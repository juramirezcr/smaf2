<?php

namespace App\Services\Sip;

use App\Models\PortaoneAccount;
use App\Models\SipCall;
use App\Models\SipIpBlock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\IpUtils;

/** Actividad por dirección IP y reglas sobre cuáles se pueden bloquear. */
class SipAddressService
{
    private const LIMIT = 200;

    private const PROTECTED_NETWORKS = ['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.168.0.0/16', '224.0.0.0/3'];

    public function __construct(private readonly IpCountry $countries) {}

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

        $ips = $auth->keys()->merge($calls->keys())->unique()->values();

        // Cada IP debe traer sus dos mitades, aunque solo encabezara una de las listas.
        $auth = $this->authQuery($since)->whereIn('ip', $ips)->groupBy('ip')->get()->keyBy('ip');
        $calls = $this->callQuery($since)->whereIn('source_ip', $ips)->groupBy('source_ip')->get()->keyBy('ip');

        return $this->describe($ips, $auth, $calls)
            ->sortByDesc(fn (array $row) => [$row['invalidAccount'], $row['failedAuth'], $row['calls']])
            ->take(self::LIMIT)
            ->values();
    }

    /** Actividad de una IP en toda la retención. */
    public function find(string $ip): array
    {
        $since = CarbonImmutable::now('UTC')->subMinutes($this->retentionMinutes());

        return $this->describe(
            collect([$ip]),
            $this->authQuery($since)->where('ip', $ip)->groupBy('ip')->get()->keyBy('ip'),
            $this->callQuery($since)->where('source_ip', $ip)->groupBy('source_ip')->get()->keyBy('ip'),
        )->first();
    }

    /** Por qué no se puede bloquear, o null si se puede. */
    public function protectionReason(string $ip, bool $isAccount, int $successes): ?string
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return 'No es una dirección IPv4 válida';
        }

        $own = array_filter(array_map('trim', explode(',', (string) config('smaf.siplog.allowlist'))));

        if (IpUtils::checkIp($ip, [...self::PROTECTED_NETWORKS, ...$own])) {
            return 'IP propia o de red privada';
        }

        if ($isAccount) {
            return 'Es una cuenta de un cliente en PortaOne';
        }

        return $successes > 0 ? 'Tiene registros o llamadas autorizadas' : null;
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

    public function retentionMinutes(): int
    {
        return 60 * max(1, (int) config('smaf.siplog.retention_hours'));
    }

    private function authQuery(CarbonImmutable $since)
    {
        return DB::table('sip_ip_stats')
            ->where('seen_at', '>=', $since->format('Y-m-d H:i:s'))
            ->selectRaw('ip, sum(register_ok) as register_ok, sum(register_failed) as register_failed, sum(call_ok) as call_ok, sum(call_failed) as call_failed, sum(invalid_account) as invalid_account, max(seen_at) as seen_at');
    }

    private function callQuery(CarbonImmutable $since)
    {
        return SipCall::query()
            ->whereNotNull('source_ip')
            ->where('first_at', '>=', $since->format('Y-m-d H:i:s.v'))
            ->selectRaw('source_ip as ip, count(*) as calls, sum(case when final_status between 200 and 299 then 1 else 0 end) as answered, max(first_at) as seen_at')
            ->toBase();
    }

    private function describe(Collection $ips, Collection $auth, Collection $calls): Collection
    {
        // En PortaOne las troncales autenticadas por IP usan la propia IP como cuenta.
        $accounts = PortaoneAccount::query()->whereIn('account_id', $ips)->pluck('account_id')->flip();
        $blocks = SipIpBlock::query()->active()->whereIn('ip', $ips)->get()->keyBy('ip');
        // Autorizaciones en toda la retención: protegen aunque la ventana vista sea corta.
        $successes = DB::table('sip_ip_stats')
            ->whereIn('ip', $ips)
            ->groupBy('ip')
            ->selectRaw('ip, sum(register_ok) + sum(call_ok) as total')
            ->pluck('total', 'ip');
        $answeredEver = SipCall::query()->whereIn('source_ip', $ips)->whereBetween('final_status', [200, 299])->distinct()->pluck('source_ip')->flip();

        return $ips->map(function (string $ip) use ($auth, $calls, $accounts, $blocks, $successes, $answeredEver) {
            $a = $auth->get($ip);
            $c = $calls->get($ip);
            $isAccount = $accounts->has($ip);
            $ok = (int) ($successes[$ip] ?? 0) + ($answeredEver->has($ip) ? 1 : 0);
            $protection = $this->protectionReason($ip, $isAccount, $ok);
            $block = $blocks->get($ip);
            $failed = (int) ($a->register_failed ?? 0) + (int) ($a->call_failed ?? 0);

            return [
                'ip' => $ip,
                'country' => $this->countries->lookup($ip),
                'calls' => (int) ($c->calls ?? 0),
                'answered' => (int) ($c->answered ?? 0),
                'registerOk' => (int) ($a->register_ok ?? 0),
                'registerFailed' => (int) ($a->register_failed ?? 0),
                'callRejected' => (int) ($a->call_failed ?? 0),
                'invalidAccount' => (int) ($a->invalid_account ?? 0),
                'failedAuth' => $failed,
                'kind' => $isAccount ? 'client' : ($ok > 0 ? 'registered' : ($protection === null ? 'unknown' : 'own')),
                'protection' => $protection,
                // Solo se ofrece bloquear lo desconocido que además está fallando.
                'canBlock' => $protection === null && $block === null && $failed > 0,
                'blockedUntil' => $block?->expires_at->toIso8601String(),
            ];
        });
    }
}
