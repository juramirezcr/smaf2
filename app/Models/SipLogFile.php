<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SipLogFile extends Model
{
    protected $fillable = [
        'user_id',
        'source',
        'original_filename',
        'storage_path',
        'checksum',
        'size_bytes',
        'status',
        'progress',
        'duration_ms',
        'processed_at',
        'messages_count',
        'calls_count',
        'failure_reason',
    ];

    protected function casts(): array
    {
        return ['processed_at' => 'datetime'];
    }
}
