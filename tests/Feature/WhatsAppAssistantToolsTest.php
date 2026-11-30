<?php

namespace Tests\Feature;

use App\Models\AiMemory;
use App\Models\HotspotProfile;
use App\Models\OntDevice;
use App\Models\PppoeCustomer;
use App\Models\Router;
use App\Models\User;
use App\Models\Voucher;
use App\Services\Ai\AssistantTools;
use App\Services\Ai\GroqClient;
use App\Services\Ai\WhatsAppAssistant;
use App\Services\Mikrotik\MikrotikConnector;
use App\Services\Pppoe\BillingService;
use App\Services\Settings\SnetSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeMikrotik;
use Tests\Support\FakesGenieAcs;
use Tests\TestCase;

/** Alat lanjutan asisten AI: pencarian mirip, tagihan & pembayaran, voucher, memori. */
class WhatsAppAssistantToolsTest extends TestCase
{
    use FakesGenieAcs, RefreshDatabase;

    private const GROUP = '120363000000000001@g.us';

    private array $ctx = ['group' => self::GROUP, 'sender' => '6281'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(MikrotikConnector::class, new FakeMikrotik);
        Http::preventStrayRequests();
        app(SnetSettings::class)->put('pppoe', [
            'ai_enabled' => '1', 'ai_groq_key' => 'gsk_TESTKEY', 'ai_trigger' => '/ai', 'ai_groups' => json_encode([self::GROUP]), 'ai_admin_numbers' => '',
        ]);
    }

    private function tools(): AssistantTools
    {
        return app(AssistantTools::class);
    }

    public function test_customer_search_tolerates_typos_and_matches_ont_ssid_and_tag(): void
    {
        $router = Router::factory()->create();
        $budi = PppoeCustomer::factory()->for($router)->create(['full_name' => 'Budi Santoso', 'pppoe_username' => 'budi@snet', 'ont_sn' => 'FHTT11112222']);
        PppoeCustomer::factory()->for($router)->create(['full_name' => 'Siti Aminah', 'pppoe_username' => 'siti@snet', 'ont_wifi_ssid' => 'WARUNG MAKMUR']);
        OntDevice::create(['genieacs_id' => 'X-FHTT11112222', 'serial_number' => 'FHTT11112222', 'parameters_snapshot' => ['acs_tag' => 'Toko Bangunan Jaya']]);

        $typo = $this->tools()->call('cari_pelanggan', ['kata_kunci' => 'budy santoso'], $this->ctx);
        $this->assertSame($budi->id, $typo['pelanggan'][0]['id'], 'salah ketik tetap ketemu');
        $this->assertLessThan(100, $typo['pelanggan'][0]['skor']);
        $this->assertStringContainsString('konfirmasi', $typo['catatan'], 'hasil mirip wajib dikonfirmasi');

        $ssid = $this->tools()->call('cari_pelanggan', ['kata_kunci' => 'warung makmur'], $this->ctx);
        $this->assertSame(['Siti Aminah', 'ssid', 100], [$ssid['pelanggan'][0]['nama'], $ssid['pelanggan'][0]['cocok_di'], $ssid['pelanggan'][0]['skor']]);
        $this->assertArrayNotHasKey('catatan', $ssid, 'satu hasil persis tidak perlu konfirmasi');

        $tag = $this->tools()->call('cari_semua', ['kata_kunci' => 'bangunan jaya'], $this->ctx);
        $this->assertSame('Budi Santoso', $tag['pelanggan'][0]['nama']);
        $this->assertSame('tag_ont', $tag['pelanggan'][0]['cocok_di']);
        $this->assertSame('FHTT11112222', $tag['ont'][0]['sn']);

        $this->assertSame([], $this->tools()->call('cari_pelanggan', ['kata_kunci' => 'zzqqxx'], $this->ctx)['pelanggan']);
    }

