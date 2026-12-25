<?php

namespace Tests\Feature;

use App\Http\Controllers\WaInboxWebhookController;
use App\Jobs\HandleWaAssistantMessage;
use App\Models\GenieAcsSetting;
use App\Models\OntBlockedClient;
use App\Models\OntDevice;
use App\Models\PppoeCustomer;
use App\Models\Router;
use App\Models\User;
use App\Services\Ai\AiNews;
use App\Services\Ai\AssistantTools;
use App\Services\Ai\GroqClient;
use App\Services\Ai\WhatsAppAssistant;
use App\Services\Mikrotik\MikrotikConnector;
use App\Services\ONT\OntClientService;
use App\Services\ONT\OntLookupService;
use App\Services\ONT\OntSpeedTest;
use App\Services\Pppoe\OntWifiService;
use App\Services\Settings\SnetSettings;
use App\Services\WhatsApp\WaServiceClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeMikrotik;
use Tests\TestCase;

/** Asisten untuk pelanggan: grup cek saja (tanpa perubahan) dan japri ganti kode WiFi milik sendiri. */
class WhatsAppAssistantCustomerTest extends TestCase
{
    use RefreshDatabase;

    private const STAFF = '120363000000000001@g.us';

    private const CHECK = '120363000000000002@g.us';

    private const PHONE = '6281234567890';

    private const CHAT = '99887766554433@lid';

    private FakeMikrotik $mikrotik;

    private Router $router;

    private PppoeCustomer $budi;

