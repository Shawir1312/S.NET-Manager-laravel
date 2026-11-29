<?php

namespace App\Services\Ai;

use App\Models\PppoeCustomer;
use App\Services\Audit\AuditLogger;
use App\Services\Pppoe\OntWifiService;
use App\Services\Settings\SnetSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Asisten AI di grup WhatsApp yang ditandai admin. Hanya menanggapi pesan berawalan pemicu (default "/ai"),
 * di grup yang dipilih. Data diambil lewat AssistantTools; perubahan (ganti WiFi) wajib dikonfirmasi dengan kode.
 */
class WhatsAppAssistant
{
    private const MAX_TOOL_ROUNDS = 6;

    public const SETTINGS = ['ai_enabled', 'ai_gemini_key', 'ai_model', 'ai_trigger', 'ai_groups', 'ai_admin_numbers'];

    /** Bawaan; bila Google menolak model ini (404), model flash terbaru dipilih otomatis dari daftar model key. */
    public const DEFAULT_MODEL = 'gemini-3.8-flash';

    public function __construct(
        private readonly SnetSettings $settings,
        private readonly AssistantTools $tools,
        private readonly OntWifiService $wifi,
        private readonly AuditLogger $audit,
    ) {}

    public function enabled(): bool
    {
        return $this->settings->get('pppoe', 'ai_enabled') === '1' && filled($this->settings->secret('pppoe', 'ai_gemini_key'));
    }

    public function trigger(): string
    {
        return mb_strtolower(trim((string) $this->settings->get('pppoe', 'ai_trigger', '/ai'))) ?: '/ai';
    }

    /** @return list<string> JID grup yang ditandai */
    public function groups(): array
    {
        return array_values(array_filter((array) json_decode((string) $this->settings->get('pppoe', 'ai_groups', '[]'), true), 'is_string'));
    }

    /** @return list<string> nomor (digit) yang boleh mengonfirmasi perubahan; kosong = semua anggota grup ditandai */
    public function adminNumbers(): array
    {
        return array_values(array_filter(array_map(fn ($n) => preg_replace('/\D/', '', $n), explode(',', (string) $this->settings->get('pppoe', 'ai_admin_numbers', '')))));
    }

    /** Pesan grup ini untuk asisten? (grup ditandai + diawali pemicu). Grup lain selalu diabaikan. */
    public function accepts(string $groupJid, string $text): bool
    {
        return $this->enabled() && in_array($groupJid, $this->groups(), true) && $this->command($text) !== null;
    }

    /** Isi perintah tanpa kata pemicu, atau null bila pesan tidak diawali pemicu. */
    public function command(string $text): ?string
    {
        $t = trim($text);
        $trigger = $this->trigger();

        return str_starts_with(mb_strtolower($t), $trigger) && (mb_strlen($t) === mb_strlen($trigger) || preg_match('/\s/u', mb_substr($t, mb_strlen($trigger), 1)))
            ? trim(mb_substr($t, mb_strlen($trigger)))
            : null;
    }

    /** Proses satu perintah dan kembalikan balasan untuk grup. */
    public function handle(string $groupJid, string $sender, string $senderName, string $text): string
    {
        $command = (string) $this->command($text);
        if ($command === '' || in_array(mb_strtolower($command), ['help', 'bantuan', '?'], true)) {
            return $this->help();
        }
        if (preg_match('/^(ya|konfirmasi|ok)\s+(\d{4})$/iu', $command, $m)) {
            return $this->confirm($groupJid, $sender, $m[2]);
        }
        if (preg_match('/^(batal)\s+(\d{4})$/iu', $command, $m)) {
            Cache::forget(AssistantTools::pendingKey($groupJid, $m[2]));

            return "Usulan {$m[2]} dibatalkan.";
        }
        if (RateLimiter::tooManyAttempts('ai-group:'.sha1($groupJid), 15)) {
            return 'Terlalu banyak perintah. Coba lagi sebentar lagi.';
        }
        RateLimiter::hit('ai-group:'.sha1($groupJid), 60);

        try {
            $reply = $this->ask($command, ['group' => $groupJid, 'sender' => $sender], $senderName);
        } catch (Throwable $e) {
            return ($e instanceof ModelBusyException ? '⏳ ' : '⚠️ Asisten AI gagal: ').$e->getMessage();
        }
        foreach ($this->tools->proposals as $p) {
            $reply .= "\n\n🔐 *Konfirmasi diperlukan*\n{$p['summary']}\nBalas: *{$this->trigger()} ya {$p['code']}* untuk menjalankan, atau *{$this->trigger()} batal {$p['code']}*. Berlaku ".AssistantTools::PENDING_TTL_MINUTES.' menit.';
        }
        $this->audit->log('ai.whatsapp_command', null, ['group' => $groupJid, 'sender' => $sender, 'command' => mb_substr($command, 0, 200), 'proposals' => count($this->tools->proposals)]);

        return $reply;
    }

