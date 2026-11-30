<?php

namespace App\Http\Controllers;

use App\Models\SipCall;
use App\Models\SipIpBlock;
use App\Models\SipLogFile;
use App\Models\User;
use App\Services\Sip\SipAddressService;
use App\Services\Sip\SipLogParser;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SipAddressController extends Controller
{
    private const TRACED_CALLS = 5;

    private const MAX_FILES = 10;

    private const MAX_MESSAGES = 200;

    public function __construct(private readonly SipAddressService $addresses) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'window' => ['nullable', 'in:15,60,360,1440'],
            'ip' => ['nullable', 'string', 'max:15', 'regex:/^[0-9.]+$/'],
        ]);
        $window = (int) ($filters['window'] ?? 60);

        return Inertia::render('SipTraces/Addresses', [
            'autoBlock' => [
                'failures' => (int) config('smaf.siplog.auto_block_failures'),
                'minutes' => (int) config('smaf.siplog.auto_block_minutes'),
                'hours' => (int) config('smaf.siplog.auto_block_hours'),
                'repeatHours' => (int) config('smaf.siplog.auto_block_repeat_hours'),
            ],
            'window' => $window,
            'search' => $filters['ip'] ?? '',
            'addresses' => fn () => $this->addresses->summary($window, $filters['ip'] ?? null),
            'blocks' => fn () => $this->blockHistory(SipIpBlock::query()->active()),
            'blocklistSeconds' => $this->secondsSinceFetch(),
        ]);
    }

    public function show(string $ip): Response
    {
        abort_unless(filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false, 404);

        $calls = SipCall::query()->where(fn ($q) => $q->where('source_ip', $ip)->orWhere('challenged_ip', $ip))->orderByDesc('first_at')->limit(50)->get();
        $rejected = DB::table('sip_ip_stats')->where('ip', $ip)->where('accounts', '!=', '')->orderByDesc('seen_at')->limit(100)->get(['accounts']);

        return Inertia::render('SipTraces/Address', [
            'address' => $this->addresses->find($ip),
            'rejectedAccounts' => $rejected->flatMap(fn (object $row) => explode(',', $row->accounts))->unique()->take(50)->values(),
            'calls' => $calls->map(fn (SipCall $call) => [
                'id' => $call->id,
                'from' => $call->from_user,
                'to' => $call->to_user,
                'account' => $call->account,
                'status' => $call->final_status === null ? null : (int) $call->final_status,
                'startedAt' => $this->iso($call->first_at),
            ]),
            'messages' => $this->messages($ip, $calls->take(self::TRACED_CALLS)),
            'history' => $this->blockHistory(SipIpBlock::query()->where('ip', $ip)),
            'blocklistSeconds' => $this->secondsSinceFetch(),
        ]);
    }

    public function block(Request $request, string $ip): RedirectResponse
    {
        $validated = $request->validate(['hours' => ['required', 'integer', 'in:0,1,24,168,720']]);
        $address = $this->addresses->find($ip);

        // La regla se comprueba aquí: ocultar el botón no basta.
        if (! $address['canBlock']) {
            throw ValidationException::withMessages(['ip' => $address['protection'] ?? 'La IP ya está bloqueada o no tiene rechazos.']);
        }

        SipIpBlock::create([
            'ip' => $ip,
            'user_id' => $request->user()->id,
            'reason' => "Manual: {$address['unauthorized']} sin autorización, ".($address['calls'] - $address['answered']).' llamadas no contestadas',
            // 0 horas = permanente.
            'expires_at' => (int) $validated['hours'] === 0 ? SipIpBlock::PERMANENT : now()->addHours((int) $validated['hours']),
        ]);
        Log::warning('IP SIP bloqueada', ['ip' => $ip, 'user_id' => $request->user()->id, 'hours' => $validated['hours']]);

        return back();
    }

    public function release(Request $request, string $ip): RedirectResponse
    {
        SipIpBlock::query()->active()->where('ip', $ip)->update(['released_at' => now(), 'released_by' => $request->user()->id]);
        Log::warning('IP SIP desbloqueada', ['ip' => $ip, 'user_id' => $request->user()->id]);

        return back();
    }

    private function blockHistory($query): Collection
    {
        $blocks = $query->latest('id')->limit(100)->get();
        $users = User::query()->whereIn('id', $blocks->pluck('user_id')->merge($blocks->pluck('released_by'))->filter())->pluck('name', 'id');

        return $blocks->map(fn (SipIpBlock $block) => [
            'ip' => $block->ip,
            'reason' => $block->reason,
            'by' => $block->user_id === null ? 'Automático' : ($users[$block->user_id] ?? '—'),
            'createdAt' => $block->created_at->toIso8601String(),
            'expiresAt' => $block->isPermanent() ? null : $block->expires_at->toIso8601String(),
            'releasedAt' => $block->released_at?->toIso8601String(),
            'releasedBy' => $users[$block->released_by] ?? null,
        ]);
    }

    /** Segundos desde que el PortaSIP consultó la lista; null si nunca (nadie aplica los bloqueos). */
    private function secondsSinceFetch(): ?int
    {
        $fetched = Cache::get(SipBlocklistController::FETCHED_KEY);

        return $fetched === null ? null : max(0, now()->getTimestamp() - (int) $fetched);
    }

    /** Mensajes SIP intercambiados con la IP en sus llamadas más recientes. */
    private function messages(string $ip, Collection $calls): array
    {
        if ($calls->isEmpty()) {
            return [];
        }

        $wanted = $calls->pluck('call_id')->flip()->all();
        $files = SipLogFile::query()
            ->whereIn('id', DB::table('sip_call_files')->whereIn('sip_call_id', $calls->pluck('id'))->select('sip_log_file_id'))
            ->orderByDesc('id')
            ->limit(self::MAX_FILES)
            ->get();
        $messages = [];

        foreach ($files as $file) {
            if (! Storage::exists($file->storage_path)) {
                continue;
            }

            $parser = new SipLogParser(config('smaf.siplog.timezone'), new DateTimeImmutable($file->created_at->toIso8601String()));

            foreach ($parser->parseFile(Storage::path($file->storage_path), $wanted) as $message) {
                if (str_starts_with($message['source'], $ip.':') || str_starts_with($message['destination'], $ip.':')) {
                    $messages[$message['hash']] = $message;
                }
            }
        }

        return collect(array_values($messages))
            ->sortByDesc('occurred_at')
            ->take(self::MAX_MESSAGES)
            ->values()
            ->map(fn (array $m) => [
                'time' => $this->iso($m['occurred_at']),
                'direction' => str_starts_with($m['destination'], $ip.':') ? 'sent' : 'received',
                'summary' => $m['summary'].($m['status_code'] === null ? '' : " ({$m['method']})"),
                'raw' => $m['raw'],
            ])
            ->all();
    }

    private function iso(?string $utc): ?string
    {
        return $utc === null ? null : CarbonImmutable::parse($utc, 'UTC')->format('Y-m-d\TH:i:s.v\Z');
    }
}
