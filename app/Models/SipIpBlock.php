<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class SipIpBlock extends Model
{
    protected $fillable = ['ip', 'user_id', 'reason', 'expires_at', 'released_at', 'released_by'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'released_at' => 'datetime'];
    }

    public function scopeActive(Builder $query): void
    {
        $query->whereNull('released_at')->where('expires_at', '>', now());
    }
}
