<?php

namespace App\Jobs;

use App\Models\CallRecord;
use App\Models\Client;
use App\Models\PortaoneAccount;
use App\Models\PortaoneCustomer;
use App\Models\ProcessRun;
use App\Services\PortaOneClient;
use App\Support\CallPrefix;
use Illuminate\Bus\Batch;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Throwable;

class SyncPortaOneCalls implements ShouldBeUnique, ShouldQueue
{
    use Batchable, Queueable;

    /**
     * Tiempo de trabajo por job, con margen bajo el --timeout=900 del worker.
     * Lo que no quepa sigue en otro job desde la misma cuenta y página.
     */
    private const TIME_BUDGET_SECONDS = 600;

    private const WORKER_TIMEOUT_SECONDS = 900;

    /**
     * Evita apilar corridas: si el lote anterior de este mismo grupo de
     * cuentas sigue corriendo, el scheduler simplemente omite el disparo
     * actual en vez de encolar otro job detrás; el siguiente tick lo
     * vuelve a intentar.
     */
    public int $uniqueFor = 3600;

    /**
     * Declaradas con valor por defecto (y no promovidas en el constructor)
     * para que los jobs encolados antes de un despliegue sigan abriendo.
     */
    public ?\DateTimeInterface $fromDate = null;

    public ?\DateTimeInterface $toDate = null;

    public int $offset = 0;

    /**
     * @var array<int, string|null>
     */
    private array $customerNameCache = [];

    /**
     * PortaOne exige i_account en get_xdr_list (no admite consulta en lote
     * por fecha), así que hay que consultarlo cuenta por cuenta. Con
     * clientes de muchas cuentas eso puede sumar miles de llamadas SOAP por
     * corrida; el scheduler reparte las cuentas en lotes de este tamaño y
     * despacha un job por lote, para que corran en paralelo entre los
     * workers de la cola y ninguno solo acumule minutos por volumen.
     *
     * La ventana ($fromDate - $toDate) la fija quien despacha, para que
     * ningún lote dependa de lo que hagan los demás. Solo el catch-up
     * completo (dispatchCatchUp) avanza clients.xdr_synced_until, y solo
     * cuando todos sus lotes terminaron bien.
     *
     * @param  array<int, int>  $iAccounts
     * @param  int  $offset  registros ya procesados de la primera cuenta
     */
    public function __construct(
        public readonly int $clientId,
        public readonly array $iAccounts,
        ?\DateTimeInterface $fromDate = null,
        ?\DateTimeInterface $toDate = null,
        int $offset = 0,
    ) {
        $this->fromDate = $fromDate;
        $this->toDate = $toDate;
        $this->offset = $offset;

        // Cola propia (worker queue-xdr): el sync horario de SyncPortaOneData
        // puede tardar varios minutos y, compartiendo la cola "default",
        // retrasaba los CDR (el dashboard quedaba vacío hasta que terminaba).
        $this->onQueue('xdr');
    }

    /**
     * Pone al día el historial de todas las cuentas activas del cliente desde
     * donde quedó el último catch-up completo.
     */
    public static function dispatchCatchUp(Client $client): void
    {
        $toDate = now();

        // smaf:prune-old-data borra lo anterior a 7 días: no se pide más atrás.
        // El solape de 3 horas cubre las llamadas largas que seguían en curso
        // durante la corrida anterior.
        $oldest = $toDate->clone()->subDays(7);
        $since = $client->xdr_synced_until?->clone()->subHours(3);
        $fromDate = $since !== null && $since->greaterThan($oldest) ? $since : $oldest;

        $jobs = PortaoneAccount::query()
            ->where('client_id', $client->id)
            ->active()
            ->pluck('i_account')
            ->filter()
            ->chunk(150)
            ->map(fn ($chunk) => new self($client->id, $chunk->values()->all(), $fromDate, $toDate))
            ->values()
            ->all();

        if ($jobs === []) {
            return;
        }

        $clientId = $client->id;
        $syncedUntil = $toDate->toDateTimeString();

        // allowFailures: un lote fallido no cancela a los demás, pero then()
        // no corre y la marca se queda donde estaba para reintentar mañana.
        Bus::batch($jobs)
            ->name("xdr-catchup:{$clientId}")
            ->onQueue('xdr')
            ->allowFailures()
            ->then(static function (Batch $batch) use ($clientId, $syncedUntil): void {
                Client::query()
                    ->whereKey($clientId)
                    ->where(fn ($query) => $query->whereNull('xdr_synced_until')->orWhere('xdr_synced_until', '<', $syncedUntil))
                    ->update(['xdr_synced_until' => $syncedUntil]);
            })
            ->dispatch();
    }

    public function uniqueId(): string
    {
        return $this->clientId.':'.md5(implode(',', $this->iAccounts)).':'.$this->offset;
    }

