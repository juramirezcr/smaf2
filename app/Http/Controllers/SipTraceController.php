<?php

namespace App\Http\Controllers;

use App\Models\SipCall;
use App\Models\SipLogFile;
use App\Services\Sip\SipLogParser;
use App\Services\Sip\SipLogUploader;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class SipTraceController extends Controller
{
    private const MAX_TRACE_MESSAGES = 1000;

    private const MAX_TRACE_FILES = 60;

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'from' => ['nullable', 'string', 'max:64'],
            'to' => ['nullable', 'string', 'max:64'],
            'call_id' => ['nullable', 'string', 'max:191'],
            'status' => ['nullable', 'in:answered,failed,pending'],
            'since' => ['nullable', 'date'],
            'until' => ['nullable', 'date'],
        ]);

        $timezone = $request->user()->effectiveTimezone();
        // Las fechas del filtro vienen en la hora del usuario; la base guarda UTC.
        $utc = fn (string $value) => CarbonImmutable::parse($value, $timezone)->utc()->format('Y-m-d H:i:s.v');

        $calls = SipCall::query()
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->where('from_user', 'like', '%'.$v.'%'))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->where('to_user', 'like', '%'.$v.'%'))
            ->when($filters['call_id'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('call_id', 'like', '%'.$v.'%')->orWhere('conf_id', 'like', '%'.$v.'%')))
            ->when(($filters['status'] ?? null) === 'answered', fn ($q) => $q->whereBetween('final_status', [200, 299]))
            ->when(($filters['status'] ?? null) === 'failed', fn ($q) => $q->where('final_status', '>=', 300))
            ->when(($filters['status'] ?? null) === 'pending', fn ($q) => $q->whereNull('final_status'))
            ->when($filters['since'] ?? null, fn ($q, $v) => $q->where('first_at', '>=', $utc($v)))
            ->when($filters['until'] ?? null, fn ($q, $v) => $q->where('first_at', '<=', $utc($v)))
            ->orderByDesc('first_at')
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString()
            ->through(fn (SipCall $call) => $this->callData($call));

        return Inertia::render('SipTraces/Index', [
            'calls' => $calls,
            'filters' => (object) $filters,
            'files' => SipLogFile::query()->latest()->latest('id')->limit(15)->get()->map(fn (SipLogFile $file) => [
                'id' => $file->id,
                'name' => $file->original_filename,
                'source' => $file->source,
                'status' => $file->status,
                'messages' => $file->messages_count,
                'calls' => $file->calls_count,
                'failureReason' => $file->failure_reason,
                'createdAt' => $file->created_at->toIso8601String(),
            ]),
            'maxUploadMb' => intdiv((int) config('smaf.siplog.max_kb'), 1024),
        ]);
    }

    public function store(Request $request, SipLogUploader $uploader): RedirectResponse
    {
        $validated = $request->validate([
            'files' => ['required', 'array', 'max:20'],
            'files.*' => ['file', 'max:'.config('smaf.siplog.max_kb')],
        ]);

        if (! $uploader->hasFreeSpace()) {
            return back()->withErrors(['files' => 'No hay espacio suficiente en el servidor para más logs SIP.']);
        }

        foreach ($validated['files'] as $upload) {
            $uploader->store($upload, 'manual', $request->user()->id);
        }

        return to_route('sip-traces.index');
    }

    public function show(SipCall $call): Response
    {
        // Una misma llamada puede tener varios Call-ID unidos por el H323-Conf-ID.
        $calls = $call->conf_id === null
            ? collect([$call])
            : SipCall::query()->where('conf_id', $call->conf_id)->get();

        return Inertia::render('SipTraces/Show', [
            'call' => $this->callData($call),
            'messages' => $this->readMessages($calls),
        ]);
    }

    /**
     * Lee de los archivos comprimidos los mensajes de la llamada.
     *
     * @param  Collection<int, SipCall>  $calls
     */
    private function readMessages(Collection $calls): Collection
    {
        $wanted = $calls->pluck('call_id')->flip()->all();
        $files = SipLogFile::query()
            ->whereIn('id', DB::table('sip_call_files')->whereIn('sip_call_id', $calls->pluck('id'))->select('sip_log_file_id'))
            ->orderBy('id')
            ->limit(self::MAX_TRACE_FILES)
            ->get();

        $messages = [];

        foreach ($files as $file) {
            if (! Storage::exists($file->storage_path)) {
                continue;
            }

            $parser = new SipLogParser(config('smaf.siplog.timezone'), new DateTimeImmutable($file->created_at->toIso8601String()));

            foreach ($parser->parseFile(Storage::path($file->storage_path), $wanted) as $message) {
                // Por hash: un mismo lote reenviado no repite mensajes.
                $messages[$message['hash']] = $message;

                if (count($messages) >= self::MAX_TRACE_MESSAGES) {
                    break 2;
                }
            }
        }

        $ordered = collect(array_values($messages))->sortBy('occurred_at')->values();

        return $this->withoutDoubleLogging($ordered)->map(fn (array $m, int $index) => [
            'id' => $index + 1,
            'time' => $this->iso($m['occurred_at']),
            'source' => $m['source'],
            'destination' => $m['destination'],
            'method' => $m['method'],
            'status' => $m['status_code'],
            'summary' => $m['summary'],
            'callId' => $m['leg_call_id'],
            'raw' => $m['raw'],
        ]);
    }

    /**
     * PortaSIP registra cada salto interno dos veces (quien envía y quien recibe).
     * Se omite la copia idéntica casi simultánea; las retransmisiones reales llegan más tarde.
     */
    private function withoutDoubleLogging(Collection $messages): Collection
    {
        $seen = [];

        return $messages->filter(function (array $m) use (&$seen) {
            // El otro extremo puede registrar las cabeceras en otro orden y anotar el rport.
            $lines = array_filter(explode("\n", preg_replace('~rport=\d+~', 'rport', $m['raw'])));
            sort($lines);
            $key = sha1("{$m['source']}|{$m['destination']}|".implode("\n", $lines));
            $time = $m['occurred_at'] === null ? null : (float) CarbonImmutable::parse($m['occurred_at'], 'UTC')->format('U.u');
            $duplicate = isset($seen[$key]) && $time !== null && $time - $seen[$key] < 0.1;
            $seen[$key] = $time;

            return ! $duplicate;
        })->values();
    }

    private function callData(SipCall $call): array
    {
        return [
            'id' => $call->id,
            'callId' => $call->call_id,
            'confId' => $call->conf_id,
            'from' => $call->from_user,
            'to' => $call->to_user,
            'startedAt' => $this->iso($call->first_at),
            'endedAt' => $this->iso($call->last_at),
            'status' => $call->final_status === null ? null : (int) $call->final_status,
            'messages' => (int) $call->message_count,
        ];
    }

    private function iso(?string $utc): ?string
    {
        return $utc === null ? null : CarbonImmutable::parse($utc, 'UTC')->format('Y-m-d\TH:i:s.v\Z');
    }
}
