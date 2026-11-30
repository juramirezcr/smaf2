<?php

namespace App\Console\Commands;

use App\Models\SipIpBlock;
use App\Services\Sip\SipAddressService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class AutoBlockSipAddresses extends Command
{
    protected $signature = 'smaf:auto-block-sip';

    protected $description = 'Bloquea las IP desconocidas que acumulan solicitudes sin autorización.';

    public function handle(SipAddressService $addresses): int
    {
        $threshold = (int) config('smaf.siplog.auto_block_failures');

        if ($threshold < 1) {
            return self::SUCCESS;
        }

        $minutes = max(1, (int) config('smaf.siplog.auto_block_minutes'));

        $blocked = 0;

        foreach ($addresses->offenders($minutes, $threshold) as $ip) {
            // Un desbloqueo manual se respeta: no se vuelve a bloquear sola en un día.
            if (SipIpBlock::query()->where('ip', $ip)->where(fn ($q) => $q->where('released_at', '>', now()->subDay())->orWhere(fn ($q) => $q->whereNull('released_at')->where('expires_at', '>', now())))->exists()) {
                continue;
            }

            // Solo las desconocidas: ni cuentas de clientes, ni IP con alguna autorización, ni propias.
            $address = $addresses->find($ip);

            // Si intenta cuentas que existen, puede ser un cliente con la clave mal: se decide a mano.
            if ($address['kind'] !== 'unknown' || $address['targeted'] !== []) {
                continue;
            }

            $count = $addresses->find($ip, $minutes)['unauthorized'];

            SipIpBlock::create([
                'ip' => $ip,
                'user_id' => null,
                'reason' => "{$count} solicitudes sin autorización en {$minutes} min",
                'expires_at' => SipIpBlock::nextExpiry($ip),
            ]);
            Log::warning('IP SIP bloqueada automáticamente', ['ip' => $ip, 'unauthorized' => $count]);
            $blocked++;
        }

        $this->info("IP bloqueadas automáticamente: {$blocked}.");

        return self::SUCCESS;
    }
}
