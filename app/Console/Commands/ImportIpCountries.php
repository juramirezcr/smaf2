<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ImportIpCountries extends Command
{
    protected $signature = 'smaf:import-ip-countries {file : CSV (o .gz) con "ip_inicial,ip_final,PAÍS", como DB-IP Country Lite}';

    protected $description = 'Reemplaza la tabla de país por IP con la de un archivo CSV.';

    public function handle(): int
    {
        $handle = is_readable($this->argument('file')) ? gzopen($this->argument('file'), 'rb') : false;

        if ($handle === false) {
            $this->error('No se puede leer el archivo.');

            return self::FAILURE;
        }

        $rows = [];
        $total = 0;

        DB::transaction(function () use ($handle, &$rows, &$total) {
            DB::table('ip_countries')->delete();

            while (($line = gzgets($handle)) !== false) {
                [$start, $end, $country] = array_pad(str_getcsv(trim($line), ',', '"', ''), 3, '');

                // Los rangos IPv6 se omiten.
                if (! filter_var($start, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || ! filter_var($end, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || ! preg_match('/^[A-Z]{2}$/', $country)) {
                    continue;
                }

                $rows[] = ['start' => ip2long($start), 'end' => ip2long($end), 'country' => $country];
                $total++;

                if (count($rows) === 2000) {
                    DB::table('ip_countries')->insert($rows);
                    $rows = [];
                }
            }

            if ($rows !== []) {
                DB::table('ip_countries')->insert($rows);
            }

            if ($total === 0) {
                throw new \RuntimeException('El archivo no contiene rangos IPv4 válidos; no se cambió la tabla.');
            }
        });

        gzclose($handle);
        $this->info("Rangos importados: {$total}.");

        return self::SUCCESS;
    }
}
