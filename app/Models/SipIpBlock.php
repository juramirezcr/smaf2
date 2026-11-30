<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class SipIpBlock extends Model
{
    /** Fecha que representa un bloqueo sin vencimiento (límite del tipo timestamp). */
    public const PERMANENT = '2037-01-01 00:00:00';

    protected $fillable = ['ip', 'user_id', 'reason', 'expires_at', 'released_at', 'released_by'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'released_at' => 'datetime'];
    }

    public function isPermanent(): bool
    {
        return $this->expires_at->year >= 2037;
    }

    /**
     * Vencimiento del próximo bloqueo automático: la primera vez 24 horas, si
     * reincide una semana y a la tercera, permanente. Los bloqueos que alguien
     * deshizo no cuentan.
     */
    public static function nextExpiry(string $ip): \DateTimeInterface
    {
        return match (static::query()->where('ip', $ip)->whereNull('released_at')->count()) {
            0 => now()->addHours(max(1, (int) config('smaf.siplog.auto_block_hours'))),
            1 => now()->addHours(max(1, (int) config('smaf.siplog.auto_block_repeat_hours'))),
            default => Carbon::parse(self::PERMANENT),
        };
    }

    public function scopeActive(Builder $query): void
    {
        $query->whereNull('released_at')->where('expires_at', '>', now());
    }
}
