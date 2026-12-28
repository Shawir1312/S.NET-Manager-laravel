<?php

namespace Tests\Feature;

use App\Http\Controllers\MonitoringController;
use App\Models\HotspotProfile;
use App\Models\Penagihan;
use App\Models\Router;
use App\Models\SalesLog;
use App\Models\User;
use App\Models\Voucher;
use App\Services\Hotspot\ResellerBilling;
use App\Services\Hotspot\VoucherService;
use App\Services\Mikrotik\MikrotikConnector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeMikrotik;
use Tests\TestCase;

class HotspotVoucherTest extends TestCase
{
    use RefreshDatabase;

    private HotspotProfile $profile;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(MikrotikConnector::class, new FakeMikrotik);
        $this->operator = User::factory()->teknisi()->create();
        $this->profile = HotspotProfile::create(['name' => '1JAM', 'validity_value' => 1, 'validity_unit' => 'days', 'duration_value' => 1, 'duration_unit' => 'hours',
            'rate_up' => '2M', 'rate_down' => '5M', 'quota_mb' => 0, 'price' => 3000, 'include_in_sales' => true, 'is_active' => true]);
    }

    public function test_generate_batch_writes_radius_attributes(): void
    {
        $this->actingAs($this->operator)->post('/vouchers', ['profile_id' => $this->profile->id, 'qty' => 5, 'user_mode' => 'vc', 'char_length' => 6, 'char_type' => 'num', 'prefix' => 'SN'])
            ->assertRedirect();

        $this->assertSame(5, Voucher::count());
        $v = Voucher::first();
        $this->assertMatchesRegularExpression('/^SN[2-9]{6}$/', $v->username);
        $this->assertSame($v->username, $v->password);
        $this->assertDatabaseHas('radcheck', ['username' => $v->username, 'attribute' => 'Cleartext-Password', 'value' => $v->password]);
        $this->assertDatabaseHas('radreply', ['username' => $v->username, 'attribute' => 'Session-Timeout', 'value' => '3600']);
        $this->assertDatabaseHas('radreply', ['username' => $v->username, 'attribute' => 'Mikrotik-Rate-Limit', 'value' => '2M/5M']);

        $this->actingAs($this->operator)->get('/vouchers/print?batch_id='.$v->batch_id)->assertOk()->assertSee($v->username);
    }

    public function test_generate_up_to_2000_and_skips_taken_usernames(): void
    {
        $this->actingAs($this->operator)->post('/vouchers', ['profile_id' => $this->profile->id, 'qty' => 2000, 'user_mode' => 'vc', 'char_length' => 6, 'char_type' => 'mix'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2000, Voucher::distinct()->count('username'));
        $this->assertSame(2000, DB::table('radcheck')->where('attribute', 'Cleartext-Password')->count());
        $this->actingAs($this->operator)->post('/vouchers', ['profile_id' => $this->profile->id, 'qty' => 2001, 'user_mode' => 'vc', 'char_length' => 6, 'char_type' => 'mix'])
            ->assertSessionHasErrors('qty');

        // Hanya 8 kemungkinan kode (angka 2–9, 1 karakter); 3 sudah dipakai → sisa 5, tidak ada yang dobel.
        DB::table('radcheck')->insert(['username' => 'X2', 'attribute' => 'Cleartext-Password', 'op' => ':=', 'value' => 'x']);
        Voucher::create(['username' => 'X3', 'password' => 'x', 'profile_id' => $this->profile->id, 'batch_id' => 'lama', 'status' => 'unused']);
        Voucher::create(['username' => 'X4', 'password' => 'x', 'profile_id' => $this->profile->id, 'batch_id' => 'lama', 'status' => 'unused']);
        $r = app(VoucherService::class)->generate($this->profile, 8, 'vc', 1, 'num', 'X', $this->operator);
        $this->assertSame(5, $r['count']);
        $this->assertSame(0, Voucher::where('batch_id', $r['batch_id'])->whereIn('username', ['X2', 'X3', 'X4'])->count());
    }

    public function test_first_login_activates_logs_sale_and_expiry_removes_radius(): void
    {
        $this->actingAs($this->operator)->post('/vouchers', ['profile_id' => $this->profile->id, 'qty' => 1, 'user_mode' => 'vc', 'char_length' => 6, 'char_type' => 'mix']);
        $v = Voucher::first();
        DB::table('radacct')->insert(['acctsessionid' => 's1', 'acctuniqueid' => 'u1', 'username' => $v->username, 'nasipaddress' => '10.0.0.1',
            'acctstarttime' => now()->subMinutes(30), 'acctsessiontime' => 1800]);

        $this->artisan('snet:vouchers-expire')->assertSuccessful();
        $v->refresh();
        $this->assertSame('active', $v->status);
        $this->assertDatabaseHas('sales_log', ['voucher_id' => $v->id, 'price' => 3000]);
        $this->assertDatabaseHas('radreply', ['username' => $v->username, 'attribute' => 'Session-Timeout', 'value' => '1800']);

        // Waktu pakai habis -> kedaluwarsa & dicabut dari RADIUS.
        DB::table('radacct')->where('username', $v->username)->update(['acctsessiontime' => 3600]);
        $this->artisan('snet:vouchers-expire')->assertSuccessful();
        $this->assertSame('expired', $v->fresh()->status);
        $this->assertDatabaseMissing('radcheck', ['username' => $v->username]);
        $this->assertSame(1, DB::table('sales_log')->count(), 'penjualan tidak tercatat dua kali');
    }

    public function test_profile_change_updates_unused_vouchers(): void
    {
        $this->actingAs($this->operator)->post('/vouchers', ['profile_id' => $this->profile->id, 'qty' => 2, 'user_mode' => 'up', 'char_length' => 6, 'char_type' => 'mix']);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->put("/hotspot-profiles/{$this->profile->id}", $this->profile->only(['name', 'validity_value', 'validity_unit', 'duration_value', 'duration_unit', 'price']) + ['rate_up' => '1M', 'rate_down' => '3M', 'is_active' => 1, 'sync_existing_vouchers' => 1])
            ->assertRedirect();
        $this->assertSame(2, DB::table('radreply')->where('attribute', 'Mikrotik-Rate-Limit')->where('value', '1M/3M')->count());
        $this->actingAs($admin)->get('/hotspot-profiles')->assertOk()->assertSee('1JAM');
        $this->actingAs($admin)->get('/hotspot-profiles/create')->assertOk()->assertSee('Isi Otomatis dari Template');
        $this->actingAs($admin)->get("/hotspot-profiles/{$this->profile->id}/edit")->assertOk();
        $this->actingAs($this->operator)->get('/hotspot-profiles')->assertForbidden();
    }

    public function test_list_reactivate_and_bulk_delete(): void
    {
        $this->actingAs($this->operator)->post('/vouchers', ['profile_id' => $this->profile->id, 'qty' => 3, 'user_mode' => 'vc', 'char_length' => 6, 'char_type' => 'num']);
        [$a, $b] = Voucher::orderBy('id')->take(2)->get()->all();
        app(VoucherService::class)->retire($a, 'expired');

        $this->actingAs($this->operator)->get('/vouchers?status=expired')->assertOk()->assertSee($a->username)->assertDontSee($b->username);
        $this->actingAs($this->operator)->get('/vouchers/print?voucher_id='.$b->id)->assertOk()->assertSee($b->username);

        $this->actingAs($this->operator)->post('/vouchers/reactivate', ['voucher_ids' => (string) $a->id])->assertRedirect();
        $this->assertSame('unused', $a->fresh()->status);
        $this->assertDatabaseHas('radcheck', ['username' => $a->username]);

        $this->actingAs($this->operator)->post('/vouchers/bulk-delete', ['confirm_all' => 1])->assertSessionHasErrors('bulk');
        $this->actingAs($this->operator)->post('/vouchers/bulk-delete', ['batch_id' => $a->batch_id, 'confirm_all' => 1])->assertRedirect();
        $this->assertSame(0, Voucher::where('status', '!=', 'deleted')->count());
        $this->assertSame(0, DB::table('radcheck')->count());
    }

    public function test_restored_voucher_starts_fresh_despite_old_sessions(): void
    {
        $this->actingAs($this->operator)->post('/vouchers', ['profile_id' => $this->profile->id, 'qty' => 1, 'user_mode' => 'vc', 'char_length' => 6, 'char_type' => 'num']);
        $v = Voucher::first();
        $session = fn (string $id, $start) => DB::table('radacct')->insert(['acctsessionid' => $id, 'acctuniqueid' => $id, 'username' => $v->username, 'nasipaddress' => '10.0.0.1',
            'acctstarttime' => $start, 'acctsessiontime' => 3600]);
        $this->travel(1)->hours();
        $session('lama', now()->subMinutes(30));
        $this->artisan('snet:vouchers-expire');
        $this->assertSame('expired', $v->fresh()->status);

        $this->travel(40)->days();
        $this->post('/vouchers/reactivate', ['voucher_ids' => (string) $v->id])->assertRedirect();
        $this->artisan('snet:vouchers-expire');
        $this->assertSame('unused', $v->fresh()->status, 'sesi lama tidak dihitung');

        $this->travel(1)->hours();
        $session('baru', now());
        DB::table('radacct')->where('acctuniqueid', 'baru')->update(['acctsessiontime' => 600]);
        $this->artisan('snet:vouchers-expire');
        $this->assertSame('active', $v->fresh()->status);
        $this->assertSame('3000', DB::table('radreply')->where('username', $v->username)->where('attribute', 'Session-Timeout')->value('value'));
    }

    public function test_bulk_delete_covers_more_than_one_chunk_with_one_router_connection(): void
    {
        $router = Router::factory()->create(['status' => 'active']);
        $row = ['password' => 'x', 'profile_id' => $this->profile->id, 'router_id' => $router->id, 'batch_id' => 'BANYAK', 'status' => 'unused', 'generated_by' => $this->operator->id, 'created_at' => now(), 'updated_at' => now()];
        foreach (array_chunk(range(1, 1500), 100) as $chunk) {
            DB::table('vouchers')->insert(array_map(fn ($i) => $row + ['username' => "bulk{$i}"], $chunk));
        }
        $this->mock(MikrotikConnector::class, fn ($m) => $m->shouldReceive('with')->once());

        $this->actingAs($this->operator)->post('/vouchers/bulk-delete', ['batch_id' => 'BANYAK', 'confirm_all' => 1])->assertSessionHas('status', '1500 voucher dihapus secara massal.');
        $this->assertSame(0, Voucher::where('status', '!=', 'deleted')->count());
    }

    public function test_active_users_json_feed_and_disconnect(): void
    {
        $this->actingAs($this->operator)->post('/vouchers', ['profile_id' => $this->profile->id, 'qty' => 1, 'user_mode' => 'vc', 'char_length' => 6, 'char_type' => 'num']);
        $v = Voucher::first();
        DB::table('radacct')->insert(['acctsessionid' => 's1', 'acctuniqueid' => 'u1', 'username' => $v->username, 'nasipaddress' => '10.0.0.1',
            'acctstarttime' => now()->subMinutes(30), 'acctsessiontime' => 1800, 'acctoutputoctets' => 1048576]);

        $res = $this->actingAs($this->operator)->getJson('/monitoring/active?format=json')->assertOk()
            ->assertJsonPath('count', 1)->assertJsonPath('users.0.username', $v->username)->assertJsonPath('users.0.profile', '1JAM');
        $this->assertStringContainsString('30m', $res->json('users.0.sisa_waktu'));

        $this->actingAs($this->operator)->postJson('/monitoring/disconnect', ['radacctid' => $res->json('users.0.radacctid')])->assertJsonPath('success', true);
        $this->actingAs($this->operator)->getJson('/monitoring/active?format=json')->assertJsonPath('count', 0);
    }

    public function test_active_users_include_sessions_only_known_to_mikrotik(): void
    {
        $fake = app(MikrotikConnector::class);
        $router = Router::factory()->create(['name' => 'MT-PUSAT', 'status' => 'active']);
        $fake->active = ['budi@snet']; // PPP secret lokal, tidak ada di radacct
        $fake->responses['/ip/hotspot/active/print'] = [['.id' => '*1', 'user' => 'VC1234', 'address' => '10.5.0.9', 'mac-address' => 'AA:BB:CC:DD:EE:FF', 'uptime' => '1h2m', 'bytes-out' => '2097152', 'bytes-in' => '1024']];
        DB::table('radacct')->insert(['acctsessionid' => 's1', 'acctuniqueid' => 'u1', 'username' => 'radius-user', 'nasipaddress' => $router->ip_address, 'acctstarttime' => now()]);

        DB::table('radacct')->insert(['acctsessionid' => 's2', 'acctuniqueid' => 'u2', 'username' => 'andi@snet', 'nasipaddress' => $router->ip_address, 'acctstarttime' => now(), 'framedprotocol' => 'PPP']);

        // Halaman User Aktif = hotspot saja; PPPoE dipisah ke ?type=pppoe.
        $res = $this->actingAs($this->operator)->getJson('/monitoring/active?format=json')->assertOk()->assertJsonPath('count', 2);
        $users = collect($res->json('users'))->keyBy('username');
        $this->assertEqualsCanonicalizing(['VC1234', 'radius-user'], $users->keys()->all());
        $ppp = collect($this->actingAs($this->operator)->getJson('/monitoring/active?format=json&type=pppoe')->assertJsonPath('count', 2)->json('users'))->keyBy('username');
        $this->assertEqualsCanonicalizing(['budi@snet', 'andi@snet'], $ppp->keys()->all());
        $this->assertSame(['pppoe', 'MT-PUSAT', '10.10.0.2'], [$ppp['budi@snet']['type'], $ppp['budi@snet']['router_name'], $ppp['budi@snet']['framedipaddress']]);
        $this->actingAs($this->operator)->get('/monitoring/active?type=pppoe')->assertOk()->assertSee('User Aktif PPPoE');
        $this->actingAs($this->operator)->get('/monitoring/active')->assertOk()->assertSee('User Aktif Hotspot');
        $this->assertSame(['10.5.0.9', 'AA:BB:CC:DD:EE:FF', '2 MB'], [$users['VC1234']['framedipaddress'], $users['VC1234']['callingstationid'], $users['VC1234']['dl']]);
        $this->assertNotSame('-', $users['VC1234']['duration'], 'lama online dihitung dari uptime MikroTik');
        $this->assertSame(3720, MonitoringController::uptimeSeconds('1h2m'));
        $this->assertSame('', $ppp['budi@snet']['radacctid']);
        $this->assertArrayNotHasKey('source', $users['radius-user'], 'sesi RADIUS tetap dari radacct (tidak dobel)');

        // Disconnect sesi yang hanya ada di MikroTik: lewat username + router.
        $this->actingAs($this->operator)->postJson('/monitoring/disconnect', ['username' => 'budi@snet', 'router_id' => $router->id])->assertJsonPath('success', true);
        $this->assertSame([], $fake->active);
        $this->actingAs($this->operator)->getJson('/monitoring/active?format=json&type=pppoe')->assertJsonPath('count', 1);
    }

    public function test_sales_report_can_start_from_zero_without_deleting_anything(): void
    {
        $router = $this->resellerOnAllBranches();
        $this->actingAs($this->operator)->post('/vouchers', ['profile_id' => $this->profile->id, 'router_id' => $router->id, 'qty' => 1, 'user_mode' => 'vc', 'char_length' => 6, 'char_type' => 'num']);
        $v = Voucher::first();
        DB::table('radacct')->insert(['acctsessionid' => 's1', 'acctuniqueid' => 'u1', 'username' => $v->username, 'nasipaddress' => '10.0.0.1', 'acctstarttime' => now(), 'acctsessiontime' => 60]);
        $this->artisan('snet:vouchers-expire')->assertSuccessful();

        $this->actingAs($this->operator)->get('/reports/sales')->assertOk()->assertSee($v->username)->assertSee('1JAM');
        $other = Router::factory()->create(['name' => 'Cabang Lain']);
        SalesLog::create(['voucher_username' => 'LAMA', 'router_id' => $router->id, 'profile_name' => '1JAM', 'price' => 7000, 'sold_at' => now()->subDays(40)]);
        SalesLog::create(['voucher_username' => 'LAIN', 'router_id' => $other->id, 'profile_name' => '1JAM', 'price' => 5000, 'sold_at' => now()]);
        SalesLog::create(['voucher_username' => 'TANPA CABANG', 'profile_name' => '1JAM', 'price' => 1000, 'sold_at' => now()]);

        $admin = User::factory()->admin()->create();
        $zero = ['router_id' => $router->id, 'mulai' => now()->toDateString()];
        $this->actingAs($this->operator)->post('/reports/sales/mulai-nol', $zero)->assertForbidden();
        $this->actingAs($admin)->post('/reports/sales/mulai-nol', ['mulai' => now()->addDay()->toDateString()])->assertSessionHasErrors(['mulai', 'router_id']);
        $this->actingAs($admin)->post('/reports/sales/mulai-nol', $zero)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame([4, 1], [SalesLog::count(), Voucher::count()], 'penjualan dan voucher tidak dihapus');
        $sold = fn (string $query = '') => (float) $this->actingAs($admin)->get("/reports/sales{$query}")->assertOk()->viewData('summary')['revenue'];
        $this->assertSame([6000.0, 0.0, 5000.0], [$sold(), $sold("?router_id={$router->id}"), $sold("?router_id={$other->id}")], 'hanya cabang yang dipilih kembali 0');
        $this->actingAs($admin)->get('/dashboard')->assertViewHas('monthSales', fn ($x) => (float) $x->gross === 6000.0);
        $this->assertSame(7000.0, $sold('?from='.now()->subDays(60)->toDateString().'&to='.now()->subDays(30)->toDateString()), 'periode lama tetap bisa dilihat');
    }

    public function test_usage_report_clamps_duration_and_deletes_user_sessions(): void
    {
        DB::table('radacct')->insert([
            ['acctsessionid' => 'a', 'acctuniqueid' => 'a', 'username' => 'budi', 'nasipaddress' => '10.0.0.1', 'acctstarttime' => now()->startOfMonth()->addHour(),
                'acctstoptime' => now()->startOfMonth()->addHours(3), 'acctsessiontime' => 7200, 'acctoutputoctets' => 2 * 1073741824, 'acctinputoctets' => 1048576],
            ['acctsessionid' => 'b', 'acctuniqueid' => 'b', 'username' => 'ani', 'nasipaddress' => '10.0.0.1', 'acctstarttime' => now()->startOfMonth()->addHour(),
                'acctstoptime' => now()->startOfMonth()->addHours(2), 'acctsessiontime' => 3600, 'acctoutputoctets' => 1048576, 'acctinputoctets' => 0],
        ]);
        $this->actingAs($this->operator)->get('/reports/usage')->assertOk()->assertSee('budi')->assertSee('3 Jam')->assertSee('2 GB');
        $this->actingAs($this->operator)->get('/reports/usage/export')->assertOk();

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->delete('/reports/usage', ['username' => 'budi', 'nasipaddress' => '10.0.0.1'])->assertRedirect();
        $this->assertSame(['ani'], DB::table('radacct')->pluck('username')->all());
    }

    public function test_penagihan_page_records_and_deletes(): void
    {
        $router = Router::create(['name' => 'Cabang A', 'ip_address' => '10.0.0.1', 'api_user' => 'a', 'api_password' => 'b', 'api_port' => 8728, 'radius_secret' => 's', 'status' => 'active']);
        $this->profile->update(['reseller_percent' => 20, 'router_id' => $router->id]);
        $this->actingAs($this->operator)->post('/vouchers', ['profile_id' => $this->profile->id, 'qty' => 2, 'user_mode' => 'vc', 'char_length' => 6, 'char_type' => 'num']);
        $this->sell(Voucher::all());

        $this->actingAs($this->operator)->get('/reports/penagihan')->assertOk()->assertSee('Belum pernah ditagih')->assertViewHas('bills', fn ($b) => $b->sole()['target'] === 4800.0);
        $bill = ['router_id' => $router->id, 'profile_id' => $this->profile->id, 'tampil_target' => 4800, 'tampil_voucher' => 2];
        $this->actingAs(User::factory()->teknisi()->create())->post('/reports/penagihan', $bill + ['uang_diterima' => 2400])->assertRedirect()->assertSessionHasNoErrors();
        // Klik dua kali / sudah ditagih orang lain: ditolak, bukan dicatat sebagai kelebihan.
        $this->actingAs($this->operator)->post('/reports/penagihan', $bill + ['uang_diterima' => 2400])->assertSessionHasErrors('uang_diterima');
        $p = Penagihan::firstOrFail();
        $this->assertSame('tekor', $p->status_kecocokan);
        $this->actingAs($this->operator)->get('/reports/penagihan')->assertOk()->assertSee('Kurang Rp 2.400')->assertSee('Cabang A');
        $this->actingAs($this->operator)->get('/reports/penagihan/export')->assertOk();

        $this->actingAs(User::factory()->teknisi()->create())->delete("/reports/penagihan/{$p->id}")->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->delete("/reports/penagihan/{$p->id}")->assertRedirect();
        $s = app(ResellerBilling::class)->summary($router, $this->profile);
        $this->assertSame([4800.0, 0.0], [$s['target'], $s['tekor']], 'penagihan salah input dihapus: tagihan kembali seperti semula');
    }

    /** Pembeli login pertama kali (RADIUS) → voucher aktif & tercatat di penjualan, seperti di lapangan. */
    private function sell($vouchers): void
    {
        foreach ($vouchers as $i => $v) {
            DB::table('radacct')->insert(['acctsessionid' => "s{$v->id}", 'acctuniqueid' => "u{$v->id}", 'username' => $v->username, 'nasipaddress' => '10.0.0.1', 'acctstarttime' => now()->subMinutes(5), 'acctsessiontime' => 60]);
        }
        $this->artisan('snet:vouchers-expire')->assertSuccessful();
    }

    private function resellerOnAllBranches(): Router
    {
        $this->profile->update(['reseller_percent' => 20, 'router_id' => null]);

        return Router::create(['name' => 'Cabang B', 'ip_address' => '10.0.0.2', 'api_user' => 'a', 'api_password' => 'b', 'api_port' => 8728, 'radius_secret' => 's', 'status' => 'active']);
    }

    public function test_sales_are_recorded_under_the_voucher_maker_and_penagihan_matches_sales_report(): void
    {
        $router = $this->resellerOnAllBranches();
        $this->actingAs($this->operator)->post('/vouchers', ['profile_id' => $this->profile->id, 'router_id' => $router->id, 'qty' => 3, 'user_mode' => 'vc', 'char_length' => 6, 'char_type' => 'num']);
        $this->assertSame([$router->id], Voucher::distinct()->pluck('router_id')->all(), 'cabang yang dipilih ikut disimpan');
        $this->sell(Voucher::limit(2)->get());

        $this->assertSame([$this->operator->id], DB::table('sales_log')->distinct()->pluck('sold_by')->all(), 'penjualan tercatat atas nama pembuat voucher');
        $summary = app(ResellerBilling::class)->summary($router, $this->profile);
        $this->assertSame([2, 6000.0, 4800.0, 1], [$summary['vouchers'], $summary['gross'], $summary['target'], $summary['stock']]);

        // Penjualan yang dihapus admin dari laporan juga hilang dari target penagihan (satu sumber data).
        DB::table('sales_log')->limit(1)->delete();
        $this->assertSame(1, app(ResellerBilling::class)->summary($router, $this->profile)['vouchers']);
    }

    public function test_operator_must_report_previous_voucher_money_before_generating_more(): void
    {
        $router = $this->resellerOnAllBranches();
        $gen = fn (User $u, array $extra = []) => $this->actingAs($u)->post('/vouchers', ['profile_id' => $this->profile->id, 'router_id' => $router->id, 'qty' => 2, 'user_mode' => 'vc', 'char_length' => 6, 'char_type' => 'num'] + $extra);
        $gen($this->operator)->assertRedirect();
        $this->sell(Voucher::all());

        $this->actingAs($this->operator)->getJson("/vouchers/billing-summary?profile_id={$this->profile->id}&router_id={$router->id}")
            ->assertOk()->assertJson(['is_reseller' => true, 'required' => true, 'vouchers' => 2, 'gross' => 6000, 'target' => 4800, 'stock' => 0]);

        $gen($this->operator)->assertSessionHasErrors('uang_diterima');
        $this->assertSame(2, Voucher::count(), 'voucher baru tidak dibuat sebelum uang dilaporkan');

        $gen($this->operator, ['uang_diterima' => 2400, 'tampil_target' => 4800, 'tampil_voucher' => 2, 'catatan_tagih' => 'warung bu ani'])->assertRedirect()->assertSessionHas('status', fn ($m) => str_contains($m, 'tekor'));
        $this->assertSame(4, Voucher::count());
        $this->assertDatabaseHas('penagihan', ['router_id' => $router->id, 'profile_id' => $this->profile->id, 'total_pendapatan' => 3000, 'pendapatan_bersih' => 2400, 'status_kecocokan' => 'tekor', 'catatan' => 'warung bu ani', 'ditagih_oleh' => $this->operator->id]);

        // Kekurangan jadi tekor terpisah: tagihan kembali 0 dan tidak menghalangi generate berikutnya.
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->getJson("/vouchers/billing-summary?profile_id={$this->profile->id}&router_id={$router->id}")->assertJson(['required' => false, 'tekor' => 2400, 'target' => 0, 'stock' => 2]);
        $gen($admin)->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_broken_voucher_claims_need_evidence_and_approved_ones_leave_the_bill(): void
    {
        $router = $this->resellerOnAllBranches();
        $this->actingAs($this->operator)->post('/vouchers', ['profile_id' => $this->profile->id, 'router_id' => $router->id, 'qty' => 4, 'user_mode' => 'vc', 'char_length' => 6, 'char_type' => 'num']);
        [$used, $broken, $alsoUsed, $unsold] = Voucher::orderBy('id')->get()->all();
        $this->sell([$used, $broken, $alsoUsed]);
        // Pemakaian nyata vs hampir nol (login beberapa detik tanpa data).
        DB::table('radacct')->where('username', $used->username)->update(['acctsessiontime' => 7200, 'acctoutputoctets' => 900 * 1048576, 'callingstationid' => 'A4:5E:60:00:00:01']);
        DB::table('radacct')->where('username', $alsoUsed->username)->update(['acctsessiontime' => 3600, 'acctoutputoctets' => 300 * 1048576]);
        DB::table('radacct')->where('username', $broken->username)->update(['acctsessiontime' => 8, 'acctoutputoctets' => 2048]);

        $check = $this->actingAs($this->operator)->getJson("/vouchers/claim-check?profile_id={$this->profile->id}&router_id={$router->id}&codes={$used->username},{$broken->username} {$unsold->username} TIDAKADA")->assertOk()->json();
        $this->assertSame(['terbukti_dipakai', 'kemungkinan_rusak'], [$check[0]['bukti']['kesimpulan'], $check[1]['bukti']['kesimpulan']]);
        $this->assertSame(['A4:5E:60:00:00:01'], $check[0]['bukti']['perangkat']);
        $this->assertStringContainsString('Belum pernah dipakai', $check[2]['error']);
        $this->assertStringContainsString('tidak ditemukan', $check[3]['error']);

        // 3 laku, 1 rusak disetujui, 1 klaim ditolak → target 2 voucher (bersih Rp 4.800) → bayar 4.800 = sesuai.
        $this->actingAs($this->operator)->post('/reports/penagihan', ['router_id' => $router->id, 'profile_id' => $this->profile->id, 'uang_diterima' => 4800, 'tampil_target' => 7200, 'tampil_voucher' => 3,
            'rusak_setuju' => [$broken->username], 'rusak_tolak' => [$used->username]])->assertRedirect()->assertSessionHasNoErrors();
        $p = Penagihan::latest('id')->first();
        $this->assertSame(['sesuai', 2, 1], [$p->status_kecocokan, $p->voucher_aktual, $p->voucher_rusak]);
        $this->assertSame('rusak', $broken->fresh()->status);
        $this->assertDatabaseMissing('radcheck', ['username' => $broken->username]);
        $this->assertDatabaseMissing('sales_log', ['voucher_id' => $broken->id]);
        $this->assertSame(2, DB::table('sales_log')->count(), 'laporan penjualan ikut berkurang: tetap sama dengan penagihan');
        $this->assertDatabaseHas('voucher_claims', ['voucher_username' => $used->username, 'status' => 'ditolak', 'penagihan_id' => $p->id]);
        $this->assertDatabaseHas('voucher_claims', ['voucher_username' => $broken->username, 'status' => 'disetujui', 'claimed_by' => $this->operator->id]);

        // Voucher yang sama tidak bisa diklaim dua kali.
        $again = $this->actingAs($this->operator)->getJson("/vouchers/claim-check?profile_id={$this->profile->id}&router_id={$router->id}&codes={$broken->username}")->json();
        $this->assertNotNull($again[0]['error']);
    }

    public function test_admin_can_close_the_book_for_one_reseller_only(): void
    {
        $router = $this->resellerOnAllBranches();
        $other = HotspotProfile::create(['name' => 'LAIN', 'validity_value' => 1, 'validity_unit' => 'days', 'duration_value' => 1, 'duration_unit' => 'hours', 'price' => 3000, 'include_in_sales' => true, 'is_active' => true, 'reseller_percent' => 10]);
        foreach ([$this->profile, $other] as $profile) {
            $this->actingAs($this->operator)->post('/vouchers', ['profile_id' => $profile->id, 'router_id' => $router->id, 'qty' => 2, 'user_mode' => 'vc', 'char_length' => 6, 'char_type' => 'num']);
        }
        $this->sell(Voucher::all());
        $billing = app(ResellerBilling::class);
        $billing->record($router, $this->profile, 0, $this->operator); // lupa ditagih → tekor

        $this->actingAs($this->operator)->post('/reports/penagihan/tutup-buku', ['router_id' => $router->id, 'profile_id' => $this->profile->id, 'alasan' => 'sudah lunas dicek owner'])->assertForbidden();
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->post('/reports/penagihan/tutup-buku', ['router_id' => $router->id, 'profile_id' => $this->profile->id, 'alasan' => 'sudah lunas dicek owner'])->assertRedirect()->assertSessionHasNoErrors();

        $s = $billing->summary($router, $this->profile);
        $this->assertSame([0.0, 0.0], [$s['target'], $s['tekor']], 'tagihan & tekor reseller ini mulai dari 0');
        $this->assertSame(5400.0, $billing->summary($router, $other)['target'], 'reseller lain tidak ikut di-nol-kan');
        $this->assertDatabaseHas('penagihan', ['profile_id' => $this->profile->id, 'catatan' => 'TUTUP BUKU: sudah lunas dicek owner']);
        $this->assertSame(2, Penagihan::count(), 'penagihan lama tetap tersimpan (tidak dihapus)');
    }

    public function test_weekly_billing_returns_to_zero_and_keeps_debt_apart_while_monthly_income_stays(): void
    {
        $this->travelTo('2027-01-04 10:00:00');
        $router = $this->resellerOnAllBranches();
        $billing = app(ResellerBilling::class);
        $sales = fn (int $n, string $at) => collect(range(1, $n))->each(fn ($i) => SalesLog::create(['voucher_username' => "{$at}-{$i}", 'profile_id' => $this->profile->id,
            'profile_name' => '1JAM', 'router_id' => $router->id, 'price' => 3000, 'sold_at' => $at]));
        $state = fn () => array_values(collect($billing->summary($router, $this->profile))->only(['vouchers', 'target', 'tekor'])->all());

        $sales(100, '2027-01-03 08:00:00');
        $this->assertSame([100, 240000.0, 0.0], $state());
        $billing->record($router, $this->profile, 192000, $this->operator);
        $this->assertSame([0, 0.0, 48000.0], $state());

        // Laku sebelum jam penagihan tetapi baru tersinkron dari server lain setelahnya: tetap tertagih.
        $sales(1, '2027-01-04 09:59:00');
        $this->travelTo('2027-01-11 10:00:00');
        $sales(49, '2027-01-08 08:00:00');
        $this->assertSame([50, 120000.0, 48000.0], $state());

        // Hanya mencicil tekor: tagihan berjalan tidak berubah. Tidak bisa melebihi tekor.
        $bill = ['router_id' => $router->id, 'profile_id' => $this->profile->id, 'tampil_target' => 120000, 'tampil_voucher' => 50];
        $this->actingAs($this->operator)->post('/reports/penagihan', $bill + ['bayar_tekor' => 8000])->assertSessionHasNoErrors();
        $this->assertSame([50, 120000.0, 40000.0], $state());
        $this->actingAs($this->operator)->post('/reports/penagihan', $bill + ['bayar_tekor' => 50000])->assertSessionHasErrors('bayar_tekor');

        // Voucher yang laku setelah halaman dibuka masuk tagihan berikutnya, bukan jadi tekor.
        $sales(1, '2027-01-11 09:59:30');
        $this->actingAs($this->operator)->post('/reports/penagihan', $bill + ['uang_diterima' => 130000, 'bayar_tekor' => 30000])->assertSessionHasNoErrors();
        $this->assertSame([1, 2400.0, 0.0], $state(), 'kelebihan 10.000 melunasi sisa tekor');

        // Mengubah persen reseller tidak mengubah pendapatan yang sudah lewat; penagihan tidak mengurangi pendapatan sebulan.
        $this->profile->update(['reseller_percent' => 50]);
        $this->actingAs($this->operator)->get('/reports/sales')->assertViewHas('summary', fn ($x) => [(int) $x['cnt'], (float) $x['revenue'], (float) $x['net']] === [151, 453000.0, 362400.0]);
        $this->actingAs($this->operator)->get('/dashboard')->assertViewHas('monthSales', fn ($x) => (float) $x->net === 362400.0);

        // Mulai dari 0: tagihan dan tekor nol, riwayat tetap ada.
        $billing->record($router, $this->profile, 0, $this->operator);
        $this->travel(1)->minutes();
        $this->actingAs(User::factory()->admin()->create())->post('/reports/sales/mulai-nol', ['router_id' => $router->id, 'mulai' => '2027-01-11'])->assertSessionHasNoErrors();
        $this->assertSame([0, 0.0, 0.0], $state());
        $this->assertSame([151, 4], [SalesLog::count(), Penagihan::count()]);
        $this->actingAs($this->operator)->get('/reports/penagihan')->assertViewHas('total_transaksi', 0)->assertViewHas('total_uang', 0)
            ->assertViewHas('bills', fn ($b) => $b->sum('target') + $b->sum('tekor') === 0.0);
        $this->actingAs($this->operator)->get('/reports/penagihan?start_date=2027-01-01&end_date=2027-01-10')->assertViewHas('total_transaksi', 1);
    }

    public function test_old_unpaid_vouchers_become_debt_in_rupiah_when_upgrading(): void
    {
        $router = $this->resellerOnAllBranches();
        $migration = require database_path('migrations/2026_12_28_120000_add_net_billing_columns.php');
        $migration->down();
        DB::table('sales_log')->insert(['voucher_username' => 'LAMA', 'profile_id' => $this->profile->id, 'price' => 3000, 'sold_at' => now()->subDay()]);
        DB::table('penagihan')->insert(['router_id' => $router->id, 'profile_id' => $this->profile->id, 'total_pendapatan' => 3000, 'estimasi_voucher' => 1, 'voucher_aktual' => 3,
            'status_kecocokan' => 'tekor', 'ditagih_oleh' => $this->operator->id, 'tanggal' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        $migration->up();

        $s = app(ResellerBilling::class)->summary($router, $this->profile);
        $this->assertSame([0.0, 4800.0], [$s['target'], $s['tekor']]);
        $this->assertSame(20.0, (float) SalesLog::sole()->reseller_percent);
    }

    public function test_vouchers_made_before_starting_from_zero_are_not_counted(): void
    {
        $this->travelTo('2027-01-05 08:00:00');
        $router = $this->resellerOnAllBranches();
        $make = fn (int $qty) => $this->actingAs($this->operator)->post('/vouchers', ['profile_id' => $this->profile->id, 'router_id' => $router->id, 'qty' => $qty,
            'user_mode' => 'vc', 'char_length' => 6, 'char_type' => 'num'])->assertSessionHasNoErrors();
        $make(3);
        $old = Voucher::all();
        $this->travelTo('2027-01-05 10:00:00');
        app(ResellerBilling::class)->startFromZero($router, now()->toImmutable());
        $this->travelTo('2027-01-06 10:00:00');
        $make(2);
        $new = Voucher::whereNotIn('id', $old->pluck('id'))->get();

        // Voucher lama laku setelah di-0-kan: tidak masuk pendapatan & tagihan, tetapi tetap tercatat.
        $this->sell([$old[0], $old[1], $new[0]]);
        $s = app(ResellerBilling::class)->summary($router, $this->profile);
        $this->assertSame([1, 2400.0, 1, 2, 1], [$s['vouchers'], $s['target'], $s['stock'], $s['old_sold'], $s['old_stock']]);
        $this->assertSame(3, SalesLog::count());
        $this->assertSame('active', $old[0]->fresh()->status, 'pembeli voucher lama tetap bisa memakainya');
        $this->actingAs($this->operator)->get('/dashboard')->assertViewHas('monthSales', fn ($x) => (float) $x->net === 2400.0);
        $this->actingAs($this->operator)->get('/reports/penagihan')->assertOk()->assertSee('Voucher lama (tidak dihitung): 2 laku');
        $this->assertStringContainsString('Voucher lama', app(ResellerBilling::class)->checkClaims($router, $this->profile, [$old[0]->username])[0]['error']);

        // Voucher yang dihapus dari daftar tidak mengubah hitungan.
        DB::table('vouchers')->whereIn('id', $old->pluck('id'))->delete();
        $this->assertSame(1, app(ResellerBilling::class)->summary($router, $this->profile)['vouchers']);
    }
}