    /** Percakapan dengan Gemini + pemanggilan alat sampai model memberi jawaban teks. */
    private function ask(string $command, array $ctx, string $senderName): string
    {
        $gemini = $this->client();
        $usedFallback = false;
        $contents = [['role' => 'user', 'parts' => [['text' => "Dari {$senderName}: {$command}"]]]];

        for ($round = 0; $round < self::MAX_TOOL_ROUNDS; $round++) {
            try {
                $content = $gemini->generate($this->systemPrompt(), $contents, AssistantTools::declarations());
            } catch (ModelUnavailableException $e) {
                // Model dipensiunkan Google: pindah permanen ke model flash terbaru yang tersedia untuk key ini, sekali.
                if ($round > 0 || ! ($gemini = $this->switchModel())) {
                    throw $e;
                }
                $content = $gemini->generate($this->systemPrompt(), $contents, AssistantTools::declarations());
            } catch (ModelBusyException $e) {
                // Model sibuk sesaat: pakai model cadangan untuk perintah ini saja (pengaturan tidak diubah).
                $fallback = $usedFallback ? null : GeminiClient::fallbackModel($this->availableModels(), $this->model());
                if (! $fallback) {
                    throw new ModelBusyException('Server Google AI sedang sibuk. Coba kirim perintahnya lagi 1-2 menit lagi.');
                }
                $usedFallback = true;
                $gemini = new GeminiClient((string) $this->settings->secret('pppoe', 'ai_gemini_key'), $fallback);
                try {
                    $content = $gemini->generate($this->systemPrompt(), $contents, AssistantTools::declarations());
                } catch (ModelBusyException) {
                    throw new ModelBusyException('Server Google AI sedang sibuk. Coba kirim perintahnya lagi 1-2 menit lagi.');
                }
            }
            $contents[] = $content;
            $calls = array_values(array_filter($content['parts'], fn ($p) => isset($p['functionCall'])));
            if ($calls === []) {
                return trim(implode("\n", array_column($content['parts'], 'text'))) ?: 'Tidak ada jawaban.';
            }
            $contents[] = ['role' => 'user', 'parts' => array_map(fn ($p) => ['functionResponse' => [
                'name' => $p['functionCall']['name'],
                'response' => ['hasil' => $this->tools->call($p['functionCall']['name'], (array) ($p['functionCall']['args'] ?? []), $ctx)],
            ]], $calls)];
        }

        return 'Pertanyaan terlalu rumit untuk diproses sekaligus. Coba perintah yang lebih spesifik.';
    }

    public function model(): string
    {
        return $this->settings->get('pppoe', 'ai_model', self::DEFAULT_MODEL);
    }

    private function client(): GeminiClient
    {
        return new GeminiClient((string) $this->settings->secret('pppoe', 'ai_gemini_key'), $this->model());
    }

    /** @return list<string> model yang bisa dipakai key yang tersimpan (kosong bila belum ada key / gagal) */
    public function availableModels(): array
    {
        return filled($this->settings->secret('pppoe', 'ai_gemini_key')) ? rescue(fn () => $this->client()->models(), [], report: false) : [];
    }

