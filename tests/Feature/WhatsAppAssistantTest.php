<?php

namespace Tests\Feature;

use App\Http\Controllers\WaInboxWebhookController;
use App\Jobs\HandleWaAssistantMessage;
use App\Models\GenieAcsSetting;
use App\Models\OntDevice;
use App\Models\PppoeCustomer;
use App\Models\Router;
use App\Models\User;
use App\Services\Ai\AssistantTools;
use App\Services\Ai\GroqClient;
use App\Services\Ai\WhatsAppAssistant;
use App\Services\Mikrotik\MikrotikConnector;
use App\Services\Pppoe\OntWifiService;
use App\Services\Settings\SnetSettings;
use App\Services\WhatsApp\WaServiceClient;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Support\FakeMikrotik;
use Tests\TestCase;

class WhatsAppAssistantTest extends TestCase
{
    use RefreshDatabase;

    private const GROUP = '120363000000000001@g.us';

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(MikrotikConnector::class, new FakeMikrotik);
        app(SnetSettings::class)->put('pppoe', [
            'ai_enabled' => '1', 'ai_groq_key' => 'gsk_TESTKEY', 'ai_groq_model' => 'openai/gpt-oss-120b', 'ai_trigger' => '/ai',
            'ai_groups' => json_encode([self::GROUP]), 'ai_admin_numbers' => '',
        ]);
    }

    /** Groq palsu: tiap panggilan chat/completions mengambil balasan berikutnya (parts: text / functionCall) dari antrean. */
    private function fakeAi(array ...$replies): void
    {
        $seq = Http::sequence();
        foreach ($replies as $i => $parts) {
            $text = implode("\n", array_column($parts, 'text'));
            $calls = array_map(fn ($p, $j) => ['id' => "call_{$i}_{$j}", 'type' => 'function', 'function' => [
                'name' => $p['functionCall']['name'], 'arguments' => json_encode((object) ($p['functionCall']['args'] ?? [])),
            ]], $fc = array_values(array_filter($parts, fn ($p) => isset($p['functionCall']))), array_keys($fc));
            $seq->push(['choices' => [['message' => array_filter(['role' => 'assistant', 'content' => $text ?: null, 'tool_calls' => $calls ?: null])]]]);
        }
        Http::fake([GroqClient::BASE.'/chat/completions' => $seq, '*' => Http::response(['success' => true])]);
    }

    private function webhook(array $data, array $server = [])
    {
        return $this->withServerVariables($server)->postJson('/webhooks/wa-inbox', $data + [
            'sender_phone' => '6281234567890', 'sender_name' => 'Teknisi A', 'is_group' => true, 'group_jid' => self::GROUP, 'text' => '/ai cek budi',
        ]);
    }

    public function test_only_marked_group_with_trigger_reaches_the_assistant(): void
    {
        Queue::fake();
        $this->webhook([])->assertOk()->assertJson(['queued' => 'assistant']);
        $this->webhook(['group_jid' => '999@g.us'])->assertJson(['skipped' => 'group']);
        $this->webhook(['text' => 'halo semua, ada yang lihat budi?'])->assertJson(['skipped' => 'group']);
        $this->webhook(['text' => '/aiku cek'])->assertJson(['skipped' => 'group']);
        $this->webhook(['from_me' => true])->assertJson(['skipped' => 'group']);
        Queue::assertPushed(HandleWaAssistantMessage::class, 1);
        Queue::assertPushed(HandleWaAssistantMessage::class, fn ($job) => $job->groupJid === self::GROUP && $job->sender === '6281234567890');

        // Dari IP publik (wa-service lewat domain): wajib token.
        $this->webhook([], ['REMOTE_ADDR' => '203.0.113.5'])->assertForbidden();
        $this->withHeader('X-Webhook-Token', WaInboxWebhookController::token())->webhook([], ['REMOTE_ADDR' => '203.0.113.5'])->assertOk();

        app(SnetSettings::class)->put('pppoe', ['ai_enabled' => '0']);
        $this->webhook([])->assertJson(['skipped' => 'group']);
    }

    public function test_assistant_uses_tools_and_never_sends_passwords_to_ai(): void
    {
        $router = Router::factory()->create();
        PppoeCustomer::factory()->for($router)->create(['full_name' => 'Budi Santoso', 'pppoe_username' => 'budi@snet', 'ont_wifi_pass' => 'rahasia-wifi-lama']);
        $this->fakeAi(
            [['functionCall' => ['name' => 'cari_pelanggan', 'args' => ['kata_kunci' => 'budi']]]],
            [['text' => '*Budi Santoso* (budi@snet) sedang offline.']],
        );

        $reply = app(WhatsAppAssistant::class)->handle(self::GROUP, '6281', 'Teknisi A', '/ai cek budi');

        $this->assertSame('*Budi Santoso* (budi@snet) sedang offline.', $reply);
        $sent = collect(Http::recorded())->map(fn ($r) => $r[0])->filter(fn (Request $r) => str_contains($r->url(), 'chat/completions'));
        $this->assertCount(2, $sent);
        $this->assertSame('Bearer gsk_TESTKEY', $sent->first()->header('Authorization')[0]);
        $this->assertStringContainsString('budi@snet', json_encode($sent->last()->data()), 'hasil alat dikirim balik ke model');
        $this->assertStringNotContainsString('rahasia-wifi-lama', json_encode($sent->map->data()));
    }

    public function test_wifi_change_needs_confirmation_code_and_admin_number(): void
    {
        $router = Router::factory()->create();
        $c = PppoeCustomer::factory()->for($router)->create(['full_name' => 'Siti', 'ont_sn' => 'ZTEGC1234567']);
        $this->fakeAi(
            [['functionCall' => ['name' => 'usul_ganti_wifi', 'args' => ['id' => $c->id, 'password_baru' => 'wifibaru123']]]],
            [['text' => 'Siap, saya siapkan perubahan WiFi Siti.']],
        );
        $assistant = app(WhatsAppAssistant::class);
        $reply = $assistant->handle(self::GROUP, '6281', 'Teknisi A', '/ai ganti password wifi siti jadi wifibaru123');

        $this->assertMatchesRegularExpression('/\/ai ya (\d{4})/', $reply);
        $this->assertStringContainsString('wi*******23', $reply, 'password ditampilkan tersamar');
        preg_match('/\/ai ya (\d{4})/', $reply, $m);

        // Hanya nomor admin yang boleh konfirmasi bila daftar admin diisi.
        app(SnetSettings::class)->put('pppoe', ['ai_admin_numbers' => '6289999']);
        $this->assertStringContainsString('tidak termasuk admin', app(WhatsAppAssistant::class)->handle(self::GROUP, '6281', 'Teknisi A', "/ai ya {$m[1]}"));

        $this->mock(OntWifiService::class, fn ($mock) => $mock->shouldReceive('change')->once()
            ->withArgs(fn ($customer, $ssid, $password) => $customer->is($c) && $ssid === null && $password === 'wifibaru123')->andReturn('WiFi berhasil diperbarui.'));
        $ok = app(WhatsAppAssistant::class)->handle(self::GROUP, '62-8999-9', 'Admin', "/ai ya {$m[1]}");
        $this->assertSame('✅ Siti: WiFi berhasil diperbarui.', $ok);

        // Kode sekali pakai & hanya berlaku di grup asalnya.
        $this->assertStringContainsString('tidak ditemukan', app(WhatsAppAssistant::class)->handle(self::GROUP, '6289999', 'Admin', "/ai ya {$m[1]}"));
        $this->assertDatabaseHas('audit_logs', ['action' => 'ai.wifi_changed']);
    }

    public function test_settings_page_saves_encrypted_key_and_marked_groups(): void
    {
        Http::fake(['*/api/groups' => Http::response(['groups' => [['jid' => self::GROUP, 'subject' => 'Teknisi S.NET'], ['jid' => '2@g.us', 'subject' => 'Keluarga']]])]);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get('/whatsapp/asisten-ai')->assertOk()->assertSee('Teknisi S.NET')->assertSee('Keluarga')->assertDontSee('gsk_TESTKEY');
        $this->actingAs($admin)->put('/whatsapp/asisten-ai', ['ai_enabled' => 1, 'ai_groq_key' => 'gsk_BARU', 'ai_groq_model' => 'llama-3.3-70b-versatile', 'ai_trigger' => '/Bot', 'ai_groups' => ['2@g.us'], 'ai_admin_numbers' => '0812-111, 62813'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $s = app(SnetSettings::class);
        $this->assertSame('gsk_BARU', $s->secret('pppoe', 'ai_groq_key'));
        $this->assertNotSame('gsk_BARU', $s->get('pppoe', 'ai_groq_key'), 'key disimpan terenkripsi');
        $this->assertSame('llama-3.3-70b-versatile', $s->get('pppoe', 'ai_groq_model'));
        $assistant = app(WhatsAppAssistant::class);
        $this->assertSame(['2@g.us'], $assistant->groups());
        $this->assertSame('/bot', $assistant->trigger());
        $this->assertSame(['0812111', '62813'], $assistant->adminNumbers());

        // Spasi di ujung key dibuang; centang "hapus" menghapus key.
        $this->actingAs($admin)->put('/whatsapp/asisten-ai', ['ai_groq_key' => '  gsk_Test-123 ', 'ai_trigger' => '/ai'])->assertSessionHasNoErrors();
        $this->assertSame('gsk_Test-123', app(SnetSettings::class)->secret('pppoe', 'ai_groq_key'));
        $this->actingAs($admin)->put('/whatsapp/asisten-ai', ['remove_groq_key' => 1, 'ai_trigger' => '/ai'])->assertSessionHasNoErrors();
        $this->assertFalse(app(WhatsAppAssistant::class)->hasKey('groq'));

        $this->actingAs(User::factory()->teknisi()->create())->get('/whatsapp/asisten-ai')->assertForbidden();
    }

    public function test_retired_model_switches_to_best_available_model_automatically(): void
    {
        app(SnetSettings::class)->put('pppoe', ['ai_groq_model' => 'llama3-70b-8192']);
        Http::fake([
            GroqClient::BASE.'/models' => Http::response(['data' => [['id' => 'openai/gpt-oss-120b'], ['id' => 'whisper-large-v3']]]),
            GroqClient::BASE.'/chat/completions' => fn (Request $r) => $r['model'] === 'llama3-70b-8192'
                ? Http::response(['error' => ['message' => 'The model has been decommissioned.', 'code' => 'model_decommissioned']], 400)
                : Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Jaringan normal.']]]]),
        ]);

        $reply = app(WhatsAppAssistant::class)->handle(self::GROUP, '6281', 'Teknisi A', '/ai ringkasan');

        $this->assertSame('Jaringan normal.', $reply);
        $this->assertSame('openai/gpt-oss-120b', app(SnetSettings::class)->get('pppoe', 'ai_groq_model'), 'model baru disimpan');
        $this->assertDatabaseHas('audit_logs', ['action' => 'ai.model_switched']);
    }

    /** @return array{0: array<string, mixed>, 1: PromiseInterface, 2: PromiseInterface} */
    private function busySetup(): array
    {
        Sleep::fake();

        return [
            ['choices' => [['message' => ['role' => 'assistant', 'content' => 'Beres.']]]],
            Http::response(['error' => ['message' => 'Rate limit reached.']], 429),
            Http::response(['data' => [['id' => 'openai/gpt-oss-120b'], ['id' => 'llama-3.3-70b-versatile']]]),
        ];
    }

    public function test_busy_model_is_retried_without_switching(): void
    {
        [$ok, $busy] = $this->busySetup();
        Http::fake([GroqClient::BASE.'/chat/completions' => Http::sequence()->pushResponse($busy)->push($ok)]);

        $this->assertSame('Beres.', app(WhatsAppAssistant::class)->handle(self::GROUP, '6281', 'A', '/ai ringkasan'));
        Sleep::assertSleptTimes(2); // 0 ms lalu 1 dtk
    }

    public function test_still_busy_model_uses_fallback_for_this_command_only(): void
    {
        [$ok, $busy, $models] = $this->busySetup();
        Http::fake([
            GroqClient::BASE.'/models' => $models,
            GroqClient::BASE.'/chat/completions' => fn (Request $r) => $r['model'] === 'openai/gpt-oss-120b' ? $busy : Http::response($ok),
        ]);

        $this->assertSame('Beres.', app(WhatsAppAssistant::class)->handle(self::GROUP, '6281', 'A', '/ai ringkasan'));
        $this->assertSame('openai/gpt-oss-120b', app(SnetSettings::class)->get('pppoe', 'ai_groq_model'), 'model utama tidak diubah');
    }

    public function test_everything_busy_gives_friendly_try_later_message(): void
    {
        [, $busy, $models] = $this->busySetup();
        Http::fake([GroqClient::BASE.'/models' => $models, GroqClient::BASE.'/chat/completions' => $busy]);

        $this->assertSame('⏳ Server AI sedang sibuk. Coba kirim perintahnya lagi 1-2 menit lagi.', app(WhatsAppAssistant::class)->handle(self::GROUP, '6281', 'A', '/ai ringkasan'));
    }

    public function test_groq_provider_with_tool_call_round_trip(): void
    {
        $router = Router::factory()->create();
        PppoeCustomer::factory()->for($router)->create(['full_name' => 'Budi Santoso', 'pppoe_username' => 'budi@snet']);
        app(SnetSettings::class)->put('pppoe', ['ai_groq_key' => 'gsk_TEST']);
        Http::fake(['api.groq.com/openai/v1/chat/completions' => Http::sequence()
            ->push(['choices' => [['message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [
                ['id' => 'call_abc', 'type' => 'function', 'function' => ['name' => 'cari_pelanggan', 'arguments' => '{"kata_kunci":"budi"}']],
            ]], 'finish_reason' => 'tool_calls']]])
            ->push(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Budi Santoso ditemukan.'], 'finish_reason' => 'stop']]]),
        ]);

        $assistant = app(WhatsAppAssistant::class);
        $this->assertTrue($assistant->enabled(), 'aktif cukup dengan key Groq');
        $this->assertSame('Budi Santoso ditemukan.', $assistant->handle(self::GROUP, '6281', 'A', '/ai cek budi'));

        $sent = collect(Http::recorded())->map(fn ($r) => $r[0])->filter(fn (Request $r) => str_contains($r->url(), 'groq'))->values();
        $this->assertSame('Bearer gsk_TEST', $sent[0]->header('Authorization')[0]);
        $this->assertSame('openai/gpt-oss-120b', $sent[0]['model']);
        $this->assertSame('object', $sent[0]['tools'][0]['function']['parameters']['type'], 'skema alat diubah ke JSON Schema');
        $second = $sent[1]['messages'];
        $this->assertSame('assistant', $second[2]['role']);
        $this->assertSame('call_abc', $second[2]['tool_calls'][0]['id']);
        $this->assertSame(['role' => 'tool', 'tool_call_id' => 'call_abc'], array_intersect_key($second[3], array_flip(['role', 'tool_call_id'])));
        $this->assertStringContainsString('budi@snet', $second[3]['content']);
    }

    public function test_job_shows_typing_then_replies_quoting_the_question(): void
    {
        $this->fakeAi([['text' => 'Saya Asisten AI S.NET.']]);
        Http::fake(['*/api/typing' => Http::response(['success' => true]), '*/api/send' => Http::response(['success' => true])]);

        (new HandleWaAssistantMessage(self::GROUP, '6281', 'Teknisi A', '/ai kamu siapa?', 'MSGID123', '6281@s.whatsapp.net'))
            ->handle(app(WhatsAppAssistant::class), app(WaServiceClient::class));

        $wa = collect(Http::recorded())->map(fn ($r) => $r[0])->filter(fn (Request $r) => str_contains($r->url(), '/api/'))->values();
        $this->assertStringEndsWith('/api/typing', $wa[0]->url(), 'mengetik dulu sebelum AI bekerja');
        $this->assertSame(['jid' => self::GROUP, 'state' => 'composing'], array_intersect_key($wa[0]->data(), array_flip(['jid', 'state'])));
        $send = $wa->last();
        $this->assertStringEndsWith('/api/send', $send->url());
        $this->assertSame([self::GROUP, 'Saya Asisten AI S.NET.', 'MSGID123', '6281@s.whatsapp.net', '/ai kamu siapa?'],
            [$send['phone'], $send['message'], $send['quoted_id'], $send['quoted_participant'], $send['quoted_text']]);

        // Model diberi tahu identitasnya sebagai Asisten AI S.NET milik perusahaan.
        $prompt = collect(Http::recorded())->map(fn ($r) => $r[0])->first(fn (Request $r) => str_contains($r->url(), 'chat/completions'))['messages'][0]['content'];
        $this->assertStringContainsString('Asisten AI S.NET', $prompt);
        $this->assertStringContainsString(config('snet.company'), $prompt);
    }

    public function test_webhook_passes_message_id_and_participant_for_quoting(): void
    {
        Queue::fake();
        $this->webhook(['message_id' => 'ABC', 'participant' => '6281234567890@s.whatsapp.net'])->assertOk();
        Queue::assertPushed(HandleWaAssistantMessage::class, fn ($job) => $job->messageId === 'ABC' && $job->participant === '6281234567890@s.whatsapp.net');
    }

    public function test_ont_tools_see_all_genieacs_onts_even_without_pppoe_customers(): void
    {
        $mk = fn (string $sn, ?int $minutesAgo, array $snap = []) => OntDevice::create([
            'genieacs_id' => "X-{$sn}", 'serial_number' => $sn, 'product_class' => 'F670', 'manufacturer' => 'ZTE',
            'last_inform_at' => $minutesAgo === null ? null : now()->subMinutes($minutesAgo), 'ip_address' => '10.20.30.1', 'parameters_snapshot' => $snap,
        ]);
        $mk('ZTEGD4CA5D6E', 1, ['rx' => '-26.98', 'acs_tag' => 'S.NET', 'ssid_24' => 'S.NET']);
        $mk('HWTC9C7E19F0', 2, ['rx' => '-29.5', 'acs_tag' => 'Warung Ani']);
        $mk('CDTCAF8D7514', 60, ['rx' => '-20']);
        $this->assertSame(0, PppoeCustomer::count(), 'tidak ada pelanggan PPPoE, tapi ONT ada');

        $tools = app(AssistantTools::class);
        $sum = $tools->call('ringkasan_ont', [], ['group' => self::GROUP, 'sender' => '1']);
        $this->assertSame([3, 2, 1, 1], [$sum['total'], $sum['online'], $sum['offline'], $sum['rx_buruk_jumlah']]);
        $this->assertSame('CDTCAF8D7514', $sum['ont_offline'][0]['sn']);
        $this->assertSame('Warung Ani', $sum['rx_buruk'][0]['nama_tag']);

        $found = $tools->call('cari_ont', ['kata_kunci' => 'warung'], ['group' => self::GROUP, 'sender' => '1']);
        $this->assertSame(1, $found['jumlah']);
        $this->assertTrue($found['ont'][0]['online']);
        // SN bentuk hex (label Huawei) menemukan ONT yang tersimpan sebagai HWTC….
        $this->assertSame(1, $tools->call('cari_ont', ['kata_kunci' => '485754439C7E19F0'], ['group' => self::GROUP, 'sender' => '1'])['jumlah']);

        $net = $tools->call('ringkasan_jaringan', [], ['group' => self::GROUP, 'sender' => '1']);
        $this->assertSame(['total' => 3, 'online' => 2, 'offline' => 1, 'rx_buruk_jumlah' => 1], $net['ont']);
    }

    public function test_markdown_from_model_is_converted_to_whatsapp_format(): void
    {
        $this->assertSame("*Ringkasan*\n• *Router*: TEST\n• *ONT online*: 37\nteks _miring_",
            WhatsAppAssistant::whatsappFormat("## Ringkasan\n- **Router**: TEST\n* **ONT online**: 37\nteks __miring__"));
    }

    public function test_admin_sees_wifi_password_added_by_app_never_sent_to_ai(): void
    {
        $router = Router::factory()->create();
        $c = PppoeCustomer::factory()->for($router)->create(['full_name' => 'Budi', 'ont_wifi_ssid' => 'S.NET - Budi', 'ont_wifi_pass' => 'RahasiaBudi99']);
        // 4 pertanyaan x (panggil alat lalu jawab) = 8 balasan AI, diantrekan sekaligus.
        $this->fakeAi(...array_merge(...array_fill(0, 4, [
            [['functionCall' => ['name' => 'lihat_password_wifi', 'args' => ['id' => $c->id]]]],
            [['text' => 'Ini data WiFi Budi.']],
        ])));
        $ask = fn (string $sender) => app(WhatsAppAssistant::class)->handle(self::GROUP, $sender, 'Admin', '/ai password wifi budi berapa?');

        $reply = $ask('6281');
        $this->assertStringContainsString("Ini data WiFi Budi.\n\n🔑 *WiFi Budi*\nNama WiFi: S.NET - Budi\nPassword: RahasiaBudi99", $reply);
        $toAi = collect(Http::recorded())->map(fn ($r) => $r[0])->filter(fn (Request $r) => str_contains($r->url(), 'generativelanguage'))->map->data();
        $this->assertStringNotContainsString('RahasiaBudi99', json_encode($toAi), 'password tidak pernah dikirim ke AI');
        $this->assertDatabaseHas('audit_logs', ['action' => 'ai.wifi_password_shown']);

        // Daftar admin diisi: nomor lain tidak dapat password.
        app(SnetSettings::class)->put('pppoe', ['ai_admin_numbers' => '6289999']);
        $this->assertStringNotContainsString('RahasiaBudi99', $ask('6281'));
        $this->assertStringContainsString('RahasiaBudi99', $ask('6289999'));

        // Saklar dimatikan: tidak ada yang dapat.
        app(SnetSettings::class)->put('pppoe', ['ai_show_wifi_pass' => '0']);
        $this->assertStringNotContainsString('RahasiaBudi99', $ask('6289999'));
    }

    public function test_system_check_reports_offline_router_acs_wa_and_failed_config(): void
    {
        Router::factory()->create(['name' => 'MT-MATI', 'status' => 'active', 'is_online' => false, 'last_checked_at' => now(), 'last_error' => 'timeout']);
        GenieAcsSetting::create(['name' => 'ACS-1', 'nbi_url' => 'http://acs.test:7557', 'is_active' => true]);
        Http::fake(['acs.test:7557/*' => Http::response('down', 500), '*/api/status' => Http::response(['status' => 'disconnected'])]);

        $r = app(AssistantTools::class)->call('cek_kesalahan_sistem', [], ['group' => self::GROUP, 'sender' => '1']);
        $joined = implode(' | ', $r['masalah']);
        $this->assertStringContainsString('Router MT-MATI offline: timeout', $joined);
        $this->assertStringContainsString('GenieACS ACS-1', $joined);
        $this->assertStringContainsString('WhatsApp gateway: disconnected', $joined);
        $this->assertFalse($r['genieacs'][0]['ok']);
    }

    public function test_add_customer_from_whatsapp_after_confirmation(): void
    {
        $fake = app(MikrotikConnector::class);
        $router = Router::factory()->create(['name' => 'MT-PUSAT', 'status' => 'active']);
        User::factory()->admin()->create();

        // Paket diambil langsung dari MikroTik (bukan dari pelanggan yang sudah ada).
        $pk = app(AssistantTools::class)->call('daftar_router_dan_paket', [], ['group' => self::GROUP, 'sender' => '1']);
        $this->assertSame(['default', '10Mbps'], $pk['router'][0]['paket_pppoe'], 'profil isolir tidak ditawarkan');
        $bad = app(AssistantTools::class)->call('usul_tambah_pelanggan', ['nama' => 'Andi', 'paket' => '50Mbps', 'harga' => 1], ['group' => self::GROUP, 'sender' => '1']);
        $this->assertSame('Paket "50Mbps" tidak ada di MikroTik MT-PUSAT. Paket tersedia: default, 10Mbps.', $bad['error']);
        // Router tidak terhubung: paket tidak bisa dicek → usulan ditolak, bukan menerima paket karangan.
        $fake->offline = true;
        $down = app(AssistantTools::class)->call('usul_tambah_pelanggan', ['nama' => 'Andi', 'paket' => '10Mbps', 'harga' => 1], ['group' => self::GROUP, 'sender' => '1']);
        $this->assertStringContainsString('tidak bisa dibaca', $down['error']);
        $fake->offline = false;
        $this->fakeAi(
            [['functionCall' => ['name' => 'usul_tambah_pelanggan', 'args' => ['nama' => 'Siti Aminah', 'paket' => '10 mbps', 'harga' => 150000, 'jatuh_tempo' => 5, 'password_wifi' => 'wifisiti99']]]],
            [['text' => 'Siap, usulan pelanggan baru sudah saya buat.']],
        );

        $reply = app(WhatsAppAssistant::class)->handle(self::GROUP, '6281', 'Admin', '/ai tambah pelanggan Siti Aminah paket 10Mbps 150rb jatuh tempo 5');
        $this->assertStringContainsString('Username PPPoE: sitiaminah@snet', $reply);
        $this->assertStringContainsString('Rp 150.000/bln', $reply);
        $this->assertStringNotContainsString('wifisiti99', $reply);
        $this->assertSame(0, PppoeCustomer::count(), 'belum dibuat sebelum konfirmasi');
        preg_match('/\/ai ya (\d{4})/', $reply, $m);

        $ok = app(WhatsAppAssistant::class)->handle(self::GROUP, '6281', 'Admin', "/ai ya {$m[1]}");
        $this->assertStringStartsWith('✅ Pelanggan Siti Aminah ditambahkan (user: sitiaminah@snet).', $ok);
        $c = PppoeCustomer::where('pppoe_username', 'sitiaminah@snet')->firstOrFail();
        $this->assertSame([$router->id, '10Mbps', 150000, 5, 'wifisiti99'], [$c->router_id, $c->profile, (int) $c->monthly_price, (int) $c->due_day, $c->ont_wifi_pass]);
        $this->assertArrayHasKey('sitiaminah@snet', $fake->secrets, 'secret MikroTik dibuat');
        $this->assertDatabaseHas('audit_logs', ['action' => 'ai.action_confirmed']);
    }

    public function test_add_customer_proposal_asks_for_missing_router_when_several(): void
    {
        Router::factory()->create(['name' => 'Cabang A', 'status' => 'active']);
        Router::factory()->create(['name' => 'Cabang B', 'status' => 'active']);
        $r = app(AssistantTools::class)->call('usul_tambah_pelanggan', ['nama' => 'Budi', 'paket' => '10M', 'harga' => 100000], ['group' => self::GROUP, 'sender' => '1']);
        $this->assertSame('Router/cabang belum jelas. Pilihan: Cabang A, Cabang B.', $r['error']);
        $ok = app(AssistantTools::class)->call('usul_tambah_pelanggan', ['nama' => 'Budi', 'paket' => '10mbps', 'harga' => '350rb', 'router' => 'cabang b'], ['group' => self::GROUP, 'sender' => '1']);
        $this->assertTrue($ok['usulan_dibuat']);
        $this->assertStringContainsString('Paket: 10Mbps · Rp 350.000/bln', $ok['ringkasan'], 'paket dicek ke MikroTik router itu & harga "350rb" dipahami');
    }

    public function test_sn_check_explains_not_found_offline_online_and_already_used(): void
    {
        GenieAcsSetting::create(['name' => 'ACS-1', 'nbi_url' => 'http://acs.test:7557', 'is_active' => true]);
        $doc = fn (string $sn, int $minutesAgo) => ['_id' => "X-{$sn}", '_deviceId' => ['_SerialNumber' => $sn, '_Manufacturer' => 'ZTE', '_ProductClass' => 'F670L', '_OUI' => 'X'], '_lastInform' => now()->subMinutes($minutesAgo)->toIso8601String()];
        Http::fake(function (Request $r) use ($doc) {
            $q = urldecode($r->url());

            return Http::response(match (true) {
                str_contains($q, 'ZTEGONLINE01') => [$doc('ZTEGONLINE01', 1)],
                str_contains($q, 'ZTEGOFFLINE1') => [$doc('ZTEGOFFLINE1', 120)],
                default => [],
            });
        });
        PppoeCustomer::factory()->for(Router::factory()->create())->create(['full_name' => 'Pak Lama', 'ont_sn' => 'ZTEGONLINE01']);
        $tools = app(AssistantTools::class);
        $ctx = ['group' => self::GROUP, 'sender' => '1'];

        $this->assertSame('tidak_ditemukan', $tools->call('cek_sn_ont', ['sn' => 'ZTEG00000000'], $ctx)['status']);
        $off = $tools->call('cek_sn_ont', ['sn' => 'ztegoffline1'], $ctx);
        $this->assertSame('offline', $off['status']);
        $this->assertStringContainsString('lampu PON', $off['saran']);
        $on = $tools->call('cek_sn_ont', ['sn' => 'ZTEG ONLINE01'], $ctx);
        $this->assertSame(['online', 'ZTE F670L', 'ACS-1'], [$on['status'], $on['model'], $on['server_genieacs']]);
        $this->assertStringContainsString('Pak Lama', $on['sudah_dipakai']);
        $this->assertSame(Router::where('status', 'active')->pluck('name')->sort()->values()->all(), array_column($on['pilihan_router_dan_paket']['router'], 'nama'), 'pilihan router asli ikut hasil cek SN');
        $this->assertNull($off['pilihan_router_dan_paket']);
        $this->assertTrue($tools->flowActive, 'cek SN memulai alur tambah pelanggan');
    }

    public function test_add_flow_continues_without_trigger_and_remembers_conversation(): void
    {
        Queue::fake();
        $this->fakeAi(
            [['functionCall' => ['name' => 'cek_sn_ont', 'args' => ['sn' => 'ZTEG00000000']]]],
            [['text' => 'SN tidak ditemukan. Benar ONT ini?']],
            [['text' => 'Pilih jenis: 1. Voucher/Hotspot atau 2. Rumahan.']],
        );
        Http::fake(['*/devices/*' => Http::response([])]);
        $a = app(WhatsAppAssistant::class);
        $a->handle(self::GROUP, '6281', 'Teknisi A', '/ai tambah pelanggan ZTEG00000000');

        // Balasan berikutnya dari pengirim yang sama tanpa "/ai" diterima; pengirim lain tidak.
        $this->assertTrue(app(WhatsAppAssistant::class)->accepts(self::GROUP, 'ya benar', '6281'));
        $this->assertFalse(app(WhatsAppAssistant::class)->accepts(self::GROUP, 'ya benar', '6289'));
        $this->webhook(['text' => 'ya benar', 'sender_phone' => '6281'])->assertJson(['queued' => 'assistant']);

        app(WhatsAppAssistant::class)->handle(self::GROUP, '6281', 'Teknisi A', 'ya benar');
        $last = collect(Http::recorded())->map(fn ($r) => $r[0])->filter(fn (Request $r) => str_contains($r->url(), 'chat/completions'))->last();
        $texts = collect($last['messages'])->pluck('content')->filter(fn ($c) => is_string($c))->implode(' | ');
        $this->assertStringContainsString('tambah pelanggan ZTEG00000000', $texts, 'riwayat percakapan ikut dikirim');
        $this->assertStringContainsString('ya benar', $texts);

        $this->assertSame('Alur tambah pelanggan dibatalkan.', app(WhatsAppAssistant::class)->handle(self::GROUP, '6281', 'Teknisi A', 'batal'));
        $this->assertFalse(app(WhatsAppAssistant::class)->inFlow(self::GROUP, '6281'));
    }

    public function test_photo_of_barcode_is_downloaded_and_sent_to_ai(): void
    {
        Http::fake(['*/api/media' => Http::response(['success' => true, 'mimetype' => 'image/jpeg', 'base64' => base64_encode('JPEGDATA'),
            'codes' => [['format' => 'QRCode', 'text' => 'SN:ZTEGC1234567;MAC:AA:BB']]]),
            GroqClient::BASE.'/models' => Http::response(['data' => [['id' => 'meta-llama/llama-4-scout-17b-16e-instruct']]])]);
        $this->fakeAi([['text' => 'SN terbaca: HWTC79FC699D']]);

        (new HandleWaAssistantMessage(self::GROUP, '6281', 'A', '/ai cek sn ini', 'IMG1', '', true))
            ->handle(app(WhatsAppAssistant::class), app(WaServiceClient::class));

        $chat = collect(Http::recorded())->map(fn ($r) => $r[0])->first(fn (Request $r) => str_contains($r->url(), 'chat/completions'));
        $content = json_encode(collect($chat['messages'])->last()['content']);
        $this->assertStringNotContainsString(base64_encode('JPEGDATA'), $content, 'QR sudah terbaca: foto tidak perlu dikirim ke AI');
        $this->assertSame('openai/gpt-oss-120b', $chat['model'], 'cukup model teks');
        $this->assertStringContainsString('Kode terbaca otomatis dari foto (akurat): QRCode: SN:ZTEGC1234567;MAC:AA:BB', $content, 'hasil pembaca QR diberikan ke AI');
    }

    public function test_delete_customer_only_after_confirmation(): void
    {
        $fake = app(MikrotikConnector::class);
        $router = Router::factory()->create();
        User::factory()->admin()->create();
        $c = PppoeCustomer::factory()->for($router)->create(['full_name' => 'Budi Hapus', 'pppoe_username' => 'budihapus@snet']);
        $fake->secrets['budihapus@snet'] = ['name' => 'budihapus@snet'];

        $tools = app(AssistantTools::class);
        $r = $tools->call('usul_hapus_pelanggan', ['id' => $c->id], ['group' => self::GROUP, 'sender' => '1']);
        $this->assertStringContainsString('HAPUS pelanggan *Budi Hapus*', $r['ringkasan']);
        $this->assertModelExists($c);

        $ok = app(WhatsAppAssistant::class)->handle(self::GROUP, '1', 'Admin', '/ai ya '.$tools->proposals[0]['code']);
        $this->assertStringStartsWith('✅ Pelanggan Budi Hapus (budihapus@snet) dihapus', $ok);
        $this->assertModelMissing($c);
        $this->assertArrayNotHasKey('budihapus@snet', $fake->secrets);
    }

    public function test_groq_uses_vision_model_for_photos(): void
    {
        $photo = ['mime' => 'image/jpeg', 'data' => base64_encode('QR')];

        // 1) Groq punya model vision → dipakai untuk pesan berfoto.
        Http::fake([
            'api.groq.com/openai/v1/models' => Http::response(['data' => [['id' => 'openai/gpt-oss-120b'], ['id' => 'meta-llama/llama-4-scout-17b-16e-instruct']]]),
            'api.groq.com/openai/v1/chat/completions' => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'SN: ZTEGC1234567']]]]),
        ]);
        $this->assertSame('SN: ZTEGC1234567', app(WhatsAppAssistant::class)->handle(self::GROUP, '6281', 'A', '/ai baca sn', $photo));
        $chat = collect(Http::recorded())->map(fn ($r) => $r[0])->first(fn (Request $r) => str_contains($r->url(), 'chat/completions'));
        $this->assertSame('meta-llama/llama-4-scout-17b-16e-instruct', $chat['model']);
    }

    public function test_photo_without_working_vision_model_continues_as_text(): void
    {
        Sleep::fake();
        Http::fake([
            GroqClient::BASE.'/models' => Http::response(['data' => [['id' => 'openai/gpt-oss-120b'], ['id' => 'meta-llama/llama-4-scout-17b-16e-instruct']]]),
            GroqClient::BASE.'/chat/completions' => fn (Request $r) => str_contains($r['model'], 'scout')
                ? Http::response(['error' => ['message' => 'Request too large']], 413)
                : Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Foto belum terbaca, ketik SN ONT-nya ya.']]]]),
        ]);

        $this->assertSame('Foto belum terbaca, ketik SN ONT-nya ya.', app(WhatsAppAssistant::class)->handle(self::GROUP, '6281', 'A', '/ai baca sn', ['mime' => 'image/jpeg', 'data' => 'AAA']));
        $text = collect(Http::recorded())->map(fn ($r) => $r[0])->filter(fn (Request $r) => str_contains($r->url(), 'chat/completions'))->last();
        $this->assertSame('openai/gpt-oss-120b', $text['model']);
        $this->assertStringContainsString('tidak bisa dibaca model AI', json_encode($text['messages']));
        $this->assertStringNotContainsString('image_url', json_encode($text['messages']));
    }
}
