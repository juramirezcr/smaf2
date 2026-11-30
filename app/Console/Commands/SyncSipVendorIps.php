<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Services\PortaOneClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class SyncSipVendorIps extends Command
{
    protected $signature = 'smaf:sync-sip-vendor-ips';

    protected $description = 'Trae de PortaOne las IP de las conexiones de vendors, que nunca deben bloquearse.';

    public function handle(): int
    {
        $failed = 0;
        $clients = Client::query()->whereNotNull('portaone_username')->whereNotNull('portaone_token')->get();

        foreach ($clients as $client) {
            try {
                $rows = $this->rows($client->id, app()->makeWith(PortaOneClient::class, ['client' => $client])->fetchVendorConnections());
            } catch (Throwable $exception) {
                // Si PortaOne falla se conserva la lista anterior.
                report($exception);
                $this->error("Cliente {$client->id}: {$exception->getMessage()}");
                $failed++;

                continue;
            }

            DB::transaction(function () use ($client, $rows) {
                DB::table('sip_vendor_ips')->where('client_id', $client->id)->delete();
                DB::table('sip_vendor_ips')->insert($rows);
            });
            $this->info("Cliente {$client->id}: ".count($rows).' IP de vendors.');
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function rows(int $clientId, array $connections): array
    {
        $rows = [];

        foreach ($connections as $connection) {
            // remote_ip puede traer puerto o varias direcciones.
            preg_match_all('~(?<![\d.])(?:\d{1,3}\.){3}\d{1,3}~', (string) ($connection['remote_ip'] ?? ''), $matches);

            foreach ($matches[0] as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    $rows[$ip] = [
                        'client_id' => $clientId,
                        'ip' => $ip,
                        'vendor_name' => mb_substr((string) ($connection['vendor_name'] ?? ''), 0, 255),
                        'description' => mb_substr((string) ($connection['description'] ?? ''), 0, 255),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }
            }
        }

        return array_values($rows);
    }
}
