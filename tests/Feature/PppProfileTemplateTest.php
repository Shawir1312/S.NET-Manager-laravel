<?php

namespace Tests\Feature;

use App\Models\PppoeCustomer;
use App\Models\Router;
use App\Models\User;
use App\Services\Mikrotik\MikrotikConnection;
use App\Services\Mikrotik\MikrotikConnector;
use App\Services\Mikrotik\MikrotikException;
use App\Services\Mikrotik\RouterosAPI;
use App\Services\Settings\SnetSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PppProfileTemplateTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, array<string, list<array<string, string>>>> nama router => menu => baris */
    private array $ros;

    private Router $lusuo;

    private Router $pangeo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lusuo = Router::factory()->create(['name' => 'LUSUO', 'ip_address' => '10.66.66.2']);
        $this->pangeo = Router::factory()->create(['name' => 'PANGEO', 'ip_address' => '10.66.66.5']);
        $this->ros = [
            'LUSUO' => [
                '/ppp/profile' => [['name' => 'default'], ['name' => 'PROFIL-RUMAHAN', 'remote-address' => 'POOL-PPPOE', 'rate-limit' => '5M/9M 80M/80M 3M/3M 25/25 8'], ['name' => 'isolir', 'rate-limit' => '10k/10k'], ['name' => 'default-encryption']],
                '/ip/pool' => [['name' => 'POOL-PPPOE', 'ranges' => '40.40.40.2-40.40.40.254']],
            ],
            'PANGEO' => [
                '/ppp/profile' => [['name' => 'default'], ['name' => 'PAKET RUMAHAN', 'remote-address' => 'PAKET RUMAHAN', 'rate-limit' => '5M/10M']],
                '/ip/pool' => [['name' => 'hs-pool', 'ranges' => '40.40.40.2-40.40.43.254'], ['name' => 'PAKET RUMAHAN', 'ranges' => '192.168.52.254']],
                '/ip/address' => [['address' => '10.50.1.1/24']],
                '/ip/route' => [['dst-address' => '0.0.0.0/0'], ['dst-address' => '10.50.2.128/25']],
                '/ip/firewall/nat' => [['chain' => 'srcnat', 'action' => 'masquerade', 'out-interface' => 'ether1']],
            ],
        ];
        $this->app->instance(MikrotikConnector::class, new class($this->ros) extends MikrotikConnector
        {
            public function __construct(private array &$ros) {}

            public function connect(Router $router): MikrotikConnection
            {
                if (! isset($this->ros[$router->name])) {
                    throw new MikrotikException("Gagal terhubung ke {$router->name}.");
                }

                return new class($this->ros[$router->name]) extends MikrotikConnection
                {
                    public function __construct(private array &$menus) {}

                    public function comm(string $command, array $args = []): array
                    {
                        $menu = dirname($command);
                        $rows = &$this->menus[$menu];
                        $rows ??= [];
                        $yesNo = array_map(fn ($v) => ['yes' => 'true', 'no' => 'false'][$v] ?? $v, $args);
                        $at = fn (string $id) => array_search($id, array_map(fn ($r) => $r['.id'] ?? null, $rows), true);
                        if (basename($command) === 'add') {
                            $before = $args['place-before'] ?? null;
                            unset($yesNo['place-before']);
                            array_splice($rows, $before === null ? count($rows) : $at($before), 0, [$yesNo + ['.id' => '*N'.count($rows), 'disabled' => 'false']]);

                            return [];
                        }
                        if (basename($command) === 'set') {
                            $i = isset($args['.id']) ? $at($args['.id']) : 0;
                            $rows[$i] = $yesNo + ($rows[$i] ?? []);

                            return [];
                        }
                        if (basename($command) === 'remove') {
                            array_splice($rows, $at($args['.id']), 1);

                            return [];
                        }
                        $found = array_values(array_filter($rows, fn ($row) => ! isset($args['?name']) || ($row['name'] ?? '') === $args['?name']));

                        // Seperti router asli: hanya kolom yang diminta yang dikembalikan.
                        $columns = isset($args['.proplist']) ? array_flip(explode(',', $args['.proplist'])) : null;

                        return array_map(fn (array $row) => $columns ? array_intersect_key($row, $columns) : $row, $found);
                    }

                    public function close(): void {}
                };
            }
        });
    }

    public function test_customer_form_gets_packages_of_the_chosen_router_with_usual_price(): void
    {
        PppoeCustomer::factory()->for($this->pangeo)->create(['profile' => 'PAKET RUMAHAN', 'monthly_price' => 350000]);
        $operator = User::factory()->teknisi()->create();
        $packages = fn (Router $r) => $this->actingAs($operator)->getJson("/customers/profiles?router_id={$r->id}")->assertOk();

        $this->assertSame(['PROFIL-RUMAHAN', 'default'], array_column($packages($this->lusuo)->json('packages'), 'name'), 'tanpa isolir & default-encryption');
        $packages($this->pangeo)->assertJsonPath('error', null)->assertJsonPath('packages.0', ['name' => 'PAKET RUMAHAN', 'rate' => '5M/10M', 'price' => 350000]);

        unset($this->ros['PANGEO']);
        $down = $packages($this->pangeo);
        $this->assertStringContainsString('Gagal terhubung', $down->json('error'));
        $down->assertJsonPath('packages.0.name', 'PAKET RUMAHAN');
    }

    public function test_template_adds_only_missing_profiles_on_a_free_subnet_and_is_repeatable(): void
    {
        PppoeCustomer::factory()->for($this->pangeo)->create(['profile' => 'CCTV']);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->get('/pppoe-profiles/template')->assertOk()->assertSee('PROFIL-RUMAHAN')->assertSee('CCTV')->assertSee('PAKET RUMAHAN (1 IP)');
        $before = $this->ros;

        $packages = [['name' => 'PROFIL-RUMAHAN', 'rate' => '5M/9M'], ['name' => 'CCTV', 'rate' => ''], ['name' => '', 'rate' => '']];
        $this->actingAs($admin)->post('/pppoe-profiles/template', ['packages' => $packages])->assertSessionHasNoErrors();

        $pangeo = collect($this->ros['PANGEO']['/ppp/profile'])->keyBy('name');
        $this->assertSame(['10.50.3.1', 'pool-pppoe-snet', '5M/9M'], [$pangeo['PROFIL-RUMAHAN']['local-address'], $pangeo['PROFIL-RUMAHAN']['remote-address'], $pangeo['PROFIL-RUMAHAN']['rate-limit']], 'subnet dari alamat & rute yang terpakai dilewati');
        $this->assertArrayNotHasKey('rate-limit', $pangeo['CCTV']);
        $this->assertArrayNotHasKey('isolir', $pangeo->all(), 'isolir dipasang terpisah, bersama pengalihannya');
        $this->assertSame($before['PANGEO']['/ppp/profile'], array_slice($this->ros['PANGEO']['/ppp/profile'], 0, 2), 'profil lama tidak diubah');
        $this->assertSame(['CCTV'], array_column(array_slice($this->ros['LUSUO']['/ppp/profile'], 4), 'name'), 'yang sudah ada di Lusuo tidak dibuat lagi');
        [$onLusuo, $onPangeo] = session('template_results');
        $this->assertStringContainsString('NAT', implode(' ', $onLusuo['notes']));
        $this->assertStringNotContainsString('NAT', implode(' ', $onPangeo['notes']));

        $after = $this->ros;
        $this->actingAs($admin)->post('/pppoe-profiles/template', ['packages' => $packages]);
        $this->assertSame($after, $this->ros, 'diulang tidak menambah apa pun');
    }

    public function test_isolir_closes_the_internet_and_redirects_http_to_the_billing_page(): void
    {
        // Seperti Lusuo: profil isolir 10k, aturan lama nonaktif, dan proxy access "deny" yang mendahului.
        $this->ros['LUSUO']['/ppp/profile'][2] = ['.id' => '*I', 'name' => 'isolir', 'rate-limit' => '10k/10k', 'address-list' => 'ISOLIR', 'remote-address' => 'pool-isolir'];
        $this->ros['LUSUO']['/ip/pool'][] = ['name' => 'pool-isolir', 'ranges' => '10.10.99.2-10.10.99.254'];
        $this->ros['LUSUO'] += [
            '/ip/firewall/filter' => [['.id' => '*D', 'chain' => 'forward', 'dynamic' => 'true', 'action' => 'jump'], ['.id' => '*F1', 'chain' => 'forward', 'action' => 'accept', 'comment' => 'ISOLIR: Allow DNS UDP', 'disabled' => 'true']],
            '/ip/firewall/nat' => [['.id' => '*M', 'chain' => 'srcnat', 'action' => 'masquerade']],
            '/ip/proxy' => [['enabled' => 'false', 'port' => '8080']],
            '/ip/proxy/access' => [['.id' => '*1', 'src-address' => '10.10.99.0/24', 'action' => 'deny']],
            '/ppp/secret' => [['.id' => '*S1', 'name' => 'telat', 'profile' => 'PROFIL-RUMAHAN'], ['.id' => '*S2', 'name' => 'lunas', 'profile' => 'PROFIL-RUMAHAN']],
            '/ppp/active' => [['.id' => '*A1', 'name' => 'telat'], ['.id' => '*A2', 'name' => 'lunas']],
        ];
        PppoeCustomer::factory()->for($this->lusuo)->create(['pppoe_username' => 'telat', 'status' => 'isolated']);
        PppoeCustomer::factory()->for($this->lusuo)->create(['pppoe_username' => 'lunas', 'status' => 'active']);
        app(SnetSettings::class)->put('pppoe', ['isolir_redirect_url' => '/portal/isolir.php']);
        $admin = User::factory()->admin()->create();
        $install = fn () => $this->actingAs($admin)->post('/pppoe-profiles/isolir', ['router_id' => $this->lusuo->id, 'active' => 1])->assertSessionHasNoErrors();

        $install();
        $ros = $this->ros['LUSUO'];

        // Aturan pengalihan berada di atas aturan lama, berurutan, dan aturan lama tidak disentuh.
        $forward = collect($ros['/ip/firewall/filter'])->where('chain', 'forward')->values();
        $this->assertSame(['jump', 'accept', 'accept', 'accept', 'reject', 'drop', 'accept'], $forward->pluck('action')->all());
        $this->assertSame(['ISOLIR'], $forward->slice(1, 5)->pluck('src-address-list')->unique()->values()->all(), 'hanya pelanggan terisolir yang kena');
        $this->assertSame('true', $forward->last()['disabled']);
        $input = collect($ros['/ip/firewall/filter'])->firstWhere('chain', 'input');
        $this->assertSame(['8080', '!ISOLIR', 'drop'], [$input['dst-port'], $input['src-address-list'], $input['action']], 'proxy tidak terbuka ke luar');
        $this->assertSame([['redirect', route('isolir')], ['deny', null]], array_map(fn ($a) => [$a['action'], $a['action-data'] ?? null], $ros['/ip/proxy/access']), 'alamat gaya lama tidak dipakai');
        $this->assertSame('10.10.99.0/24', $ros['/ip/proxy/access'][0]['src-address'], 'pelanggan hotspot tidak ikut dialihkan');
        $this->assertSame('true', $ros['/ip/proxy'][0]['enabled']);
        $this->assertSame(['redirect', '80', '!SNET-ISOLIR-IZIN'], [$ros['/ip/firewall/nat'][0]['action'], $ros['/ip/firewall/nat'][0]['dst-port'], $ros['/ip/firewall/nat'][0]['dst-address-list']]);
        $this->assertContains(parse_url(route('isolir'), PHP_URL_HOST), array_column($ros['/ip/firewall/address-list'], 'address'));

        // Profil dipercepat agar halaman bisa dibuka; hanya pelanggan terisolir yang dipindah & diputus.
        $this->assertSame('256k/256k', $ros['/ppp/profile'][2]['rate-limit']);
        $this->assertSame(['isolir', 'PROFIL-RUMAHAN'], array_column($ros['/ppp/secret'], 'profile'));
        $this->assertSame(['lunas'], array_column($ros['/ppp/active'], 'name'));

        $install();
        $this->assertEquals($ros, $this->ros['LUSUO'], 'diulang tidak menambah aturan');

        app(SnetSettings::class)->put('pppoe', ['isolir_redirect_url' => 'https://tagihan.test/isolir']);
        $install();
        $this->assertSame('http://tagihan.test/isolir', $this->ros['LUSUO']['/ip/proxy/access'][0]['action-data'], 'aturan lama diperbarui, tanpa https');

        $this->actingAs($admin)->get('/pppoe-profiles/template')->assertOk()->assertViewHas('isolirActive', fn ($a) => $a[$this->lusuo->id] === true && $a[$this->pangeo->id] === false);
        $this->post('/pppoe-profiles/isolir', ['router_id' => $this->lusuo->id, 'active' => 0])->assertSessionHasNoErrors();
        $ros = $this->ros['LUSUO'];
        $this->assertSame('false', $ros['/ip/proxy'][0]['enabled']);
        $this->assertSame([], collect($ros['/ip/firewall/filter'])->where('chain', 'forward')->where('src-address-list', 'ISOLIR')->where('disabled', '!=', 'true')->all());
        $install();
        $this->assertSame('true', $this->ros['LUSUO']['/ip/proxy'][0]['enabled'], 'bisa dinyalakan lagi');
    }

    public function test_isolir_creates_the_profile_when_missing_and_leaves_a_proxy_in_use_alone(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $this->post('/pppoe-profiles/isolir', ['router_id' => $this->pangeo->id, 'active' => 1])->assertSessionHasNoErrors();
        $profile = collect($this->ros['PANGEO']['/ppp/profile'])->firstWhere('name', 'isolir');
        $this->assertSame(['10.10.99.1', 'pool-isolir', 'ISOLIR', '256k/256k'], [$profile['local-address'], $profile['remote-address'], $profile['address-list'], $profile['rate-limit']]);

        $this->ros['LUSUO']['/ip/proxy'] = [['enabled' => 'true', 'port' => '3128']];
        $before = $this->ros['LUSUO'];
        $this->post('/pppoe-profiles/isolir', ['router_id' => $this->lusuo->id, 'active' => 1])->assertSessionHasErrors('router_id');
        $this->assertSame($before['/ip/proxy'], $this->ros['LUSUO']['/ip/proxy']);
        $this->assertSame([], $this->ros['LUSUO']['/ip/firewall/nat'] ?? []);

        $this->actingAs(User::factory()->teknisi()->create())->post('/pppoe-profiles/isolir', ['router_id' => $this->pangeo->id, 'active' => 0])->assertForbidden();
    }

    public function test_unreachable_router_does_not_stop_the_others_and_only_admin_may_install(): void
    {
        unset($this->ros['LUSUO']);
        $this->actingAs(User::factory()->teknisi()->create())->post('/pppoe-profiles/template', ['packages' => []])->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->post('/pppoe-profiles/template', ['packages' => [['name' => 'A; /system reset', 'rate' => '']]])->assertSessionHasErrors('packages.0.name');

        $this->post('/pppoe-profiles/template', ['packages' => [['name' => 'BARU', 'rate' => '']]]);

        $this->assertStringContainsString('Gagal terhubung', session('template_results')[0]['error']);
        $this->assertSame(['BARU'], session('template_results')[1]['created']);
    }

    public function test_router_timeout_is_an_error_not_an_empty_list(): void
    {
        $api = $this->createStub(RouterosAPI::class);
        $api->method('comm')->willReturn([]);
        $api->connected = false;

        $this->expectException(MikrotikException::class);
        (new MikrotikConnection($api))->comm('/ppp/profile/print');
    }

    public function test_slow_router_is_waited_for_longer_than_the_connect_timeout(): void
    {
        // Router tiruan: login langsung dijawab, perintah baru dijawab setelah 1,3 detik.
        $server = <<<'PHP'
            $s = stream_socket_server('tcp://127.0.0.1:0'); echo stream_socket_get_name($s, false), "\n";
            $word = fn (string ...$w) => implode('', array_map(fn ($x) => chr(strlen($x)).$x, $w)).chr(0);
            while ($c = stream_socket_accept($s, 10)) {
                fread($c, 4096); fwrite($c, $word('!done'));
                fread($c, 4096); usleep(1300000); @fwrite($c, $word('!re', '=name=PAKET-A').$word('!done')); usleep(200000); fclose($c);
            }
            PHP;
        $process = proc_open([PHP_BINARY, '-r', $server], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        [$host, $port] = explode(':', trim(fgets($pipes[1])));

        try {
            $names = function (?int $readTimeout) use ($host, $port): array {
                $api = new RouterosAPI;
                [$api->timeout, $api->read_timeout] = [1, $readTimeout];
                $this->assertTrue($api->connect($host, 'a', 'b', (int) $port));

                return array_column((new MikrotikConnection($api))->comm('/ppp/profile/print'), 'name');
            };
            $this->assertSame(['PAKET-A'], $names(4));
            $this->expectException(MikrotikException::class);
            $names(null);
        } finally {
            proc_terminate($process);
        }
    }
}
