<?php

namespace App\Services\Sip;

use App\Models\PortaoneAccount;
use App\Models\PortaoneCustomer;
use App\Models\SipCall;
use App\Models\SipIpBlock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Actividad por dirección IP y reglas sobre cuáles se pueden bloquear. */
class SipAddressService
{
    // Tope de cada lista (más rechazos, más llamadas, más retos); la pantalla filtra y ordena la unión.
    private const LIMIT = 200;

    public function __construct(private readonly IpCountry $countries, private readonly SipIpOwners $owners) {}

    /**
     * IP con más rechazos y, después, con más llamadas.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function summary(int $minutes, ?string $search = null): Collection
    {
        $since = CarbonImmutable::now('UTC')->subMinutes($minutes);

        $auth = $this->authQuery($since)
            ->when($search, fn ($q) => $q->where('ip', 'like', $search.'%'))
            ->groupBy('ip')
            ->orderByRaw('sum(invalid_account) desc, sum(register_failed) + sum(call_failed) desc')
            ->limit(self::LIMIT)
            ->get()
            ->keyBy('ip');

        $calls = $this->callQuery($since)
            ->when($search, fn ($q) => $q->where('source_ip', 'like', $search.'%'))
            ->groupBy('source_ip')
            ->orderByDesc('calls')
            ->limit(self::LIMIT)
            ->get()
            ->keyBy('ip');

        $challenges = $this->unansweredChallenges($since)
            ->when($search, fn ($q) => $q->where('challenged_ip', 'like', $search.'%'))
            ->orderByDesc('total')
            ->limit(self::LIMIT)
            ->pluck('total', 'ip');

        $ips = $auth->keys()->merge($calls->keys())->merge($challenges->keys())->unique()->values();

        // Cada IP debe traer sus dos mitades, aunque solo encabezara una de las listas.
        $auth = $this->authQuery($since)->whereIn('ip', $ips)->groupBy('ip')->get()->keyBy('ip');
        $calls = $this->callQuery($since)->whereIn('source_ip', $ips)->groupBy('source_ip')->get()->keyBy('ip');

        $challenges = $this->unansweredChallenges($since)->whereIn('challenged_ip', $ips)->pluck('total', 'ip');

        return $this->describe($ips, $auth, $calls, $challenges)
            ->sortByDesc(fn (array $row) => [$row['calls'], $row['unauthorized'], $row['failedAuth']])
            ->values();
    }

    /** Actividad de una IP en los últimos $minutes (por defecto, toda la retención). */
    public function find(string $ip, ?int $minutes = null): array
    {
        $since = CarbonImmutable::now('UTC')->subMinutes($minutes ?? $this->retentionMinutes());

        return $this->describe(
            collect([$ip]),
            $this->authQuery($since)->where('ip', $ip)->groupBy('ip')->get()->keyBy('ip'),
            $this->callQuery($since)->where('source_ip', $ip)->groupBy('source_ip')->get()->keyBy('ip'),
            $this->unansweredChallenges($since)->where('challenged_ip', $ip)->pluck('total', 'ip'),
        )->first();
    }

    /**
     * IP con al menos $threshold solicitudes sin autorización en los últimos $minutes.
     *
     * @return Collection<int, string>
     */
    public function offenders(int $minutes, int $threshold): Collection
    {
        $since = CarbonImmutable::now('UTC')->subMinutes($minutes);
        $totals = $this->authQuery($since)->groupBy('ip')->havingRaw('sum(unauthorized) > 0')->pluck('unauthorized', 'ip')->map(fn ($n) => (int) $n);

        foreach ($this->unansweredChallenges($since)->pluck('total', 'ip') as $ip => $total) {
            $totals[$ip] = ($totals[$ip] ?? 0) + (int) $total;
        }

        return $totals->filter(fn (int $total) => $total >= $threshold)->keys();
    }

    /**
     * Cuentas existentes contra las que la IP fue rechazada, con su entorno.
     *
     * @return array<int, array{client_id: int, account: string, customer: string|null}>
     */
    public function accountsTried(string $ip, int $minutes): array
    {
        $tried = DB::table('sip_ip_stats')
            ->where('ip', $ip)
            ->where('seen_at', '>=', CarbonImmutable::now('UTC')->subMinutes($minutes)->format('Y-m-d H:i:s'))
            ->where('accounts', '!=', '')
            ->pluck('accounts')
            ->flatMap(fn (string $list) => explode(',', $list))
            ->unique()
            ->values();

        return PortaoneAccount::query()
            ->whereIn('account_id', $tried)
            ->limit(20)
            ->get(['account_id', 'client_id', 'i_customer'])
            ->map(fn (PortaoneAccount $account) => [
                'client_id' => (int) $account->client_id,
                'account' => $account->account_id,
                'customer' => PortaoneCustomer::query()->where('client_id', $account->client_id)->where('i_customer', $account->i_customer)->value('name'),
            ])
            ->all();
    }

    /** Por qué una IP no se puede bloquear ni a mano, o null si se puede. */
    public function forbiddenReason(string $ip, ?string $vendor = null): ?string
    {
        if ($vendor !== null) {
            return "Vendor en PortaOne: {$vendor}";
        }

        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return 'No es una dirección IPv4 válida';
        }

