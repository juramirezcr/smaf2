<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\PortaoneAccount;
use App\Models\SipIpBlock;
use App\Models\SipLogFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class SipAddressTest extends TestCase
{
    use RefreshDatabase;

    private const ATTACKER = '203.0.113.50';

    private const CUSTOMER = '198.51.100.7';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config([
            'smaf.siplog.token' => 'secret-token',
            'smaf.siplog.min_free_gb' => 0,
            'smaf.siplog.blocklist_token' => 'block-token',
            'smaf.siplog.allowlist' => '192.0.2.0/24',
        ]);
        $this->travelTo('2026-11-27 20:10:00 UTC');

        $log = "27 Nov 20:02:03.100/x@y/b2bua: RECEIVED message from 203.0.113.50:5060:\n"
            ."INVITE sip:900@198.51.100.1 SIP/2.0\nCall-ID: scan-1\nCSeq: 1 INVITE\nContent-Length: 0\n\n\n"
            ."27 Nov 20:02:03.200/x@y/b2bua: SENDING message to 203.0.113.50:5060:\n"
            ."SIP/2.0 403 Forbidden\nCall-ID: scan-1\nCSeq: 1 INVITE\nContent-Length: 0\n\n\n"
            ."#smaf-source|scan-1|203.0.113.50\n"
            ."#smaf-auth|203.0.113.50|call|invalid_account|100\n"
            ."#smaf-auth|203.0.113.50|register|invalid_account|101\n"
            // Un cliente que falla a veces pero también se autoriza.
            ."#smaf-auth|198.51.100.7|register|ok|50600000000\n"
            ."#smaf-auth|198.51.100.7|register|invalid_account|50600000001\n"
            ."#smaf-auth|192.0.2.9|register|invalid_account|1\n";

        $this->withToken('secret-token')
            ->post('/api/sip-logs', ['file' => UploadedFile::fake()->createWithContent('b.log', $log)], ['Accept' => 'application/json'])
            ->assertCreated();
        $this->assertSame('completed', SipLogFile::sole()->status);
    }

    private function admin(): User
    {
        return User::factory()->create(['client_id' => null, 'role' => 'client_admin']);
    }

    private function addresses(): array
    {
        $response = $this->actingAs($this->admin())->get('/sip-traces/ips')->assertOk();

        return collect($response->viewData('page')['props']['addresses'])->keyBy('ip')->all();
    }

    public function test_addresses_show_activity_and_which_can_be_blocked(): void
    {
        $rows = $this->addresses();

        $this->assertSame(self::ATTACKER, array_key_first($rows));
        $attacker = $rows[self::ATTACKER];
        $this->assertSame([1, 0, 2, 'unknown', true], [$attacker['calls'], $attacker['answered'], $attacker['invalidAccount'], $attacker['kind'], $attacker['canBlock']]);
        $this->assertSame(['registered', false], [$rows[self::CUSTOMER]['kind'], $rows[self::CUSTOMER]['canBlock']]);
        $this->assertSame(['own', false], [$rows['192.0.2.9']['kind'], $rows['192.0.2.9']['canBlock']]);

        // Una IP que es cuenta de un cliente queda protegida aunque solo falle.
        PortaoneAccount::query()->create(['client_id' => Client::factory()->create()->id, 'i_account' => 1, 'i_customer' => 1, 'account_id' => self::ATTACKER]);
        $this->assertSame(['client', false], [$this->addresses()[self::ATTACKER]['kind'], $this->addresses()[self::ATTACKER]['canBlock']]);
    }

    public function test_the_detail_shows_attempted_accounts_and_messages(): void
    {
        $this->actingAs($this->admin())->get('/sip-traces/ips/'.self::ATTACKER)->assertInertia(fn (AssertableInertia $page) => $page
            ->component('SipTraces/Address')
            ->where('rejectedAccounts', ['100', '101'])
            ->has('calls', 1)
            ->has('messages', 2)
            ->where('messages.0.direction', 'sent'));
    }

    public function test_block_and_release_reach_the_blocklist(): void
    {
        $admin = $this->admin();
        $list = fn () => $this->withToken('block-token')->get('/api/sip-blocklist')->assertOk()->getContent();
        $this->assertSame("#fin\n", $list());

        $this->actingAs($admin)->post('/sip-traces/ips/'.self::ATTACKER.'/block', ['hours' => 1])->assertSessionHasNoErrors();
        $this->assertSame(self::ATTACKER." 3600\n#fin\n", $list());
        $this->assertSame($admin->id, (int) SipIpBlock::sole()->user_id);

        $this->actingAs($admin)->delete('/sip-traces/ips/'.self::ATTACKER.'/block');
        $this->assertSame("#fin\n", $list());
        $this->assertSame($admin->id, (int) SipIpBlock::sole()->released_by);
    }

    public function test_protected_addresses_and_unauthorized_users_cannot_block(): void
    {
        foreach ([self::CUSTOMER, '192.0.2.9', '10.0.0.1', '8.8.8.8'] as $ip) {
            $this->actingAs($this->admin())->post("/sip-traces/ips/{$ip}/block", ['hours' => 24])->assertSessionHasErrors('ip');
        }

        $this->actingAs(User::factory()->create())->post('/sip-traces/ips/'.self::ATTACKER.'/block', ['hours' => 24])->assertForbidden();
        $readOnly = User::factory()->create(['client_id' => null, 'role' => 'client_admin', 'read_only' => true]);
        $this->actingAs($readOnly)->post('/sip-traces/ips/'.self::ATTACKER.'/block', ['hours' => 24])->assertForbidden();

        $this->assertSame(0, SipIpBlock::count());
    }

    public function test_ten_failed_calls_to_a_destination_block_only_unknown_addresses(): void
    {
        $calls = [];

        foreach ([self::ATTACKER => 10, self::CUSTOMER => 12, '203.0.113.77' => 9] as $ip => $total) {
            for ($i = 0; $i < $total; $i++) {
                $calls[] = ['call_id' => "{$ip}-{$i}", 'source_ip' => $ip, 'to_user' => '50670000000', 'final_status' => 403, 'first_at' => '2026-11-27 20:05:00.000', 'message_count' => 2];
            }
        }

        DB::table('sip_calls')->insert($calls);

        $this->artisan('smaf:auto-block-sip')->assertSuccessful();
        $this->artisan('smaf:auto-block-sip')->assertSuccessful();

        $this->assertSame([self::ATTACKER], SipIpBlock::pluck('ip')->all());
        $this->assertNull(SipIpBlock::sole()->user_id);
        $this->assertStringContainsString('10 llamadas fallidas a 50670000000', SipIpBlock::sole()->reason);

        // Si alguien la desbloquea, no se vuelve a bloquear sola.
        $this->actingAs($this->admin())->delete('/sip-traces/ips/'.self::ATTACKER.'/block');
        $this->artisan('smaf:auto-block-sip')->assertSuccessful();
        $this->assertSame(1, SipIpBlock::count());
    }

    public function test_auto_block_can_be_disabled(): void
    {
        config(['smaf.siplog.auto_block_failures' => 0]);
        DB::table('sip_calls')->insert(array_map(fn (int $i) => ['call_id' => "x-{$i}", 'source_ip' => self::ATTACKER, 'to_user' => '1', 'final_status' => 403, 'first_at' => '2026-11-27 20:05:00.000', 'message_count' => 1], range(1, 20)));

        $this->artisan('smaf:auto-block-sip')->assertSuccessful();

        $this->assertSame(0, SipIpBlock::count());
    }

    public function test_countries_are_imported_and_shown_with_incidents(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'geo');
        file_put_contents($path, "203.0.113.0,203.0.113.255,NL\n2001:db8::,2001:db8::ffff,US\n");
        $this->artisan('smaf:import-ip-countries', ['file' => $path])->assertSuccessful();
        unlink($path);

        $this->assertSame(1, DB::table('ip_countries')->count());
        $this->assertSame('NL', $this->addresses()[self::ATTACKER]['country']);
        $this->assertNull($this->addresses()[self::CUSTOMER]['country']);

        $this->actingAs($this->admin())->get('/sip-traces/dashboard?window=60')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('incidents.addresses', 1)
            ->where('incidents.countries.0.country', 'NL')
            ->where('incidents.countries.0.rejected', 2));
    }

    public function test_blocklist_needs_its_own_token(): void
    {
        $this->get('/api/sip-blocklist')->assertUnauthorized();
        $this->withToken('secret-token')->get('/api/sip-blocklist')->assertUnauthorized();

        config(['smaf.siplog.blocklist_token' => null]);
        $this->withToken('')->get('/api/sip-blocklist')->assertUnauthorized();
    }

    public function test_address_statistics_are_pruned_with_their_files_but_blocks_remain(): void
    {
        $this->actingAs($this->admin())->post('/sip-traces/ips/'.self::ATTACKER.'/block', ['hours' => 720]);

        $this->travel(25)->hours();
        $this->artisan('smaf:prune-sip-logs')->assertSuccessful();

        $this->assertSame(0, DB::table('sip_ip_stats')->count());
        $this->assertSame(1, SipIpBlock::count());
    }
}