    private PppoeCustomer $siti;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(MikrotikConnector::class, $this->mikrotik = new FakeMikrotik);
        app(SnetSettings::class)->put('pppoe', [
            'ai_enabled' => '1', 'ai_groq_key' => 'gsk_TESTKEY', 'ai_groq_model' => 'openai/gpt-oss-120b', 'ai_trigger' => '/ai',
            'ai_groups' => json_encode([self::STAFF]), 'ai_check_groups' => json_encode([self::CHECK]), 'ai_admin_numbers' => '6289999',
        ]);
        $this->router = Router::factory()->create(['is_online' => true, 'last_checked_at' => now()]);
        $this->budi = PppoeCustomer::factory()->for($this->router)->create(['full_name' => 'Budi Santoso', 'pppoe_username' => 'budi@snet', 'phone' => '0812-3456-7890', 'address' => 'Jalan Mawar 7', 'ont_sn' => 'FHTT11112222', 'status' => 'active']);
        $this->siti = PppoeCustomer::factory()->for($this->router)->create(['full_name' => 'Siti Aminah', 'pppoe_username' => 'siti@snet', 'phone' => '081111111111', 'ont_sn' => 'FHTT33334444', 'status' => 'active']);
    }

    /** @param  array<string, mixed>|string  ...$replies  teks balasan, atau [nama alat, argumen] */
    private function fakeAi(array|string ...$replies): void
    {
        $seq = Http::sequence();
        foreach ($replies as $i => $r) {
            $seq->push(['choices' => [['message' => is_string($r) ? ['role' => 'assistant', 'content' => $r] : ['role' => 'assistant', 'content' => null, 'tool_calls' => [
                ['id' => "call_{$i}", 'type' => 'function', 'function' => ['name' => $r[0], 'arguments' => json_encode((object) $r[1])]],
            ]]]]]);
        }
        Http::fake([GroqClient::BASE.'/chat/completions' => $seq, '*' => Http::response(['success' => true])]);
    }

    private function say(string $chat, string $sender, string $text): string
    {
        return app(WhatsAppAssistant::class)->handle($chat, $sender, 'Budi', $text);
    }

    /** @return list<array<string, mixed>> isi permintaan ke Groq */
    private function sentToAi(): array
    {
        return collect(Http::recorded())->map(fn ($r) => $r[0])->filter(fn (Request $r) => str_contains($r->url(), 'chat/completions'))->map->data()->values()->all();
    }

    private function private(array $data = [], bool $token = true)
    {
        return $this->withHeaders($token ? ['X-Webhook-Token' => WaInboxWebhookController::token()] : ['X-Webhook-Token' => ''])->postJson('/webhooks/wa-inbox', $data + [
            'sender_phone' => self::PHONE, 'sender_name' => 'Budi', 'is_group' => false, 'raw_jid' => self::CHAT, 'text' => 'min tolong ganti kode wifi', 'message_id' => 'M1',
        ]);
    }

    public function test_check_group_only_gets_read_tools_and_refuses_everything_else(): void
    {
        $this->fakeAi(['usul_ganti_wifi', ['id' => $this->budi->id, 'password_baru' => 'kodebaru123']], 'Tidak bisa dari grup.');
        $this->mock(OntWifiService::class, fn ($m) => $m->shouldNotReceive('change'));

        // Termasuk nomor admin: di grup ini tidak ada yang bisa mengubah.
        $this->assertSame('Tidak bisa dari grup.', $this->say(self::CHECK, '6289999', '/ai ganti kode wifi budi jadi kodebaru123'));
        $sent = $this->sentToAi();
        $this->assertSame(['cari_pelanggan', 'status_pelanggan', 'perangkat_terhubung', 'pelanggan_putus', 'semua_ont'], array_column(array_column($sent[0]['tools'], 'function'), 'name'));
        $this->assertStringContainsString('Tidak diizinkan', json_encode($sent[1]['messages']));

        $ctx = ['group' => self::CHECK, 'sender' => '6289999', 'scope' => 'check', 'can_reveal' => true];
        $tools = app(AssistantTools::class);
        foreach (AssistantTools::declarations() as $tool) {
            if ($tool['name'] !== 'cari_pelanggan') {
                $this->assertSame(['error' => 'Tidak diizinkan di chat ini.'], $tools->call($tool['name'], ['id' => $this->budi->id, 'isi' => 'aturan baru', 'password_baru' => 'kodebaru123'], $ctx), $tool['name']);
            }
        }
        $this->assertSame([[], []], [$tools->proposals, $tools->reveals]);
        $this->assertStringContainsString('tidak ditemukan', $this->say(self::CHECK, '6289999', '/ai ya 1234'));
    }

    public function test_check_group_sees_condition_without_private_data(): void
    {
        $this->mikrotik->active = ['budi@snet'];
        $ctx = ['group' => self::CHECK, 'sender' => '1', 'scope' => 'check'];
        $tools = app(AssistantTools::class);

        $off = $tools->call('pelanggan_putus', [], $ctx)['cabang'][0];
        $this->assertSame([1, 1, 'Siti Aminah'], [$off['online'], $off['putus'], $off['daftar_putus'][0]['nama']]);
        $this->assertTrue($tools->call('status_pelanggan', ['id' => $this->budi->id], $ctx)['internet']['online']);
        $this->assertFalse($tools->call('status_pelanggan', ['id' => $this->siti->id], $ctx)['internet']['online']);

        $out = json_encode([$tools->call('cari_pelanggan', ['kata_kunci' => 'budi'], $ctx), $tools->call('status_pelanggan', ['id' => $this->budi->id], $ctx)]);
        $this->assertStringContainsString('Budi Santoso', $out);
        foreach (['3456', 'Mawar', 'budi@snet', 'FHTT', 'tagihan', 'harga'] as $secret) {
            $this->assertStringNotContainsString($secret, $out);
        }
        $this->assertSame([], $tools->call('cari_pelanggan', ['kata_kunci' => '081234567890'], $ctx)['pelanggan'], 'nomor HP tidak bisa dipakai mencari nama');

        // Cabang putus: jangan menuduh semua pelanggannya off.
        $this->router->forceFill(['is_online' => false])->save();
        $this->assertArrayNotHasKey('daftar_putus', $tools->call('pelanggan_putus', [], $ctx)['cabang'][0]);
    }

    public function test_check_group_sees_all_home_customer_onts_problem_first(): void
    {
        $this->mikrotik->active = ['budi@snet'];
        $mk = fn (string $sn, int $minutes, string $rx) => OntDevice::create(['genieacs_id' => "X-{$sn}", 'serial_number' => $sn, 'last_inform_at' => now()->subMinutes($minutes), 'parameters_snapshot' => ['rx' => $rx]]);
        $mk('FHTT11112222', 1, '-29.1');
        $mk('FHTT33334444', 600, '-20');
        $mk('HOTSPOT00001', 1, '-20');
        PppoeCustomer::factory()->for($this->router)->create(['full_name' => 'Tanpa Modem', 'ont_sn' => '']);

        $ctx = ['group' => self::CHECK, 'sender' => '1', 'scope' => 'check'];
        $all = app(AssistantTools::class)->call('semua_ont', [], $ctx);
        $this->assertSame([2, 1, 1], [$all['total_ont'], $all['sinyal_lemah'], $all['pelanggan_tanpa_ont_terdaftar']], 'ONT hotspot tidak ikut');
        $this->assertSame([['Siti Aminah', 'mati', 'putus'], ['Budi Santoso', 'menyala', 'online']], array_map(fn ($o) => [$o['nama'], $o['modem'], $o['internet']], $all['ont']));
        $this->assertStringNotContainsString('FHTT', json_encode($all));

        // Server modem tidak terbaca: jangan disebut mati.
        Http::fake(['*' => Http::response('', 500)]);
        $acs = GenieAcsSetting::create(['nbi_url' => 'http://acs.test:7557', 'is_active' => true]);
        OntDevice::query()->update(['genie_acs_setting_id' => $acs->id]);
        Cache::put(OntLookupService::syncKey($acs->id), now()->subMinutes(8)->getTimestamp());
        $this->assertSame(['belum bisa dipastikan' => 2], app(AssistantTools::class)->call('semua_ont', [], $ctx)['per_kondisi_modem']);

        $own = ['group' => self::CHAT, 'sender' => self::PHONE, 'scope' => 'self', 'customer_ids' => [$this->budi->id]];
        $this->assertSame(['error' => 'Tidak diizinkan di chat ini.'], app(AssistantTools::class)->call('semua_ont', ['id' => $this->budi->id], $own));
    }

    public function test_assistant_introduces_itself_as_ai_snet(): void
    {
        $this->fakeAi('Saya AI S.NET.', 'Saya AI S.NET.');
        $this->say(self::CHECK, '6281', '/ai kamu siapa?');
        $this->say(self::CHAT, self::PHONE, '/ai kamu siapa?');
        foreach ($this->sentToAi() as $sent) {
            $this->assertStringContainsString('AI S.NET', $sent['messages'][0]['content']);
            $this->assertStringContainsString(config('snet.company'), $sent['messages'][0]['content']);
            $this->assertStringContainsString('jelaskan dengan detail', $sent['messages'][0]['content']);
        }
    }

    public function test_connected_device_count_ignores_inactive_and_blocked(): void
    {
        OntDevice::create(['genieacs_id' => 'X-1', 'serial_number' => 'FHTT11112222']);
        $dev = fn (?string $name, string $via, ?bool $active, bool $blocked = false) => ['mac' => 'AA:BB:CC:DD:EE:FF', 'name' => $name, 'ip' => '192.168.1.2', 'via' => $via, 'active' => $active, 'blocked' => $blocked];
        $this->mock(OntClientService::class, fn ($m) => $m->shouldReceive('read')->once()->andReturn(['can_block' => true, 'clients' => [
            $dev('HP-Budi', 'WiFi RUMAH', true), $dev('TV', 'LAN 2', true), $dev('Laptop', 'WiFi RUMAH', false), $dev(null, 'WiFi RUMAH', null, true),
        ]]));
        $args = ['id' => $this->budi->id];

        $group = app(AssistantTools::class)->call('perangkat_terhubung', $args, ['group' => self::CHECK, 'sender' => '1', 'scope' => 'check']);
        $this->assertSame(['nama' => 'Budi Santoso', 'jumlah_perangkat' => 2, 'lewat_wifi' => 1, 'lewat_kabel_atau_lainnya' => 1], $group);
        // Pemiliknya melihat nama perangkat (hasil semenit terakhir dipakai ulang), tetap tanpa MAC/IP.
        $own = app(AssistantTools::class)->call('perangkat_terhubung', $args, ['group' => self::CHAT, 'sender' => self::PHONE, 'scope' => 'self', 'customer_ids' => [$this->budi->id]]);
        $this->assertSame(['nama' => 'HP-Budi', 'kode' => 'EEFF', 'lewat' => 'WiFi RUMAH'], $own['perangkat'][0]);
        $this->assertCount(1, $own['diblokir']);
        $this->assertStringNotContainsString('AA:BB', json_encode($own));
    }

    public function test_customer_changes_own_wifi_code_by_private_chat(): void
    {
        $this->fakeAi(['usul_ganti_wifi', ['id' => $this->budi->id, 'password_baru' => 'KodeBaru123', 'nama_wifi_baru' => 'HACK']], 'Siap.');
        $reply = $this->say(self::CHAT, self::PHONE, 'ganti kode wifi jadi KodeBaru123');
        $this->assertStringContainsString('*KodeBaru123*', $reply, 'pelanggan bisa memeriksa kodenya sendiri');
        $this->assertStringContainsString('Balas *YA*', $reply);
        $this->assertStringNotContainsString('HACK', $reply);

        $this->mock(OntWifiService::class, fn ($m) => $m->shouldReceive('change')->once()
            ->withArgs(fn ($c, $ssid, $password) => $c->is($this->budi) && $ssid === null && $password === 'KodeBaru123')->andReturn('WiFi berhasil diperbarui.'));
        $this->assertSame('✅ Budi Santoso: WiFi berhasil diperbarui.', $this->say(self::CHAT, self::PHONE, 'Ya'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'ai.wifi_changed']);
        $this->assertStringNotContainsString('KodeBaru123', json_encode(DB::table('audit_logs')->get()));
    }

    public function test_customer_sees_own_wifi_code_without_it_reaching_ai_or_audit(): void
    {
        $this->budi->forceFill(['ont_wifi_ssid' => 'RUMAH-BUDI', 'ont_wifi_pass' => 'rahasiaBudi9'])->save();
        $this->siti->forceFill(['ont_wifi_pass' => 'rahasiaSiti9'])->save();
        $this->fakeAi(['lihat_password_wifi', ['id' => $this->budi->id]], 'Ini kodenya.', ['lihat_password_wifi', ['id' => $this->siti->id]], 'Tidak bisa.');

        $reply = $this->say(self::CHAT, self::PHONE, 'min lupa kode wifi saya');
        $this->assertStringContainsString("Nama WiFi: RUMAH-BUDI\nPassword: rahasiaBudi9", $reply);
        $this->assertDatabaseHas('audit_logs', ['action' => 'ai.wifi_password_shown']);
        $this->assertSame('Tidak bisa.', $this->say(self::CHAT, self::PHONE, 'kode wifi siti apa'), 'milik orang lain');

        $this->assertStringNotContainsString('rahasia', json_encode($this->sentToAi()), 'termasuk di ingatan percakapan');
        $this->assertStringNotContainsString('rahasia', json_encode(DB::table('audit_logs')->get()));
    }

    public function test_wifi_code_read_from_the_modem_only_shows_the_customers_own_ssid(): void
    {
        $this->budi->forceFill(['ont_wifi_ssid' => 'RUMAH-BUDI', 'ont_wifi_pass' => null])->save();
        $acs = GenieAcsSetting::create(['nbi_url' => 'http://acs.test:7557', 'is_active' => true]);
        OntDevice::create(['genieacs_id' => 'X-1', 'serial_number' => 'FHTT11112222', 'genie_acs_setting_id' => $acs->id]);
        $wlan = fn (string $ssid, string $pass) => ['SSID' => ['_value' => $ssid], 'PreSharedKey' => ['1' => ['KeyPassphrase' => ['_value' => $pass]]]];
        Http::fake(['acs.test*' => Http::response([['_id' => 'X-1', 'InternetGatewayDevice' => ['LANDevice' => ['1' => ['WLANConfiguration' => ['1' => $wlan('RUMAH-BUDI', 'kodeModem12'), '2' => $wlan('TEKNISI', 'jangantampil')]]]]]])]);
        $tools = app(AssistantTools::class);
        $tools->call('lihat_password_wifi', ['id' => $this->budi->id], ['group' => self::CHAT, 'sender' => self::PHONE, 'scope' => 'self', 'customer_ids' => [$this->budi->id], 'can_reveal' => true]);
        $this->assertSame(['kodeModem12'], array_column($tools->reveals, 'password'));
    }

    public function test_customer_cannot_touch_other_customers_wifi(): void
    {
        $this->fakeAi(['usul_ganti_wifi', ['id' => $this->siti->id, 'password_baru' => 'kodebaru123']], 'Hanya WiFi Anda sendiri.');
        $this->mock(OntWifiService::class, fn ($m) => $m->shouldNotReceive('change'));

        $this->assertSame('Hanya WiFi Anda sendiri.', $this->say(self::CHAT, self::PHONE, 'ganti kode wifi siti jadi kodebaru123'));
        $sent = $this->sentToAi();
        $this->assertStringNotContainsString('Siti Aminah', $sent[0]['messages'][0]['content']);
        $this->assertStringContainsString('terdaftar atas nomor', json_encode($sent[1]['messages']));

        $ctx = ['group' => self::CHAT, 'sender' => self::PHONE, 'scope' => 'self', 'customer_ids' => [$this->budi->id]];
        $this->assertArrayHasKey('error', app(AssistantTools::class)->call('status_pelanggan', ['id' => $this->siti->id], $ctx));
        $this->assertSame(['error' => 'Tidak diizinkan di chat ini.'], app(AssistantTools::class)->call('cari_pelanggan', ['kata_kunci' => 'siti'], $ctx));
    }

    public function test_ownership_is_checked_again_when_confirming(): void
    {
        $this->fakeAi(['usul_ganti_wifi', ['id' => $this->budi->id, 'password_baru' => 'kodebaru123']], 'Siap.');
        $this->say(self::CHAT, self::PHONE, 'ganti kode wifi jadi kodebaru123');
        $this->budi->update(['phone' => '081222222222']);
        PppoeCustomer::factory()->for($this->router)->create(['phone' => self::PHONE]);
        $this->mock(OntWifiService::class, fn ($m) => $m->shouldNotReceive('change'));
        $this->assertStringContainsString('tidak bisa dijalankan', $this->say(self::CHAT, self::PHONE, 'ya'));
    }

    /** @return array<string, mixed> */
    private function client(string $mac, ?string $name, bool $blocked = false): array
    {
        return ['mac' => $mac, 'name' => $name, 'ip' => null, 'via' => 'WiFi RUMAH', 'active' => ! $blocked, 'blocked' => $blocked];
    }

    public function test_customer_blocks_unknown_device_on_own_modem_after_yes(): void
    {
        $device = OntDevice::create(['genieacs_id' => 'X-1', 'serial_number' => 'FHTT11112222']);
        $list = ['can_block' => true, 'clients' => [$this->client('AA:BB:CC:DD:11:22', 'HP-Asing'), $this->client('AA:BB:CC:DD:33:44', null, true)]];
        $this->mock(OntClientService::class, function ($m) use ($list, $device) {
            $m->shouldReceive('read')->andReturn($list);
            $m->shouldReceive('block')->once()->withArgs(fn ($d, $mac) => $d->is($device) && $mac === 'AA:BB:CC:DD:11:22')->andReturn($list);
            $m->shouldReceive('unblock')->once()->withArgs(fn ($d, $mac) => $d->is($device) && $mac === 'AA:BB:CC:DD:33:44')->andThrow(new \RuntimeException('Modem tidak menjawab.'));
        });
        $this->fakeAi(['usul_blokir_perangkat', ['id' => $this->budi->id, 'kode' => '11:22']], 'Siap.', ['usul_blokir_perangkat', ['id' => $this->budi->id, 'kode' => '3344', 'buka' => true]], 'Belum bisa dibuka.');

        $reply = $this->say(self::CHAT, self::PHONE, 'blokir HP-Asing');
        $this->assertStringContainsString('Blokir HP-Asing (kode 1122)', $reply);
        $this->assertStringContainsString('Pastikan bukan HP yang sedang Anda pakai', $reply);
        $this->assertStringContainsString('✅ HP-Asing (kode 1122) sudah diblokir', $this->say(self::CHAT, self::PHONE, 'Ya blokir saja min 🙏'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'ont.client_blocked']);

        $this->assertSame('Belum bisa dibuka.', $this->say(self::CHAT, self::PHONE, 'buka blokir'), 'buka blokir tidak meminta YA');
        $sent = $this->sentToAi();
        $this->assertStringContainsString('sudah diblokir', json_encode($sent[2]['messages']), 'AI tahu hasil balasan YA');
        $this->assertStringContainsString('tanpa nama (kode 3344): Modem tidak menjawab.', json_encode($sent[3]['messages']));
        $this->assertStringNotContainsString('AA:BB', json_encode($this->sentToAi()), 'MAC lengkap tidak dikirim ke AI');
    }

    public function test_several_devices_are_blocked_with_one_yes(): void
    {
        OntDevice::create(['genieacs_id' => 'X-1', 'serial_number' => 'FHTT11112222']);
        $list = ['can_block' => true, 'clients' => [$this->client('AA:BB:CC:DD:11:22', 'A'), $this->client('AA:BB:CC:DD:33:44', 'B')]];
        $this->mock(OntClientService::class, function ($m) use ($list) {
            $m->shouldReceive('read')->andReturn($list);
            $m->shouldReceive('block')->with(\Mockery::any(), 'AA:BB:CC:DD:11:22')->once()->andReturn($list);
            $m->shouldReceive('block')->with(\Mockery::any(), 'AA:BB:CC:DD:33:44')->once()->andThrow(new \RuntimeException('Modem menolak.'));
        });
        $this->fakeAi(['usul_blokir_perangkat', ['id' => $this->budi->id, 'kode' => '1122, 3344']], 'Siap.', 'Mau diganti apa?');
        $this->say(self::CHAT, self::PHONE, 'blokir A dan B');
        $this->assertSame('Mau diganti apa?', $this->say(self::CHAT, self::PHONE, 'ya tapi jangan yang B'), 'bukan persetujuan');
        $reply = $this->say(self::CHAT, self::PHONE, 'ya');
        $this->assertStringContainsString('✅ A (kode 1122) sudah diblokir', $reply);
        $this->assertStringContainsString('Belum berhasil: B (kode 3344): Modem menolak.', $reply);
    }

    public function test_block_list_can_be_read_again_even_when_the_modem_is_silent(): void
    {
        $device = OntDevice::create(['genieacs_id' => 'X-1', 'serial_number' => 'FHTT11112222']);
        OntBlockedClient::create(['ont_device_id' => $device->id, 'mac' => 'AA:BB:CC:DD:33:44', 'name' => 'HP-Asing', 'blocked_at' => now()]);
        OntBlockedClient::create(['ont_device_id' => $device->id, 'mac' => 'AA:BB:CC:DD:55:66', 'name' => 'HP-Lama', 'blocked_at' => now()->subDay(), 'unblocked_at' => now()]);
        $this->mock(OntClientService::class, fn ($m) => $m->shouldReceive('read')->twice()->andReturn(
            ['can_block' => true, 'clients' => [$this->client('AA:BB:CC:DD:33:44', 'HP-Asing', true), $this->client('AA:BB:CC:DD:55:66', 'HP-Lama')]], null));
        $own = ['group' => self::CHAT, 'sender' => self::PHONE, 'scope' => 'self', 'customer_ids' => [$this->budi->id]];
        foreach (['dibaca dari modem', 'catatan terakhir'] as $source) {
            $r = app(AssistantTools::class)->call('daftar_blokir', ['id' => $this->budi->id], $own);
            $this->assertStringContainsString($source, $r['sumber']);
            $this->assertSame([['HP-Asing', '3344']], array_map(fn ($p) => [$p['nama'], $p['kode']], $r['sedang_diblokir']));
            $this->assertSame([['HP-Lama', '5566']], array_map(fn ($p) => [$p['nama'], $p['kode']], $r['sudah_dibuka']));
            Cache::flush();
        }
        $this->assertSame(['error' => 'Tidak diizinkan di chat ini.'], app(AssistantTools::class)->call('daftar_blokir', ['id' => $this->budi->id], ['scope' => 'check'] + $own));
    }

    public function test_block_is_refused_for_others_unknown_codes_and_unsupported_modems(): void
    {
        OntDevice::create(['genieacs_id' => 'X-1', 'serial_number' => 'FHTT11112222']);
        $read = ['can_block' => true, 'clients' => [$this->client('AA:BB:CC:DD:11:22', 'A'), $this->client('AA:BB:CC:EE:11:22', 'B'), $this->client('AA:BB:CC:EE:55:66', 'C')]];
        $this->mock(OntClientService::class, function ($m) use (&$read) {
            $m->shouldReceive('read')->andReturnUsing(function () use (&$read) {
                return $read;
            });
        });
        $tools = app(AssistantTools::class);
        $own = ['group' => self::CHAT, 'sender' => self::PHONE, 'scope' => 'self', 'customer_ids' => [$this->budi->id]];
        $call = fn (array $args, array $ctx) => $tools->call('usul_blokir_perangkat', $args + ['id' => $this->budi->id], $ctx)['error'] ?? null;

        $this->assertSame('Tidak diizinkan di chat ini.', $call(['kode' => '5566'], ['scope' => 'check'] + $own));
        $this->assertStringContainsString('terdaftar atas nomor', $call(['id' => $this->siti->id, 'kode' => '5566'], $own));
        $this->assertStringContainsString('lebih dari satu', $call(['kode' => '1122'], $own));
        $this->assertStringContainsString('belum disebut', $call(['kode' => ''], $own));
        $this->assertStringContainsString('tidak ditemukan', $call(['kode' => '5566, 9999'], $own));
        $this->assertStringContainsString('tidak sedang diblokir', $call(['kode' => '5566', 'buka' => true], $own));
        $read['can_block'] = false;
        Cache::flush();
        $this->assertStringContainsString('belum mendukung', $call(['kode' => '5566'], $own));
        $this->assertSame([], $tools->proposals);
    }

    public function test_assistant_runs_the_speed_test_on_the_customers_own_modem(): void
    {
        $device = OntDevice::create(['genieacs_id' => 'X-1', 'serial_number' => 'FHTT11112222']);
        $this->mock(OntSpeedTest::class, fn ($m) => $m->shouldReceive('download')->once()->withArgs(fn ($d) => $d->is($device))->andReturn(['mbps' => 19.4, 'server' => 'Ookla']));
        $this->fakeAi(['tes_kecepatan', ['id' => $this->budi->id]], 'Download 19,4 Mbps.');
        $this->assertSame('Download 19,4 Mbps.', $this->say(self::CHAT, self::PHONE, 'cek kecepatan internet saya'));
        $this->assertStringContainsString('19.4', json_encode($this->sentToAi()[1]['messages']));
        $waits = fn () => collect(Http::recorded())->map(fn ($r) => $r[0])->filter(fn (Request $r) => str_ends_with($r->url(), '/api/send') && str_contains((string) $r['message'], 'Mohon tunggu'))->pluck('phone')->all();
        $this->assertSame([self::PHONE], $waits(), 'diberi tahu menunggu sebelum tes');

        $own = ['group' => self::CHAT, 'sender' => self::PHONE, 'scope' => 'self', 'customer_ids' => [$this->budi->id]];
        $tools = app(AssistantTools::class);
        $this->assertSame(19.4, $tools->call('tes_kecepatan', ['id' => $this->budi->id], $own)['download_mbps'], 'hasil baru saja dipakai ulang');
        $this->assertCount(1, $waits(), 'tidak ada pesan tunggu bila tidak mengukur');
        $this->assertArrayNotHasKey('download_mbps', $tools->call('tes_kecepatan', ['id' => $this->siti->id], $own));
        $this->assertSame(['error' => 'Tidak diizinkan di chat ini.'], $tools->call('tes_kecepatan', ['id' => $this->budi->id], ['scope' => 'check'] + $own));

        // Modem gagal mengukur: alasannya dan tautan cadangan diberikan, dan percobaan dibatasi.
        Cache::flush();
        $this->mock(OntSpeedTest::class, fn ($m) => $m->shouldReceive('download')->times(4)->andThrow(new \RuntimeException('Modem ini tidak mendukung.')));
        for ($i = 0; $i < 4; $i++) {
            $this->assertSame(['error' => 'Modem ini tidak mendukung.', 'tautan_tes_dari_hp' => route('speedtest')], $tools->call('tes_kecepatan', ['id' => $this->budi->id], $own));
        }
        $this->assertStringContainsString('4 kali', $tools->call('tes_kecepatan', ['id' => $this->budi->id], $own)['error']);
    }

    public function test_speedtest_link_opens_ookla_and_is_given_by_the_assistant(): void
    {
        $this->get('/speedtest')->assertRedirect('https://www.speedtest.net');
        $this->fakeAi('ok', 'ok');
        $this->say(self::CHECK, '6281', '/ai speedtest');
        $this->say(self::CHAT, self::PHONE, 'speedtest');
        foreach ($this->sentToAi() as $sent) {
            $this->assertStringContainsString(route('speedtest'), $sent['messages'][0]['content']);
        }
    }

    public function test_ai_news_is_sent_once_to_check_groups_only(): void
    {
        $up = false;
        Http::fake(['*/api/send' => function () use (&$up) {
            return $up ? Http::response(['success' => true]) : Http::response(['success' => false, 'message' => 'WhatsApp belum terhubung'], 503);
        }]);
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(0, app(AiNews::class)->send(), 'WA terputus: dicoba lagi nanti');
        }
        $up = true;
        $this->assertSame([1, 0], [app(AiNews::class)->send(), app(AiNews::class)->send()]);
        Http::assertSent(fn (Request $r) => $r['phone'] === self::CHECK && str_contains($r['message'], route('speedtest')) && ! str_contains($r['message'], '{'));
        Http::assertNotSent(fn (Request $r) => $r['phone'] === self::STAFF);

        app(SnetSettings::class)->put('pppoe', ['ai_news_sent' => '[]', 'ai_self_service' => '0']);
        $this->assertSame(0, app(AiNews::class)->send(), 'japri dimatikan');
    }

    private function assertQueued(bool $expected, array $data, string $why, bool $token = true): void
    {
        $res = $this->private($data + ['message_id' => uniqid('', true)], $token)->assertOk();
        $this->assertSame($expected, $res->json('queued') === 'assistant', $why);
    }

    public function test_registered_customer_is_answered_without_trigger(): void
    {
        Queue::fake();
        $this->assertQueued(true, ['text' => 'min internet saya kok mati'], 'tanpa kata pemicu');
        Queue::assertPushed(HandleWaAssistantMessage::class, fn ($j) => $j->groupJid === self::CHAT && $j->sender === self::PHONE);
        $this->assertQueued(true, ['text' => '', 'message_type' => 'image'], 'bukti transfer');
        Queue::assertPushed(HandleWaAssistantMessage::class, fn ($j) => $j->text === '[melampirkan foto]');

        $this->assertQueued(false, ['text' => '', 'message_type' => 'sticker'], 'stiker');
        $this->assertQueued(false, ['text' => 'halo', 'timestamp' => now()->subHour()->toIso8601String()], 'pesan lama setelah WA tersambung lagi');
        $this->assertQueued(false, ['text' => 'halo'], 'tanpa token', token: false);
        $this->assertQueued(false, ['text' => 'halo min', 'sender_phone' => '6285000000000'], 'nomor tidak terdaftar');
        $this->assertDatabaseCount('wa_inbox', 6);

        $this->assertQueued(true, ['text' => 'halo', 'message_id' => 'SAMA'], 'pertama');
        $this->assertQueued(false, ['text' => 'halo', 'message_id' => 'SAMA'], 'pesan yang sama dua kali');
        $this->assertQueued(true, ['text' => 'halo', 'raw_jid' => self::STAFF], 'JID grup di japri diganti nomornya');
        Queue::assertPushed(HandleWaAssistantMessage::class, fn ($j) => $j->groupJid === self::PHONE.'@s.whatsapp.net');

        app(SnetSettings::class)->put('pppoe', ['ai_self_service' => '0']);
        $this->assertQueued(false, ['text' => 'halo'], 'dimatikan di pengaturan');
    }

    public function test_ai_stays_quiet_while_admin_is_replying(): void
    {
        Queue::fake();
        $this->assertQueued(false, ['from_me' => true, 'text' => 'Siap pak, saya cek'], 'balasan admin dari HP');
        $this->assertQueued(false, ['text' => 'makasih min'], 'AI diam');
        $this->assertQueued(true, ['text' => '/ai cek tagihan'], 'tetap bisa dipanggil sengaja');
        $this->travel(31)->minutes();
        $this->assertQueued(true, ['text' => 'halo'], 'aktif lagi');

        // Balasan dari halaman WhatsApp di aplikasi, dengan format nomor 08xx.
        Http::fake(['*' => Http::response(['success' => true])]);
        WhatsAppAssistant::pauseFor('081234567890');
        $this->assertQueued(false, ['text' => 'halo'], 'AI diam');
    }

    public function test_customer_sees_own_bills_and_isolation_only(): void
    {
        $this->travelTo('2026-12-24 10:00');
        $this->budi->forceFill(['status' => 'isolated', 'isolated_at' => '2026-12-14 01:00', 'isolated_reason' => 'Auto-isolir: Menunggak tagihan bulan 12/2026 (Terlambat 3 hari)',
            'monthly_price' => 150000, 'is_free' => false, 'due_day' => 10, 'created_at' => '2026-01-01'])->save();
        $ctx = ['group' => self::CHAT, 'sender' => self::PHONE, 'scope' => 'self', 'customer_ids' => [$this->budi->id]];
        $tools = app(AssistantTools::class);

        $r = $tools->call('tagihan_dan_isolir', ['id' => $this->budi->id], $ctx);
        $this->assertTrue($r['terisolir']);
        $this->assertSame('Menunggak tagihan bulan 12/2026 (Terlambat 3 hari)', $r['isolir']['sebab']);
        $this->assertContains(150000, array_column($r['belum_dibayar'], 'nominal'));
        $this->assertStringContainsString('/portal/login', $r['cara_bayar']);

        $this->budi->forceFill(['isolated_reason' => 'Manual oleh Musawir'])->save();
        $this->assertStringNotContainsString('Musawir', json_encode($tools->call('tagihan_dan_isolir', ['id' => $this->budi->id], $ctx)));

        $this->assertArrayNotHasKey('belum_dibayar', $tools->call('tagihan_dan_isolir', ['id' => $this->siti->id], $ctx));
        $this->assertSame(['error' => 'Tidak diizinkan di chat ini.'], $tools->call('tagihan_dan_isolir', ['id' => $this->budi->id], ['scope' => 'check'] + $ctx), 'tagihan tidak dibuka di grup');
    }

    public function test_unregistered_number_gets_short_answer_without_ai(): void
    {
        Queue::fake();
        Http::fake();
        for ($i = 0; $i < 3; $i++) {
            $this->private(['sender_phone' => '6285000000000', 'message_id' => "U{$i}"])->assertJson(['queued' => 'assistant']);
        }
        $this->private(['sender_phone' => '6285000000000'])->assertJsonMissing(['queued' => 'assistant']);
        // 9 digit terakhir sama saja tidak cukup.
        $this->assertStringContainsString('belum terdaftar', $this->say(self::CHAT, '60'.substr(self::PHONE, 2), 'ganti kode wifi'));
        Http::assertNothingSent();
    }

    public function test_reply_goes_to_the_phone_number_and_yes_works_even_when_paused(): void
    {
        $this->fakeAi(['usul_ganti_wifi', ['id' => $this->budi->id, 'password_baru' => 'kodebaru123']], 'Siap.');
        $assistant = app(WhatsAppAssistant::class);
        (new HandleWaAssistantMessage(self::CHAT, self::PHONE, 'Budi', 'ganti sandi wifi jadi kodebaru123', 'M1'))->handle($assistant, app(WaServiceClient::class));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/api/send') && $r['phone'] === self::PHONE);

        WhatsAppAssistant::pauseFor(self::PHONE);
        $this->assertTrue($assistant->acceptsPrivate(self::CHAT, self::PHONE, 'ya'), 'usulan yang menunggu tetap bisa dikonfirmasi');
        $this->say(self::CHAT, self::PHONE, 'batal');
        $this->assertFalse($assistant->acceptsPrivate(self::CHAT, self::PHONE, 'ya'));
    }

    public function test_one_sender_cannot_use_up_the_daily_ai_quota(): void
    {
        $this->fakeAi(...array_fill(0, 40, 'ok'));
        for ($i = 0; $i < 40; $i++) {
            $this->travel(10)->seconds();
            $this->assertSame('ok', $this->say(self::CHECK, '6281', '/ai siapa yang putus'));
        }
        $this->travel(10)->seconds();
        $this->assertStringContainsString('Batas pertanyaan', $this->say(self::CHECK, '6281', '/ai siapa yang putus'));
    }

    public function test_settings_page_marks_check_group_with_least_privilege(): void
    {
        Http::fake(['*/api/groups' => Http::response(['groups' => [['jid' => self::STAFF, 'subject' => 'Teknisi'], ['jid' => self::CHECK, 'subject' => 'PELANGGAN RUMAHAN']]])]);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->get('/whatsapp/asisten-ai')->assertOk()->assertSee('PELANGGAN RUMAHAN')->assertSee('Cek saja');
        $this->actingAs($admin)->put('/whatsapp/asisten-ai', ['ai_trigger' => '/ai', 'ai_groups' => [self::STAFF, self::CHECK], 'ai_check_groups' => [self::CHECK], 'ai_self_service' => 0, 'ai_ookla_server' => '23158'])->assertSessionHasNoErrors();

        $this->assertSame('23158', app(SnetSettings::class)->get('pppoe', 'ai_ookla_server'));
        $a = app(WhatsAppAssistant::class);
        $this->assertSame([[self::STAFF], [self::CHECK], false], [$a->groups(), $a->checkGroups(), $a->selfServiceEnabled()]);
    }
}
