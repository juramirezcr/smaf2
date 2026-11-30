<?php

namespace App\Console\Commands;

use App\Models\SipCall;
use App\Models\SipLogFile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PruneSipLogs extends Command
{
    protected $signature = 'smaf:prune-sip-logs';

    protected $description = 'Borra los logs SIP (y las llamadas que solo estaban en ellos) con más horas que la retención configurada.';

    private const CHUNK = 5000;

    public function handle(): int
    {
        $cutoff = now()->subHours(max(1, (int) config('smaf.siplog.retention_hours')));
        $files = 0;

        // El vínculo con las llamadas se borra en cascada junto con el archivo.
        SipLogFile::query()->where('created_at', '<', $cutoff)->eachById(function (SipLogFile $file) use (&$files) {
            Storage::delete($file->storage_path);
            $file->delete();
            $files++;
        });

        $calls = 0;

        do {
            $ids = SipCall::query()
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('sip_call_files')->whereColumn('sip_call_files.sip_call_id', 'sip_calls.id'))
                ->limit(self::CHUNK)
                ->pluck('id');
            $calls += SipCall::query()->whereIn('id', $ids)->delete();
        } while ($ids->count() === self::CHUNK);

        $this->info("Logs SIP: {$files} archivos y {$calls} llamadas borrados.");

        return self::SUCCESS;
    }
}
