<?php

namespace Tests\Feature;

use App\Models\Odc;
use App\Models\Odp;
use App\Models\PppoeCustomer;
use App\Models\Router;
use App\Models\Splitter;
use App\Models\User;
use App\Services\Mikrotik\MikrotikConnector;
use App\Services\Settings\SnetSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeMikrotik;
use Tests\TestCase;

class NetworkMapTest extends TestCase
{
    use RefreshDatabase;

    private FakeMikrotik $mikrotik;

    private Router $router;

    private User $tech;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mikrotik = new FakeMikrotik;
        $this->app->instance(MikrotikConnector::class, $this->mikrotik);
        $this->router = Router::factory()->create(['status' => 'active', 'latitude' => 0.79, 'longitude' => 127.37]);
        $this->tech = User::factory()->teknisi()->create();
    }

    private function customer(string $user, ?Odp $odp, array $extra = []): PppoeCustomer
    {
        return PppoeCustomer::factory()->for($this->router)->create(['pppoe_username' => $user, 'odp_id' => $odp?->id, 'latitude' => 0.791, 'longitude' => 127.371] + $extra);
    }

    public function test_map_data_marks_connected_lines_and_cut_odp(): void
    {
        $odpUp = Odp::factory()->for($this->router)->create(['name' => 'ODP-A']);
        $odpDown = Odp::factory()->for($this->router)->create(['name' => 'ODP-B']);
        $this->customer('online@snet', $odpUp);
        $this->customer('putus1@snet', $odpUp);
        $this->customer('putus2@snet', $odpDown);
        $this->customer('isolir@snet', $odpDown, ['status' => 'isolated']);
        PppoeCustomer::factory()->for($this->router)->create(['pppoe_username' => 'belum@snet']); // belum di peta
        $this->mikrotik->active = ['online@snet'];

        $this->actingAs($this->tech)->get('/peta-jaringan')->assertOk()->assertSee('Peta Jaringan')->assertSee('/peta/', false);
        $d = $this->actingAs($this->tech)->getJson("/peta-jaringan/{$this->router->id}/data")->assertOk()->json();

        $status = collect($d['customers'])->pluck('status', 'username');
        $this->assertSame(['online@snet' => 'online', 'putus1@snet' => 'offline', 'putus2@snet' => 'offline', 'isolir@snet' => 'isolated'], $status->all());
        $odps = collect($d['odps'])->keyBy('name');
        $this->assertSame('up', $odps['ODP-A']['status']);
        $this->assertSame('down', $odps['ODP-B']['status'], 'semua pelanggan aktif di ODP putus = ODP/kabel putus (isolir tidak dihitung)');
        $this->assertSame(['online' => 1, 'offline' => 2, 'isolated' => 1, 'odp_down' => 1, 'odc_down' => 0, 'splitter_down' => 0, 'unplaced' => 1], $d['summary']);
        $this->assertCount(1, $d['unplaced_list']);
    }

    public function test_technician_manages_odp_and_places_customer(): void
    {
        $id = $this->actingAs($this->tech)->postJson('/peta-jaringan/odp', ['router_id' => $this->router->id, 'name' => 'ODP-01', 'lat' => 0.8, 'lng' => 127.4])
            ->assertCreated()->json('id');
        $this->actingAs($this->tech)->putJson("/peta-jaringan/odp/{$id}", ['lat' => 0.81, 'lng' => 127.41])->assertOk();
        $this->assertEqualsWithDelta(0.81, Odp::find($id)->latitude, 0.0001);

        $c = PppoeCustomer::factory()->for($this->router)->create();
        $this->actingAs($this->tech)->putJson("/peta-jaringan/pelanggan/{$c->id}", ['lat' => 0.82, 'lng' => 127.42, 'odp_id' => $id])->assertOk();
        $this->assertSame($id, $c->fresh()->odp_id);
        // ODP dari cabang lain ditolak.
        $other = Odp::factory()->create();
        $this->actingAs($this->tech)->putJson("/peta-jaringan/pelanggan/{$c->id}", ['odp_id' => $other->id])->assertUnprocessable();

        $this->actingAs($this->tech)->deleteJson("/peta-jaringan/odp/{$id}")->assertOk();
        $this->assertNull($c->fresh()->odp_id, 'pelanggan dilepas dari ODP yang dihapus');
        $this->actingAs($this->tech)->putJson("/peta-jaringan/server/{$this->router->id}", ['lat' => 1, 'lng' => 2])->assertForbidden();
    }

    public function test_public_map_needs_secret_link_and_hides_private_data(): void
    {
        $this->customer('rahasia@snet', null, ['full_name' => 'Budi', 'phone' => '0812']);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->get('/peta-jaringan');
        $token = (string) app(SnetSettings::class)->get('pppoe', 'map_public_token');
        $this->assertSame(40, strlen($token));
        auth()->logout();

        $this->get('/peta/salah-token')->assertNotFound();
        $this->get("/peta/{$token}")->assertOk()->assertSee('Pilih cabang')->assertSee($this->router->name);
        $json = $this->getJson("/peta/{$token}/{$this->router->id}/data")->assertOk()->assertJsonPath('customers.0.name', 'Budi')->getContent();
        $this->assertStringNotContainsString('rahasia@snet', $json);
        $this->assertStringNotContainsString('0812', $json);

        $this->actingAs($admin)->post('/peta-jaringan/link-publik')->assertRedirect();
        auth()->logout();
        $this->get("/peta/{$token}")->assertNotFound();
    }

    public function test_customer_form_saves_odp_and_gps_location(): void
    {
        $odp = Odp::factory()->for($this->router)->create();
        $c = PppoeCustomer::factory()->for($this->router)->create();
        $this->actingAs($this->tech)->get("/customers/{$c->id}/edit")->assertOk()->assertSee('Lokasi saya')
            ->assertHeader('Permissions-Policy', 'camera=(self), microphone=(), geolocation=(self)');

        $this->actingAs($this->tech)->put("/customers/{$c->id}", [
            'router_id' => $this->router->id, 'full_name' => $c->full_name, 'pppoe_username' => $c->pppoe_username, 'profile' => '10M',
            'monthly_price' => 100000, 'due_day' => 5, 'status' => 'active', 'odp_id' => $odp->id, 'latitude' => '0.7912345', 'longitude' => '127.3712345',
        ])->assertSessionHasNoErrors();
        $c->refresh();
        $this->assertSame($odp->id, $c->odp_id);
        $this->assertEqualsWithDelta(0.7912345, $c->latitude, 0.0000001);
    }

    public function test_odc_sits_between_server_and_odp_with_its_own_status(): void
    {
        $odcUp = Odc::factory()->for($this->router)->create(['name' => 'ODC-1']);
        $odcDown = Odc::factory()->for($this->router)->create(['name' => 'ODC-2']);
        Odc::factory()->for($this->router)->create(['name' => 'ODC-KOSONG']);
        $a = Odp::factory()->for($this->router)->create(['odc_id' => $odcUp->id]);
        $b = Odp::factory()->for($this->router)->create(['odc_id' => $odcDown->id]);
        $this->customer('on@snet', $a);
        $this->customer('off@snet', $b);
        $this->mikrotik->active = ['on@snet'];

        $d = $this->actingAs($this->tech)->getJson("/peta-jaringan/{$this->router->id}/data")->assertOk()->json();
        $odcs = collect($d['odcs'])->keyBy('name');
        $this->assertSame(['up', 'down', 'empty'], [$odcs['ODC-1']['status'], $odcs['ODC-2']['status'], $odcs['ODC-KOSONG']['status']]);
        $this->assertSame(1, $d['summary']['odc_down']);
        $this->assertSame($odcUp->id, collect($d['odps'])->firstWhere('id', $a->id)['odc_id']);
    }

    public function test_odc_can_be_chained_from_previous_odc(): void
    {
        $add = fn (string $type, string $name, array $extra = []) => $this->actingAs($this->tech)->postJson("/peta-jaringan/{$type}",
            ['router_id' => $this->router->id, 'name' => $name, 'lat' => 0.8, 'lng' => 127.4] + $extra);
        $spl = $add('splitter', 'SPL-1')->json('id');
        $odc1 = $add('odc', 'ODC-1', ['splitter_id' => $spl, 'capacity' => 2])->json('id');
        $odc2 = $add('odc', 'ODC-2', ['parent_odc_id' => $odc1])->assertCreated()->json('id');
        $odc3 = $add('odc', 'ODC-3', ['parent_odc_id' => $odc2])->assertCreated()->json('id');
        $add('odp', 'ODP-1', ['odc_id' => $odc1])->assertCreated();
        $this->customer('on@snet', Odp::find($add('odp', 'ODP-3', ['odc_id' => $odc3])->json('id')));
        $this->mikrotik->active = ['on@snet'];

        // Port ODC-1 (2) habis: 1 ke ODC-2, 1 ke ODP-1.
        $add('odc', 'ODC-X', ['parent_odc_id' => $odc1])->assertUnprocessable()->assertJsonPath('errors.parent_odc_id.0', 'ODC-1 sudah penuh: 2/2 port terpakai.');
        // Status pelanggan di ujung rantai naik sampai ODC-1 dan splitter.
        $d = $this->actingAs($this->tech)->getJson("/peta-jaringan/{$this->router->id}/data")->assertOk()->json();
        $odcs = collect($d['odcs'])->keyBy('name');
        $this->assertSame([null, $odc1, $odc2], [$odcs['ODC-1']['parent_odc_id'], $odcs['ODC-2']['parent_odc_id'], $odcs['ODC-3']['parent_odc_id']]);
        $this->assertSame([1, 1, 1], $odcs->pluck('online')->all());
        $this->assertSame([2, 1, 1], $odcs->pluck('used')->all());
        $this->assertSame([1, 1], [$d['splitters'][0]['online'], $d['splitters'][0]['used']]);

        // Tidak boleh melingkar, ke diri sendiri, atau ke cabang lain.
        foreach ([$odc3, $odc1, Odc::factory()->create()->id] as $bad) {
            $this->actingAs($this->tech)->putJson("/peta-jaringan/odc/{$odc1}", ['parent_odc_id' => $bad])->assertUnprocessable();
        }
        // Induk hanya satu: pindah ke splitter melepas ODC sebelumnya.
        $this->actingAs($this->tech)->putJson("/peta-jaringan/odc/{$odc3}", ['splitter_id' => $spl])->assertOk();
        $this->assertNull(Odc::find($odc3)->parent_odc_id);
        $this->actingAs($this->tech)->deleteJson("/peta-jaringan/odc/{$odc1}")->assertOk();
        $this->assertNull(Odc::find($odc2)->parent_odc_id, 'ODC berikutnya dilepas dari ODC yang dihapus');
    }

    public function test_technician_manages_odc_and_links_odp_to_it(): void
    {
        $odc = $this->actingAs($this->tech)->postJson('/peta-jaringan/odc', ['router_id' => $this->router->id, 'name' => 'ODC-01', 'lat' => 0.8, 'lng' => 127.4])
            ->assertCreated()->json('id');
        $odp = $this->actingAs($this->tech)->postJson('/peta-jaringan/odp', ['router_id' => $this->router->id, 'name' => 'ODP-01', 'lat' => 0.81, 'lng' => 127.41, 'odc_id' => $odc])
            ->assertCreated()->json('id');
        $this->assertSame($odc, Odp::find($odp)->odc_id);

        // ODC dari cabang lain ditolak.
        $foreign = Odc::factory()->create();
        $this->actingAs($this->tech)->putJson("/peta-jaringan/odp/{$odp}", ['odc_id' => $foreign->id])->assertUnprocessable();
        $this->actingAs($this->tech)->putJson("/peta-jaringan/odc/{$odc}", ['name' => 'ODC-UTAMA'])->assertOk();
        $this->assertSame('ODC-UTAMA', Odc::find($odc)->name);

        $this->actingAs($this->tech)->deleteJson("/peta-jaringan/odc/{$odc}")->assertOk();
        $this->assertNull(Odp::find($odp)->odc_id, 'ODP dilepas dari ODC yang dihapus');
    }

    public function test_olt_pon_splitter_odc_odp_chain_with_default_ratio_and_status(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->putJson("/peta-jaringan/server/{$this->router->id}", ['pon_ports' => 2])->assertOk();

        $spl = $this->actingAs($this->tech)->postJson('/peta-jaringan/splitter', ['router_id' => $this->router->id, 'name' => 'SPL-01', 'lat' => 0.8, 'lng' => 127.4])
            ->assertCreated()->json('id');
        $this->assertSame([1, 2], [Splitter::find($spl)->pon_port, Splitter::find($spl)->ratio], 'default PON 1, splitter 1:2');
        $this->actingAs($this->tech)->putJson("/peta-jaringan/splitter/{$spl}", ['pon_port' => 3])->assertUnprocessable(); // OLT hanya 2 PON
        $this->actingAs($this->tech)->putJson("/peta-jaringan/splitter/{$spl}", ['pon_port' => 2])->assertOk();

        // Splitter 1:2 -> satu ke ODC, satu langsung ke ODP; keluaran ketiga ditolak.
        $odc = $this->actingAs($this->tech)->postJson('/peta-jaringan/odc', ['router_id' => $this->router->id, 'name' => 'ODC-01', 'lat' => 0.81, 'lng' => 127.41, 'splitter_id' => $spl])->assertCreated()->json('id');
        $odpDirect = $this->actingAs($this->tech)->postJson('/peta-jaringan/odp', ['router_id' => $this->router->id, 'name' => 'ODP-S', 'lat' => 0.82, 'lng' => 127.42, 'splitter_id' => $spl])->assertCreated()->json('id');
        $this->actingAs($this->tech)->postJson('/peta-jaringan/odp', ['router_id' => $this->router->id, 'name' => 'ODP-X', 'lat' => 0.82, 'lng' => 127.42, 'splitter_id' => $spl])
            ->assertUnprocessable()->assertJsonPath('errors.splitter_id.0', 'Splitter SPL-01 (1:2) sudah penuh: 2/2 keluaran terpakai.');
        $this->assertSame(4, Odc::find($odc)->capacity, 'default ODC 4 port');
        $odp = $this->actingAs($this->tech)->postJson('/peta-jaringan/odp', ['router_id' => $this->router->id, 'name' => 'ODP-01', 'lat' => 0.83, 'lng' => 127.43, 'odc_id' => $odc])->assertCreated()->json('id');
        $this->assertSame(8, Odp::find($odp)->capacity, 'default ODP 8 port');

        $this->customer('on@snet', Odp::find($odp));
        $this->customer('off@snet', Odp::find($odpDirect));
        $this->mikrotik->active = ['on@snet'];
        $d = $this->actingAs($this->tech)->getJson("/peta-jaringan/{$this->router->id}/data")->assertOk()->json();
        $splitter = $d['splitters'][0];
        $this->assertEquals(['pon_port' => 2, 'ratio' => 2, 'used' => 2, 'status' => 'up', 'total' => 2, 'online' => 1],
            array_intersect_key($splitter, array_flip(['pon_port', 'ratio', 'used', 'status', 'total', 'online'])));
        $this->assertSame('down', collect($d['odps'])->firstWhere('id', $odpDirect)['status']);
        $this->assertEquals(['used' => 1, 'ports' => 4], array_intersect_key(collect($d['odcs'])->firstWhere('id', $odc), array_flip(['used', 'ports'])));
        $this->assertSame(2, $d['server']['pon_ports']);

        // PON tidak bisa dikurangi di bawah PON yang dipakai splitter; rasio tidak bisa dikecilkan di bawah yang terpakai.
        $this->actingAs($admin)->putJson("/peta-jaringan/server/{$this->router->id}", ['pon_ports' => 1])->assertUnprocessable();
        $this->actingAs($this->tech)->putJson("/peta-jaringan/odc/{$odc}", ['capacity' => 2])->assertOk();
    }

    public function test_odp_ports_are_enforced_for_customers(): void
    {
        $odp = Odp::factory()->for($this->router)->create(['name' => 'ODP-KECIL', 'capacity' => 2]);
        $this->customer('a@snet', $odp);
        $this->customer('b@snet', $odp);
        $c = PppoeCustomer::factory()->for($this->router)->create();

        $this->actingAs($this->tech)->putJson("/peta-jaringan/pelanggan/{$c->id}", ['odp_id' => $odp->id])
            ->assertUnprocessable()->assertJsonPath('errors.odp_id.0', 'ODP-KECIL sudah penuh: 2/2 port terpakai.');
        $this->actingAs($this->tech)->put("/customers/{$c->id}", [
            'router_id' => $this->router->id, 'full_name' => $c->full_name, 'pppoe_username' => $c->pppoe_username, 'profile' => '10M',
            'monthly_price' => 100000, 'due_day' => 5, 'status' => 'active', 'odp_id' => $odp->id,
        ])->assertSessionHasErrors('odp_id');
        $this->actingAs($this->tech)->putJson("/peta-jaringan/odp/{$odp->id}", ['capacity' => 2])->assertOk();
        $this->actingAs($this->tech)->putJson("/peta-jaringan/odp/{$odp->id}", ['capacity' => 16])->assertOk();
        $this->actingAs($this->tech)->putJson("/peta-jaringan/odp/{$odp->id}", ['capacity' => 3])->assertUnprocessable(); // bukan pilihan port
    }

    public function test_line_route_points_are_saved_and_returned(): void
    {
        $odp = Odp::factory()->for($this->router)->create();
        $c = $this->customer('jalur@snet', $odp);
        $route = [[0.7905, 127.3711], [0.7907, 127.3715]];

        $this->actingAs($this->tech)->putJson("/peta-jaringan/jalur/customer/{$c->id}", ['path' => $route])->assertOk();
        $this->actingAs($this->tech)->putJson("/peta-jaringan/jalur/odp/{$odp->id}", ['path' => [[0.8, 127.4]]])->assertOk();
        $d = $this->actingAs($this->tech)->getJson("/peta-jaringan/{$this->router->id}/data")->json();
        $this->assertSame($route, $d['customers'][0]['path']);
        $this->assertSame([[0.8, 127.4]], $d['odps'][0]['path']);

        $this->actingAs($this->tech)->putJson("/peta-jaringan/jalur/customer/{$c->id}", ['path' => [[95, 1]]])->assertUnprocessable();
        $this->actingAs($this->tech)->putJson("/peta-jaringan/jalur/customer/{$c->id}", ['path' => []])->assertOk();
        $this->assertNull($c->fresh()->map_path, 'kosong = garis lurus');
    }

    public function test_admin_adds_satellite_sources_shown_on_admin_and_public_map(): void
    {
        Http::fake(['tile.googleapis.com/v1/createSession*' => Http::response(['session' => 'SES123', 'expiry' => (string) now()->addDays(14)->getTimestamp()])]);
        $admin = User::factory()->admin()->create();

        $this->actingAs($this->tech)->post('/peta-jaringan/sumber-peta', ['maptiler' => 'abc'])->assertForbidden();
        $this->actingAs($admin)->post('/peta-jaringan/sumber-peta', ['maptiler' => 'MTKEY123', 'google' => 'GKEY456'])->assertRedirect();

        $page = $this->actingAs($admin)->get('/peta-jaringan')->assertOk()->assertSee('Sumber peta satelit')->getContent();
        $this->assertStringContainsString('api.maptiler.com', $page);
        $this->assertStringContainsString('session=SES123', $page, 'token sesi Google dibuat server-side');
        $this->assertStringNotContainsString('api.mapbox.com', $page, 'Mapbox belum diisi');

        // Isian kosong = key lama tetap; centang hapus = provider dimatikan.
        $this->actingAs($admin)->post('/peta-jaringan/sumber-peta', ['maptiler' => '', 'remove_google' => 1])->assertRedirect();
        $token = (string) app(SnetSettings::class)->get('pppoe', 'map_public_token');
        auth()->logout();
        $public = $this->get("/peta/{$token}")->assertOk()->getContent();
        $this->assertStringContainsString('MTKEY123', $public);
        $this->assertStringNotContainsString('tile.googleapis.com', $public);

        $this->actingAs($admin)->post('/peta-jaringan/sumber-peta', ['mapbox' => 'bad key!'])->assertSessionHasErrors('mapbox');
    }
}
