<?php

namespace App\Http\Controllers;

use App\Models\PortaoneAccount;
use App\Models\PortaoneCustomer;
use App\Models\SipCall;
use App\Models\SipLogFile;
use App\Services\Sip\SipAddressService;
use App\Services\Sip\SipLogParser;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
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
            'window' => ['nullable', 'in:5,15,60,360,1440'],
            'account' => ['nullable', 'string', 'max:100'],
            'code' => ['nullable', 'integer', 'between:100,699'],
        ]);

        $timezone = $request->user()->effectiveTimezone();
        // Las fechas del filtro vienen en la hora del usuario; la base guarda UTC.
        $utc = fn (string $value) => CarbonImmutable::parse($value, $timezone)->utc()->format('Y-m-d H:i:s.v');
        $window = (int) ($filters['window'] ?? 0);

        $accounts = $this->accountFilter($filters['account'] ?? null);

        // Como funciones: el refresco automático pide solo lo que necesita.
        return Inertia::render('SipTraces/Index', [
            'calls' => fn () => $this->withNames(SipCall::query()
                ->when($accounts, $accounts)
                ->when($filters['code'] ?? null, fn ($q, $v) => $q->where('final_status', $v))
                ->when($filters['from'] ?? null, fn ($q, $v) => $q->where('from_user', 'like', '%'.$v.'%'))
                ->when($filters['to'] ?? null, fn ($q, $v) => $q->where('to_user', 'like', '%'.$v.'%'))
                ->when($filters['call_id'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('call_id', 'like', '%'.$v.'%')->orWhere('conf_id', 'like', '%'.$v.'%')))
                ->when(($filters['status'] ?? null) === 'answered', fn ($q) => $q->whereBetween('final_status', [200, 299]))
                ->when(($filters['status'] ?? null) === 'failed', fn ($q) => $q->where('final_status', '>=', 300))
                ->when(($filters['status'] ?? null) === 'pending', fn ($q) => $q->whereNull('final_status'))
                // El atajo de "últimos N minutos" tiene prioridad sobre las fechas.
                ->when($window, fn ($q) => $q->where('first_at', '>=', now()->utc()->subMinutes($window)->format('Y-m-d H:i:s.v')))
                ->when(! $window && ($filters['since'] ?? null), fn ($q) => $q->where('first_at', '>=', $utc($filters['since'])))
                ->when(! $window && ($filters['until'] ?? null), fn ($q) => $q->where('first_at', '<=', $utc($filters['until'])))
                ->orderByDesc('first_at')
                ->orderByDesc('id')
                ->paginate(50)
                ->withQueryString()),
            'filters' => (object) $filters,
            'sync' => fn () => $this->syncStatus(),
        ]);
    }

    public function dashboard(Request $request): Response
    {
        $validated = $request->validate(['window' => ['nullable', 'in:15,60,360,1440']]);
        $window = (int) ($validated['window'] ?? 60);

        return Inertia::render('SipTraces/Dashboard', [
            'window' => $window,
            'incidents' => fn () => Cache::remember("sip-incidents:{$window}", 60, fn () => app(SipAddressService::class)->incidents($window)),
            // En ventanas largas son cientos de miles de filas: se reutiliza el cálculo.
            'stats' => Cache::remember("sip-dashboard:{$window}", $window > 60 ? 120 : 30, fn () => $this->stats($window)),
        ]);
    }

    private function stats(int $window): array
    {
        $bucket = [15 => 1, 60 => 2, 360 => 10, 1440 => 30][$window];
        $end = CarbonImmutable::now('UTC');
        $since = $end->subMinutes($window);
        $calls = fn () => SipCall::query()->where('first_at', '>=', $since->format('Y-m-d H:i:s.v'));

        // substr sirve igual en MySQL y en SQLite para agrupar por minuto.
        $rows = $calls()
            ->selectRaw('substr(first_at, 1, 16) as minute, final_status, count(*) as total')
            ->groupByRaw('substr(first_at, 1, 16), final_status')
            ->toBase()
            ->get();

        $size = $bucket * 60;
        $first = intdiv($since->getTimestamp(), $size) * $size;
        $series = [];

        for ($time = $first; $time <= $end->getTimestamp(); $time += $size) {
            $series[$time] = ['time' => CarbonImmutable::createFromTimestampUTC($time)->format('Y-m-d\TH:i:s\Z'), 'answered' => 0, 'other' => 0];
        }

        $byStatus = [];

        foreach ($rows as $row) {
            $status = $row->final_status === null ? 0 : (int) $row->final_status;
            $byStatus[$status] = ($byStatus[$status] ?? 0) + (int) $row->total;
            $time = intdiv(CarbonImmutable::parse($row->minute, 'UTC')->getTimestamp(), $size) * $size;

            if (isset($series[$time])) {
                $series[$time][$status >= 200 && $status < 300 ? 'answered' : 'other'] += (int) $row->total;
            }
        }

        arsort($byStatus);

        $counts = 'count(*) as total, sum(case when final_status between 200 and 299 then 1 else 0 end) as answered, sum(case when final_status >= 300 then 1 else 0 end) as failed';
        $accounts = $calls()
            ->whereNotNull('account')
            ->selectRaw("account, max(i_customer) as i_customer, {$counts}")
            ->groupBy('account')
            ->orderByDesc('total')
            ->limit(10)
            ->get();
        $names = $this->customerNames($accounts);

        return [
            'bucketMinutes' => $bucket,
            'series' => array_values($series),
            'results' => collect($byStatus)->map(fn (int $total, int $status) => ['status' => $status ?: null, 'total' => $total])->values(),
            'withAccount' => $calls()->whereNotNull('account')->count(),
            'accounts' => $accounts->map(fn (SipCall $row) => [
                'account' => $row->account,
                'customer' => $names[$row->account] ?? null,
                'total' => (int) $row->total,
                'answered' => (int) $row->answered,
                'failed' => (int) $row->failed,
            ]),
            'failedDestinations' => $calls()
                ->where('final_status', '>=', 300)
                ->whereNotNull('to_user')
                ->selectRaw('to_user, count(*) as total')
                ->groupBy('to_user')
                ->orderByDesc('total')
                ->limit(10)
                ->toBase()
                ->get()
                ->map(fn (object $row) => ['to' => $row->to_user, 'total' => (int) $row->total]),
            'generatedAt' => $end->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    /** Filtro por número de cuenta o por nombre del customer. */
    private function accountFilter(?string $value): ?Closure
    {
        if ($value === null || $value === '') {
            return null;
        }

        $customers = PortaoneCustomer::query()->where('name', 'like', '%'.$value.'%')->limit(200)->pluck('i_customer');

        return fn ($query) => $query->where(fn ($q) => $q->where('account', 'like', '%'.$value.'%')->orWhereIn('i_customer', $customers));
    }

    /** Convierte la página de llamadas agregando el nombre del customer de cada cuenta. */
    private function withNames(LengthAwarePaginator $calls): LengthAwarePaginator
    {
        $names = $this->customerNames($calls->getCollection());

        return $calls->through(fn (SipCall $call) => $this->callData($call, $names[$call->account] ?? null));
    }

    /**
     * Nombre del customer por cuenta: primero por la cuenta sincronizada y, si no
     * está, por el número de customer que trae la señalización.
     *
     * @return array<string, string>
     */
    private function customerNames(Collection $rows): array
    {
        $rows = $rows->whereNotNull('account');

        if ($rows->isEmpty()) {
            return [];
        }

        $accounts = PortaoneAccount::query()->whereIn('account_id', $rows->pluck('account')->unique())->get(['account_id', 'client_id', 'i_customer'])->keyBy('account_id');
        $customers = PortaoneCustomer::query()
            ->whereIn('i_customer', $accounts->pluck('i_customer')->merge($rows->pluck('i_customer'))->filter()->unique())
            ->get(['client_id', 'i_customer', 'name']);
        $names = [];

        foreach ($rows as $row) {
            $account = $accounts->get($row->account);
            $customer = $account !== null
                ? $customers->first(fn ($c) => $c->client_id === $account->client_id && (int) $c->i_customer === (int) $account->i_customer)
                : $customers->first(fn ($c) => (int) $c->i_customer === (int) $row->i_customer);

            if ($customer !== null) {
                $names[$row->account] = $customer->name;
            }
        }

        return $names;
    }

    /** Estado de la recepción: qué se está procesando y cuál fue el último archivo. */
    private function syncStatus(): array
    {
        $queued = SipLogFile::query()->whereIn('status', ['pending', 'processing']);
        $current = (clone $queued)->orderByRaw("status = 'processing' desc")->orderBy('id')->first();
        $last = SipLogFile::query()->whereNotNull('processed_at')->latest('processed_at')->latest('id')->first();
        $received = SipLogFile::query()->latest('id')->first();

        return [
            'queued' => $queued->count(),
            'current' => $current === null ? null : $this->fileData($current),
            'last' => $last === null ? null : $this->fileData($last),
            // Calculado en el servidor para no depender del reloj del navegador.
            'secondsSinceReceived' => $received === null ? null : (int) abs(now()->diffInSeconds($received->created_at)),
        ];
    }

    private function fileData(SipLogFile $file): array
    {
        return [
            'id' => $file->id,
            'name' => $file->original_filename,
            'source' => $file->source,
            'status' => $file->status,
            'progress' => (int) $file->progress,
            'messages' => (int) $file->messages_count,
            'calls' => (int) $file->calls_count,
            'sizeBytes' => (int) $file->size_bytes,
            'durationMs' => $file->duration_ms === null ? null : (int) $file->duration_ms,
            'receivedAt' => $file->created_at->toIso8601String(),
            'processedAt' => $file->processed_at?->toIso8601String(),
            'failureReason' => $file->failure_reason,
        ];
    }

    public function show(SipCall $call): Response
    {
        // Una misma llamada puede tener varios Call-ID unidos por el H323-Conf-ID.
        $calls = $call->conf_id === null
            ? collect([$call])
            : SipCall::query()->where('conf_id', $call->conf_id)->get();

        return Inertia::render('SipTraces/Show', [
            'call' => $this->callData($call, $this->customerNames(collect([$call]))[$call->account] ?? null),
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

    private function callData(SipCall $call, ?string $customer = null): array
    {
        return [
            'account' => $call->account,
            'customer' => $customer,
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
