<?php

namespace App\Console\Commands;

use App\Models\SipIpBlock;
use App\Services\Sip\IpCountry;
use App\Services\Sip\SipAddressService;
use App\Services\Sip\SipNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class NotifySipAccountProblems extends Command
{
    protected $signature = 'smaf:notify-sip-account-problems';

    protected $description = 'Avisa por Telegram cuando una cuenta existente acumula intentos sin autorización.';

    /** No repetir el aviso de la misma IP antes de este tiempo. */
    private const REPEAT_HOURS = 6;

    public function handle(SipAddressService $addresses, IpCountry $countries, SipNotifier $notifier): int
    {
        $threshold = (int) config('smaf.siplog.notify_failures');
        $minutes = max(1, (int) config('smaf.siplog.auto_block_minutes'));

        if ($threshold < 1) {
            return self::SUCCESS;
        }

        $events = [];

        foreach ($addresses->offenders($minutes, $threshold) as $ip) {
            if (Cache::has("sip-account-problem:{$ip}")) {
                continue;
            }

            $accounts = $addresses->accountsTried($ip, $minutes);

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

            $events[] = [
                'ip' => $ip,
                'country' => $countries->lookup($ip),
                'accounts' => $accounts,
                'lines' => ["Sin autorización: {$address['unauthorized']} en {$minutes} min", 'Estado: IP válida, sin bloquear'],
            ];
        }

        if ($notifier->send('Problemas de autenticación en cuentas', $events)) {
            foreach (array_column($events, 'ip') as $ip) {
                Cache::put("sip-account-problem:{$ip}", true, now()->addHours(self::REPEAT_HOURS));
            }

            $this->info('Aviso enviado: '.count($events).' IP.');
        }

        return self::SUCCESS;
    }
}
