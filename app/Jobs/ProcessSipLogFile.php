<?php

namespace App\Jobs;

use App\Models\SipLogFile;
use App\Services\Sip\SipLogImporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ProcessSipLogFile implements ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    public function __construct(public readonly int $fileId)
    {
        // Cola propia: llegan lotes cada minuto y no deben retrasar alertas ni CDR.
        $this->onQueue('siplogs');
    }

    public function handle(SipLogImporter $importer): void
    {
        $file = SipLogFile::find($this->fileId);

        if ($file === null) {
            return;
        }

        $started = hrtime(true);
        $elapsed = fn (): int => (int) ((hrtime(true) - $started) / 1e6);
        $file->update(['status' => 'processing', 'progress' => 0]);

        try {
            $importer->import($file);
            $file->update(['progress' => 100, 'duration_ms' => $elapsed(), 'processed_at' => now()]);
        } catch (Throwable $exception) {
            report($exception);
            $file->update([
                'status' => 'failed',
                'failure_reason' => mb_substr($exception->getMessage(), 0, 1000),
                'duration_ms' => $elapsed(),
                'processed_at' => now(),
            ]);
        }
    }
}
