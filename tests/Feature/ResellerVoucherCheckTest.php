<?php

namespace Tests\Feature;

use App\Http\Controllers\WaInboxWebhookController;
use App\Jobs\HandleWaAssistantMessage;
use App\Models\HotspotProfile;
use App\Models\Router;
use App\Models\User;
use App\Models\Voucher;
use App\Services\Ai\WhatsAppAssistant;
use App\Services\Settings\SnetSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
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
        $this->assertStringContainsString('Ketik *cek* lalu kode', $this->say($text));
    }

    public function test_letters_only_code_with_a_typo_is_answered_when_the_word_voucher_is_used(): void
    {
        $this->voucher('abcdef');

        $this->assertStringContainsString('Belum dipakai', $this->say('cek abcdef'));
        $this->assertStringContainsString('Tidak ditemukan', $this->say('cek voucher abcdeg'));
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
