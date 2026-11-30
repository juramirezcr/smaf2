<?php

namespace App\Console\Commands;

use App\Models\PortaoneAccount;
use App\Models\PortaoneCustomer;
use App\Models\SipIpBlock;
use App\Services\AdminAlertNotifier;
use App\Services\Sip\IpCountry;
use App\Services\Sip\SipAddressService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class NotifySipAccountProblems extends Command
{
    protected $signature = 'smaf:notify-sip-account-problems';

    protected $description = 'Avisa por Telegram cuando una cuenta existente acumula intentos sin autorización.';

    private const MAX_PER_MESSAGE = 10;

    /** No repetir el aviso de la misma IP antes de este tiempo. */
    private const REPEAT_HOURS = 6;

    public function handle(SipAddressService $addresses, IpCountry $countries, AdminAlertNotifier $notifier): int
    {
        $threshold = max(1, (int) config('smaf.siplog.notify_failures'));
        $minutes = max(1, (int) config('smaf.siplog.auto_block_minutes'));

        if ((int) config('smaf.siplog.notify_failures') < 1) {
            return self::SUCCESS;
        }

        $items = [];

        foreach ($addresses->offenders($minutes, $threshold) as $ip) {
            if (count($items) === self::MAX_PER_MESSAGE) {
                break;
            }

            if (Cache::has("sip-account-problem:{$ip}")) {
                continue;
            }

            $accounts = $this->existingAccountsTried($ip, $minutes);

            if ($accounts === []) {
                continue;
            }

            $address = $addresses->find($ip, $minutes);

            // Las desconocidas se bloquean solas y se avisan al bloquearse.
            if ($address['kind'] === 'unknown' && (int) config('smaf.siplog.auto_block_failures') > 0) {
                continue;
            }

            if (SipIpBlock::query()->active()->where('ip', $ip)->exists()) {
                continue;
            }

            $items[$ip] = implode("\n", [
                'Cliente: <b>'.e(implode(', ', array_unique(array_filter(array_column($accounts, 'customer')))) ?: '—').'</b>',
                'Cuentas: '.e(implode(', ', array_column($accounts, 'account'))),
                'IP: '.e($ip).' ('.e($countries->lookup($ip) ?? 'sin país').')',
                "Sin autorización: {$address['unauthorized']} en {$minutes} min",
                'Estado: IP válida, sin bloquear',
            ]);
        }

        if ($items === []) {
            return self::SUCCESS;
        }

        $message = "<b>Problemas de autenticación en cuentas</b>\nPosible clave mal configurada o intento de intrusión.\n\n"
            .implode("\n\n", $items)
            ."\n\n".route('sip-traces.ips.index');

        if ($notifier->notify($message)) {
            foreach (array_keys($items) as $ip) {
                Cache::put("sip-account-problem:{$ip}", true, now()->addHours(self::REPEAT_HOURS));
            }

            $this->info('Aviso enviado: '.count($items).' IP.');
        }

        return self::SUCCESS;
    }

    /** @return array<int, array{account: string, customer: string|null}> */
    private function existingAccountsTried(string $ip, int $minutes): array
    {
        $tried = DB::table('sip_ip_stats')
            ->where('ip', $ip)
            ->where('seen_at', '>=', now()->utc()->subMinutes($minutes)->format('Y-m-d H:i:s'))
            ->where('accounts', '!=', '')
            ->pluck('accounts')
            ->flatMap(fn (string $list) => explode(',', $list))
            ->unique()
            ->values();

        return PortaoneAccount::query()
            ->whereIn('account_id', $tried)
            ->limit(5)
            ->get(['account_id', 'client_id', 'i_customer'])
            ->map(fn (PortaoneAccount $account) => [
                'account' => $account->account_id,
                'customer' => PortaoneCustomer::query()->where('client_id', $account->client_id)->where('i_customer', $account->i_customer)->value('name'),
            ])
            ->all();
    }
}