    public function handle(): void
    {
        $client = Client::findOrFail($this->clientId);
        $startedAt = now();
        $fromDate = $this->fromDate ?? $startedAt->clone()->subDays(7);
        $toDate = $this->toDate ?? $startedAt->clone();

        // Una corrida que el worker mató (timeout, reinicio) nunca llega a
        // cerrar su registro; pasado el timeout ya no puede seguir viva.
        ProcessRun::query()
            ->where('client_id', $client->id)
            ->where('type', 'portaone_xdr_sync')
            ->where('status', 'started')
            ->where('started_at', '<', $startedAt->clone()->subSeconds(self::WORKER_TIMEOUT_SECONDS + 60))
            ->update([
                'status' => 'failed',
                'message' => 'Interrumpida: el worker se detuvo antes de terminar.',
                'finished_at' => $startedAt,
            ]);

        $run = ProcessRun::create([
            'client_id' => $client->id,
            'type' => 'portaone_xdr_sync',
            'status' => 'started',
            'context' => ['calls' => ['total' => 0, 'synced' => 0], 'accounts' => count($this->iAccounts)],
            'started_at' => $startedAt,
        ]);

        if ($this->iAccounts === []) {
            $run->update(['status' => 'completed', 'finished_at' => now()]);

            return;
        }

        $portaOne = app(PortaOneClient::class, ['client' => $client]);
        $deadline = $startedAt->clone()->addSeconds(self::TIME_BUDGET_SECONDS);
        $synced = 0;
        $totalAcrossAccounts = 0;

        try {
            $pending = $portaOne->syncXdrsForAccounts(
                $this->iAccounts,
                $fromDate,
                onPage: function (array $rows) use ($client, $run, &$synced) {
                    $synced += $this->saveRecords($client, $rows);
                    $this->setContext($run, 'calls', ['synced' => $synced], merge: true);
                },
                onTotal: function (int $accountTotal) use ($run, &$totalAcrossAccounts) {
                    $totalAcrossAccounts += $accountTotal;
                    $this->setContext($run, 'calls', ['total' => $totalAcrossAccounts], merge: true);
                },
                toDate: $toDate,
                offset: $this->offset,
                shouldStop: fn (): bool => now()->greaterThanOrEqualTo($deadline),
            );

            if ($pending !== null) {
                $this->dispatchContinuation(
                    new self($client->id, $pending['accounts'], $fromDate, $toDate, $pending['offset']),
                );
            }

            $run->update(['status' => 'completed', 'finished_at' => now()]);
        } catch (Throwable $exception) {
            report($exception);
            $run->update([
                'status' => 'failed',
                'message' => $exception->getMessage(),
                'finished_at' => now(),
            ]);

            throw $exception;
        }
    }

    private function dispatchContinuation(self $next): void
    {
        // Dentro de un catch-up la continuación entra al mismo lote, para que
        // la marca no avance mientras quede trabajo.
        if ($this->batch() !== null) {
            $this->batch()->add([$next]);

            return;
        }

        dispatch($next);
    }

    /**
     * Guarda una página de XDRs con una sola sentencia: fila por fila, un
     * cliente con más de 100 000 llamadas no cabía en el timeout del worker.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function saveRecords(Client $client, array $rows): int
    {
        $records = [];

        foreach ($rows as $row) {
            if (! isset($row['i_xdr'])) {
                continue;
            }

            $iXdr = (int) $row['i_xdr'];
            $iCustomer = isset($row['i_customer']) ? (int) $row['i_customer'] : null;
            $duration = 0;

            if (isset($row['unix_connect_time'], $row['unix_disconnect_time'])) {
                $duration = max(0, (int) $row['unix_disconnect_time'] - (int) $row['unix_connect_time']);
            }

            $records[$iXdr] = [
                'client_id' => $client->id,
                'external_id' => (string) $iXdr,
                'i_xdr' => $iXdr,
                'i_customer' => $iCustomer,
                'i_account' => isset($row['i_account']) ? (int) $row['i_account'] : null,
                'account' => $row['account_id'] ?? '',
                'customer' => $this->customerName($client, $iCustomer),
                'origin' => $row['CLI'] ?? null,
                'destination' => $row['CLD'] ?? '',
                'prefix' => CallPrefix::forDestination((string) ($row['CLD'] ?? '')),
                'duration_seconds' => $duration,
                'charged_amount' => $row['charged_amount'] ?? null,
                'connected_at' => isset($row['connect_time']) ? Carbon::parse($row['connect_time']) : null,
            ];
        }

        if ($records !== []) {
            CallRecord::upsert(
                array_values($records),
                ['client_id', 'external_id'],
                array_values(array_diff(array_keys(reset($records)), ['client_id', 'external_id'])),
            );
        }

        return count($records);
    }

    private function customerName(Client $client, ?int $iCustomer): ?string
    {
        if ($iCustomer === null) {
            return null;
        }

        if (! array_key_exists($iCustomer, $this->customerNameCache)) {
            $this->customerNameCache[$iCustomer] = PortaoneCustomer::query()
                ->where('client_id', $client->id)
                ->where('i_customer', $iCustomer)
                ->value('name');
        }

        return $this->customerNameCache[$iCustomer];
    }

    private function setContext(ProcessRun $run, string $section, array $values, bool $merge = false): void
    {
        $context = $run->context ?? [];
        $context[$section] = $merge ? [...($context[$section] ?? []), ...$values] : $values;
        $run->update(['context' => $context]);
    }
}