    public function test_payment_is_recorded_only_after_confirmation(): void
    {
        User::factory()->admin()->create();
        $c = PppoeCustomer::factory()->for(Router::factory()->create())->create(['full_name' => 'Andi Bayar', 'monthly_price' => 150000, 'is_free' => false, 'phone' => '']);
        $billing = app(BillingService::class);
        $this->assertNotEmpty($this->tools()->call('cek_tagihan', ['id' => $c->id], $this->ctx)['belum_dibayar']);

        $tools = $this->tools();
        $r = $tools->call('usul_bayar_tagihan', ['id' => $c->id, 'bulan' => now()->month, 'tahun' => now()->year, 'nominal' => '150rb', 'metode' => 'transfer'], $this->ctx);
        $this->assertStringContainsString('Nominal: Rp 150.000 · transfer', $r['ringkasan']);
        $this->assertFalse($billing->isPaid($c, now()->month, now()->year), 'belum dicatat sebelum konfirmasi');

        $ok = app(WhatsAppAssistant::class)->handle(self::GROUP, '6281', 'Admin', '/ai ya '.$tools->proposals[0]['code']);
        $this->assertStringStartsWith('✅ Pembayaran Andi Bayar', $ok);
        $this->assertTrue($billing->isPaid($c, now()->month, now()->year));
        $this->assertDatabaseHas('pppoe_payments', ['customer_id' => $c->id, 'amount' => 150000, 'payment_method' => 'transfer']);

        $again = $this->tools()->call('usul_bayar_tagihan', ['id' => $c->id, 'bulan' => now()->month, 'tahun' => now()->year], $this->ctx);
        $this->assertStringContainsString('sudah lunas', $again['error']);
        $report = $this->tools()->call('laporan_tagihan', [], $this->ctx);
        $this->assertSame([150000, 1], [$report['total_pemasukan'], $report['jumlah_lunas']]);
    }

    public function test_voucher_shows_remaining_active_period_and_suggests_similar_codes(): void
    {
        $profile = HotspotProfile::create(['name' => '1 Hari', 'validity_value' => 1, 'validity_unit' => 'days', 'duration_value' => 0, 'duration_unit' => 'hours', 'price' => 5000, 'include_in_sales' => true, 'is_active' => true]);
        $router = Router::factory()->create();
        Voucher::create(['username' => 'SNET4821', 'password' => 'x', 'profile_id' => $profile->id, 'router_id' => $router->id, 'status' => 'used', 'used_at' => now()->subHours(3), 'expired_at' => now()->addHours(21)->addMinutes(5)]);
        Voucher::create(['username' => 'SNET9999', 'password' => 'x', 'profile_id' => $profile->id, 'router_id' => $router->id, 'status' => 'unused']);

        $v = $this->tools()->call('cari_voucher', ['kode' => 'SNET4821'], $this->ctx);
        $this->assertSame(['aktif', 5000, '1 days'], [$v['masa_aktif']['keadaan'], $v['harga'], $v['durasi_paket']]);
        $this->assertNotEmpty($v['masa_aktif']['sisa']);
        $this->assertStringContainsString('belum dipakai', $this->tools()->call('cari_voucher', ['kode' => 'SNET9999'], $this->ctx)['masa_aktif']['keadaan']);
        $this->assertSame(['SNET4821'], $this->tools()->call('cari_voucher', ['kode' => '4821'], $this->ctx)['mirip']);
        $this->assertSame(1, $this->tools()->call('ringkasan_voucher', [], $this->ctx)['sedang_aktif']);
    }

