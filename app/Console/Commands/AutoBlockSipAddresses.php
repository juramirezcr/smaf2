<?php

namespace App\Console\Commands;

use App\Models\SipCall;
use App\Models\SipIpBlock;
use App\Services\Sip\SipAddressService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class AutoBlockSipAddresses extends Command
{
    protected $signature = 'smaf:auto-block-sip';

    protected $description = 'Bloquea las IP desconocidas que acumulan llamadas fallidas a un mismo destino.';

    public function handle(SipAddressService $addresses): int
    {
        $threshold = (int) config('smaf.siplog.auto_block_failures');

        if ($threshold < 1) {
            return self::SUCCESS;
        }

        $minutes = max(1, (int) config('smaf.siplog.auto_block_minutes'));
        $hours = max(1, (int) config('smaf.siplog.auto_block_hours'));

        $offenders = SipCall::query()
            ->whereNotNull('source_ip')
            ->whereNotNull('to_user')
            ->where('first_at', '>=', now()->utc()->subMinutes($minutes)->format('Y-m-d H:i:s.v'))
            ->where('final_status', '>=', 300)
            ->groupBy('source_ip', 'to_user')
            ->havingRaw('count(*) >= ?', [$threshold])
            ->selectRaw('source_ip, to_user, count(*) as total')
            ->orderByDesc('total')
            ->toBase()
            ->get()
            ->unique('source_ip');

        $blocked = 0;

        foreach ($offenders as $offender) {
            $ip = $offender->source_ip;

            // Un desbloqueo manual se respeta: no se vuelve a bloquear sola en un día.
            if (SipIpBlock::query()->where('ip', $ip)->where(fn ($q) => $q->where('released_at', '>', now()->subDay())->orWhere(fn ($q) => $q->whereNull('released_at')->where('expires_at', '>', now())))->exists()) {
                continue;
            }

            // Las mismas protecciones que el botón: nunca clientes, registros válidos ni IP propias.
            if ($addresses->find($ip)['protection'] !== null) {
                continue;
            }

            SipIpBlock::create([
                'ip' => $ip,
                'user_id' => null,
                'reason' => "{$offender->total} llamadas fallidas a {$offender->to_user} en {$minutes} min",
                'expires_at' => now()->addHours($hours),
            ]);
            Log::warning('IP SIP bloqueada automáticamente', ['ip' => $ip, 'to' => $offender->to_user, 'failed' => $offender->total]);
            $blocked++;
        }

        $this->info("IP bloqueadas automáticamente: {$blocked}.");

        return self::SUCCESS;
    }
}