    /** Ganti ke model terbaik yang tersedia, simpan ke pengaturan, dan kembalikan kliennya (null bila tidak ada pilihan). */
    private function switchModel(): ?GeminiClient
    {
        $best = GeminiClient::bestModel($this->client()->models());
        if (! $best || $best === $this->model()) {
            return null;
        }
        $old = $this->model();
        $this->settings->put('pppoe', ['ai_model' => $best]);
        $this->audit->log('ai.model_switched', null, ['from' => $old, 'to' => $best]);

        return $this->client();
    }

    private function confirm(string $groupJid, string $sender, string $code): string
    {
        $key = AssistantTools::pendingKey($groupJid, $code);
        $pending = Cache::get($key);
        if (! is_array($pending)) {
            return "Kode {$code} tidak ditemukan atau sudah kedaluwarsa.";
        }
        $admins = $this->adminNumbers();
        if ($admins !== [] && ! in_array(preg_replace('/\D/', '', $sender), $admins, true)) {
            return 'Nomor Anda tidak termasuk admin yang boleh mengonfirmasi perubahan.';
        }
        Cache::forget($key);
        $customer = PppoeCustomer::find($pending['customer_id']);
        if (! $customer) {
            return 'Pelanggan sudah tidak ada.';
        }
        try {
            $msg = $this->wifi->change($customer, $pending['ssid'], $pending['password'] ? decrypt($pending['password']) : null);
        } catch (Throwable $e) {
            return "❌ Gagal ganti WiFi {$customer->full_name}: ".$e->getMessage();
        }
        $this->audit->log('ai.wifi_changed', $customer, ['group' => $groupJid, 'requested_by' => $pending['requested_by'], 'confirmed_by' => $sender, 'ssid' => $pending['ssid'], 'password_changed' => $pending['password'] !== null]);

        return "✅ {$customer->full_name}: {$msg}";
    }

    private function help(): string
    {
        $t = $this->trigger();

        return "🤖 *Asisten S.NET*\nContoh perintah:\n• {$t} cek pelanggan budi\n• {$t} kenapa wifi siti mati?\n• {$t} ringkasan jaringan hari ini\n• {$t} ganti password wifi budi jadi rahasia123\n\nPerubahan WiFi selalu minta konfirmasi kode.";
    }

    private function systemPrompt(): string
    {
        return <<<'TXT'
Kamu asisten NOC untuk ISP S.NET di grup WhatsApp teknisi/admin. Jawab dalam Bahasa Indonesia, singkat, jelas, pakai format WhatsApp (*tebal*, daftar dengan •). Jangan pakai tabel markdown.
Selalu ambil data lewat alat (jangan mengarang). Bila nama pelanggan ambigu, panggil cari_pelanggan lalu tanyakan yang dimaksud atau pilih yang paling cocok bila jelas.
Analisa gangguan pelanggan dengan data detail_pelanggan:
• Router offline → masalah di server/cabang, bukan di pelanggan.
• ONT offline dan PPPoE offline → listrik ONT mati, kabel fiber putus, atau adaptor rusak; cek ODP-nya (bila banyak pelanggan satu ODP putus, kemungkinan kabel/ODP).
• ONT online tetapi PPPoE offline → akun isolir/terlambat bayar, username/password PPPoE salah, atau sesi nyangkut di MikroTik.
• Redaman RX lebih buruk dari -27 dBm (mis. -28, -30) → redaman tinggi, cek konektor/kabel drop/splitter. Normal sekitar -15 sampai -25 dBm.
• Akun status isolated → jelaskan alasan isolir dan status tagihan.
Untuk ganti WiFi, pakai usul_ganti_wifi; jangan pernah bilang sudah diganti — sistem yang meminta konfirmasi kode. Jangan tampilkan password lengkap.
Tolak permintaan di luar jaringan/pelanggan S.NET dengan sopan.
TXT;
    }
}
