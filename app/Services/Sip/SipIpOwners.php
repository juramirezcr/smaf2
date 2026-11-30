<?php

namespace App\Services\Sip;

use App\Models\PortaoneAccount;
use App\Models\PortaoneCustomer;
use App\Models\SipCall;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** A qué cliente de PortaOne pertenece cada IP, según las cuentas que la usan. */
class SipIpOwners
{
    private const PER_IP = 3;

    /**
     * @param  Collection<int, string>  $ips
     * @return array<string, array{customers: array<int, string>, accounts: array<int, string>, targeted: array<int, string>}>
     */
    public function resolve(Collection $ips): array
    {
        $used = [];
        $tried = [];

        foreach (DB::table('sip_ip_stats')->whereIn('ip', $ips)->where(fn ($q) => $q->where('ok_accounts', '!=', '')->orWhere('accounts', '!=', ''))->orderByDesc('seen_at')->limit(5000)->get(['ip', 'ok_accounts', 'accounts']) as $row) {
            foreach (array_filter(explode(',', $row->ok_accounts)) as $account) {
                $used[$row->ip][$account] = null;
            }

            foreach (array_filter(explode(',', $row->accounts)) as $account) {
                $tried[$row->ip][$account] = null;
            }
        }

        // Llamadas contestadas: la cuenta facturada y su número de customer.
        foreach (SipCall::query()->whereIn('source_ip', $ips)->whereNotNull('account')->whereBetween('final_status', [200, 299])->select('source_ip', 'account', 'i_customer')->distinct()->limit(5000)->toBase()->get() as $row) {
            $used[$row->source_ip][$row->account] = $row->i_customer;
        }

        // En las troncales por IP, la propia IP es la cuenta.
        foreach ($ips as $ip) {
            $used[$ip][$ip] ??= null;
        }

        // concat y no merge: las dos listas usan la IP como clave y merge pisaría una.
        $names = collect(array_values($used))->concat(array_values($tried))->flatMap(fn (array $accounts) => array_keys($accounts))->map(fn ($a) => (string) $a)->unique()->values();
        $accounts = PortaoneAccount::query()->whereIn('account_id', $names)->get(['account_id', 'client_id', 'i_customer'])->keyBy('account_id');
        $customers = PortaoneCustomer::query()
            ->whereIn('i_customer', $accounts->pluck('i_customer')->merge(collect($used)->flatMap(fn (array $a) => array_values($a)))->filter()->unique())
            ->get(['client_id', 'i_customer', 'name']);

        $nameOf = function (string $account, $iCustomer) use ($accounts, $customers): ?string {
            $known = $accounts->get($account);
            $customer = $known !== null
                ? $customers->first(fn ($c) => $c->client_id === $known->client_id && (int) $c->i_customer === (int) $known->i_customer)
                : ($iCustomer === null ? null : $customers->first(fn ($c) => (int) $c->i_customer === (int) $iCustomer));

            return $customer?->name;
        };

        $result = [];

        foreach ($ips as $ip) {
            $owners = ['customers' => [], 'accounts' => [], 'targeted' => []];

            foreach ($used[$ip] ?? [] as $account => $iCustomer) {
                $account = (string) $account;
                $name = $nameOf($account, $iCustomer);

                // La IP como cuenta solo cuenta si de verdad existe en PortaOne.
                if ($account === $ip && ! $accounts->has($ip)) {
                    continue;
                }

                $owners['accounts'][] = $account;

                if ($name !== null) {
                    $owners['customers'][] = $name;
                }
            }

            // Cuentas reales contra las que se intentó sin éxito: posible intrusión.
            foreach (array_keys($tried[$ip] ?? []) as $account) {
                $account = (string) $account;

                // Si la cuenta existe, se anota aunque no se conozca el nombre del customer.
                if ($accounts->has($account)) {
                    $owners['targeted'][] = $nameOf($account, null) ?? $account;
                }
            }

            $result[$ip] = array_map(fn (array $values) => array_slice(array_values(array_unique($values)), 0, self::PER_IP), $owners);
        }

        return $result;
    }
}
