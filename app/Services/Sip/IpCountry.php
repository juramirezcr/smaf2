<?php

namespace App\Services\Sip;

use Illuminate\Support\Facades\DB;

/** País de una IPv4 según la tabla local importada; ninguna IP sale del servidor. */
class IpCountry
{
    /** @var array<string, string|null> */
    private array $known = [];

    public function lookup(string $ip): ?string
    {
        if (array_key_exists($ip, $this->known)) {
            return $this->known[$ip];
        }

        $number = ip2long($ip);

        if ($number === false) {
            return $this->known[$ip] = null;
        }

        $range = DB::table('ip_countries')->where('start', '<=', $number)->orderByDesc('start')->first(['end', 'country']);

        // ZZ es como la base marca los rangos sin país asignado.
        return $this->known[$ip] = $range !== null && (int) $range->end >= $number && $range->country !== 'ZZ' ? $range->country : null;
    }
}
