<?php

namespace Tests\Feature;

use App\Models\HotspotProfile;
use App\Models\Odc;
use App\Models\Penagihan;
use App\Models\PppoeCustomer;
use App\Models\PppoePayment;
use App\Models\RedundantLog;
use App\Models\RedundantNode;
use App\Models\Router;
use App\Models\SalesLog;
use App\Models\User;
use App\Models\Voucher;
use App\Services\Hotspot\VoucherService;
use App\Services\Mikrotik\MikrotikConnector;
use App\Services\Pppoe\CustomerService;
use App\Services\Radius\FreeRadiusService;
use App\Services\Radius\RadiusSync;
use App\Services\Settings\SnetSettings;
use App\Services\Sync\Redundancy;
use App\Services\Sync\SyncService;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeMikrotik;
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

    public function test_chained_odcs_keep_their_parent_even_when_child_arrives_first(): void
    {
        $router = Router::factory()->create();
        $child = Odc::factory()->for($router)->create(['name' => 'ODC-2']);
        $this->travel(1)->minutes();
        $parent = Odc::factory()->for($router)->create(['name' => 'ODC-1']);
        DB::table('odcs')->where('id', $child->id)->update(['parent_odc_id' => $parent->id]);
        $payload = $this->sync()->export([]);
        $this->assertSame(['ODC-2', 'ODC-1'], array_column($payload['tables']['odcs'], 'name'), 'anak dikirim lebih dulu');
        $this->becomeEmptyServer();
        Odc::factory()->create()->delete();

        $this->assertSame([], $this->sync()->import($payload)['errors']);
        $this->assertSame(Odc::where('name', 'ODC-1')->sole()->id, Odc::where('name', 'ODC-2')->sole()->parent_odc_id);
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

    public function test_vps_relays_late_branch_changes_and_deletions_to_other_branches(): void
    {
        $a = $this->seedServerA();
        $fromBranchA = $this->sync()->export([]);
        $deleteOnA = ['tombstones' => [['table' => 'vouchers', 'uuid' => $a['voucher']->sync_uuid, 'at' => now()->toDateTimeString()]]];

        // Cabang B sudah menarik semuanya; cursornya sudah melewati waktu ubah data di bawah.
        $this->travel(1)->hours();
        $cursorsB = $this->sync()->export([])['cursors'];

        // Cabang A (sempat putus dari VPS) baru mengirim perubahan lama + penghapusan.
        $fromBranchA['tables']['pppoe_customers'][0]['full_name'] = 'Budi Cabang A';
        $fromBranchA['tables']['pppoe_customers'][0]['updated_at'] = now()->subMinutes(30)->toDateTimeString();
        $this->travel(1)->minutes();
        $this->sync()->import(['tables' => ['pppoe_customers' => $fromBranchA['tables']['pppoe_customers']]]);
        $this->sync()->import($deleteOnA);

        $forB = $this->sync()->export($cursorsB);
        $this->assertSame('Budi Cabang A', $forB['tables']['pppoe_customers'][0]['full_name'] ?? null, 'VPS meneruskan perubahan cabang A ke cabang B');
        $this->assertArrayNotHasKey('synced_at', $forB['tables']['pppoe_customers'][0]);
        $this->assertSame($a['voucher']->sync_uuid, collect($forB['tombstones'])->firstWhere('table', 'vouchers')['uuid'] ?? null, 'penghapusan ikut diteruskan');
    }

    /** @param  array<string, mixed>  $changes */
    #[DataProvider('routerChangesFromPeer')]
    public function test_freeradius_restarts_only_when_nas_data_changes(array $changes, int $restarts): void
    {
        $router = Router::factory()->create(['name' => 'S.NET PANGEO']);
        $router->syncNas();
        $row = ['updated_at' => now()->addMinute()->toDateTimeString()] + $changes + $this->sync()->export([])['tables']['routers'][0];
        $this->mock(FreeRadiusService::class)->shouldReceive('restart')->times($restarts);

        $result = $this->sync()->import(['tables' => ['routers' => [$row]]]);

        $this->assertSame([1, []], [$result['applied'], $result['errors']]);
    }

    /** @return array<string, array{array<string, mixed>, int}> */
    public static function routerChangesFromPeer(): array
    {
        return [
            'hanya updated_at' => [[], 0],
            'lokasi' => [['location' => 'Kantor cabang'], 0],
            'nama' => [['name' => 'S.NET LUSUO'], 1],
        ];
    }

    public function test_sync_nas_reports_address_and_secret_changes(): void
    {
        $router = Router::factory()->create();
        $router->syncNas();
        $this->assertFalse($router->syncNas());

        $router->update(['nas_ip' => '10.66.66.9']);
        $this->assertTrue($router->syncNas());
        $router->update(['radius_secret' => 'rahasia-baru']);
        $this->assertTrue($router->syncNas());

        $this->assertDatabaseHas('nas', ['id' => $router->nas_id, 'nasname' => '10.66.66.9', 'secret' => 'rahasia-baru']);
        $this->assertFalse($router->syncNas());
    }

    public function test_freeradius_restarts_when_a_router_is_added_or_deleted_by_the_peer(): void
    {
        $router = Router::factory()->create();
        $payload = $this->sync()->export([]);
        $this->becomeEmptyServer();
        $freeRadius = $this->spy(FreeRadiusService::class);

        $this->sync()->import($payload);
        $freeRadius->shouldHaveReceived('restart')->times(1);
        $this->assertDatabaseCount('nas', 1);

        $this->sync()->import(['tombstones' => [['table' => 'routers', 'uuid' => $router->sync_uuid, 'at' => now()->addMinute()->toDateTimeString()]]]);
        $freeRadius->shouldHaveReceived('restart')->times(2);
        $this->assertDatabaseCount('nas', 0);
    }

    /** Tiap server punya APP_KEY sendiri: isi terenkripsi harus dienkripsi ulang, dan yang terlanjur tidak terbaca dipulihkan. */
    public function test_encrypted_values_are_readable_on_a_server_with_another_app_key(): void
    {
        $a = $this->seedServerA();
        $a['customer']->update(['ont_wifi_pass' => 'wifi-budi']);
        $a['router']->update(['api_password' => 'api-rahasia']);
        app(SnetSettings::class)->put('pppoe', ['midtrans_server_key' => 'kunci-midtrans']);
        $payload = $this->sync()->export([]);
        $old = $payload;
        unset($old['tables']['pppoe_customers'][0]['_plain'], $old['tables']['routers'][0]['_plain']);
        $old['settings'] = array_map(fn ($s) => collect($s)->except('plain')->all(), $old['settings']);

        foreach ([[$payload], [$old, $payload]] as $received) {
            $this->becomeEmptyServer();
            Crypt::swap(new Encrypter(random_bytes(32), 'aes-256-cbc'));
            app()->forgetInstance(SnetSettings::class);
            foreach ($received as $p) {
                $this->assertSame([], $this->sync()->import($p)['errors']);
            }

            $this->assertSame('wifi-budi', PppoeCustomer::sole()->ont_wifi_pass);
            $this->assertSame('api-rahasia', Router::sole()->api_password);
            $this->assertSame('kunci-midtrans', app(SnetSettings::class)->secret('pppoe', 'midtrans_server_key'));
        }

        $this->travel(1)->minutes();
        app(SnetSettings::class)->put('pppoe', ['midtrans_server_key' => '']);
        $this->sync()->import($payload);
        $this->assertNull(app(SnetSettings::class)->secret('pppoe', 'midtrans_server_key'), 'kunci yang sengaja dikosongkan tidak diisi lagi');
    }

    public function test_changing_only_the_pppoe_password_is_sent_to_the_other_server(): void
    {
        $a = $this->seedServerA();
        $this->app->instance(MikrotikConnector::class, new FakeMikrotik);
        $save = fn (array $more) => app(CustomerService::class)->update($a['customer']->refresh(), $a['customer']->only(['router_id', 'pppoe_username', 'full_name', 'phone', 'address',
            'profile', 'monthly_price', 'is_free', 'due_day', 'status', 'ont_sn', 'ont_vlan', 'ont_wifi_ssid']) + $more, $a['tech']);
        $save([]);
        $cursors = $this->sync()->export([])['cursors'];
        $this->travel(5)->minutes();

        $save(['pppoe_password' => 'passwordBaru']);

        $this->assertSame('passwordBaru', $this->sync()->export($cursors)['tables']['pppoe_customers'][0]['_pppoe_password'] ?? null);
    }

    public function test_new_profile_speed_reaches_unused_vouchers_on_the_other_server(): void
    {
        $a = $this->seedServerA();
        $payload = $this->sync()->export([]);
        $this->travel(1)->minutes();
        $payload['tables'] = ['profiles' => [['rate_up' => '3M', 'rate_down' => '7M', 'updated_at' => now()->toDateTimeString()] + $payload['tables']['profiles'][0]]];

        $this->sync()->import($payload);

        $this->assertDatabaseHas('radreply', ['username' => $a['voucher']->username, 'attribute' => 'Mikrotik-Rate-Limit', 'value' => '3M/7M']);
    }

    public function test_router_connection_settings_stay_per_server(): void
    {
        $a = $this->seedServerA();
        $payload = $this->sync()->export([]);
        $a['router']->update(['ip_address' => '10.66.66.5', 'api_password' => 'lokal', 'name' => 'Nama Lama']);

        $this->travel(1)->minutes();
        $payload['tables']['routers'][0] = ['name' => 'PANGEO BARU', 'ip_address' => '192.168.1.1', 'api_password' => 'vps', 'updated_at' => now()->toDateTimeString()] + $payload['tables']['routers'][0];
        $this->sync()->import($payload);

        $r = $a['router']->fresh();
        $this->assertSame(['PANGEO BARU', '10.66.66.5', 'lokal'], [$r->name, $r->ip_address, $r->api_password], 'nama ikut, koneksi router tetap milik server ini');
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

    /** Kasus nyata: penjualan tiba di cabang sebelum vouchernya, lalu cabang mencatat penjualan voucher yang sama sekali lagi. */
    public function test_sale_received_before_its_voucher_is_not_recorded_twice(): void
    {
        $a = $this->seedServerA();
        $a['voucher']->update(['status' => 'active', 'used_at' => now()]);
        $payload = $this->sync()->export([]);
        $sale = $payload['tables']['sales_log'][0];
        $this->becomeEmptyServer();

        $this->sync()->import(['tables' => ['vouchers' => []] + $payload['tables']]);
        $this->assertNull(SalesLog::sole()->voucher_id);

        // Voucher datang belakangan dan dipakai: cabang mengenali penjualannya, bukan membuat yang kedua.
        $payload['tables']['vouchers'][0]['status'] = 'unused';
        $this->sync()->import(['tables' => ['vouchers' => $payload['tables']['vouchers']]]);
        DB::table('radacct')->insert(['acctsessionid' => 's1', 'acctuniqueid' => 'u1', 'username' => $a['voucher']->username, 'nasipaddress' => '10.0.0.1', 'acctstarttime' => now()]);
        app(VoucherService::class)->activateUsed();
        $this->assertSame(1, SalesLog::count());

        // UUID berbeda untuk voucher yang sama tetap satu penjualan, dan relasi yang tadinya kosong dilengkapi.
        $this->sync()->import(['tables' => ['sales_log' => [['sync_uuid' => '22222222-2222-4222-8222-222222222222'] + $sale]]]);
        $this->assertSame(1, SalesLog::count());
        $this->assertSame(Voucher::sole()->id, SalesLog::sole()->voucher_id);
    }

    public function test_repair_migration_removes_double_sales_on_the_branch_only(): void
    {
        Storage::fake('local');
        $a = $this->seedServerA();
        $sale = SalesLog::sole();
        $sale->replicate(['sync_uuid'])->fill(['voucher_id' => null])->save();
        $other = $sale->replicate(['sync_uuid'])->fill(['voucher_id' => null, 'sold_at' => now()->subMonth()]);
        $other->save();
        $sameDay = $other->replicate(['sync_uuid'])->fill(['sold_at' => $other->sold_at->copy()->addHour()]);
        $sameDay->save();
        $repair = fn () => (require database_path('migrations/2026_12_27_040000_repair_synced_sales.php'))->up();

        app(SnetSettings::class)->put('redundant', ['sync_enabled' => '1', 'sync_role' => 'utama']);
        $repair();
        $this->assertSame(4, SalesLog::count(), 'data VPS tidak dihapus');
        $cursor = ['t' => now()->subMinute()->toDateTimeString(), 'u' => ''];
        DB::table('sales_log')->update(['updated_at' => now()->subYear()]);
        $this->assertCount(4, $this->sync()->export(array_fill_keys(array_keys(SyncService::TABLES), $cursor))['tables']['sales_log'], 'penjualan lama ikut dikirim');

        $this->configureBranch();
        $repair();
        $this->assertSame([$sale->id, $other->id, $sameDay->id], SalesLog::orderBy('id')->pluck('id')->all());
        $this->assertSame(0, DB::table('sync_tombstones')->count(), 'VPS tidak ikut terhapus');
        $this->assertCount(1, Storage::disk('local')->files());
    }

    public function test_branch_compares_its_rows_with_the_vps_without_changing_anything(): void
    {
        $a = $this->seedServerA();
        $this->configureBranch();
        $this->travel(1)->hours();
        $baru = $a['customer']->replicate(['sync_uuid', 'portal_username'])->fill(['pppoe_username' => 'baru@snet']);
        $baru->save(); // belum sempat terkirim, bukan selisih
        $vps = $this->sync()->versions('pppoe_customers');
        unset($vps[$baru->sync_uuid]);
        $reply = fn (array $customers) => Http::response(Redundancy::seal(['versions' => $customers], self::KEY));
        $server = $vps;
        Http::fake(function (Request $r) use (&$server, $reply) {
            $table = Redundancy::open($r->body(), self::KEY)['table'];

            return $reply($table === 'pppoe_customers' ? $server : $this->sync()->versions($table));
        });

        $this->artisan('snet:sync-cek')->expectsOutputToContain('Database cabang sama dengan VPS.')->assertSuccessful();

        $uuid = $a['customer']->sync_uuid;
        $server = ['hanya-di-vps' => '2026-01-01 00:00:00', $uuid => '2026-01-01 00:00:00'];
        $this->assertSame(['here' => 2, 'there' => 2, 'missing_here' => 1, 'missing_there' => 0, 'different' => 1], app(Redundancy::class)->compare()['pppoe_customers']);
        $server = [];
        $this->assertSame(1, app(Redundancy::class)->compare()['pppoe_customers']['missing_there']);
        $this->artisan('snet:sync-cek')->assertFailed();
    }

    public function test_vps_gives_row_versions_only_to_a_known_branch(): void
    {
        $a = $this->seedServerA();
        app(SnetSettings::class)->put('redundant', ['sync_enabled' => '1', 'sync_role' => 'utama']);
        $node = RedundantNode::register('Cabang Pangeo');
        $ask = fn (string $table) => Redundancy::open($this->postAsBranch('versions', ['table' => $table], $node->secret, $node->node_code)->assertOk()->getContent(), $node->secret)['versions'];

        $this->assertSame([$a['voucher']->sync_uuid], array_keys($ask('vouchers')));
        $this->assertSame([], $ask('wa_config'), 'tabel lain tidak dibuka');
        $this->postAsBranch('versions', ['table' => 'vouchers'], str_repeat('x', 40), $node->node_code)->assertForbidden();
    }

    public function test_migration_resends_only_what_may_be_unreadable(): void
    {
        $a = $this->seedServerA();
        $migration = fn () => (require database_path('migrations/2026_12_28_090000_resend_encrypted_values.php'))->up();
        $settings = app(SnetSettings::class);
        $settings->put('redundant', ['sync_enabled' => '1', 'sync_role' => 'utama']);
        $cursors = $this->sync()->export([])['cursors'];
        $this->travel(1)->minutes();
        $migration();
        $this->assertSame(['routers', 'pppoe_customers'], array_keys($this->sync()->export($cursors)['tables']));

        $this->configureBranch();
        $settings->put('redundant', ['sync_pull_cursors' => json_encode($cursors)]);
        $migration();
        $left = json_decode($settings->get('redundant', 'sync_pull_cursors'), true);
        $this->assertSame([], array_intersect(['routers', 'pppoe_customers', '_settings'], array_keys($left)));
        $this->assertArrayHasKey('vouchers', $left);
    }

    /** Kasus nyata: 5.676 penjualan di cabang tidak tersambung ke profilnya, laporan menampilkan tiap profil dua kali. */
    public function test_branch_pulls_everything_again_and_reconnects_sales_to_their_profile(): void
    {
        $a = $this->seedServerA();
        $payload = $this->sync()->export([]);
        $settings = $this->configureBranch();
        $settings->put('redundant', ['sync_pull_cursors' => json_encode(['sales_log' => ['t' => now()->toDateTimeString(), 'u' => 'x'], '_tombstones' => 7])]);
        $second = SalesLog::sole()->replicate(['sync_uuid'])->fill(['voucher_id' => null, 'voucher_username' => 'LAIN', 'profile_id' => null]);
        $second->save();
        $this->actingAs(User::factory()->admin()->create())->get('/reports/sales')
            ->assertViewHas('by_profile', fn (array $rows) => array_column($rows, 'cnt') === [2]);
        SalesLog::where('voucher_id', $a['voucher']->id)->toBase()->update(['profile_id' => 9999]);

        (require database_path('migrations/2026_12_27_050000_pull_all_tables_again_on_branch.php'))->up();
        $this->assertSame(['_tombstones' => 7], json_decode($settings->get('redundant', 'sync_pull_cursors'), true));

        $this->sync()->import($payload);
        $this->assertSame($a['profile']->id, SalesLog::where('voucher_id', $a['voucher']->id)->sole()->profile_id);
    }

    /** Server ini sebagai cabang yang sudah diisi kode & kunci dari VPS. */
    private function configureBranch(string $peer = 'http://10.66.66.1'): SnetSettings
    {
        $settings = app(SnetSettings::class);
        $settings->put('redundant', ['sync_enabled' => '1', 'sync_role' => 'cadangan', 'sync_peer_url' => $peer, 'sync_node_code' => 'PANGEO', 'sync_key' => self::KEY]);

        return $settings;
    }

    /** POST terenkripsi ke endpoint sinkron VPS atas nama cabang. */
    private function postAsBranch(string $endpoint, array $data, string $key = self::KEY, string $code = 'PANGEO')
    {
        return $this->call('POST', "/webhooks/sync/{$endpoint}", [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_X_SYNC_NODE' => $code], Redundancy::seal($data, $key));
    }

    public function test_branch_pushes_and_pulls_encrypted_with_its_own_code_and_key(): void
    {
        $this->seedServerA();
        $settings = $this->configureBranch();
        $remote = (new SyncService)->export([]);
        $remote['tables']['routers'][0]['sync_uuid'] = '11111111-1111-4111-8111-111111111111';
        $remote['tables']['routers'][0]['ip_address'] = '10.9.9.9';
        $remote['tables']['routers'][0]['name'] = 'CABANG DARI VPS';
        $remote = ['tables' => ['routers' => $remote['tables']['routers']], 'tombstones' => [], 'settings' => [], 'radacct' => [], 'cursors' => ['routers' => ['t' => now()->toDateTimeString(), 'u' => 'x']],
            'more' => false, 'count' => 1, 'node' => ['name' => 'Cabang Pangeo']];
        $pushed = null;
        Http::fake(['10.66.66.1/webhooks/sync/push' => function (Request $r) use (&$pushed) {
            $this->assertSame('PANGEO', $r->header('X-Sync-Node')[0]);
            $pushed = Redundancy::open($r->body(), self::KEY);

            return Http::response(Redundancy::seal(['applied' => 1, 'skipped' => 0, 'deleted' => 0, 'errors' => []], self::KEY));
        }, '10.66.66.1/webhooks/sync/pull' => Http::response(Redundancy::seal($remote, self::KEY))]);

        $this->artisan('snet:sync')->assertSuccessful();

        $this->assertSame('KICI', $pushed['tables']['profiles'][0]['name'], 'perubahan cabang dikirim terenkripsi');
        $this->assertSame('CABANG DARI VPS', Router::where('ip_address', '10.9.9.9')->value('name'), 'perubahan pusat diterima');
        $this->assertSame('Cabang Pangeo', $settings->get('redundant', 'sync_node_name'), 'info cabang dari VPS disimpan');
        $this->assertSame([], app(Redundancy::class)->dutyRouterIds(), 'cabang tidak mengirim WA selama VPS terhubung');
        $this->travel(11)->minutes();
        $this->assertNull(app(Redundancy::class)->dutyRouterIds(), 'VPS putus > 10 menit → cabang mengurus semua router');
    }

    /** VPS palsu: mencatat UUID voucher yang dikirim cabang; $onPush dijalankan sebelum menjawab (mis. putus koneksi). */
    private function fakeVps(array &$pushedVouchers, ?callable $onPush = null, array $pull = []): void
    {
        Http::fake(['*/webhooks/sync/push' => function (Request $r) use (&$pushedVouchers, $onPush) {
            if ($onPush) {
                $onPush();
            }
            $payload = Redundancy::open($r->body(), self::KEY);
            array_push($pushedVouchers, ...array_column($payload['tables']['vouchers'] ?? [], 'sync_uuid'));

            return Http::response(Redundancy::seal(['applied' => 0, 'skipped' => 0, 'deleted' => 0, 'errors' => []], self::KEY));
        }, '*/webhooks/sync/pull' => Http::response(Redundancy::seal($pull + ['tables' => [], 'tombstones' => [], 'settings' => [], 'radacct' => [], 'cursors' => [], 'more' => false, 'count' => 0], self::KEY))]);
    }

    /** Ribuan voucher yang masuk sekaligus: waktu ubahnya sama persis. */
    private function insertBulkVouchers(int $count, HotspotProfile $profile): void
    {
        $at = now()->subHour()->toDateTimeString();
        $rows = array_map(fn (int $i) => ['username' => "massal{$i}", 'password' => 'x', 'profile_id' => $profile->id, 'router_id' => $profile->router_id, 'status' => 'unused',
            'sync_uuid' => sprintf('00000000-0000-4000-8000-%012d', $i), 'created_at' => $at, 'updated_at' => $at], range(1, $count));
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('vouchers')->insert($chunk);
        }
    }

    /** MikroTik mengirim NAS-IP berbeda ke VPS dan server lokal, jadi sesi yang sama punya acctuniqueid berbeda. */
    public function test_one_session_recorded_by_both_radius_servers_is_counted_once(): void
    {
        $voucher = $this->seedServerA()['voucher'];
        $voucher->profile->update(['duration_value' => 2, 'duration_unit' => 'hours']);
        $start = now()->subMinutes(70);
        $voucher->update(['status' => 'active', 'used_at' => $start, 'expired_at' => now()->addDay()]);
        $base = ['acctsessionid' => '80a00001', 'username' => $voucher->username, 'callingstationid' => 'AA:BB', 'acctstoptime' => null, 'synced_at' => null];
        $vps = ['acctuniqueid' => 'vps', 'nasipaddress' => '10.66.66.2', 'acctstarttime' => $start->toDateTimeString(),
            'acctupdatetime' => now()->subMinutes(5)->toDateTimeString(), 'acctsessiontime' => 3900] + $base;
        $branch = ['acctuniqueid' => 'lokal', 'nasipaddress' => '192.168.9.1', 'acctstarttime' => $start->copy()->addSeconds(4)->toDateTimeString(),
            'acctupdatetime' => now()->toDateTimeString(), 'acctsessiontime' => 4200] + $base;
        $only = fn () => DB::table('radacct')->where('acctsessionid', '80a00001')->sole();

        // Di VPS: sesi versi cabang masuk ke baris milik VPS, dan voucher tidak habis (65 + 70 menit > 2 jam bila dobel).
        DB::table('radacct')->insert($vps);
        $this->sync()->import(['radacct' => [$branch]]);
        $this->assertSame(['vps', '10.66.66.2', 4200], [$only()->acctuniqueid, $only()->nasipaddress, (int) $only()->acctsessiontime]);
        $this->assertNotNull($only()->synced_at, 'diteruskan ke cabang lain');
        $id = $only()->radacctid;
        $this->assertSame(0, $this->sync()->import(['radacct' => [$branch]])['applied'], 'kiriman ulang yang sama tidak diterapkan (log tidak penuh)');
        $this->assertSame($id, $only()->radacctid);
        app(VoucherService::class)->expire();
        $this->assertSame('active', $voucher->fresh()->status);

        // Di cabang: baris VPS sudah ada saat FreeRADIUS lokal mengambil alih sesi yang sedang berjalan.
        DB::table('radacct')->delete();
        DB::table('radacct')->insert([['synced_at' => now()->subMinutes(4)->toDateTimeString()] + $vps, $branch]);
        app(VoucherService::class)->expire();
        $this->assertSame('active', $voucher->fresh()->status);
        $this->assertSame(['lokal', 4200], [$only()->acctuniqueid, (int) $only()->acctsessiontime]);
        $this->assertSame(['lokal'], array_column($this->sync()->export([], skipReceived: true)['radacct'], 'acctuniqueid'), 'tetap dikirim ke VPS');

        // Sesi ditutup di VPS setelah VPS hidup lagi: baris lokal ikut tertutup dan tidak dikirim balik.
        $this->travel(2)->minutes();
        $this->sync()->import(['radacct' => [['acctstoptime' => now()->subSecond()->toDateTimeString(), 'acctsessiontime' => 4320] + $vps]]);
        $this->assertSame('lokal', $only()->acctuniqueid);
        $this->assertNotNull($only()->acctstoptime);
        $this->assertSame([], $this->sync()->export([], skipReceived: true)['radacct']);

        // Nomor sesi yang dipakai ulang setelah router restart, atau perangkat lain, tetap sesi terpisah.
        DB::table('radacct')->insert([['acctuniqueid' => 'lama', 'acctstarttime' => now()->subHours(9)->toDateTimeString()] + $vps, ['acctuniqueid' => 'hp-lain', 'callingstationid' => 'CC:DD'] + $vps]);
        app(VoucherService::class)->expire();
        $this->assertSame(3, DB::table('radacct')->where('acctsessionid', '80a00001')->count());
    }

    public function test_branch_does_not_send_back_rows_received_from_the_vps_until_changed_locally(): void
    {
        $voucher = $this->seedServerA()['voucher'];
        $this->configureBranch();
        DB::table('vouchers')->where('id', $voucher->id)->update(['updated_at' => now()->subHour(), 'synced_at' => now()->subMinute()]);
        $session = ['acctsessionid' => 's', 'username' => 'u', 'nasipaddress' => '10.0.0.1', 'acctstarttime' => now()->subHour()];
        DB::table('radacct')->insert([['acctuniqueid' => 'dari-vps', 'synced_at' => now()->subMinute()] + $session, ['acctuniqueid' => 'lokal', 'synced_at' => null] + $session]);

        $sent = $this->sync()->export([], skipReceived: true);
        $this->assertArrayNotHasKey('vouchers', $sent['tables'], 'baris dari VPS tidak dikirim balik');
        $this->assertSame(['lokal'], array_column($sent['radacct'], 'acctuniqueid'));
        $this->assertCount(1, $this->sync()->export([])['tables']['vouchers'], 'VPS tetap meneruskan data cabang lain');

        $pushed = [];
        $this->fakeVps($pushed);
        $this->artisan('snet:sync')->assertSuccessful();
        $this->assertSame([], $pushed);
        $voucher->refresh()->update(['status' => 'active']);
        $this->artisan('snet:sync')->assertSuccessful();
        $this->assertSame([$voucher->sync_uuid], $pushed, 'perubahan lokal sesudahnya tetap dikirim');
    }

    public function test_interrupted_push_resumes_without_sending_bulk_rows_again(): void
    {
        $this->insertBulkVouchers(1100, $this->seedServerA()['profile']);
        $this->configureBranch();
        $pushed = [];
        $calls = 0;
        $this->fakeVps($pushed, function () use (&$calls) {
            if (++$calls === 2) {
                throw new ConnectionException('putus');
            }
        });

        rescue(fn () => app(Redundancy::class)->run(), report: false);
        $this->assertCount(500, $pushed);
        $this->assertStringContainsString('tidak bisa dihubungi', app(SnetSettings::class)->get('redundant', 'sync_last_error'));
        $this->assertSame([], app(Redundancy::class)->dutyRouterIds(), 'sebagian terkirim = VPS terhubung, tugas otomatis tidak diambil alih');

        $this->artisan('snet:sync')->assertSuccessful();
        $bulk = array_filter($pushed, fn (string $uuid) => str_starts_with($uuid, '00000000-'));
        $this->assertCount(1100, $bulk);
        $this->assertCount(1100, array_unique($bulk), 'tidak ada yang dikirim dua kali');
        $this->assertSame('', (string) app(SnetSettings::class)->get('redundant', 'sync_last_error'));
    }

    public function test_long_push_stops_after_the_time_limit_and_still_pulls(): void
    {
        $this->insertBulkVouchers(1100, $this->seedServerA()['profile']);
        $this->configureBranch();
        $pushed = [];
        $this->fakeVps($pushed, fn () => $this->travel(9)->minutes());

        $stats = app(Redundancy::class)->run();

        $this->assertTrue($stats['unfinished']);
        $this->assertCount(500, $pushed);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/webhooks/sync/pull'));
    }

    public function test_second_sync_does_nothing_while_another_is_running(): void
    {
        $this->configureBranch();
        $pushed = [];
        $this->fakeVps($pushed);
        $lock = Cache::lock('snet.sync.run', 60);
        $lock->get();

        $this->artisan('snet:sync')->expectsOutput('Sinkron lain masih berjalan.')->assertSuccessful();
        $this->actingAs(User::factory()->admin()->create())->post('/settings/server-redundan/sinkron')->assertSessionHas('status', fn (string $s) => str_contains($s, 'masih berjalan'));
        Http::assertNothingSent();

        $lock->release();
        $this->assertFalse(app(Redundancy::class)->run()['busy']);
        $this->assertFalse(app(Redundancy::class)->run()['busy'], 'kunci dilepas setelah selesai');
    }

    public function test_vps_serves_each_branch_with_its_own_key_and_tracks_it(): void
    {
        $this->seedServerA();
        app(SnetSettings::class)->put('redundant', ['sync_enabled' => '1', 'sync_role' => 'utama']);
        $node = RedundantNode::register('Cabang Pangeo');
        $other = RedundantNode::register('Cabang Lain');

        $body = $this->postAsBranch('pull', ['cursors' => []], $node->secret, $node->node_code)->assertOk()->getContent();
        $reply = Redundancy::open($body, $node->secret);
        $this->assertArrayHasKey('routers', $reply['tables']);
        $this->assertSame(['name' => 'Cabang Pangeo'], $reply['node']);
        $this->assertTrue($node->fresh()->isOnline());
        $this->assertFalse($other->fresh()->isOnline());

        // Data yang diterima dari cabang tercatat di log VPS; kiriman yang tidak mengubah apa pun tidak.
        $session = ['radacct' => [['acctuniqueid' => 'u9', 'acctsessionid' => 's9', 'username' => 'x', 'acctstarttime' => now()->toDateTimeString()]]];
        $this->postAsBranch('push', $session, $node->secret, $node->node_code)->assertOk();
        $this->postAsBranch('push', $session, $node->secret, $node->node_code)->assertOk();
        $this->assertSame(['success', 'Terima dari Cabang Pangeo: diterapkan 1, dihapus 0'], [RedundantLog::sole()->status, RedundantLog::sole()->summary]);

        // Kunci cabang lain, kode tak dikenal, atau cabang nonaktif → ditolak.
        $this->postAsBranch('pull', ['cursors' => []], $other->secret, $node->node_code)->assertForbidden();
        $this->postAsBranch('pull', ['cursors' => []], $node->secret, 'TIDAKADA')->assertForbidden();
        $node->update(['status' => 'inactive']);
        $this->postAsBranch('ping', ['ping' => true], $node->secret, $node->node_code)->assertForbidden();
        app(SnetSettings::class)->put('redundant', ['sync_enabled' => '0']);
        $this->postAsBranch('ping', ['ping' => true], $other->secret, $other->node_code)->assertNotFound();
    }

    public function test_admin_manages_branches_on_vps_and_branch_settings(): void
    {
        $admin = User::factory()->admin()->create();
        app(SnetSettings::class)->put('redundant', ['sync_enabled' => '1', 'sync_role' => 'utama']);

        $this->actingAs($admin)->post('/settings/server-redundan/cabang', ['node_name' => 'Cabang Pangeo'])
            ->assertRedirect()->assertSessionHas('node_key', fn ($k) => $k['code'] === 'CABANGPANGEO' && strlen($k['key']) === 48);
        $node = RedundantNode::sole();
        $this->assertNotSame($node->secret, $node->getRawOriginal('secret'), 'kunci cabang disimpan terenkripsi');
        $this->actingAs($admin)->get('/settings/server-redundan')->assertOk()->assertSee('Daftar cabang')->assertSee('CABANGPANGEO')->assertDontSee('router_ids[]', false);

        $oldKey = $node->secret;
        $this->actingAs($admin)->post("/settings/server-redundan/cabang/{$node->id}/kunci")->assertRedirect();
        $this->assertNotSame($oldKey, $node->fresh()->secret, 'kunci baru, yang lama tidak berlaku');
        $this->actingAs($admin)->put("/settings/server-redundan/cabang/{$node->id}", ['node_name' => 'Pangeo', 'status' => 'inactive'])->assertRedirect();
        $this->assertSame(['Pangeo', 'inactive'], [$node->fresh()->node_name, $node->fresh()->status]);

        // Di server cabang: alamat VPS (domain/IP), kode & kunci cabang.
        $this->actingAs($admin)->put('/settings/server-redundan', ['sync_enabled' => 1, 'sync_role' => 'cadangan', 'sync_peer_url' => 'smanager.shawir.id, 10.66.66.1:8080/', 'sync_node_code' => 'pangeo', 'sync_key' => self::KEY])
            ->assertRedirect()->assertSessionHasNoErrors();
        $s = app(SnetSettings::class);
        $this->assertSame(['https://smanager.shawir.id, http://10.66.66.1:8080', 'PANGEO', self::KEY], [$s->get('redundant', 'sync_peer_url'), $s->get('redundant', 'sync_node_code'), $s->secret('redundant', 'sync_key')]);
        $this->actingAs($admin)->put('/settings/server-redundan', ['sync_role' => 'cadangan', 'sync_peer_url' => 'smanager.shawir.id', 'sync_node_code' => ''])->assertSessionHasErrors('sync_node_code');
        $this->actingAs($admin)->put('/settings/server-redundan', ['sync_role' => 'cadangan', 'sync_peer_url' => 'http://', 'sync_node_code' => 'PANGEO'])->assertSessionHasErrors('sync_peer_url');
        $this->actingAs(User::factory()->teknisi()->create())->get('/settings/server-redundan')->assertForbidden();
    }

    public function test_peer_addresses_accept_domain_or_ip_and_fall_back_to_the_next_one(): void
    {
        $this->assertSame(['https://sync.snetwifi.com', 'http://10.66.66.1', 'https://vps.snetwifi.com:8443', 'http://localhost:8001', 'http://[::1]:8001'],
            Redundancy::parseAddresses('sync.snetwifi.com 10.66.66.1/, https://vps.snetwifi.com:8443; localhost:8001 [::1]:8001'));

        $this->configureBranch('sync.snetwifi.com, 10.66.66.1');
        $empty = ['tables' => [], 'tombstones' => [], 'settings' => [], 'radacct' => [], 'cursors' => [], 'more' => false, 'count' => 0];
        Http::fake([
            'sync.snetwifi.com/*' => fn () => throw new ConnectionException('domain tidak bisa dihubungi'),
            '10.66.66.1/webhooks/sync/pull' => Http::response(Redundancy::seal($empty, self::KEY)),
        ]);

        $this->artisan('snet:sync')->assertSuccessful();

        Http::assertSent(fn (Request $r) => $r->url() === 'http://10.66.66.1/webhooks/sync/pull');
        $this->assertNotNull(app(SnetSettings::class)->get('redundant', 'sync_last_ok_at'), 'domain gagal → IP cadangan dipakai');
    }

    public function test_branch_checks_vps_online_status(): void
    {
        $this->configureBranch('smanager.shawir.id, 10.66.66.1');
        $admin = User::factory()->admin()->create();
        $vps = 'mati';
        Http::fake(['*' => function () use (&$vps) {
            return match ($vps) {
                'mati' => throw new ConnectionException('timeout'),
                'kunci-salah' => Http::response('Forbidden', 403),
                'wib' => Http::response(Redundancy::seal(['role' => 'utama', 'time' => time(), 'clock' => ['now' => now()->subHours(2)->toDateTimeString(), 'tz' => 'Asia/Jakarta'],
                    'tables' => [], 'cursors' => [], 'count' => 0, 'more' => false], self::KEY)),
                default => Http::response(Redundancy::seal(['role' => 'utama', 'time' => time(), 'node' => ['name' => 'Cabang Pangeo']], self::KEY)),
            };
        }]);

        $off = app(Redundancy::class)->ping();
        $this->assertFalse($off['online']);
        $this->assertStringContainsString('https://smanager.shawir.id: tidak bisa dihubungi', $off['message']);
        $this->assertStringContainsString('http://10.66.66.1: tidak bisa dihubungi', $off['message']);

        $vps = 'kunci-salah';
        $this->assertStringContainsString('kode/kunci cabang tidak cocok', app(Redundancy::class)->ping()['message']);

        $vps = 'hidup';
        $this->actingAs($admin)->getJson('/settings/server-redundan/ping')->assertOk()
            ->assertJson(['online' => true, 'url' => 'https://smanager.shawir.id', 'role' => 'utama', 'message' => 'Online.']);
        $this->assertSame('Cabang Pangeo', app(SnetSettings::class)->get('redundant', 'sync_node_name'));

        // VPS masih WIB, cabang WIT → ditolak, bukan diam-diam melewatkan perubahan VPS.
        $vps = 'wib';
        $this->assertStringContainsString('beda 120 menit', app(Redundancy::class)->ping()['message']);
        rescue(fn () => app(Redundancy::class)->run(), report: false);
        $this->assertStringContainsString('Asia/Jakarta', app(SnetSettings::class)->get('redundant', 'sync_last_error'));
    }

    /** Kasus nyata: VPS mati, cabang tidak menerima pembayaran terbaru lalu mengisolir pelanggan yang sudah bayar. */
    public function test_branch_never_isolates_while_the_vps_is_down(): void
    {
        $this->travelTo('2026-12-26 18:00');
        $customer = PppoeCustomer::factory()->create(['due_day' => 1]);
        $this->mock(CustomerService::class, fn ($m) => $m->shouldNotReceive('setStatus'));
        $this->configureBranch();
        $this->assertNull(app(Redundancy::class)->dutyRouterIds(), 'VPS tak terhubung');

        $this->artisan('snet:auto-isolir')->expectsOutputToContain('hanya dijalankan server utama')->assertSuccessful();

        $this->assertSame('active', $customer->fresh()->status);
    }
}
