<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\PortaoneCustomer;
use App\Models\SipCall;
use App\Models\SipLogFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class SipTraceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['smaf.siplog.token' => 'secret-token', 'smaf.siplog.min_free_gb' => 0]);
        $this->travelTo('2026-11-28 12:00:00');
    }

    private function sample(?string $content = null, string $name = 'sip.log'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content ?? file_get_contents(base_path('tests/Fixtures/sip-sample.log')));
    }

    private function push(UploadedFile $file, string $token = 'secret-token')
    {
        return $this->withToken($token)->post('/api/sip-logs', ['file' => $file, 'source' => 'web-slave'], ['Accept' => 'application/json']);
    }

    private function admin(): User
    {
        return User::factory()->create(['client_id' => null, 'role' => 'client_admin']);
    }

    /** Mensajes de la traza tal como los recibe la pantalla. */
    private function trace(): array
    {
        $response = $this->actingAs($this->admin())->get('/sip-traces/'.SipCall::sole()->id)->assertOk();

        return $response->viewData('page')['props']['messages'];
    }

    public function test_uploaded_log_is_indexed_as_a_single_call_with_both_legs(): void
    {
        $this->push($this->sample())->assertCreated();

        $file = SipLogFile::sole();
        $this->assertSame('completed', $file->status);
        // Se conserva comprimido: de ahí se leen los mensajes.
        $this->assertSame("\x1f\x8b", substr(Storage::get($file->storage_path), 0, 2));

        $call = SipCall::sole();
        $this->assertSame('aaaa-1111@192.0.2.10', $call->call_id);
        $this->assertSame('+50640000000', $call->from_user);
        $this->assertSame('50661110000', $call->to_user);
        $this->assertSame(486, (int) $call->final_status);
        $this->assertSame(4, (int) $call->message_count);
        $this->assertStringStartsWith('2026-11-27 20:02:03.1', $call->first_at);

        $messages = $this->trace();
        $this->assertCount(4, $messages);
        $this->assertSame(['192.0.2.10:5060', 'PortaSIP'], [$messages[0]['source'], $messages[0]['destination']]);
        $this->assertSame(['PortaSIP', '203.0.113.5:5060'], [$messages[2]['source'], $messages[2]['destination']]);
        $this->assertStringContainsString('m=audio 40000', $messages[0]['raw']);
        $this->assertStringContainsString('Proxy-Authorization: [oculto]', $messages[0]['raw']);
        $this->assertStringNotContainsString('deadbeef', $messages[0]['raw']);
    }

    public function test_a_call_spread_over_several_files_is_merged_in_any_order(): void
    {
        $blocks = preg_split('~(?=^27 Nov )~m', file_get_contents(base_path('tests/Fixtures/sip-sample.log')), -1, PREG_SPLIT_NO_EMPTY);

        // Primero llega el final de la llamada y después su comienzo.
        $this->push($this->sample($blocks[2].$blocks[3]))->assertCreated();
        $this->push($this->sample($blocks[0].$blocks[1]))->assertCreated();

        $call = SipCall::sole();
        $this->assertSame('50661110000', $call->to_user);
        $this->assertSame(486, (int) $call->final_status);
        $this->assertSame(4, (int) $call->message_count);
        $this->assertStringStartsWith('2026-11-27 20:02:03.100', $call->first_at);
        $this->assertSame(2, DB::table('sip_call_files')->count());
        $this->assertSame(['INVITE', 'INVITE', 'INVITE', 'INVITE'], array_column($this->trace(), 'method'));
    }

    public function test_portasip_signaling_format_and_double_logged_hops(): void
    {
        $invite = "INVITE sip:50670000000@192.0.2.22:5070 SIP/2.0\nCall-ID: bbbb@192.0.2.9\nCSeq: 101 INVITE\nContent-Length: 0\n\n\n";

        // El receptor anota el rport y cambia el orden de las cabeceras.
        $received = str_replace("Call-ID: bbbb@192.0.2.9\nCSeq: 101 INVITE", "CSeq: 101 INVITE\nCall-ID: bbbb@192.0.2.9", $invite);

        $this->push($this->sample(
            "2026-11-27T20:02:03.100.100Z|edgeproxy[1]|bbbb@192.0.2.9|IS|1| SENDING message to UDP:192.0.2.22:5070 from UDP:192.0.2.21:5060:\n{$invite}"
            ."2026-11-27T20:02:03.101.200Z|b2bua[2]|bbbb@192.0.2.9|IS|1| RECEIVED message from UDP:192.0.2.21:5060 at UDP:192.0.2.22:5070:\n{$received}"
        ))->assertCreated();

        $messages = $this->trace();
        $this->assertCount(1, $messages);
        $this->assertSame(['192.0.2.21:5060', '192.0.2.22:5070'], [$messages[0]['source'], $messages[0]['destination']]);
        $this->assertSame('2026-11-27T20:02:03.100Z', $messages[0]['time']);
    }

    public function test_repeated_uploads_do_not_repeat_messages_in_the_trace(): void
    {
        $content = file_get_contents(base_path('tests/Fixtures/sip-sample.log'));

        $this->push($this->sample())->assertCreated();
        $this->push($this->sample())->assertOk();
        $this->push($this->sample(gzencode($content), 'sip.log.gz'))->assertCreated();

        $this->assertSame(2, SipLogFile::count());
        $this->assertCount(4, $this->trace());
    }

    public function test_uploads_are_rejected_when_the_disk_is_nearly_full(): void
    {
        config(['smaf.siplog.min_free_gb' => 1e9]);

        $this->push($this->sample())->assertStatus(507);
        $this->assertSame(0, SipLogFile::count());
    }

    public function test_a_file_without_sip_messages_is_marked_as_failed(): void
    {
        $this->push($this->sample("nada que ver\notra línea\n"))->assertCreated();

        $this->assertSame('failed', SipLogFile::sole()->status);
        Storage::assertExists(SipLogFile::sole()->storage_path);
        $this->assertSame(0, SipCall::count());
    }

    public function test_api_rejects_a_wrong_or_unconfigured_token(): void
    {
        $this->push($this->sample(), 'otro')->assertUnauthorized();

        config(['smaf.siplog.token' => null]);
        $this->push($this->sample(), '')->assertUnauthorized();

        $this->assertSame(0, SipLogFile::count());
    }

    public function test_only_platform_admins_can_search_and_view_traces(): void
    {
        $this->push($this->sample());
        $call = SipCall::sole();

        $this->actingAs(User::factory()->create())->get('/sip-traces')->assertForbidden();
        $this->actingAs(User::factory()->create())->get("/sip-traces/{$call->id}")->assertForbidden();

        $admin = $this->admin();

        $this->actingAs($admin)->get('/sip-traces?to=6111&status=failed')
            ->assertInertia(fn (AssertableInertia $page) => $page->component('SipTraces/Index')->has('calls.data', 1));
        $this->actingAs($admin)->get('/sip-traces?status=answered')
            ->assertInertia(fn (AssertableInertia $page) => $page->has('calls.data', 0));
        $this->actingAs($admin)->get("/sip-traces/{$call->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page->component('SipTraces/Show')->has('messages', 4));
    }

    public function test_sync_status_and_recent_minutes_filter(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->get('/sip-traces')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('sync.last', null)->where('sync.queued', 0)->where('sync.secondsSinceReceived', null));

        $this->push($this->sample())->assertCreated();

        $this->actingAs($admin)->get('/sip-traces')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sync.last.status', 'completed')
            ->where('sync.last.progress', 100)
            ->where('sync.last.calls', 1)
            ->whereType('sync.last.durationMs', 'integer')
            ->where('sync.queued', 0));

        // La llamada de la muestra empezó el 27 de noviembre a las 20:02 UTC.
        $this->travelTo('2026-11-27 20:12:00 UTC');
        $count = fn (string $window) => fn (AssertableInertia $page) => $page->has('calls.data', (int) $window);

        $this->actingAs($admin)->get('/sip-traces?window=5')->assertInertia($count('0'));
        $this->actingAs($admin)->get('/sip-traces?window=15')->assertInertia($count('1'));
        $this->actingAs($admin)->get('/sip-traces?window=60')->assertInertia($count('1'));
    }

    public function test_origin_account_and_customer_are_shown_and_searchable(): void
    {
        $client = Client::factory()->create();
        PortaoneCustomer::query()->create(['client_id' => $client->id, 'i_customer' => 501, 'name' => 'Cliente Demo']);
        $sample = file_get_contents(base_path('tests/Fixtures/sip-sample.log'));

        // La autorización trae el usuario; la facturación, la cuenta y el customer.
        $this->push($this->sample($sample."#smaf-account|aaaa-1111@192.0.2.10|usuario-auth||1\n"))->assertCreated();
        $this->assertSame('usuario-auth', SipCall::sole()->account);

        // Un lote posterior sin mensajes SIP completa la cuenta de la llamada ya indexada.
        $this->push($this->sample("#smaf-account|aaaa-1111@192.0.2.10-b2b_1|cuenta-9|501|2\n"))->assertCreated();
        $this->assertSame(['cuenta-9', 501], [SipCall::sole()->account, (int) SipCall::sole()->i_customer]);
        $this->assertSame(0, SipLogFile::where('status', 'failed')->count());

        $admin = $this->admin();
        $this->actingAs($admin)->get('/sip-traces?account=Demo&code=486')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('calls.data', 1)
            ->where('calls.data.0.account', 'cuenta-9')
            ->where('calls.data.0.customer', 'Cliente Demo'));
        $this->actingAs($admin)->get('/sip-traces?account=otra')->assertInertia(fn (AssertableInertia $page) => $page->has('calls.data', 0));
    }

    public function test_dashboard_summarizes_results_and_accounts(): void
    {
        $this->push($this->sample(file_get_contents(base_path('tests/Fixtures/sip-sample.log'))."#smaf-account|aaaa-1111@192.0.2.10|cuenta-9|501|2\n"));
        $this->travelTo('2026-11-27 20:30:00 UTC');

        $this->actingAs(User::factory()->create())->get('/sip-traces/dashboard')->assertForbidden();
        $this->actingAs($this->admin())->get('/sip-traces/dashboard?window=60')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('SipTraces/Dashboard')
            ->where('window', 60)
            ->where('stats.results.0.status', 486)
            ->where('stats.results.0.total', 1)
            ->where('stats.accounts.0.account', 'cuenta-9')
            ->where('stats.accounts.0.failed', 1)
            ->where('stats.failedDestinations.0.to', '50661110000')
            ->where('stats.series', fn ($series) => collect($series)->sum('other') === 1 && collect($series)->sum('answered') === 0));
        $this->actingAs($this->admin())->get('/sip-traces/dashboard?window=15')->assertInertia(fn (AssertableInertia $page) => $page->has('stats.results', 0));
    }

    public function test_old_logs_are_pruned_with_their_calls_and_files(): void
    {
        $this->push($this->sample());
        $path = SipLogFile::sole()->storage_path;

        $this->travel(23)->hours();
        $this->artisan('smaf:prune-sip-logs')->assertSuccessful();
        $this->assertSame(1, SipCall::count());

        $this->travel(2)->hours();
        $this->artisan('smaf:prune-sip-logs')->assertSuccessful();

        $this->assertSame(0, SipLogFile::count() + SipCall::count() + DB::table('sip_call_files')->count());
        Storage::assertMissing($path);
    }
}
