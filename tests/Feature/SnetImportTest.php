<?php

namespace Tests\Feature;

use App\Models\GenieAcsSetting;
use App\Models\HotspotProfile;
use App\Models\PppoeCustomer;
use App\Models\Router;
use App\Models\SalesLog;
use App\Models\User;
use App\Models\Voucher;
use App\Services\Settings\SnetSettings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SnetImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.legacy' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $s = Schema::connection('legacy');
        $s->create('admins', function (Blueprint $t) {
            $t->id();
            $t->string('username');
            $t->string('password');
            $t->string('full_name')->nullable();
            $t->string('role');
            $t->text('router_access')->nullable();
            $t->boolean('is_active');
            $t->timestamp('created_at')->nullable();
        });
        $s->create('genie_config', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('url');
            $t->string('username');
            $t->string('password');
            $t->boolean('is_active');
        });
        $s->create('routers', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('ip_address');
            $t->string('api_user');
            $t->string('api_password');
            $t->integer('api_port');
            $t->string('radius_secret');
            $t->string('status');
            $t->integer('genie_server_id')->nullable();
            $t->integer('default_vlan');
            $t->timestamp('created_at')->nullable();
        });
        $s->create('pppoe_customers', function (Blueprint $t) {
            $t->id();
            $t->integer('router_id');
            $t->string('pppoe_username');
            $t->string('portal_username');
            $t->string('portal_password');
            $t->string('portal_password_plain');
            $t->string('full_name');
            $t->string('phone');
            $t->string('profile');
            $t->integer('monthly_price');
            $t->integer('due_day');
            $t->string('status');
            $t->string('ont_sn');
            $t->string('ont_wifi_pass');
            $t->integer('created_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        $s->create('pppoe_settings', function (Blueprint $t) {
            $t->id();
            $t->string('setting_key');
            $t->text('setting_value');
        });
        $s->create('radcheck', function (Blueprint $t) {
            $t->id();
            $t->string('username');
            $t->string('attribute');
            $t->string('op');
            $t->string('value');
        });

        $s->create('penagihan', fn (Blueprint $t) => $t->id());
        $s->create('wg_settings', fn (Blueprint $t) => $t->string('key'));

        $db = DB::connection('legacy');
        $db->table('admins')->insert([
            ['id' => 7, 'username' => 'bos', 'password' => password_hash('lamaBos1', PASSWORD_DEFAULT), 'full_name' => 'Pak Bos', 'role' => 'superadmin', 'router_access' => null, 'is_active' => 1, 'created_at' => now()],
            ['id' => 8, 'username' => 'kasir', 'password' => password_hash('kasir123', PASSWORD_DEFAULT), 'full_name' => 'Kasir', 'role' => 'operator', 'router_access' => '[1]', 'is_active' => 1, 'created_at' => now()],
        ]);
        $db->table('genie_config')->insert(['id' => 3, 'name' => 'ACS', 'url' => 'http://acs.lama:7557/', 'username' => 'nbi', 'password' => 'nbipass', 'is_active' => 1]);
        $db->table('routers')->insert(['id' => 5, 'name' => 'MT-Pusat', 'ip_address' => '10.0.0.1', 'api_user' => 'admin', 'api_password' => 'apipass', 'api_port' => 8728, 'radius_secret' => 'rad', 'status' => 'active', 'genie_server_id' => 3, 'default_vlan' => 100, 'created_at' => now()]);
        $db->table('pppoe_customers')->insert([
            ['id' => 11, 'router_id' => 5, 'pppoe_username' => 'budi@snet', 'portal_username' => 'budi', 'portal_password' => '', 'portal_password_plain' => '445566', 'full_name' => 'Budi', 'phone' => '0812', 'profile' => '10M', 'monthly_price' => 150000, 'due_day' => 5, 'status' => 'active', 'ont_sn' => 'fhtt0001', 'ont_wifi_pass' => 'wifibudi1', 'created_by' => 8, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 12, 'router_id' => 5, 'pppoe_username' => 'ani@snet', 'portal_username' => '', 'portal_password' => password_hash('aniani', PASSWORD_DEFAULT), 'portal_password_plain' => '', 'full_name' => 'Ani', 'phone' => '', 'profile' => '10M', 'monthly_price' => 0, 'due_day' => 1, 'status' => 'isolated', 'ont_sn' => '0', 'ont_wifi_pass' => '', 'created_by' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $db->table('pppoe_settings')->insert([['setting_key' => 'company_name', 'setting_value' => 'S.NET'], ['setting_key' => 'midtrans_server_key', 'setting_value' => 'SB-xyz']]);
        $db->table('radcheck')->insert(['username' => 'budi@snet', 'attribute' => 'Cleartext-Password', 'op' => ':=', 'value' => '445566']);
        $this->legacyVouchers();
    }

    public function test_import_maps_data_and_is_idempotent(): void
    {
        $this->artisan('snet:import')->assertSuccessful();
        $this->artisan('snet:import')->assertSuccessful();

        $this->assertSame(2, User::count());
        $kasir = User::where('username', 'kasir')->firstOrFail();
        $this->assertSame('teknisi', $kasir->role->value);
        $this->post('/login', ['email' => 'bos', 'password' => 'lamaBos1'])->assertRedirect(route('dashboard'));

        $server = GenieAcsSetting::firstOrFail();
        $this->assertSame('http://acs.lama:7557', $server->nbi_url);
        $this->assertSame('nbipass', $server->password);
        $router = Router::findOrFail(5);
        $this->assertSame($server->id, $router->genie_acs_setting_id);
        $this->assertSame('apipass', $router->api_password);

        $this->assertSame(2, PppoeCustomer::count());
        $budi = PppoeCustomer::findOrFail(11);
        $this->assertTrue(password_verify('445566', $budi->portal_password));
        $this->assertSame('FHTT0001', $budi->ont_sn);
        $this->assertSame('wifibudi1', $budi->ont_wifi_pass);
        $this->assertSame($kasir->id, $budi->created_by);
        $this->assertTrue(password_verify('aniani', PppoeCustomer::findOrFail(12)->portal_password));
        $this->assertSame('', PppoeCustomer::findOrFail(12)->ont_sn);

        $this->assertSame('SB-xyz', app(SnetSettings::class)->secret('pppoe', 'midtrans_server_key'));
        $this->assertSame(1, DB::table('radcheck')->where(['username' => 'budi@snet', 'attribute' => 'Cleartext-Password', 'value' => '445566'])->count());
        $this->assertDatabaseHas('radusergroup', ['username' => 'ani@snet', 'groupname' => 'isolir']);
    }

    public function test_import_merges_without_touching_existing_v2_data(): void
    {
        // v2 sudah dipakai: ID-nya bentrok dengan ID v1, dan sebagian data sama.
        $admin = User::factory()->admin()->create(['username' => 'bos', 'password' => 'passwordV2']);
        app(SnetSettings::class)->put('pppoe', ['company_name' => 'Nama di V2']);
        $router = Router::factory()->create(['name' => 'MT-PUSAT', 'ip_address' => '172.16.0.1', 'api_password' => 'apiV2']);
        $profile = HotspotProfile::create(['name' => 'Profil V2', 'price' => 9000]);
        $native = Voucher::create(['username' => 'buatanv2', 'password' => 'x', 'profile_id' => $profile->id, 'status' => 'unused']);
        $shared = Voucher::create(['username' => 'terpakai', 'password' => 'terpakai', 'profile_id' => $profile->id, 'status' => 'unused']);
        DB::table('radcheck')->insert(['username' => 'buatanv2', 'attribute' => 'Cleartext-Password', 'op' => ':=', 'value' => 'x']);
        DB::table('radcheck')->insert(['username' => 'terpakai', 'attribute' => 'Cleartext-Password', 'op' => ':=', 'value' => 'terpakai']);

        DB::table('radacct')->insert(['acctuniqueid' => 'sesi1', 'username' => 'terpakai', 'acctstarttime' => '2026-12-01 10:00:00']);

        $this->artisan('snet:import --dry-run')->assertSuccessful();
        $this->assertSame(2, Voucher::count(), 'uji coba tidak menyimpan apa pun');
        $this->artisan('snet:import')->assertSuccessful();
        $this->artisan('snet:import')->assertSuccessful();

        $this->assertTrue(password_verify('passwordV2', $admin->fresh()->password));
        $this->assertSame('Nama di V2', app(SnetSettings::class)->get('pppoe', 'company_name'));
        $this->assertSame(1, Router::count());
        $this->assertSame(['172.16.0.1', 'apiV2'], [$router->fresh()->ip_address, $router->fresh()->api_password]);
        $this->assertSame($router->id, PppoeCustomer::where('pppoe_username', 'budi@snet')->value('router_id'), 'relasi ikut ID router v2');

        $this->assertSame(['buatanv2', 'unused'], [$native->fresh()->username, $native->fresh()->status]);
        $this->assertDatabaseHas('radcheck', ['username' => 'buatanv2']);
        $this->assertSame('expired', $shared->fresh()->status, 'status v1 yang lebih maju dipakai');
        $this->assertDatabaseMissing('radcheck', ['username' => 'terpakai']);
        $new = Voucher::where('username', 'baruv1')->sole();
        $this->assertNotSame(1, $new->id);
        $this->assertSame('Profil V1', $new->profile->name);
        $this->assertSame(2, DB::table('radcheck')->where('username', 'baruv1')->count(), 'atribut dobel v1 dirapikan');

        $this->assertSame('2026-12-01 11:00:00', DB::table('radacct')->where('acctuniqueid', 'sesi1')->value('acctstoptime'), 'sesi yang sudah selesai di v1 ikut ditutup');

        $open = DB::table('radacct')->where('acctuniqueid', 'sesi2')->sole();
        $this->assertNotNull($open->acctstoptime, 'sesi terbuka v1 tidak menahan login di v2');
        $this->assertSame('172.16.0.1', $open->nasipaddress, 'riwayat sesi mengikuti IP router v2');
        $this->assertDatabaseCount('wg_routers', 0);

        // Penjualan menempel ke voucher yang benar; voucher yang sudah dihapus di v1 tidak menunjuk voucher v2.
        $this->assertSame(2, SalesLog::count());
        $this->assertSame($shared->id, SalesLog::where('voucher_username', 'terpakai')->sole()->voucher_id);
        $this->assertNull(SalesLog::where('voucher_username', 'sudahdihapus')->sole()->voucher_id);
        $this->assertSame(0, SalesLog::whereNull('updated_at')->count());
    }

    public function test_second_import_continues_sessions_and_voucher_status(): void
    {
        $this->artisan('snet:import')->assertSuccessful();

        // v1 masih dipakai setelah impor pertama: sesi terbuka berlanjut lalu selesai, voucher jadi aktif.
        $legacy = DB::connection('legacy');
        $legacy->table('radacct')->where('acctuniqueid', 'sesi2')->update(['acctstoptime' => '2026-12-02 12:00:00', 'acctsessiontime' => 7200]);
        $legacy->table('vouchers')->where('username', 'baruv1')->update(['status' => 'active']);
        $this->artisan('snet:import')->assertSuccessful();

        $session = DB::table('radacct')->where('acctuniqueid', 'sesi2')->sole();
        $this->assertSame(['2026-12-02 12:00:00', 7200], [$session->acctstoptime, (int) $session->acctsessiontime]);
        $this->assertSame('active', Voucher::where('username', 'baruv1')->value('status'));
        $this->assertDatabaseHas('radcheck', ['username' => 'baruv1']);
    }

    public function test_incomplete_legacy_database_is_refused(): void
    {
        Schema::connection('legacy')->drop('routers');

        $this->artisan('snet:import')->expectsOutputToContain('belum termuat lengkap, tabel tidak ada: routers')->assertFailed();
        $this->assertSame(0, User::count());
    }

    public function test_failed_import_changes_nothing(): void
    {
        Schema::connection('legacy')->drop('radcheck');
        Schema::connection('legacy')->create('radcheck', fn (Blueprint $t) => $t->id());
        DB::connection('legacy')->table('radcheck')->insert(['id' => 1]);

        $this->artisan('snet:import')->assertFailed();

        $this->assertSame([0, 0, 0], [User::count(), Voucher::count(), PppoeCustomer::count()]);
    }

    /** ID 1 & 2 sengaja sama dengan voucher yang dibuat di v2. */
    private function legacyVouchers(): void
    {
        $s = Schema::connection('legacy');
        $s->create('profiles', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->decimal('price');
            $t->integer('router_id')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        $s->create('vouchers', function (Blueprint $t) {
            $t->id();
            $t->string('username');
            $t->string('password');
            $t->integer('profile_id');
            $t->integer('router_id')->nullable();
            $t->string('status');
            $t->integer('generated_by')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        $s->create('sales_log', function (Blueprint $t) {
            $t->id();
            $t->integer('voucher_id')->nullable();
            $t->string('voucher_username');
            $t->integer('profile_id');
            $t->integer('router_id');
            $t->integer('sold_by')->nullable();
            $t->decimal('price');
            $t->timestamp('sold_at');
        });
        $s->create('radacct', function (Blueprint $t) {
            $t->id('radacctid');
            $t->string('acctuniqueid');
            $t->string('username');
            $t->string('nasipaddress');
            $t->dateTime('acctstarttime');
            $t->dateTime('acctstoptime')->nullable();
            $t->integer('acctsessiontime')->nullable();
        });
        DB::connection('legacy')->table('radacct')->insert([
            ['acctuniqueid' => 'sesi1', 'username' => 'terpakai', 'nasipaddress' => '10.0.0.1', 'acctstarttime' => '2026-12-01 10:00:00', 'acctstoptime' => '2026-12-01 11:00:00'],
            ['acctuniqueid' => 'sesi2', 'username' => 'baruv1', 'nasipaddress' => '10.0.0.1', 'acctstarttime' => '2026-12-02 10:00:00', 'acctstoptime' => null],
        ]);
        $s->create('wg_routers', function (Blueprint $t) {
            $t->id();
            $t->string('tunnel_ip');
        });
        DB::connection('legacy')->table('wg_routers')->insert(['tunnel_ip' => '10.77.77.3']);
        $db = DB::connection('legacy');
        $db->table('profiles')->insert(['id' => 1, 'name' => 'Profil V1', 'price' => 5000, 'router_id' => 5, 'created_at' => now()]);
        $db->table('vouchers')->insert([
            ['id' => 1, 'username' => 'baruv1', 'password' => 'baruv1', 'profile_id' => 1, 'router_id' => 5, 'status' => 'unused', 'generated_by' => 8, 'created_at' => now()],
            ['id' => 2, 'username' => 'terpakai', 'password' => 'terpakai', 'profile_id' => 1, 'router_id' => 5, 'status' => 'expired', 'generated_by' => 8, 'created_at' => now()],
        ]);
        $db->table('sales_log')->insert([
            ['id' => 1, 'voucher_id' => 2, 'voucher_username' => 'terpakai', 'profile_id' => 1, 'router_id' => 5, 'sold_by' => null, 'price' => 5000, 'sold_at' => now()],
            ['id' => 2, 'voucher_id' => 99, 'voucher_username' => 'sudahdihapus', 'profile_id' => 1, 'router_id' => 5, 'sold_by' => 8, 'price' => 5000, 'sold_at' => now()],
        ]);
        foreach ([1, 2] as $_) {
            $db->table('radcheck')->insert([['username' => 'baruv1', 'attribute' => 'Cleartext-Password', 'op' => ':=', 'value' => 'baruv1'], ['username' => 'baruv1', 'attribute' => 'Simultaneous-Use', 'op' => ':=', 'value' => '1']]);
        }
    }
}
