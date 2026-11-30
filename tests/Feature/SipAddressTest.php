<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\NotificationSetting;
use App\Models\PortaoneAccount;
use App\Models\PortaoneCustomer;
use App\Models\SipIpBlock;
use App\Models\SipLogFile;
use App\Models\User;
use App\Services\PortaOneClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
        // Una IP válida con rechazos se puede bloquear a mano.
        $this->assertSame(['registered', true], [$rows[self::CUSTOMER]['kind'], $rows[self::CUSTOMER]['canBlock']]);
        $this->assertSame(['own', false], [$rows['192.0.2.9']['kind'], $rows['192.0.2.9']['canBlock']]);

        // Una IP que es cuenta de un cliente no se bloquea sola, pero sí a mano.
        PortaoneAccount::query()->create(['client_id' => Client::factory()->create()->id, 'i_account' => 1, 'i_customer' => 1, 'account_id' => self::ATTACKER]);
        $this->assertSame(['client', true], [$this->addresses()[self::ATTACKER]['kind'], $this->addresses()[self::ATTACKER]['canBlock']]);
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

    public function test_own_addresses_and_unauthorized_users_cannot_block(): void
    {
        // Propias, privadas o sin actividad.
        foreach (['192.0.2.9', '10.0.0.1', '8.8.8.8'] as $ip) {
            $this->actingAs($this->admin())->post("/sip-traces/ips/{$ip}/block", ['hours' => 24])->assertSessionHasErrors('ip');
        }

        $this->actingAs(User::factory()->create())->post('/sip-traces/ips/'.self::ATTACKER.'/block', ['hours' => 24])->assertForbidden();
        $readOnly = User::factory()->create(['client_id' => null, 'role' => 'client_admin', 'read_only' => true]);
        $this->actingAs($readOnly)->post('/sip-traces/ips/'.self::ATTACKER.'/block', ['hours' => 24])->assertForbidden();

        $this->assertSame(0, SipIpBlock::count());
    }

    public function test_ten_unauthorized_requests_block_only_unknown_addresses(): void
    {
        $rejected = fn (string $ip, int $times, string $reason) => str_repeat("#smaf-auth|{$ip}|register|{$reason}|100\n", $times);
        $log = $rejected('203.0.113.60', 10, 'wrong_passwd')
            .$rejected('203.0.113.61', 9, 'invalid_account')
            // Rechazos que no son de autorización: no cuentan.
            .$rejected('203.0.113.62', 30, 'cld_blocked')
            // Un cliente que además se autoriza.
            .$rejected(self::CUSTOMER, 40, 'invalid_account');

        // Diez llamadas que reciben el reto y nunca envían credenciales.
        for ($i = 0; $i < 10; $i++) {
            $log .= "27 Nov 20:02:0{$i}.000/c/b2bua: RECEIVED message from 203.0.113.63:5060:\nINVITE sip:900@198.51.100.1 SIP/2.0\nCall-ID: reto-{$i}\nCSeq: 1 INVITE\nContent-Length: 0\n\n\n"
                ."27 Nov 20:02:0{$i}.100/c/b2bua: SENDING message to 203.0.113.63:5060:\nSIP/2.0 401 Unauthorized\nCall-ID: reto-{$i}\nCSeq: 1 INVITE\nContent-Length: 0\n\n\n";
        }

        // El reto normal seguido de la validación correcta no cuenta.
        for ($i = 0; $i < 12; $i++) {
            $log .= "27 Nov 20:03:{$i}.000/c/b2bua: SENDING message to 203.0.113.64:5060:\nSIP/2.0 401 Unauthorized\nCall-ID: ok-{$i}\nCSeq: 1 INVITE\nContent-Length: 0\n\n\n#smaf-source|ok-{$i}|203.0.113.64\n";
        }

        $this->withToken('secret-token')
            ->post('/api/sip-logs', ['file' => UploadedFile::fake()->createWithContent('c.log', $log)], ['Accept' => 'application/json'])
            ->assertCreated();

        $this->artisan('smaf:auto-block-sip')->assertSuccessful();
        $this->artisan('smaf:auto-block-sip')->assertSuccessful();

        $this->assertSame(['203.0.113.60', '203.0.113.63'], SipIpBlock::orderBy('ip')->pluck('ip')->all());
        $this->assertStringContainsString('10 solicitudes sin autorización', SipIpBlock::first()->reason);
        $this->assertNull(SipIpBlock::first()->user_id);

        // Si alguien la desbloquea, no se vuelve a bloquear sola.
        $this->actingAs($this->admin())->delete('/sip-traces/ips/203.0.113.60/block');
        $this->artisan('smaf:auto-block-sip')->assertSuccessful();
        $this->assertSame(2, SipIpBlock::count());
    }

    public function test_auto_block_can_be_disabled(): void
    {
        config(['smaf.siplog.auto_block_failures' => 0]);
        DB::table('sip_ip_stats')->update(['unauthorized' => 500]);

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

    private function telegramReady(): void
    {
        NotificationSetting::current()->update(['telegram_bot_token' => 'bot', 'admin_telegram_chat_id' => '1']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    }

    private function existingAccount(string $account, string $customer): void
    {
        $client = Client::factory()->create();
        PortaoneCustomer::query()->create(['client_id' => $client->id, 'i_customer' => 8, 'name' => $customer]);
        PortaoneAccount::query()->create(['client_id' => $client->id, 'i_account' => 2, 'i_customer' => 8, 'account_id' => $account]);
    }

    public function test_bad_credentials_on_an_existing_account_are_blocked_and_notified(): void
    {
        config(['smaf.siplog.auto_block_failures' => 1, 'smaf.siplog.notify_failures' => 1]);
        $this->existingAccount('101', 'Cliente <Demo>');
        $this->telegramReady();

        $this->artisan('smaf:auto-block-sip')->assertSuccessful();
        $this->artisan('smaf:auto-block-sip')->assertSuccessful();
        $this->artisan('smaf:notify-sip-account-problems')->assertSuccessful();

        $this->assertSame(1, SipIpBlock::where('ip', self::ATTACKER)->count());
        // Un solo aviso, con el nombre escapado para el HTML de Telegram.
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_contains($request['text'], 'Cliente &lt;Demo&gt;') && str_contains($request['text'], self::ATTACKER));

        $this->actingAs($this->admin())->get('/sip-traces/ips')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('sipAutoBlocks', 1));
    }

    public function test_each_client_is_told_only_about_its_own_accounts(): void
    {
        config(['smaf.siplog.auto_block_failures' => 1]);
        $owner = Client::factory()->create(['telegram_chat_id' => '-100']);
        $other = Client::factory()->create(['telegram_chat_id' => '-200']);
        $withBot = Client::factory()->create(['telegram_chat_id' => '-300', 'use_custom_telegram_bot' => true, 'telegram_bot_token' => 'botpropio']);

        foreach ([[$owner, '100', 'Customer Uno'], [$withBot, '101', 'Customer Dos']] as [$client, $account, $name]) {
            PortaoneCustomer::query()->create(['client_id' => $client->id, 'i_customer' => 8, 'name' => $name]);
            PortaoneAccount::query()->create(['client_id' => $client->id, 'i_account' => 2, 'i_customer' => 8, 'account_id' => $account]);
        }

        $this->telegramReady();
        $this->artisan('smaf:auto-block-sip')->assertSuccessful();

        // Administración y los dos clientes dueños de cuentas; el tercero no recibe nada.
        Http::assertSentCount(3);
        $sent = fn (string $chat) => collect(Http::recorded())->map(fn (array $pair) => $pair[0])->first(fn ($r) => (string) $r['chat_id'] === $chat);
        $this->assertNull($sent((string) $other->telegram_chat_id));
        $this->assertStringContainsString('Cuentas: 100, 101', $sent('1')['text']);
        $this->assertStringContainsString('Customer Uno', $sent('-100')['text']);
        $this->assertStringNotContainsString('101', $sent('-100')['text']);
        $this->assertStringNotContainsString('Customer Dos', $sent('-100')['text']);
        $this->assertStringNotContainsString('sip-traces', $sent('-100')['text']);
        $this->assertStringContainsString('/botbotpropio/', $sent('-300')->url());
    }

    public function test_valid_addresses_failing_on_existing_accounts_are_only_notified(): void
    {
        config(['smaf.siplog.auto_block_failures' => 1, 'smaf.siplog.notify_failures' => 1]);
        $this->existingAccount('50600000001', 'Cliente Registrado');
        $this->telegramReady();
        DB::table('sip_ip_stats')->where('ip', self::CUSTOMER)->update(['unauthorized' => 3]);

        $this->artisan('smaf:notify-sip-account-problems')->assertSuccessful();
        $this->artisan('smaf:notify-sip-account-problems')->assertSuccessful();

        $this->assertSame(0, SipIpBlock::where('ip', self::CUSTOMER)->count());
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_contains($request['text'], 'Cuentas: 50600000001') && str_contains($request['text'], 'sin bloquear'));
    }

    public function test_repeat_offenders_get_a_week_and_then_a_permanent_block(): void
    {
        config(['smaf.siplog.auto_block_failures' => 2]);
        $offend = function () {
            DB::table('sip_ip_stats')->where('ip', self::ATTACKER)->update(['unauthorized' => 5, 'seen_at' => now()->utc()->format('Y-m-d H:i:s')]);
            $this->artisan('smaf:auto-block-sip')->assertSuccessful();

            return SipIpBlock::latest('id')->first();
        };

        $first = $offend();
        $this->assertSame(24, (int) round(now()->diffInHours($first->expires_at)));

        $this->travel(25)->hours();
        $second = $offend();
        $this->assertSame(168, (int) round(now()->diffInHours($second->expires_at)));

        $this->travel(8)->days();
        $this->assertTrue($offend()->isPermanent());
        $this->assertSame(3, SipIpBlock::count());
    }

    public function test_vendor_addresses_from_portaone_are_never_blocked(): void
    {
        $client = Client::factory()->create(['portaone_username' => 'u', 'portaone_token' => 't']);
        $this->app->bind(PortaOneClient::class, fn () => new class
        {
            public function fetchVendorConnections(): array
            {
                return [['remote_ip' => '203.0.113.50:5060', 'vendor_name' => 'Carrier Demo'], ['remote_ip' => null]];
            }
        });

        $this->artisan('smaf:sync-sip-vendor-ips')->assertSuccessful();
        $this->assertSame(['203.0.113.50'], DB::table('sip_vendor_ips')->where('client_id', $client->id)->pluck('ip')->all());

        $row = $this->addresses()[self::ATTACKER];
        $this->assertSame(['vendor', false], [$row['kind'], $row['canBlock']]);

        $this->actingAs($this->admin())->post('/sip-traces/ips/'.self::ATTACKER.'/block', ['hours' => 0])->assertSessionHasErrors('ip');
        config(['smaf.siplog.auto_block_failures' => 1]);
        $this->artisan('smaf:auto-block-sip')->assertSuccessful();
        $this->assertSame(0, SipIpBlock::where('ip', self::ATTACKER)->count());
    }

    public function test_addresses_are_linked_to_their_customer(): void
    {
        $client = Client::factory()->create();
        PortaoneCustomer::query()->create(['client_id' => $client->id, 'i_customer' => 7, 'name' => 'Cliente Registrado']);
        PortaoneCustomer::query()->create(['client_id' => $client->id, 'i_customer' => 8, 'name' => 'Cliente Atacado']);
        PortaoneAccount::query()->create(['client_id' => $client->id, 'i_account' => 1, 'i_customer' => 7, 'account_id' => '50600000000']);
        PortaoneAccount::query()->create(['client_id' => $client->id, 'i_account' => 2, 'i_customer' => 8, 'account_id' => '101']);

        $rows = $this->addresses();

        $this->assertSame(['Cliente Registrado'], $rows[self::CUSTOMER]['customers']);
        $this->assertSame(['50600000000'], $rows[self::CUSTOMER]['accounts']);
        $this->assertSame([], $rows[self::ATTACKER]['customers']);
        $this->assertSame(['Cliente Atacado'], $rows[self::ATTACKER]['targeted']);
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
