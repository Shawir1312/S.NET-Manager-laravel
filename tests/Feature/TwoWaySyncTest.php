<?php

namespace Tests\Feature;

use App\Models\HotspotProfile;
use App\Models\Penagihan;
use App\Models\PppoeCustomer;
use App\Models\PppoePayment;
use App\Models\RedundantLog;
use App\Models\Router;
use App\Models\SalesLog;
use App\Models\User;
use App\Models\Voucher;
use App\Services\Hotspot\VoucherService;
use App\Services\Radius\RadiusSync;
use App\Services\Settings\SnetSettings;
use App\Services\Sync\Redundancy;
use App\Services\Sync\SyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Sinkron dua arah. Satu database diperankan bergantian sebagai "server A" (sumber) dan "server B"
 * (penerima, dikosongkan lalu diisi ulang dengan ID yang sengaja digeser).
 */
class TwoWaySyncTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'kunci-sinkron-rahasia-0123456789abcdefghijklmn';

    private function sync(): SyncService
    {
        return app(SyncService::class);
    }

    /** Kosongkan semua tabel sinkron + RADIUS (server B baru), dengan ID awal digeser agar beda dari server A. */
    private function becomeEmptyServer(): void
    {
        foreach (['voucher_claims', 'penagihan', 'pppoe_payments', 'sales_log', 'vouchers', 'pppoe_customers', 'odps', 'odcs', 'splitters', 'profiles', 'routers', 'users',
            'radcheck', 'radreply', 'radusergroup', 'radacct', 'sync_tombstones', 'pppoe_settings', 'nas'] as $t) {
            DB::table($t)->delete();
        }
        Router::factory()->create(['name' => 'Pengganjal ID'])->delete();
        DB::table('sync_tombstones')->delete();
    }

    /** @return array{router: Router, profile: HotspotProfile, voucher: Voucher, customer: PppoeCustomer, tech: User} */
    private function seedServerA(): array
    {
        $tech = User::factory()->teknisi()->create(['email' => 'tek@snet.test']);
        $router = Router::factory()->create(['name' => 'S.NET PANGEO']);
        $profile = HotspotProfile::create(['name' => 'KICI', 'validity_value' => 1, 'validity_unit' => 'days', 'duration_value' => 3, 'duration_unit' => 'hours', 'price' => 5000,
            'include_in_sales' => true, 'is_active' => true, 'reseller_percent' => 20, 'router_id' => $router->id]);
        app(VoucherService::class)->generate($profile, 1, 'vc', 6, 'num', 'KC', $tech);
        $voucher = Voucher::sole();
        SalesLog::create(['voucher_id' => $voucher->id, 'voucher_username' => $voucher->username, 'profile_id' => $profile->id, 'profile_name' => 'KICI',
            'router_id' => $router->id, 'sold_by' => $tech->id, 'price' => 5000, 'sold_at' => now()]);
        $customer = PppoeCustomer::factory()->for($router)->create(['full_name' => 'Budi', 'pppoe_username' => 'budi@snet', 'created_by' => $tech->id]);
        app(RadiusSync::class)->syncCustomer($customer, 'rahasiaPPPoE');
        PppoePayment::create(['customer_id' => $customer->id, 'amount' => 150000, 'payment_method' => 'cash', 'midtrans_order_id' => 'MANUAL-1', 'midtrans_status' => 'paid',
            'period_month' => 12, 'period_year' => 2026, 'paid_at' => now(), 'created_by' => $tech->id]);
        Penagihan::create(['router_id' => $router->id, 'profile_id' => $profile->id, 'total_pendapatan' => 5000, 'bagian_reseller' => 1000, 'pendapatan_bersih' => 4000,
            'estimasi_voucher' => 1, 'voucher_aktual' => 1, 'status_kecocokan' => 'sesuai', 'ditagih_oleh' => $tech->id, 'tanggal' => now()->toDateString()]);
        app(SnetSettings::class)->put('pppoe', ['isolir_profile' => 'ISOLIR-X', 'ai_enabled' => '1']);

        return compact('router', 'profile', 'voucher', 'customer', 'tech');
    }

    public function test_full_copy_to_an_empty_server_remaps_ids_and_rebuilds_radius(): void
    {
        $a = $this->seedServerA();
        $payload = $this->sync()->export([]);
        $this->becomeEmptyServer();

        $result = $this->sync()->import($payload);

        $this->assertSame([], $result['errors']);
        $router = Router::where('sync_uuid', $a['router']->sync_uuid)->sole();
        $this->assertNotSame($a['router']->id, $router->id, 'ID lokal boleh berbeda');
        $this->assertDatabaseHas('nas', ['id' => $router->nas_id, 'nasname' => $a['router']->nas_ip, 'secret' => $a['router']->radius_secret]);
        $voucher = Voucher::where('sync_uuid', $a['voucher']->sync_uuid)->sole();
        $this->assertSame([$router->id, HotspotProfile::where('sync_uuid', $a['profile']->sync_uuid)->value('id')], [$voucher->router_id, $voucher->profile_id], 'relasi dikembalikan ke ID lokal');
        $this->assertSame(User::where('email', 'tek@snet.test')->value('id'), SalesLog::sole()->sold_by);
        $this->assertSame(PppoeCustomer::sole()->id, PppoePayment::sole()->customer_id);
        $this->assertSame(1, Penagihan::count());

        // RADIUS dibuat ulang: voucher bisa login, pelanggan PPPoE dengan password yang sama.
        $this->assertDatabaseHas('radcheck', ['username' => $voucher->username, 'attribute' => 'Cleartext-Password', 'value' => $voucher->password]);
        $this->assertSame('rahasiaPPPoE', app(RadiusSync::class)->passwordOf('budi@snet'));
        $this->assertSame('ISOLIR-X', DB::table('pppoe_settings')->where('setting_key', 'isolir_profile')->value('setting_value'));
        $this->assertNull(DB::table('pppoe_settings')->where('setting_key', 'ai_enabled')->value('setting_value'), 'pengaturan AI tetap per server');

        // Impor ulang data yang sama tidak membuat dobel.
        $this->assertSame(0, $this->sync()->import($payload)['applied'] - count($payload['radacct']));
        $this->assertSame(1, Voucher::count());
    }

    public function test_newest_change_wins_and_deletions_follow(): void
    {
        $a = $this->seedServerA();
        $old = $this->sync()->export([]);

        // Di server ini pelanggan diubah lebih baru → paket lama dari pasangan tidak menimpa.
        $this->travel(5)->minutes();
        $a['customer']->update(['full_name' => 'Budi Terbaru']);
        $this->sync()->import($old);
        $this->assertSame('Budi Terbaru', $a['customer']->fresh()->full_name);

        // Perubahan pasangan yang lebih baru menimpa.
        $newer = $this->sync()->export([]);
        $this->travel(5)->minutes();
        $a['customer']->update(['full_name' => 'Nama Lokal']);
        $this->travelBack();
        $newer['tables']['pppoe_customers'][0]['full_name'] = 'Dari Pasangan';
        $newer['tables']['pppoe_customers'][0]['updated_at'] = now()->addHour()->toDateTimeString();
        $this->sync()->import($newer);
        $this->assertSame('Dari Pasangan', $a['customer']->fresh()->full_name);

        // Hapus di server A → tombstone menghapus di server B beserta RADIUS-nya.
        $copy = $this->sync()->export([]);
        $voucherUser = $a['voucher']->username;
        $a['voucher']->delete();
        $tombs = $this->sync()->export(['_tombstones' => 0] + $copy['cursors']);
        $this->becomeEmptyServer();
        $this->sync()->import($copy);
        $this->assertDatabaseHas('radcheck', ['username' => $voucherUser]);
        $this->sync()->import($tombs);
        $this->assertSame(0, Voucher::count());
        $this->assertDatabaseMissing('radcheck', ['username' => $voucherUser]);
    }

    public function test_same_month_paid_on_both_servers_is_flagged_for_owner(): void
    {
        $a = $this->seedServerA();
        $payload = $this->sync()->export([]);
        $payload['tables']['pppoe_payments'][0]['sync_uuid'] = '00000000-0000-4000-8000-000000000001';
        $payload['tables']['pppoe_payments'][0]['midtrans_order_id'] = 'MANUAL-LOKAL';

        $this->sync()->import($payload);

        $this->assertSame(2, PppoePayment::count(), 'tidak dihapus otomatis');
        $this->assertSame('Pembayaran ganda Budi periode 12/2026', RedundantLog::where('status', 'conflict')->sole()->summary);
    }

    public function test_standby_server_pushes_and_pulls_encrypted_and_primary_rejects_wrong_key(): void
    {
        $this->seedServerA();
        $settings = app(SnetSettings::class);
        $settings->put('redundant', ['sync_enabled' => '1', 'sync_role' => 'cadangan', 'sync_peer_url' => 'http://10.66.66.1', 'sync_key' => self::KEY]);
        $remote = (new SyncService)->export([]);
        $remote['tables']['routers'][0]['sync_uuid'] = '11111111-1111-4111-8111-111111111111';
        $remote['tables']['routers'][0]['ip_address'] = '10.9.9.9';
        $remote['tables']['routers'][0]['name'] = 'CABANG DARI VPS';
        $remote = ['tables' => ['routers' => $remote['tables']['routers']], 'tombstones' => [], 'settings' => [], 'radacct' => [], 'cursors' => ['routers' => ['t' => now()->toDateTimeString(), 'u' => 'x']], 'more' => false, 'count' => 1];
        $pushed = null;
        Http::fake(['10.66.66.1/webhooks/sync/push' => function (Request $r) use (&$pushed) {
            $pushed = Redundancy::open($r->body(), self::KEY);

            return Http::response(Redundancy::seal(['applied' => 1, 'skipped' => 0, 'deleted' => 0, 'errors' => []], self::KEY));
        }, '10.66.66.1/webhooks/sync/pull' => Http::response(Redundancy::seal($remote, self::KEY))]);

        $this->artisan('snet:sync')->assertSuccessful();

        $this->assertSame('KICI', $pushed['tables']['profiles'][0]['name'], 'perubahan lokal dikirim terenkripsi');
        $this->assertSame('CABANG DARI VPS', Router::where('ip_address', '10.9.9.9')->value('name'), 'perubahan utama diterima');
        $this->assertNotNull($settings->get('redundant', 'sync_last_ok_at'));
        $this->assertFalse(app(Redundancy::class)->runsDuties(), 'cadangan tidak mengirim WA selama utama terhubung');
        $this->travel(11)->minutes();
        $this->assertTrue(app(Redundancy::class)->runsDuties(), 'utama putus > 10 menit → cadangan mengambil alih');

        // Sisi server utama: kunci benar dilayani, kunci salah ditolak.
        $settings->put('redundant', ['sync_role' => 'utama']);
        $body = $this->call('POST', '/webhooks/sync/pull', [], [], [], ['CONTENT_TYPE' => 'text/plain'], Redundancy::seal(['cursors' => []], self::KEY))->assertOk()->getContent();
        $this->assertArrayHasKey('routers', Redundancy::open($body, self::KEY)['tables']);
        $this->call('POST', '/webhooks/sync/pull', [], [], [], ['CONTENT_TYPE' => 'text/plain'], Redundancy::seal(['cursors' => []], 'kunci-salah-0123456789abcdefghijklmnopqrstu'))->assertForbidden();
        $settings->put('redundant', ['sync_enabled' => '0']);
        $this->call('POST', '/webhooks/sync/pull', [], [], [], ['CONTENT_TYPE' => 'text/plain'], Redundancy::seal(['cursors' => []], self::KEY))->assertNotFound();
    }

    public function test_admin_configures_redundancy_page(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->put('/settings/server-redundan', ['sync_enabled' => 1, 'sync_role' => 'cadangan', 'sync_peer_url' => 'sync.snetwifi.com, 10.66.66.1:8080/', 'sync_key' => self::KEY])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('https://sync.snetwifi.com, http://10.66.66.1:8080', app(SnetSettings::class)->get('redundant', 'sync_peer_url'), 'domain → https, IP → http');
        $this->assertSame(self::KEY, app(SnetSettings::class)->secret('redundant', 'sync_key'));
        $this->assertNotSame(self::KEY, app(SnetSettings::class)->get('redundant', 'sync_key'), 'kunci disimpan terenkripsi');
        $this->actingAs($admin)->get('/settings/server-redundan')->assertOk()->assertSee('Sinkron sekarang')->assertSee('https://sync.snetwifi.com');
        $this->actingAs($admin)->put('/settings/server-redundan', ['sync_role' => 'cadangan', 'sync_peer_url' => 'http://', 'sync_key' => self::KEY])->assertSessionHasErrors('sync_peer_url');
        $this->actingAs(User::factory()->teknisi()->create())->get('/settings/server-redundan')->assertForbidden();
    }

    public function test_peer_addresses_accept_domain_or_ip_and_fall_back_to_the_next_one(): void
    {
        $this->assertSame(['https://sync.snetwifi.com', 'http://10.66.66.1', 'https://vps.snetwifi.com:8443', 'http://localhost:8001', 'http://[::1]:8001'],
            Redundancy::parseAddresses('sync.snetwifi.com 10.66.66.1/, https://vps.snetwifi.com:8443; localhost:8001 [::1]:8001'));

        app(SnetSettings::class)->put('redundant', ['sync_enabled' => '1', 'sync_role' => 'cadangan', 'sync_peer_url' => 'sync.snetwifi.com, 10.66.66.1', 'sync_key' => self::KEY]);
        $empty = ['tables' => [], 'tombstones' => [], 'settings' => [], 'radacct' => [], 'cursors' => [], 'more' => false, 'count' => 0];
        Http::fake([
            'sync.snetwifi.com/*' => fn () => throw new ConnectionException('domain tidak bisa dihubungi'),
            '10.66.66.1/webhooks/sync/pull' => Http::response(Redundancy::seal($empty, self::KEY)),
        ]);

        $this->artisan('snet:sync')->assertSuccessful();

        Http::assertSent(fn (Request $r) => $r->url() === 'http://10.66.66.1/webhooks/sync/pull');
        $this->assertNotNull(app(SnetSettings::class)->get('redundant', 'sync_last_ok_at'), 'domain gagal → IP cadangan dipakai');
    }

    public function test_peer_online_status_is_checked_both_ways(): void
    {
        $settings = app(SnetSettings::class);
        $settings->put('redundant', ['sync_enabled' => '1', 'sync_role' => 'utama', 'sync_peer_url' => 'hs.shawir.id, 10.66.66.2', 'sync_key' => self::KEY]);
        $admin = User::factory()->admin()->create();

        $peer = 'ok';
        Http::fake(['hs.shawir.id/*' => function () use (&$peer) {
            return $peer === 'ok' ? Http::response(Redundancy::seal(['role' => 'cadangan', 'time' => time()], self::KEY)) : Http::response('Forbidden', 403);
        }]);

        // Pasangan (cadangan) menjawab ping terenkripsi → Online, dengan alamat, peran & waktu respons.
        $this->actingAs($admin)->getJson('/settings/server-redundan/ping')->assertOk()
            ->assertJson(['online' => true, 'url' => 'https://hs.shawir.id', 'role' => 'cadangan', 'message' => 'Online.']);

        // Kunci berbeda di pasangan → jelas penyebabnya.
        $peer = 'kunci-salah';
        $this->assertStringContainsString('kunci sinkron tidak cocok', app(Redundancy::class)->ping()['message']);
    }

    public function test_peer_offline_and_same_role_are_reported(): void
    {
        app(SnetSettings::class)->put('redundant', ['sync_enabled' => '1', 'sync_role' => 'cadangan', 'sync_peer_url' => 'smanager.shawir.id, 10.66.66.1', 'sync_key' => self::KEY]);
        $peer = 'mati';
        Http::fake(['*' => function () use (&$peer) {
            return $peer === 'mati' ? throw new ConnectionException('timeout') : Http::response(Redundancy::seal(['role' => 'cadangan', 'time' => time()], self::KEY));
        }]);
        $off = app(Redundancy::class)->ping();
        $this->assertFalse($off['online']);
        $this->assertStringContainsString('https://smanager.shawir.id: tidak bisa dihubungi', $off['message']);
        $this->assertStringContainsString('http://10.66.66.1: tidak bisa dihubungi', $off['message']);

        $peer = 'hidup';
        $this->assertStringContainsString('peran kedua server sama', app(Redundancy::class)->ping()['message']);

        // Endpoint ping juga dilayani server cadangan (dicek dari utama).
        $body = $this->call('POST', '/webhooks/sync/ping', [], [], [], ['CONTENT_TYPE' => 'text/plain'], Redundancy::seal(['ping' => true], self::KEY))->assertOk()->getContent();
        $this->assertSame('cadangan', Redundancy::open($body, self::KEY)['role']);
    }
}
