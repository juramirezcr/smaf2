<?php

namespace Tests\Feature;

use App\Jobs\SyncPortaOneCalls;
use App\Models\CallRecord;
use App\Models\Client;
use App\Models\PortaoneAccount;
use App\Models\PortaoneSetting;
use App\Models\ProcessRun;
use App\Services\PortaOneClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class SyncPortaOneCallsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        config(['queue.default' => 'database']);
    }

    /** 151 cuentas = 2 lotes. */
    private function clientWithAccounts(int $count = 151): Client
    {
        $client = Client::factory()->create(['xdr_synced_until' => now()->subDay()]);

        foreach (range(1, $count) as $i) {
            PortaoneAccount::create([
                'client_id' => $client->id,
                'i_account' => $i,
                'account_id' => (string) $i,
                'blocked' => 'N',
            ]);
        }

        return $client;
    }

    private function fakePortaOne(callable $sync): void
    {
        $mock = Mockery::mock(PortaOneClient::class);
        $mock->shouldReceive('syncXdrsForAccounts')->andReturnUsing($sync);
        $this->app->bind(PortaOneClient::class, fn () => $mock);
    }

    private function work(): void
    {
        Artisan::call('queue:work', ['--queue' => 'xdr', '--stop-when-empty' => true, '--tries' => 1]);
    }

    private function xdr(int $id, string $destination = '50688990000'): array
    {
        return ['i_xdr' => $id, 'account_id' => '100', 'CLD' => $destination, 'connect_time' => now()->toDateTimeString()];
    }

    public function test_every_batch_uses_the_same_window_and_the_mark_advances_at_the_end(): void
    {
        $client = $this->clientWithAccounts();
        $startedAt = now()->toDateTimeString();
        $windows = [];
        $this->fakePortaOne(function ($accounts, $from, $onPage, $onTotal, $to) use (&$windows, $client) {
            // La marca no puede moverse mientras queden lotes.
            $this->assertTrue($client->fresh()->xdr_synced_until->lessThan(now()->subHours(23)));
            $windows[] = $from->toDateTimeString().' - '.$to->toDateTimeString();
            $onPage([$this->xdr(count($windows))]);

            return null;
        });

        SyncPortaOneCalls::dispatchCatchUp($client);
        $this->work();

        $this->assertCount(2, $windows);
        $this->assertSame($windows[0], $windows[1]);
        $this->assertSame($startedAt, $client->fresh()->xdr_synced_until->toDateTimeString());
        $this->assertSame(2, CallRecord::count());
    }

    public function test_a_failed_batch_keeps_the_mark_and_the_others_still_run(): void
    {
        $client = $this->clientWithAccounts();
        $mark = $client->xdr_synced_until->toDateTimeString();
        $calls = 0;
        $this->fakePortaOne(function () use (&$calls) {
            if (++$calls === 1) {
                throw new RuntimeException('PortaOne caído');
            }

            return null;
        });

        SyncPortaOneCalls::dispatchCatchUp($client);
        $this->work();

        $this->assertSame(2, $calls);
        $this->assertSame($mark, $client->fresh()->xdr_synced_until->toDateTimeString());
    }

    public function test_unfinished_work_continues_in_the_same_batch(): void
    {
        $client = $this->clientWithAccounts(2);
        $offsets = [];
        $this->fakePortaOne(function ($accounts, $from, $onPage, $onTotal, $to, $offset) use (&$offsets, $client) {
            $offsets[] = [$accounts, $offset];
            $this->assertTrue($client->fresh()->xdr_synced_until->lessThan(now()->subHours(23)));

            return count($offsets) === 1 ? ['accounts' => [2], 'offset' => 300] : null;
        });

        SyncPortaOneCalls::dispatchCatchUp($client);
        $this->work();

        $this->assertSame([[[1, 2], 0], [[2], 300]], $offsets);
        $this->assertSame(now()->toDateTimeString(), $client->fresh()->xdr_synced_until->toDateTimeString());
    }

    public function test_saving_the_same_call_twice_updates_it_and_long_destinations_fit(): void
    {
        $client = Client::factory()->create();
        $destination = '2000 (Vacante Servicio al cliente)';
        $this->fakePortaOne(function ($accounts, $from, $onPage) use ($destination) {
            $onPage([$this->xdr(7, $destination), $this->xdr(7, $destination)]);

            return null;
        });

        (new SyncPortaOneCalls($client->id, [1]))->handle();
        (new SyncPortaOneCalls($client->id, [1]))->handle();

        $record = CallRecord::sole();
        $this->assertSame($destination, $record->destination);
        $this->assertNull($record->prefix);
    }

    public function test_runs_left_open_by_a_killed_worker_are_closed(): void
    {
        $client = Client::factory()->create();
        $dead = ProcessRun::create([
            'client_id' => $client->id,
            'type' => 'portaone_xdr_sync',
            'status' => 'started',
            'started_at' => now()->subHour(),
        ]);

        (new SyncPortaOneCalls($client->id, []))->handle();

        $this->assertSame('failed', $dead->fresh()->status);
    }

    public function test_the_client_stops_between_pages_and_resumes_from_the_offset(): void
    {
        PortaoneSetting::current()->update(['base_url' => 'https://portaone.test']);

        // 250 llamadas en la cuenta 1 y 1 en la cuenta 2, en páginas de 100.
        $portaOne = new class(Client::factory()->create()) extends PortaOneClient
        {
            protected function call(string $baseUrl, string $service, string $method, array $params, ?string $sessionId = null): object
            {
                if ($method !== 'get_xdr_list') {
                    return (object) ['session_id' => 'x'];
                }

                $total = $params['i_account'] === 1 ? 250 : 1;
                $rows = array_map(
                    fn (int $i) => (object) ['i_xdr' => $params['i_account'] * 1000 + $i],
                    array_slice(range(1, $total), $params['offset'], $params['limit']),
                );

                return (object) ['total' => $total, 'xdr_list' => $rows];
            }
        };

        $seen = [];
        $accounts = [1, 2];
        $offset = 0;
        $runs = 0;

        do {
            $pending = $portaOne->syncXdrsForAccounts(
                $accounts,
                now()->subDay(),
                function (array $rows) use (&$seen) {
                    $seen = [...$seen, ...array_column($rows, 'i_xdr')];
                },
                offset: $offset,
                shouldStop: fn () => true,
            );
            $runs++;
            [$accounts, $offset] = [$pending['accounts'] ?? [], $pending['offset'] ?? 0];
        } while ($pending !== null);

        $this->assertSame(4, $runs);
        $this->assertSame([...range(1001, 1250), 2001], $seen);
    }
}
