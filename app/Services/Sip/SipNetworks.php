<?php

namespace App\Services\Sip;

use Symfony\Component\HttpFoundation\IpUtils;

/** Redes propias o reservadas: nunca se cuentan como atacantes ni se bloquean. */
class SipNetworks
{
    private const RESERVED = ['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.168.0.0/16', '224.0.0.0/3'];

    public static function isOwn(string $ip): bool
    {
        $configured = array_filter(array_map('trim', explode(',', (string) config('smaf.siplog.allowlist'))));

        return IpUtils::checkIp($ip, [...self::RESERVED, ...$configured]);
    }
}
