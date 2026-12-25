<?php

namespace Tests\Feature;

use App\Http\Controllers\WaInboxWebhookController;
use App\Jobs\HandleWaAssistantMessage;
use App\Models\HotspotProfile;
use App\Models\OntDevice;
use App\Models\PppoeCustomer;
use App\Models\Router;
use App\Models\User;
use App\Models\Voucher;
use App\Services\Ai\AiNews;
use App\Services\Ai\AssistantTools;
use App\Services\Ai\GroqClient;
use App\Services\Ai\WhatsAppAssistant;
use App\Services\Mikrotik\MikrotikConnector;
use App\Services\ONT\OntClientService;
use App\Services\Settings\SnetSettings;
use App\Services\WhatsApp\WaServiceClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\FakeMikrotik;
use Tests\TestCase;

/** Grup reseller: "cek KODE" dijawab dari database tanpa AI, dan tidak ada kemampuan lain. */
class ResellerVoucherCheckTest extends TestCase
{
    use RefreshDatabase;

    private const RESELLER = '120363000000000011@g.us';

    private const RESELLER_2 = '120363000000000012@g.us';

    private HotspotProfile $profile;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        // Tanpa API key Groq: cek voucher tetap jalan.
        app(SnetSettings::class)->put('pppoe', ['ai_enabled' => '1', 'ai_trigger' => '/ai', 'ai_reseller_groups' => json_encode([self::RESELLER, self::RESELLER_2])]);
        $this->profile = HotspotProfile::create(['name' => '1HARI', 'display_name' => '1 Hari', 'validity_value' => 1, 'validity_unit' => 'days', 'duration_value' => 10, 'duration_unit' => 'hours', 'price' => 5000, 'include_in_sales' => true, 'is_active' => true]);
    }

    /** @param  array<string, mixed>  $data */
    private function voucher(string $code, array $data = []): Voucher
    {
        return Voucher::create($data + ['username' => $code, 'password' => 'rahasia-'.$code, 'profile_id' => $this->profile->id, 'router_id' => Router::factory()->create(['name' => 'PANGEO'])->id, 'status' => 'unused']);
    }

    private function say(string $text, string $group = self::RESELLER): ?string
    {
        $assistant = app(WhatsAppAssistant::class);

        return $assistant->accepts($group, $text, '6281') ? $assistant->handle($group, '6281', 'Reseller', $text) : null;
    }

    private function radiusSession(string $code, int $seconds, ?string $stopped, ?string $started = null): void
    {
        DB::table('radacct')->insert(['acctuniqueid' => md5($code.$seconds), 'username' => $code, 'acctstarttime' => $started ?? now()->subHours(2), 'acctstoptime' => $stopped, 'acctsessiontime' => $seconds]);
    }

    public function test_unused_active_and_expired_vouchers_are_described(): void
    {
        $this->voucher('SNET1111');
        $this->voucher('SNET2222', ['status' => 'active', 'used_at' => now()->subHours(3), 'expired_at' => now()->addHours(21)->addMinutes(5)]);
        $this->radiusSession('SNET2222', 7200, null);
        $this->voucher('SNET3333', ['status' => 'expired', 'used_at' => now()->subDays(2), 'expired_at' => now()->subDay()]);

        $new = $this->say('cek SNET1111');
        $this->assertStringContainsString('Belum dipakai', $new);
        $this->assertStringContainsString('1 Hari (Rp 5.000)', $new);
        $this->assertStringContainsString('1 hari sejak login pertama', $new);
        $this->assertStringContainsString('PANGEO', $new);
        $this->assertStringNotContainsString('rahasia', $new);

        $active = $this->say('Cek voucher SNET2222', self::RESELLER_2);
        $this->assertStringContainsString('*Aktif*, sedang online', $active);
        $this->assertStringContainsString('sisa 21 jam', $active);
        $this->assertMatchesRegularExpression('/Sisa waktu pakai: (8 jam|7 jam 59 menit)/', $active);

        $this->assertStringContainsString('*Habis*', $this->say('/ai cek SNET3333'));
        Http::assertNothingSent();
    }

    public function test_voucher_that_just_logged_in_is_not_called_unused(): void
    {
        $this->voucher('SNET1111');
        $this->radiusSession('SNET1111', 60, null);

        $this->assertStringContainsString('Baru dipakai', $this->say('cek SNET1111'));
    }

    public function test_active_voucher_past_its_expiry_is_already_reported_as_expired(): void
    {
        $this->voucher('SNET1111', ['status' => 'active', 'used_at' => now()->subDay(), 'expired_at' => now()->subMinute()]);

        $this->assertStringContainsString('*Habis*', $this->say('cek SNET1111'));
    }

    public function test_several_codes_with_unknown_and_deleted_ones(): void
    {
        $this->voucher('SNET1111');
        $this->voucher('SNET2222', ['status' => 'deleted']);

        $reply = $this->say("cek SNET1111, SNET2222\nSNET1112 dong kak");
        $this->assertStringContainsString('*SNET1111*', $reply);
        $this->assertStringContainsString('Tidak ditemukan atau sudah dihapus: *SNET2222*, *SNET1112*', $reply);
        $this->assertStringNotContainsString('dong', $reply);
    }

    #[TestWith(['cek dulu ya bos'])]
    #[TestWith(['sudah saya cek SNET1111'])]
    #[TestWith(['ceknya besok'])]
    #[TestWith(['halo'])]
    public function test_ordinary_chat_is_ignored(string $text): void
    {
        $this->voucher('SNET1111');

        $this->assertNull($this->say($text));
    }

    #[TestWith(['cek'])]
    #[TestWith(['cek voucher'])]
    #[TestWith(['cek voucher dong min'])]
    #[TestWith(['/ai password wifi budi'])]
    #[TestWith(['/ai ya 1234'])]
    public function test_anything_else_only_shows_how_to_check(string $text): void
    {
        $this->assertStringContainsString('ketik *cek* lalu kodenya', $this->say($text));
    }

    /** Voucher aktif yang sedang dipakai orang lain di router cabang. */
    private function voucherInUse(): FakeMikrotik
    {
        $this->app->instance(MikrotikConnector::class, $mikrotik = new FakeMikrotik);
        $v = $this->voucher('SNET2222', ['status' => 'active', 'used_at' => now()->subHours(2), 'expired_at' => now()->addHours(22)]);
        $this->radiusSession('SNET2222', 60, null);
        DB::table('radacct')->update(['nasipaddress' => $v->router->ip_address]);
        $mikrotik->responses = [
            '/ip/hotspot/active/print' => [['.id' => '*1', 'user' => 'snet2222'], ['.id' => '*2', 'user' => 'SNET22222']],
            '/ip/hotspot/cookie/print' => [['.id' => '*7', 'user' => 'SNET2222'], ['.id' => '*8', 'user' => 'lain']],
        ];

        return $mikrotik;
    }

    public function test_reseller_kicks_the_device_using_a_voucher(): void
    {
        $mikrotik = $this->voucherInUse();
        $this->assertStringContainsString('*keluarkan SNET2222*', $this->say('cek SNET2222'));
        $this->assertTrue(app(WhatsAppAssistant::class)->accepts(self::RESELLER, 'kick SNET2222', '6281'));
        $this->assertSame([], $mikrotik->commands, 'memeriksa pesan tidak boleh mengeluarkan siapa pun');

        $this->assertStringContainsString('sudah dikeluarkan', $this->say('Keluarkan SNET2222 dong kak'));
        $removed = array_values(array_filter($mikrotik->commands, fn ($c) => str_ends_with($c[0], '/remove')));
        $this->assertSame([['/ip/hotspot/cookie/remove', ['.id' => '*7']], ['/ip/hotspot/active/remove', ['.id' => '*1']]], $removed);
        $this->assertSame(0, DB::table('radacct')->whereNull('acctstoptime')->count());
        $this->assertSame('active', Voucher::where('username', 'SNET2222')->value('status'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'ai.voucher_kicked']);

        $mikrotik->responses = [];
        $this->assertStringContainsString('tidak dipakai siapa pun', $this->say('/ai kick voucher SNET2222'));
        $this->assertStringContainsString('tidak dipakai siapa pun', $this->say('Putuskan SNET2222'));
    }

    public function test_kick_is_not_claimed_when_the_router_is_unreachable(): void
    {
        $this->voucherInUse()->offline = true;

        $this->assertStringContainsString('belum bisa dikeluarkan', $this->say('kick SNET2222'));
        $this->assertSame(1, DB::table('radacct')->whereNull('acctstoptime')->count());
    }

    public function test_kick_ignores_chat_other_groups_and_expired_vouchers(): void
    {
        $mikrotik = $this->voucherInUse();
        $this->assertNull($this->say('kick saja dia'));
        $this->assertNull($this->say('keluarkan motor dulu'));
        $this->assertNull($this->say('putus lagi internetnya'));
        $this->assertNull($this->say('kick SNET2222', '120363000000000099@g.us'));
        $this->assertStringContainsString('tidak ditemukan', $this->say('kick SNET9999'));
        $this->voucher('SNET3333', ['status' => 'expired', 'expired_at' => now()->subDay()]);
        $this->assertStringContainsString('sudah habis', $this->say('kick SNET3333'));
        $this->assertSame([], $mikrotik->commands);
    }

    private function enableAi(array ...$messages): void
    {
        app(SnetSettings::class)->put('pppoe', ['ai_groq_key' => 'gsk_TESTKEY', 'ai_groq_model' => 'openai/gpt-oss-120b']);
        $seq = Http::sequence();
        foreach ($messages as $m) {
            $seq->push(['choices' => [['message' => ['role' => 'assistant'] + $m]]]);
        }
        Http::fake([GroqClient::BASE.'/chat/completions' => $seq]);
    }

    private function ont(string $sn, ?string $name, int $minutes = 1, string $rx = '-20'): OntDevice
    {
        return OntDevice::create(['genieacs_id' => "X-{$sn}", 'serial_number' => $sn, 'last_inform_at' => now()->subMinutes($minutes), 'parameters_snapshot' => array_filter(['rx' => $rx, 'acs_tag' => $name])]);
    }

    public function test_ai_answers_questions_about_reseller_onts_with_the_trigger(): void
    {
        $this->ont('FHTT00000001', 'Warung Ani 1234');
        $this->enableAi(
            ['content' => null, 'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'cari_ont_reseller', 'arguments' => '{"kata_kunci":"warung ani"}']]]],
            ['content' => 'ONT Warung Ani menyala.'],
        );

        $this->assertNull($this->say('cek ont warung ani 1234'), 'tanpa kata pemicu dibiarkan');
        $this->assertSame('ONT Warung Ani menyala.', $this->say('/ai cek ont warung ani 1234'));
        $sent = Http::recorded()->map(fn ($r) => $r[0]->data())->all();
        $this->assertSame(['cari_ont_reseller', 'semua_ont_reseller', 'perangkat_ont_reseller', 'cek_voucher'], array_column(array_column($sent[0]['tools'], 'function'), 'name'));
        $this->assertStringContainsString('menyala', json_encode($sent[1]['messages']));
        $this->assertStringContainsString('cek ont', $this->say('/ai bantuan'));
    }

    public function test_voucher_code_never_goes_to_ai_and_changes_cannot_be_confirmed(): void
    {
        $this->voucher('SNET1111');
        $this->enableAi();

        $this->assertStringContainsString('Belum dipakai', $this->say('/ai cek SNET1111'));
        $this->assertStringContainsString('Tidak ditemukan', $this->say('/ai cek voucher SNET1112'));
        Http::assertNothingSent();
        Cache::put(AssistantTools::pendingKey(self::RESELLER, '1234'), ['action' => 'delete_customer', 'customer_id' => 1], 60);
        $this->assertStringContainsString('tidak bisa dijalankan', $this->say('/ai ya 1234'));
    }

    public function test_reseller_tools_hide_home_customers_and_everything_else(): void
    {
        $ani = $this->ont('FHTT00000001', 'Warung Ani');
        $this->ont('FHTT00000002', 'Kios Beni', 600);
        $this->ont('FHTT00000003', null);
        $home = $this->ont('FHTT00000004', 'Budi Santoso');
        PppoeCustomer::factory()->for(Router::factory())->create(['full_name' => 'Budi Santoso', 'ont_sn' => 'FHTT00000004']);
        $this->mock(OntClientService::class, fn ($m) => $m->shouldReceive('read')->once()->andReturn(['can_block' => true, 'clients' => [
            ['mac' => 'AA:BB:CC:DD:EE:FF', 'name' => 'HP-Pembeli', 'ip' => '10.0.0.2', 'via' => 'WiFi', 'active' => true, 'blocked' => false],
        ]]));
        $ctx = ['group' => self::RESELLER, 'sender' => '1', 'scope' => 'reseller'];
        $tools = app(AssistantTools::class);

        $all = $tools->call('semua_ont_reseller', [], $ctx);
        $this->assertSame([2, 1], [$all['total_ont'], $all['ont_belum_diberi_nama']]);
        $this->assertSame([['Kios Beni', 'mati'], ['Warung Ani', 'menyala']], array_map(fn ($o) => [$o['nama'], $o['modem']], $all['ont']));
        $this->assertStringNotContainsString('FHTT', json_encode($all));
        $this->assertSame([], $tools->call('cari_ont_reseller', ['kata_kunci' => 'budi santoso'], $ctx)['ont']);
        $this->assertSame([], $tools->call('cari_ont_reseller', ['kata_kunci' => 'FHTT00000004'], $ctx)['ont']);
        $this->assertSame('belum diberi nama', $tools->call('cari_ont_reseller', ['kata_kunci' => 'FHTT00000003'], $ctx)['ont'][0]['nama']);

        $devices = $tools->call('perangkat_ont_reseller', ['id' => $ani->id], $ctx);
        $this->assertSame(['Warung Ani', 1], [$devices['nama'], $devices['jumlah_perangkat']]);
        $this->assertArrayNotHasKey('perangkat', $devices);
        $this->assertArrayHasKey('error', $tools->call('perangkat_ont_reseller', ['id' => $home->id], $ctx));

        foreach (AssistantTools::declarations() as $tool) {
            $this->assertSame(['error' => 'Tidak diizinkan di chat ini.'], $tools->call($tool['name'], ['id' => 1], $ctx), $tool['name']);
        }
    }

    public function test_letters_only_code_with_a_typo_is_answered_when_the_word_voucher_is_used(): void
    {
        $this->voucher('abcdef');
        $this->voucher('sn-2345');
        $this->assertStringContainsString('Belum dipakai', $this->say('cek sn-2345'), 'awalan mirip kata ONT tetap voucher');

        $this->assertStringContainsString('Belum dipakai', $this->say('cek abcdef'));
        $this->assertStringContainsString('Tidak ditemukan', $this->say('cek voucher abcdeg'));
    }

    /** Kirim foto ke grup reseller; null = tidak diproses, '' = diproses tetapi tidak dibalas. */
    private function photo(string $caption = '', array $codes = []): ?string
    {
        $assistant = app(WhatsAppAssistant::class);

        return $assistant->accepts(self::RESELLER, $caption, '6281', true)
            ? $assistant->handle(self::RESELLER, '6281', 'Reseller', $caption, ['mime' => 'image/jpeg', 'data' => 'AAA', 'codes' => $codes]) : null;
    }

    /** @param  string|int  ...$answers  jawaban model gambar, atau kode status HTTP */
    private function fakeVision(string|int ...$answers): void
    {
        Sleep::fake();
        app(SnetSettings::class)->put('pppoe', ['ai_groq_key' => 'gsk_TESTKEY', 'ai_groq_model' => 'openai/gpt-oss-120b']);
        $seq = Http::sequence();
        foreach ($answers as $a) {
            is_int($a) ? $seq->push(['error' => ['message' => 'batas']], $a) : $seq->push(['choices' => [['message' => ['role' => 'assistant', 'content' => $a]]]]);
        }
        Http::fake([GroqClient::BASE.'/models' => Http::response(['data' => [['id' => 'openai/gpt-oss-120b'], ['id' => 'qwen/qwen3.8-27b']]]), GroqClient::BASE.'/chat/completions' => $seq]);
    }

    public function test_voucher_photo_is_read_and_answered_from_the_database(): void
    {
        $this->assertNull($this->photo(), 'tanpa API key foto diabaikan');
        $this->voucher('f2bygkas');
        $this->voucher('SNET5555');
        $this->fakeVision('{"voucher": true, "kode": ["f2bygkas"]}', "```json\n{\"voucher\": true, \"kode\": [\"fzbygka5\", \"zzzz9999\"]}\n```", '{"voucher": true, "kode": []}', '{"voucher": false, "kode": []}');

        $reply = $this->photo();
        $this->assertStringContainsString('🎫 *f2bygkas*', $reply);
        $this->assertStringContainsString('Belum dipakai', $reply);
        $sent = Http::recorded()->map(fn ($r) => $r[0])->last();
        $this->assertSame('qwen/qwen3.8-27b', $sent['model']);
        $this->assertStringContainsString('image_url', $sent->body());

        $reply = $this->photo('cek');
        $this->assertStringContainsString('yang paling mirip di sistem *f2bygkas*', $reply);
        $this->assertStringContainsString('Terbaca *zzzz9999*, tetapi tidak ada', $reply);
        $this->assertStringContainsString('belum terbaca jelas', $this->photo());
        $this->assertSame('', $this->photo('barang baru datang'), 'foto biasa tidak dibalas');

        // Kode di keterangan atau QR sudah pasti: Groq tidak dipakai (urutan jawaban palsu sudah habis).
        $this->assertStringContainsString('SNET5555', $this->photo('cek SNET5555'));
        $this->assertStringContainsString('SNET5555', $this->photo('', [['format' => 'QR', 'text' => 'http://wifi.snet/login?username=SNET5555&password=x']]));
    }

    public function test_ambiguous_photo_code_is_not_guessed(): void
    {
        $this->voucher('ab25cd');
        $this->voucher('abz5cd');
        $this->fakeVision('{"voucher": true, "kode": ["abzscd"]}');
        $reply = $this->photo();
        $this->assertStringContainsString('tidak ada di sistem', $reply);
        $this->assertStringNotContainsString('ab25cd', $reply);
    }

    public function test_unreadable_photos_are_reported_once_an_hour(): void
    {
        $this->fakeVision(429, 429, 429, 429, 429, 429);
        $this->assertStringContainsString('Foto belum bisa dibaca', $this->photo());
        $this->assertSame('', $this->photo());
    }

    public function test_ordinary_photo_sends_nothing_to_the_group(): void
    {
        $this->fakeVision('{"voucher": false}');
        Http::fake(['*/api/media' => Http::response(['success' => true, 'base64' => 'AAA']), '*/api/*' => Http::response(['success' => true])]);
        (new HandleWaAssistantMessage(self::RESELLER, '6281', 'A', '', 'M1', '', true))->handle(app(WhatsAppAssistant::class), app(WaServiceClient::class));
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/api/send') || ($r['state'] ?? '') === 'composing');
    }

    public function test_news_reaches_every_reseller_group_once(): void
    {
        app(SnetSettings::class)->put('pppoe', ['ai_groq_key' => 'gsk_TESTKEY', 'ai_self_service' => '0', 'ai_news_sent' => json_encode([self::RESELLER => '2099-01-01'])]);
        Http::fake(['*/api/send' => Http::response(['success' => true])]);
        $this->assertSame([2, 0], [app(AiNews::class)->send(), app(AiNews::class)->send()]);
        $sent = Http::recorded()->map(fn ($r) => $r[0]);
        $this->assertSame([self::RESELLER, self::RESELLER_2], $sent->pluck('phone')->all());
        $this->assertStringContainsString('foto', $sent[0]['message']);
    }

    public function test_guessing_codes_is_limited_per_person(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->assertNotNull($this->say('cek SNET'.(1000 + $i)));
        }

        $this->assertNull($this->say('cek SNET9999'));
    }

    public function test_webhook_only_answers_marked_groups(): void
    {
        Queue::fake();
        $this->voucher('SNET1111');
        $send = fn (string $group) => $this->withHeaders(['X-Webhook-Token' => WaInboxWebhookController::token()])
            ->postJson('/webhooks/wa-inbox', ['sender_phone' => '6281', 'is_group' => true, 'group_jid' => $group, 'text' => 'cek SNET1111', 'message_id' => 'M1'])->assertOk();

        $send('120363000000000099@g.us');
        Queue::assertNothingPushed();
        $send(self::RESELLER);
        Queue::assertPushed(HandleWaAssistantMessage::class, 1);
    }

    public function test_settings_page_marks_many_reseller_groups_with_least_privilege(): void
    {
        Http::fake(['*/api/groups' => Http::response(['groups' => [['jid' => self::RESELLER, 'subject' => 'RESELLER A'], ['jid' => self::RESELLER_2, 'subject' => 'RESELLER B']]])]);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->get('/whatsapp/asisten-ai')->assertOk()->assertSee('RESELLER A')->assertSee('ai_reseller_groups[]', false);
        $this->actingAs($admin)->put('/whatsapp/asisten-ai', ['ai_trigger' => '/ai', 'ai_groups' => [self::RESELLER], 'ai_check_groups' => [self::RESELLER_2], 'ai_reseller_groups' => [self::RESELLER, self::RESELLER_2]])->assertSessionHasNoErrors();

        $a = app(WhatsAppAssistant::class);
        $this->assertSame([[], [], [self::RESELLER, self::RESELLER_2]], [$a->groups(), $a->checkGroups(), $a->resellerGroups()]);
    }
}
