<?php

namespace Tests\Feature;

use App\Models\GenieAcsSetting;
use App\Models\Router;
use App\Models\User;
use App\Models\WgRouter;
use App\Services\Mikrotik\MikrotikConnector;
use App\Services\Settings\SnetSettings;
use App\Services\WireGuard\WireGuardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeMikrotik;
use Tests\TestCase;

class WireGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_store_derives_public_key_and_tools_and_settings(): void
    {
        Process::fake(['sudo -n wg set *' => Process::result(), 'sudo -n wg-quick save *' => Process::result()]);
        $admin = User::factory()->admin()->create();
        $keys = $this->actingAs($admin)->getJson('/wireguard-tools?action=generate_keys')->assertOk()->json();
        $this->assertSame(WireGuardService::publicKeyOf($keys['private_key']), $keys['public_key']);
        $ip = $this->actingAs($admin)->getJson('/wireguard-tools?action=get_next_ip')->json('ip');

        $this->actingAs($admin)->post('/wireguard', ['name' => 'Cabang A', 'tunnel_ip' => $ip, 'listen_port' => 13231, 'private_key' => $keys['private_key']])->assertRedirect();
        $router = WgRouter::firstOrFail();
        $this->assertSame($keys['public_key'], $router->public_key);
        // Di luar Linux perintah ini memang tidak dijalankan.
        if (PHP_OS_FAMILY === 'Linux') {
            Process::assertRan("sudo -n wg set 'wg0' peer '{$keys['public_key']}' allowed-ips '{$ip}/32' persistent-keepalive 25");
            Process::assertRan("sudo -n wg-quick save 'wg0'");
        }
        $this->actingAs($admin)->get("/wireguard/{$router->id}")->assertOk()->assertSee($router->tunnel_ip)->assertSee('Skrip Konfigurasi MikroTik');

        // Diagnostik hanya untuk IP tunnel terdaftar; aksi tulis wajib POST.
        $this->actingAs($admin)->getJson('/wireguard-tools?action=ping&ip=8.8.8.8')->assertNotFound();
        $this->actingAs($admin)->getJson('/wireguard-tools?action=sync_all_peers')->assertStatus(405);

        $this->actingAs($admin)->put('/wireguard-settings', ['wg_server_endpoint' => 'vpn.example.test:51820', 'wg_listen_port' => 51820, 'wg_subnet_prefix' => '10.9.9.0/24',
            'wg_interface' => 'wg0', 'wg_remote_port_range' => '20000-58000'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('10.9.9.', app(WireGuardService::class)->config()['wg_subnet_prefix']);
    }

    public function test_mikrotik_script_is_safe_to_paste_repeatedly(): void
    {
        app(SnetSettings::class)->put('wireguard', ['wg_server_pubkey' => str_repeat('A', 43).'=', 'wg_server_endpoint' => 'vpn.example.test:51820']);
        $router = WgRouter::create(['name' => 'Cabang', 'tunnel_ip' => '10.66.66.2', 'listen_port' => 13231, 'lan_subnets' => '192.168.9.0/24'] + WireGuardService::keypair());

        $script = app(WireGuardService::class)->mikrotikScript($router);

        // Bersihkan dulu objek lama milik router ini, lalu buat ulang di interface khusus aplikasi.
        $this->assertStringContainsString('/interface wireguard remove [find private-key="'.$router->private_key.'"]', $script);
        $this->assertStringContainsString('/ip address remove [find address="10.66.66.2/24"]', $script);
        $this->assertStringContainsString('/ip firewall nat remove [find comment~"^S.NET-MGR"]', $script);
        $this->assertStringContainsString('add name='.WireGuardService::MIKROTIK_IFACE.' ', $script);
        $this->assertStringContainsString('dst-address=192.168.9.0/24 action=masquerade', $script);
        $this->assertStringNotContainsString('place-before=0', $script, 'place-before=0 gagal bila daftar firewall kosong');
        $this->assertStringNotContainsString('name=wg-snet ', $script, 'tidak boleh bentrok dengan interface wg-snet lama');
        $this->assertLessThan(strpos($script, '/interface wireguard add'), strpos($script, '/interface wireguard remove'));
    }

    /** Kasus nyata: subnet baru menimpa subnet server GenieACS, semua fitur modem mati tanpa pemberitahuan. */
    public function test_warns_when_the_genieacs_subnet_is_removed(): void
    {
        Process::fake();
        GenieAcsSetting::query()->delete();
        GenieAcsSetting::create(['name' => 'ACS LUSUO', 'nbi_url' => 'http://192.168.9.11:7557', 'is_active' => true]);
        $router = WgRouter::create(['name' => 'Lusuo', 'tunnel_ip' => '10.66.66.2', 'listen_port' => 13231, 'lan_subnets' => '192.168.9.0/24'] + WireGuardService::keypair());
        $save = fn (string $lans) => $this->actingAs(User::factory()->admin()->create())->followingRedirects()
            ->put("/wireguard/{$router->id}", ['name' => 'Lusuo', 'tunnel_ip' => '10.66.66.2', 'listen_port' => 13231, 'lan_subnets' => $lans])->assertOk();

        $save('192.168.9.0/24, 10.20.30.0/24')->assertDontSee('tidak bisa dijangkau lagi');
        $save('10.20.30.0/24')->assertSee('Server GenieACS ACS LUSUO (192.168.9.11) tidak bisa dijangkau lagi');
    }

    /** Simpan subnet 192.168.66.0/24 di Pangeo; Lusuo adalah cabang lain dengan nama interface WireGuard sendiri. */
    private function savePangeoLan(FakeMikrotik $mikrotik, array $routes = [], string $lan = '192.168.66.0/24', bool $registered = true): TestResponse
    {
        Process::fake();
        $this->app->instance(MikrotikConnector::class, $mikrotik);
        $serverKey = str_repeat('A', 43).'=';
        app(SnetSettings::class)->put('wireguard', ['wg_server_pubkey' => $serverKey]);
        $mikrotik->responses += [
            '/interface/wireguard/peers/print' => [
                ['.id' => '*1', 'interface' => 'wg-lain', 'public-key' => str_repeat('B', 43).'=', 'allowed-address' => '10.1.1.0/24'],
                ['.id' => '*11', 'interface' => 'wg-snetmgrtt', 'public-key' => $serverKey, 'allowed-address' => '10.66.66.0/24,192.168.7.0/24'],
            ],
            '/ip/route/print' => [['.id' => '*2', 'dst-address' => '0.0.0.0/0', 'gateway' => '10.0.0.1'], ...$routes],
        ];
        WgRouter::create(['name' => 'Lusuo', 'tunnel_ip' => '10.66.66.2', 'listen_port' => 13231, 'lan_subnets' => '192.168.9.0/24'] + WireGuardService::keypair());
        if ($registered) {
            Router::factory()->create(['name' => 'Lusuo', 'ip_address' => '10.66.66.2', 'status' => 'active']);
        }
        $pangeo = WgRouter::create(['name' => 'Pangeo', 'tunnel_ip' => '10.66.66.5', 'listen_port' => 13231] + WireGuardService::keypair());

        return $this->actingAs(User::factory()->admin()->create())->followingRedirects()
            ->put("/wireguard/{$pangeo->id}", ['name' => 'Pangeo', 'tunnel_ip' => '10.66.66.5', 'listen_port' => 13231, 'lan_subnets' => $lan])->assertOk();
    }

    /** @return list<array{0: string, 1: array<string, string>}> */
    private function writes(FakeMikrotik $mikrotik): array
    {
        return array_values(array_filter($mikrotik->commands, fn (array $c) => ! str_ends_with($c[0], '/print')));
    }

    public function test_saving_a_lan_subnet_installs_it_on_other_branches(): void
    {
        $mikrotik = new FakeMikrotik;

        $this->savePangeoLan($mikrotik)->assertSee('Subnet LAN sudah terpasang di: Lusuo.');

        $this->assertSame([
            ['/interface/wireguard/peers/set', ['.id' => '*11', 'allowed-address' => '10.66.66.0/24,192.168.7.0/24,192.168.66.0/24']],
            ['/ip/route/add', ['dst-address' => '192.168.66.0/24', 'gateway' => 'wg-snetmgrtt', 'comment' => 'S.NET-MGR route']],
        ], $this->writes($mikrotik));
    }

    public function test_subnet_already_installed_is_not_duplicated(): void
    {
        $mikrotik = new FakeMikrotik;

        $this->savePangeoLan($mikrotik, [['dst-address' => '192.168.7.0/24', 'gateway' => 'wg-snetmgrtt']], '192.168.7.0/24')->assertSee('Subnet LAN sudah terpasang di: Lusuo.');

        $this->assertSame([], $this->writes($mikrotik));
    }

    /** @return array<string, array{0: list<array<string, string>>, 1: string, 2: string}> */
    public static function conflicts(): array
    {
        return [
            'rute lama ke gateway lain' => [[['dst-address' => '192.168.66.0/24', 'gateway' => '192.168.9.12']], '192.168.66.0/24', 'bentrok dengan rute 192.168.66.0/24 lewat 192.168.9.12'],
            'alamat lokal di dalam subnet' => [[['dst-address' => '192.168.66.128/25', 'gateway' => 'ether2', 'dynamic' => 'true']], '192.168.66.0/24', 'bentrok dengan rute 192.168.66.128/25 lewat ether2'],
            'subnet LAN cabang itu sendiri' => [[], '192.168.9.0/24', 'bentrok dengan subnet LAN cabang ini sendiri'],
            'semua internet' => [[], '0.0.0.0/0', 'terlalu luas'],
        ];
    }

    #[DataProvider('conflicts')]
    public function test_conflicting_subnet_is_reported_and_nothing_is_changed(array $routes, string $lan, string $message): void
    {
        $mikrotik = new FakeMikrotik;

        $this->savePangeoLan($mikrotik, $routes, $lan)->assertSee($message)->assertDontSee('sudah terpasang di');

        $this->assertSame([], $this->writes($mikrotik));
    }

    public function test_disabled_old_route_does_not_block_the_new_route(): void
    {
        $mikrotik = new FakeMikrotik;

        $this->savePangeoLan($mikrotik, [['dst-address' => '192.168.66.0/24', 'gateway' => '192.168.9.12', 'disabled' => 'true']])->assertSee('sudah terpasang di: Lusuo');

        $this->assertSame('/ip/route/add', $this->writes($mikrotik)[1][0]);
    }

    public function test_offline_branch_is_reported_and_the_subnet_is_still_saved(): void
    {
        $mikrotik = new FakeMikrotik;
        $mikrotik->offline = true;

        $this->savePangeoLan($mikrotik)->assertSee('Lusuo: subnet belum terpasang semua.');

        $this->assertSame('192.168.66.0/24', WgRouter::where('name', 'Pangeo')->value('lan_subnets'));
    }

    public function test_branch_missing_from_router_menu_is_reported(): void
    {
        $this->savePangeoLan(new FakeMikrotik, registered: false)->assertSee('IP tunnel 10.66.66.2 tidak ada di menu Router');
    }
}
