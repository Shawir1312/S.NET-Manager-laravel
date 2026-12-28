<?php

namespace Tests\Feature;

use App\Models\Router;
use App\Models\User;
use App\Services\Mikrotik\MikrotikConnection;
use App\Services\Mikrotik\MikrotikConnector;
use App\Services\Mikrotik\MikrotikException;
use App\Services\Radius\FreeRadiusService;
use App\Services\Sync\SyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeMikrotik;
use Tests\TestCase;

class RouterTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_test_returns_json_status_and_radius_sync_rewrites_nas(): void
    {
        $fake = new FakeMikrotik;
        $this->app->instance(MikrotikConnector::class, $fake);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->post('/routers', ['name' => 'R1', 'ip_address' => '10.0.0.1', 'nas_ip' => '0.0.0.0/0', 'api_user' => 'admin',
            'api_password' => 'x', 'api_port' => 8728, 'radius_secret' => 'sekret', 'status' => 'active'])->assertRedirect();
        $router = Router::firstOrFail();

        $this->actingAs($admin)->postJson("/routers/{$router->id}/test")->assertJson(['online' => true, 'identity' => 'MT-TEST']);
        $fake->offline = true;
        $this->actingAs($admin)->postJson("/routers/{$router->id}/test")->assertJson(['online' => false]);

        DB::table('nas')->delete();
        $this->actingAs($admin)->post('/routers/sync-radius')->assertRedirect()->assertSessionHas('status');
        $this->assertDatabaseHas('nas', ['nasname' => '0.0.0.0/0', 'secret' => 'sekret']);
    }

    /** FreeRADIUS hanya membaca daftar router saat start: tanpa restart, IP / secret baru tidak pernah dipakai. */
    public function test_freeradius_restarts_only_when_the_radius_settings_of_a_router_change(): void
    {
        $freeRadius = $this->spy(FreeRadiusService::class);
        $data = ['name' => 'R1', 'ip_address' => '10.0.0.1', 'nas_ip' => '10.66.66.2', 'api_user' => 'admin', 'api_port' => 8728, 'radius_secret' => 'sekret', 'status' => 'active'];
        $this->actingAs(User::factory()->admin()->create())->post('/routers', ['api_password' => 'x'] + $data)->assertSessionHasNoErrors();
        $freeRadius->shouldHaveReceived('restart')->times(1);
        $url = '/routers/'.Router::sole()->id;

        $this->put($url, ['location' => 'Lusuo'] + $data)->assertSessionHasNoErrors();
        $freeRadius->shouldHaveReceived('restart')->times(1);
        $this->put($url, ['nas_ip' => '192.168.9.1'] + $data)->assertSessionHasNoErrors();
        $freeRadius->shouldHaveReceived('restart')->times(2);
        $this->delete($url)->assertSessionHasNoErrors();
        $freeRadius->shouldHaveReceived('restart')->times(3);
    }

    /** Dulu tes koneksi memakai data tersimpan, jadi isian baru selalu tampak offline sampai disimpan. */
    public function test_connection_test_uses_the_typed_values_without_saving_them(): void
    {
        $fake = new class extends FakeMikrotik
        {
            public array $used = [];

            public function connect(Router $router): MikrotikConnection
            {
                $this->used = [$router->ip_address, $router->api_user, $router->api_password, $router->api_port];

                return parent::connect($router);
            }
        };
        $this->app->instance(MikrotikConnector::class, $fake);
        $this->actingAs(User::factory()->admin()->create());
        $typed = ['ip_address' => '10.0.0.9', 'api_user' => 'api', 'api_password' => 'baru', 'api_port' => 8729];

        $this->get('/routers/create')->assertSee('Test Koneksi API')->assertSee(route('routers.test-new'), false);
        $this->postJson('/routers/test', $typed)->assertJson(['online' => true]);
        $this->assertSame(['10.0.0.9', 'api', 'baru', 8729], $fake->used);
        $this->assertSame(0, Router::count());
        $this->postJson('/routers/test', ['api_password' => ''] + $typed)->assertStatus(422)->assertJsonValidationErrors('api_password');

        $router = Router::factory()->create(['ip_address' => '10.0.0.1', 'api_user' => 'admin', 'api_password' => 'lama', 'api_port' => 8728, 'is_online' => false]);
        $this->postJson("/routers/{$router->id}/test", ['api_password' => ''] + $typed)->assertJson(['online' => true]);
        $this->assertSame(['10.0.0.9', 'api', 'lama', 8729], $fake->used, 'password kosong = password tersimpan');
        $this->assertSame(['10.0.0.1', false], [$router->fresh()->ip_address, $router->fresh()->is_online], 'tidak ada yang tersimpan');

        $this->postJson("/routers/{$router->id}/test")->assertJson(['online' => true]);
        $this->assertTrue($router->fresh()->is_online);
    }

    public function test_dashboard_shows_real_online_offline_not_just_the_active_setting(): void
    {
        $fake = new FakeMikrotik;
        $this->app->instance(MikrotikConnector::class, $fake);
        $admin = User::factory()->admin()->create();
        $router = Router::factory()->create(['name' => 'MT-CABANG', 'status' => 'active']);

        $this->actingAs($admin)->get('/dashboard')->assertSee('Belum dicek');

        $fake->offline = true;
        $this->artisan('snet:routers-check')->expectsOutput('Router online: 0/1')->assertSuccessful();
        $router->refresh();
        $this->assertFalse($router->is_online);
        $this->assertSame('offline', $router->connectionState());
        $this->actingAs($admin)->get('/dashboard')->assertSee('Offline')->assertDontSee('Belum dicek');
        $this->actingAs($admin)->get('/routers')->assertSee('Offline');

        // Dashboard & daftar router memanggil status realtime tiap 10 detik (seperti S.NET lama).
        $this->actingAs($admin)->get('/dashboard')->assertSee(route('routers.status', $router), false);
        $this->actingAs($admin)->getJson("/routers/{$router->id}/status")->assertOk()->assertJson(['state' => 'offline', 'online' => false]);
        $fake->offline = false;
        $fake->active = ['budi@snet'];
        $this->assertTrue($router->fresh()->knownOffline());
        $this->assertFalse($router->fresh()->setAttribute('last_checked_at', now()->subMinutes(3))->knownOffline(), 'pengecekan lama tidak dipercaya');
        $this->travel(10)->seconds(); // hasil cek dipakai bersama 8 detik
        $this->actingAs(User::factory()->teknisi()->create())->getJson("/routers/{$router->id}/status")->assertOk()->assertJson(['state' => 'online', 'users' => 1]);
        $this->artisan('snet:routers-check')->expectsOutput('Router online: 1/1');
        $this->assertSame('online', $router->fresh()->connectionState());
        $this->assertNotNull($router->fresh()->last_seen);

        // Hasil cek basi (cron mati) tidak boleh terus menampilkan Online.
        $this->travel(10)->minutes();
        $this->assertSame('unknown', $router->fresh()->connectionState());
        $router->update(['status' => 'inactive']);
        $this->assertSame('disabled', $router->fresh()->connectionState());
        $this->actingAs($admin)->getJson("/routers/{$router->id}/status")->assertJson(['state' => 'disabled']);
    }

    public function test_dashboard_internet_graph_per_branch(): void
    {
        $fake = new FakeMikrotik;
        $this->app->instance(MikrotikConnector::class, $fake);
        $fake->responses['/interface/print'] = [
            ['name' => 'ether2-LAN', 'type' => 'ether', 'disabled' => 'false', 'rx-byte' => '100'],
            ['name' => 'ether1-WAN', 'type' => 'ether', 'disabled' => 'false', 'rx-byte' => '9000000000'],
            ['name' => 'ether5', 'type' => 'ether', 'disabled' => 'true', 'rx-byte' => '0'],
            ['name' => '<pppoe-budi>', 'type' => 'pppoe-in', 'disabled' => 'false', 'rx-byte' => '5'],
        ];
        $fake->responses['/interface/monitor-traffic'] = [['rx-bits-per-second' => '25000000', 'tx-bits-per-second' => '4000000']];
        $router = Router::factory()->create(['status' => 'active']);
        $url = "/routers/{$router->id}/interfaces";
        $teknisi = User::factory()->teknisi()->create();

        $this->actingAs($teknisi)->get('/dashboard')->assertSee(route('routers.interfaces', $router), false);
        $this->getJson($url)->assertOk()->assertExactJson(['interfaces' => ['ether2-LAN', 'ether1-WAN'], 'default' => 'ether1-WAN']);

        // Kecepatan ikut pengecekan status: tetap satu login MikroTik.
        $logins = 0;
        $fake->onCommand = function (string $command) use (&$logins) {
            $logins += $command === '/system/identity/print' ? 1 : 0;
        };
        $status = "/routers/{$router->id}/status?interface=ether1-WAN";
        $this->getJson($status)->assertOk()->assertJson(['state' => 'online', 'interface' => 'ether1-WAN', 'rx' => 25000000, 'tx' => 4000000]);
        $this->getJson($status)->assertOk();
        $this->assertSame(1, $logins);

        // Interface yang sudah dihapus di router tidak membuat router dianggap offline.
        $fake->onCommand = function (string $command) {
            if ($command === '/interface/monitor-traffic') {
                throw new MikrotikException('input does not match any value of interface');
            }
        };
        $this->getJson("/routers/{$router->id}/status?interface=hilang")->assertOk()->assertJson(['state' => 'online', 'rx' => null]);
        $fake->onCommand = null;

        // Sekali tidak menjawab: tetap online; 90 detik tanpa jawaban: offline.
        $fake->active = ['budi'];
        $this->travel(10)->seconds();
        $this->getJson($status)->assertJson(['state' => 'online', 'users' => 1]);
        $fake->offline = true;
        $this->travel(10)->seconds();
        $this->getJson($status)->assertJson(['state' => 'online', 'online' => true, 'users' => 1])->assertJsonMissing(['rx' => 25000000]);
        $this->travel(90)->seconds();
        $this->getJson($status)->assertJson(['state' => 'offline', 'online' => false, 'users' => null]);

        $viewer = User::factory()->viewer()->create();
        $this->actingAs($viewer)->getJson($url)->assertForbidden();
        $this->actingAs($viewer)->get('/dashboard')->assertDontSee(route('routers.interfaces', $router), false);
    }

    public function test_dashboard_active_users_card_matches_the_routers(): void
    {
        $fake = new FakeMikrotik;
        $this->app->instance(MikrotikConnector::class, $fake);
        $admin = User::factory()->admin()->create();
        $router = Router::factory()->create(['ip_address' => '10.66.66.2', 'nas_ip' => '10.66.66.2', 'status' => 'active']);
        DB::table('radacct')->insert(['acctuniqueid' => 'u1', 'username' => 'lama', 'nasipaddress' => '10.66.66.2', 'acctstarttime' => now()]);

        // Belum pernah dicek: dari RADIUS, IP router = IP NAS tidak dihitung dua kali.
        $this->actingAs($admin)->get('/dashboard')->assertViewHas('activeSessions', 1)->assertViewHas('activeByRouter', fn ($a) => $a[$router->id] === 1);

        // Sudah dicek: angka MikroTik yang dipakai, di kartu maupun per router.
        $fake->active = ['a', 'b', 'c'];
        $this->artisan('snet:routers-check');
        $this->actingAs($admin)->get('/dashboard')->assertViewHas('activeSessions', 3)->assertViewHas('activeByRouter', fn ($a) => $a[$router->id] === 3);
    }

    public function test_health_check_does_not_mark_the_router_as_changed_for_sync(): void
    {
        $fake = new FakeMikrotik;
        $this->app->instance(MikrotikConnector::class, $fake);
        $router = Router::factory()->create();
        $cursors = app(SyncService::class)->export([])['cursors'];
        $updatedAt = $router->fresh()->updated_at->toDateTimeString();

        foreach ([false, true] as $offline) {
            $this->travel(2)->minutes();
            $fake->offline = $offline;
            $this->artisan('snet:routers-check')->assertSuccessful();

            $checked = $router->fresh();
            $this->assertSame(! $offline, $checked->is_online);
            $this->assertSame(now()->toDateTimeString(), $checked->last_checked_at->toDateTimeString());
            $this->assertSame($updatedAt, $checked->updated_at->toDateTimeString());
            $this->assertArrayNotHasKey('routers', app(SyncService::class)->export($cursors)['tables']);
        }
    }

    public function test_mikrotik_check_command_reports_failed_login_without_crashing(): void
    {
        $r = Router::factory()->create(['name' => 'MT-X', 'ip_address' => '127.0.0.1', 'api_port' => 1]);
        $this->artisan('snet:mikrotik-check', ['router' => $r->id])
            ->expectsOutputToContain('== #'.$r->id.' MT-X (127.0.0.1:1')
            ->expectsOutputToContain('Gagal login API')
            ->assertSuccessful();
    }
}