        return SipNetworks::isOwn($ip) ? 'IP propia o de red privada' : null;
    }

    public function retentionMinutes(): int
    {
        return 60 * max(1, (int) config('smaf.siplog.retention_hours'));
    }

    /** Llamadas que recibieron el reto de autenticación y nunca enviaron credenciales. */
    private function unansweredChallenges(CarbonImmutable $since)
    {
        return SipCall::query()
            ->whereNotNull('challenged_ip')
            ->whereNull('source_ip')
            ->whereNull('final_status')
            ->where('first_at', '>=', $since->format('Y-m-d H:i:s.v'))
            // Margen para que llegue la segunda solicitud, que puede venir en otro lote.
            ->where('first_at', '<=', CarbonImmutable::now('UTC')->subSeconds(90)->format('Y-m-d H:i:s.v'))
            ->groupBy('challenged_ip')
            ->selectRaw('challenged_ip as ip, count(*) as total')
            ->toBase();
    }

    /**
     * Incidencias (IP con rechazos que no son de nadie conocido) y bloqueos
     * vigentes, agrupados por país.
     */
    public function incidents(int $minutes): array
    {
        $rows = $this->summary($minutes)->filter(fn (array $row) => $row['kind'] === 'unknown' && $row['failedAuth'] > 0);
        $blocked = SipIpBlock::query()->active()->pluck('ip')->unique();
        $countries = [];
        $empty = ['addresses' => 0, 'rejected' => 0, 'blocked' => 0];

        foreach ($rows as $row) {
            $code = $row['country'] ?? '';
            $countries[$code] ??= $empty;
            $countries[$code]['addresses']++;
            $countries[$code]['rejected'] += $row['failedAuth'];
        }

        foreach ($blocked as $ip) {
            $code = $this->countries->lookup($ip) ?? '';
            $countries[$code] ??= $empty;
            $countries[$code]['blocked']++;
        }

        return [
            'blocked' => $blocked->count(),
            'addresses' => $rows->count(),
            'countries' => collect($countries)
                ->map(fn (array $data, string $code) => ['country' => $code ?: null, ...$data])
                ->sortByDesc(fn (array $row) => [$row['blocked'], $row['rejected']])
                ->values(),
        ];
    }

    private function authQuery(CarbonImmutable $since)
    {
        return DB::table('sip_ip_stats')
            ->where('seen_at', '>=', $since->format('Y-m-d H:i:s'))
            ->selectRaw('ip, sum(register_ok) as register_ok, sum(register_failed) as register_failed, sum(call_ok) as call_ok, sum(call_failed) as call_failed, sum(invalid_account) as invalid_account, sum(unauthorized) as unauthorized, max(seen_at) as seen_at');
    }

    private function callQuery(CarbonImmutable $since)
    {
        return SipCall::query()
            ->whereNotNull('source_ip')
            ->where('first_at', '>=', $since->format('Y-m-d H:i:s.v'))
            ->selectRaw('source_ip as ip, count(*) as calls, sum(case when final_status between 200 and 299 then 1 else 0 end) as answered, max(first_at) as seen_at')
            ->toBase();
    }

    private function describe(Collection $ips, Collection $auth, Collection $calls, Collection $challenges): Collection
    {
        // En PortaOne las troncales autenticadas por IP usan la propia IP como cuenta.
        $accounts = PortaoneAccount::query()->whereIn('account_id', $ips)->pluck('account_id')->flip();
        $blocks = SipIpBlock::query()->active()->whereIn('ip', $ips)->get()->keyBy('ip');
        $vendors = DB::table('sip_vendor_ips')->whereIn('ip', $ips)->pluck('vendor_name', 'ip');
        $owners = $this->owners->resolve($ips);
        // Autorizaciones en toda la retención: protegen aunque la ventana vista sea corta.
        $successes = DB::table('sip_ip_stats')
            ->whereIn('ip', $ips)
            ->groupBy('ip')
            ->selectRaw('ip, sum(register_ok) + sum(call_ok) as total')
            ->pluck('total', 'ip');
        $answeredEver = SipCall::query()->whereIn('source_ip', $ips)->whereBetween('final_status', [200, 299])->distinct()->pluck('source_ip')->flip();

        return $ips->map(function (string $ip) use ($auth, $calls, $challenges, $accounts, $blocks, $successes, $answeredEver, $vendors, $owners) {
            $a = $auth->get($ip);
            $c = $calls->get($ip);
            $isAccount = $accounts->has($ip);
            $ok = (int) ($successes[$ip] ?? 0) + ($answeredEver->has($ip) ? 1 : 0);
            $forbidden = $this->forbiddenReason($ip, $vendors[$ip] ?? null);
            $block = $blocks->get($ip);
            $unanswered = (int) ($challenges[$ip] ?? 0);
            $failed = (int) ($a->register_failed ?? 0) + (int) ($a->call_failed ?? 0) + $unanswered;
            $kind = match (true) {
                $vendors->has($ip) => 'vendor',
                $forbidden !== null => 'own',
                $isAccount => 'client',
                $ok > 0 => 'registered',
                default => 'unknown',
            };
            $calls = (int) ($c->calls ?? 0);
            $answered = (int) ($c->answered ?? 0);

            return [
                'ip' => $ip,
                ...$owners[$ip],
                'country' => $this->countries->lookup($ip),
                'calls' => $calls,
                'answered' => $answered,
                'registerOk' => (int) ($a->register_ok ?? 0),
                'registerFailed' => (int) ($a->register_failed ?? 0),
                'callRejected' => (int) ($a->call_failed ?? 0),
                'invalidAccount' => (int) ($a->invalid_account ?? 0),
                'unanswered' => $unanswered,
                'unauthorized' => (int) ($a->unauthorized ?? 0) + $unanswered,
                'failedAuth' => $failed,
                'kind' => $kind,
                'protection' => $forbidden,
                // A mano se puede bloquear cualquier IP ajena con rechazos, también la
                // de un cliente (posible intrusión); solo las desconocidas se bloquean solas.
                'canBlock' => $forbidden === null && $block === null && ($failed > 0 || $calls > $answered),
                'blockedUntil' => $block?->expires_at->toIso8601String(),
            ];
        });
    }
}
