<?php

namespace Tests\Feature;

use App\Models\Router;
use App\Models\User;
use App\Services\Mikrotik\MikrotikConnector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeMikrotik;
use Tests\TestCase;

class MacBindingTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_merges_host_lease_and_queue_and_add_creates_binding_with_queue(): void
    {
        $fake = new FakeMikrotik;
        $fake->responses = [
            '/ip/hotspot/ip-binding/print' => [['.id' => '*1', 'mac-address' => 'AA:BB:CC:DD:EE:01', 'type' => 'bypassed', 'comment' => 'Rumah Budi', 'disabled' => 'false']],
            '/ip/dhcp-server/lease/print' => [['.id' => '*A', 'mac-address' => 'AA:BB:CC:DD:EE:01', 'address' => '10.5.0.9', 'dynamic' => 'false', 'host-name' => 'hp-budi'],
                ['.id' => '*B', 'mac-address' => 'AA:BB:CC:DD:EE:02', 'address' => '10.5.0.10', 'status' => 'bound', 'dynamic' => 'true']],
            '/ip/hotspot/host/print' => [['mac-address' => 'AA:BB:CC:DD:EE:01', 'address' => '10.5.0.9', 'uptime' => '1h', 'bytes-in' => '2048']],
            '/queue/simple/print' => [['.id' => '*Q', 'name' => 'Rumah Budi', 'target' => '10.5.0.9/32', 'max-limit' => '5M/5M']],
        ];
        $this->app->instance(MikrotikConnector::class, $fake);
        $router = Router::create(['name' => 'R1', 'ip_address' => '10.0.0.1', 'api_user' => 'a', 'api_password' => 'b', 'api_port' => 8728, 'radius_secret' => 's', 'status' => 'active']);
        $user = User::factory()->teknisi()->create();

        $this->actingAs($user)->get('/monitoring/mac?router_id='.$router->id)->assertOk()->assertSee('Daftarkan MAC Baru');
        $this->actingAs($user)->getJson("/monitoring/mac/api?action=list&router_id={$router->id}")->assertOk()
            ->assertJsonPath('data.0.is_online', true)->assertJsonPath('data.0.is_static', true)
            ->assertJsonPath('data.0.limit', '5M/5M')->assertJsonPath('data.0.host_name', 'hp-budi');

        $this->actingAs($user)->postJson('/monitoring/mac/api', ['action' => 'add', 'router_id' => $router->id, 'mac' => 'AA:BB:CC:DD:EE:01', 'name' => 'X'])
            ->assertJsonPath('success', false);
        $this->actingAs($user)->postJson('/monitoring/mac/api', ['action' => 'add', 'router_id' => $router->id, 'mac' => 'aa-bb-cc-dd-ee-02', 'name' => 'Warung', 'limit' => '2M/2M'])
            ->assertJsonPath('success', true);

        $cmds = collect($fake->commands);
        $this->assertTrue($cmds->contains(fn ($c) => $c[0] === '/ip/hotspot/ip-binding/add' && $c[1]['mac-address'] === 'AA:BB:CC:DD:EE:02'));
        $this->assertTrue($cmds->contains(fn ($c) => $c[0] === '/ip/dhcp-server/lease/make-static' && $c[1]['.id'] === '*B'));
        $this->assertTrue($cmds->contains(fn ($c) => $c[0] === '/queue/simple/add' && $c[1]['target'] === '10.5.0.10/32' && $c[1]['max-limit'] === '2M/2M'));

        $this->actingAs($user)->get("/monitoring/mac/api?action=delete&router_id={$router->id}&id=*1")->assertStatus(405);
    }

    public function test_status_follows_the_router_not_stale_arp_or_leases(): void
    {
        $mac = fn (int $n) => sprintf('AA:BB:CC:DD:EE:%02d', $n);
        $binding = fn (int $n, array $extra = []) => $extra + ['.id' => "*{$n}", 'mac-address' => $mac($n), 'type' => 'bypassed', 'disabled' => 'false', 'comment' => "P{$n}"];
        $fake = new FakeMikrotik;
        $fake->responses = [
            '/ip/hotspot/ip-binding/print' => [
                $binding(1), $binding(2), $binding(3), $binding(4), $binding(5, ['type' => 'blocked', 'disabled' => 'true']),
                ['.id' => '*6', 'address' => '10.5.0.6', 'comment' => 'Tanpa MAC'],
            ],
            '/ip/hotspot/host/print' => [
                ['mac-address' => $mac(1), 'address' => '10.5.0.1', 'uptime' => '2h', 'bytes-in' => '1048576', 'bytes-out' => '5242880'],
                ['mac-address' => $mac(66), 'address' => '10.5.0.6', 'uptime' => '1m'],
            ],
            '/ip/arp/print' => [
                ['mac-address' => $mac(1), 'address' => '10.5.0.1', 'status' => 'stale', 'complete' => 'true'],
                ['mac-address' => $mac(2), 'address' => '10.5.0.2', 'status' => 'stale', 'complete' => 'true'],
            ],
            '/ip/dhcp-server/lease/print' => [
                ['mac-address' => $mac(3), 'address' => '10.5.0.3', 'status' => 'bound', 'last-seen' => '8m27s', 'dynamic' => 'false'],
                ['mac-address' => $mac(4), 'address' => '10.5.0.4', 'active-address' => '10.5.0.4', 'status' => 'bound', 'dynamic' => 'true'],
                ['mac-address' => $mac(4), 'address' => '10.5.0.40', 'status' => 'waiting', 'dynamic' => 'false'],
            ],
            '/interface/bridge/host/print' => [['mac-address' => $mac(4), 'local' => 'false'], ['mac-address' => $mac(5), 'local' => 'true']],
            '/queue/simple/print' => [
                ['name' => 'P1', 'target' => '10.5.0.1/32', 'max-limit' => '5000000/512000'],
                ['name' => 'P2', 'target' => '10.5.0.2/32', 'max-limit' => '2000000/2000000', 'disabled' => 'true'],
                ['name' => 'P3', 'target' => '10.5.0.3/32', 'max-limit' => '0/0'],
            ],
        ];
        $this->app->instance(MikrotikConnector::class, $fake);
        $router = Router::factory()->create();

        $rows = collect($this->actingAs(User::factory()->teknisi()->create())->getJson("/monitoring/mac/api?action=list&router_id={$router->id}")->assertOk()->json('data'))->keyBy('id');

        $this->assertSame(['*1' => true, '*2' => false, '*3' => false, '*4' => true, '*5' => false, '*6' => true], $rows->map->is_online->all(),
            'host hotspot / port bridge = online; ARP stale, lease bound, dan MAC milik router sendiri bukan');
        $this->assertSame(['5M/512k', '', ''], [$rows['*1']['limit'], $rows['*2']['limit'], $rows['*3']['limit']], 'antrian mati atau 0/0 bukan limit');
        $this->assertSame(['blocked', true, 'regular'], [$rows['*5']['type'], $rows['*5']['disabled'], $rows['*6']['type']]);
        $this->assertSame(['10.5.0.4', false], [$rows['*4']['ip_address'], $rows['*4']['is_static']], 'lease yang sedang dipakai yang ditampilkan');
        $this->assertSame('8m27s', $rows['*3']['last_seen']);
        $this->assertStringStartsWith('↓ 5', $rows['*1']['traffic']);
    }
}