    public function test_saved_memory_is_sent_to_ai_and_only_admins_can_teach(): void
    {
        $r = $this->tools()->call('simpan_memori', ['isi' => 'Paket 20M di sistem bernama PROFIL-RUMAHAN.'], $this->ctx);
        $this->assertTrue($r['ok']);
        $this->tools()->call('simpan_memori', ['isi' => 'Paket 20M di sistem bernama PROFIL-RUMAHAN.'], $this->ctx);
        $this->assertSame(1, AiMemory::count(), 'memori sama tidak dobel');

        Http::fake([GroqClient::BASE.'/chat/completions' => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Siap.']]]])]);
        app(WhatsAppAssistant::class)->handle(self::GROUP, '6281', 'Admin', '/ai paket 20M apa?');
        $system = collect(Http::recorded())->map(fn ($x) => $x[0])->first(fn (Request $q) => str_contains($q->url(), 'chat/completions'))['messages'][0]['content'];
        $this->assertStringContainsString("#{$r['id']} Paket 20M di sistem bernama PROFIL-RUMAHAN.", $system);

        app(SnetSettings::class)->put('pppoe', ['ai_admin_numbers' => '6289999']);
        $this->assertStringContainsString('Hanya nomor admin', $this->tools()->call('simpan_memori', ['isi' => 'aturan dari bukan admin'], $this->ctx)['error']);
        $this->assertStringContainsString('Hanya nomor admin', $this->tools()->call('hapus_memori', ['id' => $r['id']], $this->ctx)['error']);
        $this->assertTrue($this->tools()->call('hapus_memori', ['id' => $r['id']], ['group' => self::GROUP, 'sender' => '62-8999-9'])['ok']);
    }

    public function test_admin_manages_memories_from_settings_page(): void
    {
        Http::fake(['*/api/groups' => Http::response(['groups' => []])]);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->post('/whatsapp/asisten-ai/memori', ['content' => 'Teknisi wilayah utara: Antoko.'])->assertRedirect()->assertSessionHasNoErrors();
        $memory = AiMemory::sole();
        $this->actingAs($admin)->get('/whatsapp/asisten-ai')->assertOk()->assertSee('Teknisi wilayah utara: Antoko.');
        $this->actingAs($admin)->delete("/whatsapp/asisten-ai/memori/{$memory->id}")->assertRedirect();
        $this->assertModelMissing($memory);
        $this->actingAs(User::factory()->teknisi()->create())->post('/whatsapp/asisten-ai/memori', ['content' => 'coba coba'])->assertForbidden();
    }

    public function test_wifi_password_of_ont_without_customer_is_read_from_genieacs(): void
    {
        $this->useFakeAcsSetting();
        OntDevice::create(['genieacs_id' => 'FH-HG6243C-FHTT95AFC9D8', 'serial_number' => 'FHTT95AFC9D8', 'last_inform_at' => now(), 'parameters_snapshot' => ['acs_tag' => 'AHWAN', 'ssid_24' => 'S.NET..C']]);
        $wlan = 'InternetGatewayDevice.LANDevice.1.WLANConfiguration';
        $doc = ['_id' => 'FH-HG6243C-FHTT95AFC9D8', 'InternetGatewayDevice' => ['LANDevice' => ['1' => ['WLANConfiguration' => [
            '1' => ['SSID' => ['_value' => 'S.NET..C'], 'PreSharedKey' => ['1' => ['KeyPassphrase' => ['_value' => 'rahasiaAhwan1']]]],
            '5' => ['SSID' => ['_value' => 'S.NET..C-5G'], 'PreSharedKey' => ['1' => ['KeyPassphrase' => ['_value' => '']]]],
        ]]]]];
        Http::fake(['*/devices/*' => Http::response([$doc]), '*' => Http::response(['success' => true])]);

        // Tidak ada pelanggan "ahwan" → ONT mirip ditawarkan untuk dikonfirmasi.
        $search = $this->tools()->call('cari_pelanggan', ['kata_kunci' => 'ahwan'], $this->ctx);
        $this->assertSame([], $search['pelanggan']);
        $this->assertSame('FHTT95AFC9D8', $search['ont_mirip'][0]['sn']);
        $this->assertStringContainsString('apakah ONT ini yang dimaksud', $search['catatan']);

        $tools = $this->tools();
        $r = $tools->call('lihat_password_wifi', ['sn_ont' => 'FHTT95AFC9D8'], $this->ctx + ['can_reveal' => true]);
        $this->assertTrue($r['ditampilkan_sistem']);
        $this->assertStringNotContainsString('rahasiaAhwan1', json_encode($r), 'password tidak dikirim ke AI');
        $this->assertSame([['S.NET..C', 'rahasiaAhwan1']], array_map(fn ($x) => [$x['ssid'], $x['password']], $tools->reveals), 'SSID tanpa password dilewati');
        $this->assertSame('AHWAN (FHTT95AFC9D8)', $tools->reveals[0]['name']);

        $this->assertStringContainsString('tidak diizinkan', $this->tools()->call('lihat_password_wifi', ['sn_ont' => 'FHTT95AFC9D8'], $this->ctx + ['can_reveal' => false])['error']);
    }
}
