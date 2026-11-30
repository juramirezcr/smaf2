<?php

namespace App\Services\Sip;

use App\Jobs\ProcessSipLogFile;
use App\Models\SipLogFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class SipLogUploader
{
    /** Indica si queda espacio para recibir más logs sin arriesgar la base de datos. */
    public function hasFreeSpace(): bool
    {
        return disk_free_space(storage_path()) >= (float) config('smaf.siplog.min_free_gb') * 1e9;
    }

    /**
     * Guarda el archivo comprimido y lo encola. Un archivo idéntico ya recibido
     * se devuelve sin duplicarlo; si su importación había fallado, se reintenta.
     */
    public function store(UploadedFile $upload, string $source, ?int $userId = null): SipLogFile
    {
        $checksum = hash_file('sha256', $upload->getRealPath());
        $existing = SipLogFile::query()->where('checksum', $checksum)->first();

        if ($existing !== null) {
            if ($existing->status === 'failed') {
                $existing->update(['status' => 'pending', 'failure_reason' => null]);
                ProcessSipLogFile::dispatch($existing->id);
            }

            return $existing;
        }

        $path = $this->storeCompressed($upload);
        $file = SipLogFile::create([
            'user_id' => $userId,
            'source' => $source,
            'original_filename' => mb_substr($upload->getClientOriginalName(), 0, 255),
            'storage_path' => $path,
            'checksum' => $checksum,
            'size_bytes' => Storage::size($path),
            'status' => 'pending',
        ]);

        ProcessSipLogFile::dispatch($file->id);

        return $file;
    }

    private function storeCompressed(UploadedFile $upload): string
    {
        $path = 'sip-logs/'.Str::random(40).'.log.gz';
        $source = fopen($upload->getRealPath(), 'rb');
        $compressed = fread($source, 2) === "\x1f\x8b";
        rewind($source);

        if ($compressed) {
            Storage::writeStream($path, $source);
            fclose($source);

            return $path;
        }

        Storage::makeDirectory('sip-logs');
        $target = gzopen(Storage::path($path), 'wb6');

        if ($target === false) {
            throw new RuntimeException('No se pudo guardar el archivo comprimido.');
        }

        while (! feof($source)) {
            gzwrite($target, (string) fread($source, 1 << 20));
        }

        gzclose($target);
        fclose($source);

        return $path;
    }
}
