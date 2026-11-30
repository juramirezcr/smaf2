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
        'messages_count',
        'calls_count',
        'failure_reason',
    ];
}
