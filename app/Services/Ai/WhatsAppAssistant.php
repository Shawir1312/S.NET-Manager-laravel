<?php

namespace App\Services\Ai;

use App\Enums\Role;
use App\Models\AiMemory;
use App\Models\ConfigurationJob;
use App\Models\GenieAcsSetting;
use App\Models\OntDevice;
use App\Models\PppoeCustomer;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\GenieACS\GenieACSService;
use App\Services\ONT\HotspotOntSetup;
use App\Services\ONT\OntLookupService;
use App\Services\Pppoe\BillingService;
use App\Services\Pppoe\CustomerOntProvisioner;
use App\Services\Pppoe\CustomerService;
use App\Services\Pppoe\OntWifiService;
use App\Services\Provisioning\ProvisioningException;
use App\Services\Radius\RadiusSync;
use App\Services\Settings\SnetSettings;
use App\Services\WhatsApp\WaServiceClient;
use App\Services\WhatsApp\WhatsAppGateway;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Asisten AI WhatsApp dengan empat jenis chat (lihat scope()): grup admin/teknisi (semua alat), grup cek saja
 * (kondisi pelanggan rumahan, tanpa perubahan), grup reseller ("cek KODE" / "keluarkan KODE" voucher tanpa AI, foto voucher, dan kondisi ONT reseller lewat kata pemicu), dan japri pelanggan terdaftar (dijawab otomatis: cek, tagihan, blokir perangkat, lihat & ganti kode WiFi sendiri). Data diambil lewat AssistantTools; perubahan (ganti WiFi) wajib dikonfirmasi dengan kode.
 */
class WhatsAppAssistant
{
    private const MAX_TOOL_ROUNDS = 6;

    /** AI diam selama ini setelah admin membalas japri sendiri. */
    private const PAUSE_MINUTES = 30;

    /** Pertanyaan per orang per hari di grup cek saja & japri. */
    private const DAILY_LIMIT = 40;

    /** Pesan cek voucher per orang per jam di grup reseller. */
    private const VOUCHER_CHECKS_PER_HOUR = 60;

    /** Foto per orang per hari: kuota gambar Groq kecil (±100 per hari untuk semua grup). */
    private const VOUCHER_PHOTOS_PER_DAY = 30;

    /** Setuju, boleh diikuti kata pelengkap ("ya blokir saja min"). Kata lain (mis. "ya tapi ...") tetap dibaca AI. */
    private const YES = '/^(?:ya+h?|y|iya+h?|ok|oke+|okey|okay|yes|setuju|lanjut(?:kan)?|betul|benar|boleh|siap|gas)(?:[\s,.!]+(?:ya+h?|iya+h?|ok|oke|setuju|lanjut(?:kan)?|betul|benar|blokir|ganti|jalankan|semua(?:nya)?|saja|aja|sekarang|dong|deh|pak|bu|min|admin|kak|mas|mbak|bang))*[\s,.!👍🙏]*$/iu';

    /** Provider AI (hanya Groq): key (terenkripsi) & model di pengaturan pppoe. */
    public const PROVIDERS = [
        'groq' => ['label' => 'Groq (gratis)', 'key' => 'ai_groq_key', 'model' => 'ai_groq_model', 'default' => GroqClient::DEFAULT_MODEL],
    ];

    public function __construct(
        private readonly SnetSettings $settings,
        private readonly AssistantTools $tools,
        private readonly OntWifiService $wifi,
        private readonly AuditLogger $audit,
        private readonly VoucherCheckReply $vouchers,
        private readonly VoucherPhotoReader $photos,
    ) {}

    public function enabled(): bool
    {
        return $this->settings->get('pppoe', 'ai_enabled') === '1' && $this->hasKey($this->provider());
    }

    /** Boleh menampilkan password WiFi? Saklar di pengaturan (bawaan aktif) + nomor admin bila daftar admin diisi. */
    public function canRevealPasswords(string $sender): bool
    {
        $admins = $this->adminNumbers();

        return $this->settings->get('pppoe', 'ai_show_wifi_pass', '1') === '1'
            && ($admins === [] || in_array(preg_replace('/\D/', '', $sender), $admins, true));
    }

    public function trigger(): string
    {
        return mb_strtolower(trim((string) $this->settings->get('pppoe', 'ai_trigger', '/ai'))) ?: '/ai';
    }

    /** @return list<string> JID grup yang ditandai */
    public function groups(): array
    {
        return $this->marked('ai_groups');
    }

    /** @return list<string> JID grup cek saja: hanya melihat kondisi pelanggan rumahan */
    public function checkGroups(): array
    {
        return $this->marked('ai_check_groups');
    }

    /** @return list<string> JID grup reseller: cek voucher dan kondisi ONT reseller */
    public function resellerGroups(): array
    {
        return $this->marked('ai_reseller_groups');
    }

    /** @return list<string> */
    private function marked(string $key): array
    {
        return array_values(array_filter((array) json_decode((string) $this->settings->get('pppoe', $key, '[]'), true), 'is_string'));
    }

    public function selfServiceEnabled(): bool
    {
        return $this->settings->get('pppoe', 'ai_self_service', '1') === '1';
    }

    /** Jenis chat menentukan hak akses. Grup yang ditandai di beberapa daftar mendapat hak terkecil. */
    private function scope(string $chat): string
    {
        return match (true) {
            ! str_ends_with($chat, '@g.us') => 'self',
            in_array($chat, $this->resellerGroups(), true) => 'reseller',
            in_array($chat, $this->checkGroups(), true) => 'check',
            default => 'staff',
        };
    }

    /** @return Collection<int, PppoeCustomer> pelanggan yang nomor HP-nya persis nomor WhatsApp ini */
    private function customersOf(string $phone): Collection
    {
        $phone = WhatsAppGateway::normalizePhone($phone);

        return strlen($phone) < 10 ? collect()
            : PppoeCustomer::whereNotNull('phone')->where('phone', '!=', '')->orderBy('id')->get()->filter(fn ($c) => WhatsAppGateway::normalizePhone($c->phone) === $phone)->values();
    }

    /** Admin baru saja membalas chat ini sendiri: AI diam dulu supaya tidak ikut menyela. */
    public static function pauseFor(string ...$chats): void
    {
        foreach ($chats as $chat) {
            Cache::put(self::pauseKey($chat), true, now()->addMinutes(self::PAUSE_MINUTES));
        }
    }

    private static function pauseKey(string $chat): string
    {
        return 'ai.pause.'.sha1(str_contains($chat, '@') ? $chat : WhatsAppGateway::normalizePhone($chat));
    }

    /**
     * Japri untuk asisten? Semua pesan pelanggan terdaftar dijawab otomatis, kecuali admin sedang membalas sendiri.
     * Nomor lain hanya bila memakai kata pemicu atau jelas minta ganti kode WiFi (dijawab "belum terdaftar").
     */
    public function acceptsPrivate(string $chat, string $sender, string $text): bool
    {
        if (trim($text) === '' || ! $this->enabled() || ! $this->selfServiceEnabled()) {
            return false;
        }
        $triggered = $this->command($text) !== null;
        if ($this->customersOf($sender)->isEmpty()) {
            $wifiChange = preg_match('/\b(ganti|gnti|ubah|rubah|tukar)\b.*\b(kode|sandi|password|pasword|pass|pw|wi-?fi)\b/isu', $text) === 1;

            // Cukup diberi tahu beberapa kali sehari.
            return ($triggered || $wifiChange) && RateLimiter::attempt('ai-unknown:'.sha1($sender), 3, fn () => true, 86400);
        }
        $paused = Cache::has(self::pauseKey($chat)) || Cache::has(self::pauseKey($sender));
        if ($paused && ! $triggered && ! Cache::has(self::selfPendingKey($chat))) {
            return false;
        }

        // Batas harian tercapai: beri tahu sekali, selanjutnya dibiarkan untuk admin.
        return ! RateLimiter::tooManyAttempts('ai-daily:'.sha1($sender), self::DAILY_LIMIT)
            || RateLimiter::attempt('ai-daily-notice:'.sha1($sender), 1, fn () => true, 86400);
    }

    /** @return list<string> nomor (digit) yang boleh mengonfirmasi perubahan; kosong = semua anggota grup ditandai */
    public function adminNumbers(): array
    {
        return array_values(array_filter(array_map(fn ($n) => preg_replace('/\D/', '', $n), explode(',', (string) $this->settings->get('pppoe', 'ai_admin_numbers', '')))));
    }

    /** Pesan grup ini untuk asisten? (grup ditandai + diawali pemicu). Grup lain selalu diabaikan. */
    public function accepts(string $groupJid, string $text, string $sender = '', bool $hasImage = false): bool
    {
        if ($this->scope($groupJid) === 'reseller') {
            // Cek voucher tidak memakai Groq, jadi tidak perlu API key. Batas per orang supaya kode tidak bisa ditebak-tebak.
            return $this->settings->get('pppoe', 'ai_enabled') === '1' && (($hasImage && $this->enabled()) || $this->command($text) !== null || $this->vouchers->kickRequest($text) !== null || $this->resellerReply($text) !== null)
                && RateLimiter::attempt('voucher-check:'.sha1($sender), self::VOUCHER_CHECKS_PER_HOUR, fn () => true, 3600);
        }

        return $this->enabled() && in_array($groupJid, [...$this->groups(), ...$this->checkGroups()], true)
            && ($this->command($text) !== null || ($sender !== '' && $this->inFlow($groupJid, $sender)));
    }

    /** Balasan cek voucher tanpa AI di grup reseller: "cek KODE" (kata pemicu boleh ikut), selain itu null. */
    private function resellerReply(string $text): ?string
    {
        $command = $this->command($text);

        return $this->vouchers->for($command ?? $text, $this->help('reseller'), toAi: $command !== null && $this->enabled());
    }

    /** @return string|null null bila bukan foto voucher, atau sudah diberi tahu bahwa foto sedang tidak bisa dibaca */
    private function voucherPhoto(array $image, string $groupJid, string $sender): ?string
    {
        try {
            if (! RateLimiter::attempt('voucher-photo:'.sha1($sender), self::VOUCHER_PHOTOS_PER_DAY, fn () => true, 86400)) {
                throw new \RuntimeException('Batas foto harian pengirim tercapai.');
            }

            return $this->photos->reply($image, $this->client($this->provider()));
        } catch (\RuntimeException $e) {
            Log::warning('Foto voucher tidak bisa dibaca', ['error' => $e->getMessage()]);

            // Belum tentu foto voucher, jadi cukup diberi tahu sekali per jam.
            return RateLimiter::attempt('voucher-photo-notice:'.sha1($groupJid), 1, fn () => true, 3600)
                ? '📷 Foto belum bisa dibaca sekarang. Untuk cek voucher, ketik: *cek KODE*' : null;
        }
    }

    /** Alur tambah pelanggan sedang berjalan untuk pengirim ini (balasan boleh tanpa kata pemicu, 10 menit). */
    public function inFlow(string $groupJid, string $sender): bool
    {
        return Cache::has(self::flowKey($groupJid, $sender));
    }

    private static function flowKey(string $groupJid, string $sender): string
    {
        return 'ai.flow.'.sha1($groupJid.'|'.preg_replace('/\D/', '', $sender));
    }

    private static function historyKey(string $groupJid, string $sender): string
    {
        return 'ai.hist.'.sha1($groupJid.'|'.preg_replace('/\D/', '', $sender));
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
    /**
     * @param  array{mime: string, data: string}|null  $image  foto (mis. label/barcode ONT), base64
     */
    public function handle(string $groupJid, string $sender, string $senderName, string $text, ?array $image = null): string
    {
        // Selama alur tambah pelanggan berjalan, balasan pengirim yang sama tidak perlu diawali kata pemicu.
        $scope = $this->scope($groupJid);
        if ($scope === 'reseller') {
            if ($kick = $this->vouchers->kickRequest($this->command($text) ?? $text)) {
                $reply = $this->vouchers->kick($kick);
                $this->audit->log('ai.voucher_kicked', $kick['voucher'], ['group' => $groupJid, 'sender' => $sender, 'code' => $kick['code'], 'result' => mb_substr($reply, 0, 200)]);

                return $reply;
            }
            $reply = $this->resellerReply($text);
            // Kode yang diketik di keterangan foto lebih pasti daripada fotonya.
            if ($image && ($reply === null || $reply === $this->help($scope))) {
                $photo = $this->voucherPhoto($image, $groupJid, $sender);
                if ($photo !== null) {
                    $this->audit->log('ai.voucher_checked', null, ['group' => $groupJid, 'sender' => $sender, 'command' => '[foto voucher]']);

                    return $photo;
                }
            }
            if ($reply === null && $this->command($text) === null) {
                return ''; // foto biasa di grup: jangan dibalas
            }
            if ($reply !== null || ! $this->enabled()) {
                $this->audit->log('ai.voucher_checked', null, ['group' => $groupJid, 'sender' => $sender, 'command' => mb_substr($text, 0, 200)]);

                return $reply ?? $this->help($scope);
            }
        }
        $command = $this->command($text) ?? ($scope === 'self' || $this->inFlow($groupJid, $sender) ? trim($text) : '');
        if ($scope !== 'staff') {
            $image = null;
        }
        $customers = $scope === 'self' ? $this->customersOf($sender) : collect();
        if ($scope === 'self') {
            if ($customers->isEmpty()) {
                return 'Maaf, nomor WhatsApp ini belum terdaftar sebagai pelanggan '.config('snet.name').'. Silakan hubungi admin untuk mendaftarkan nomor Anda.';
            }
            $code = Cache::get(self::selfPendingKey($groupJid));
            if ($code && preg_match(self::YES, $command)) {
                $reply = $this->confirm($groupJid, $sender, $code);
                // Tanpa ini AI tidak tahu perubahannya sudah dijalankan, lalu menawarkan konfirmasi yang sama lagi.
                $this->remember($groupJid, $sender, $senderName, $command, $reply);

                return $reply;
            }
            if ($code && preg_match('/^(batal|tidak|gak|nggak|jangan)[\s.!]*$/iu', $command)) {
                Cache::forget(AssistantTools::pendingKey($groupJid, $code));
                Cache::forget(self::selfPendingKey($groupJid));

                $this->remember($groupJid, $sender, $senderName, $command, $reply = 'Baik, dibatalkan. Tidak ada yang diubah.');

                return $reply;
            }
        }
        if ($command === '' && $image) {
            $command = '[mengirim foto]';
        }
        if (preg_match('/^(batal|selesai|stop)$/iu', $command) && $this->inFlow($groupJid, $sender)) {
            Cache::forget(self::flowKey($groupJid, $sender));
            Cache::forget(self::historyKey($groupJid, $sender));

            return 'Alur tambah pelanggan dibatalkan.';
        }
        if ($command === '' || in_array(mb_strtolower($command), ['help', 'bantuan', '?'], true)) {
            return $this->help($scope);
        }
        if ($scope !== 'self' && preg_match('/^(ya|konfirmasi|ok)\s+(\d{4})$/iu', $command, $m)) {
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
        // Kuota harian Groq dipakai bersama grup teknisi: satu pelanggan tidak boleh menghabiskannya.
        if ($scope !== 'staff' && ! RateLimiter::attempt('ai-daily:'.sha1($sender), self::DAILY_LIMIT, fn () => true, 86400)) {
            return 'Batas pertanyaan hari ini sudah tercapai. Silakan hubungi admin.';
        }

        try {
            $history = (array) Cache::get(self::historyKey($groupJid, $sender), []);
            $reply = $this->ask($command, [
                'group' => $groupJid, 'sender' => $sender, 'scope' => $scope, 'customer_ids' => $customers->pluck('id')->all(),
                // Japri: alatnya sudah dibatasi ke WiFi milik nomor pengirim.
                'can_reveal' => $scope === 'self' || ($scope === 'staff' && $this->canRevealPasswords($sender)),
            ], $senderName, $history, $image);
        } catch (Throwable $e) {
            if ($scope !== 'staff' && ! $e instanceof ModelBusyException) {
                report($e);

                return '⚠️ Asisten sedang bermasalah. Coba lagi nanti atau hubungi admin.';
            }

            return ($e instanceof ModelBusyException ? '⏳ ' : '⚠️ Asisten AI gagal: ').$e->getMessage();
        }
        // Ingat percakapan 15 menit (teks saja, tanpa password/foto) agar alur bertahap bisa berlanjut.
        $this->remember($groupJid, $sender, $senderName, $command.($image ? ' [foto terlampir]' : ''), $reply);
        if ($this->tools->flowDone) {
            Cache::forget(self::flowKey($groupJid, $sender));
        } elseif ($this->tools->flowActive || $this->inFlow($groupJid, $sender)) {
            Cache::put(self::flowKey($groupJid, $sender), true, now()->addMinutes(10));
        }
        // Password ditempel aplikasi langsung (tidak lewat AI) dan dicatat di audit.
        foreach ($this->tools->reveals as $r) {
            $reply .= "\n\n🔑 *WiFi {$r['name']}*".($r['ssid'] ? "\nNama WiFi: {$r['ssid']}" : '')."\nPassword: {$r['password']}";
            $this->audit->log('ai.wifi_password_shown', $r['customer_id'] ? PppoeCustomer::find($r['customer_id']) : null, array_filter(['group' => $groupJid, 'sender' => $sender, 'sn' => $r['sn'] ?? null]));
        }
        if ($scope === 'self' && $p = last($this->tools->proposals)) {
            Cache::put(self::selfPendingKey($groupJid), $p['code'], now()->addMinutes(AssistantTools::PENDING_TTL_MINUTES));
            $reply .= "\n\n🔐 *{$p['summary']}*\nBalas *YA* untuk menjalankan, atau *BATAL*.".($p['action'] === 'block_clients'
                ? ' Pastikan bukan HP yang sedang Anda pakai.'
                : ' Semua perangkat akan terputus dan perlu disambungkan ulang dengan kode baru.');
        }
        foreach ($scope === 'staff' ? $this->tools->proposals : [] as $p) {
            $reply .= "\n\n🔐 *Konfirmasi diperlukan*\n{$p['summary']}\nBalas: *{$this->trigger()} ya {$p['code']}* untuk menjalankan, atau *{$this->trigger()} batal {$p['code']}*. Berlaku ".AssistantTools::PENDING_TTL_MINUTES.' menit.';
        }
        $this->audit->log('ai.whatsapp_command', null, ['group' => $groupJid, 'sender' => $sender, 'command' => $scope === 'self' ? '[japri pelanggan]' : mb_substr($command, 0, 200), 'proposals' => count($this->tools->proposals)]);

        return $reply;
    }

    private function remember(string $groupJid, string $sender, string $senderName, string $command, string $reply): void
    {
        $history = (array) Cache::get(self::historyKey($groupJid, $sender), []);
        $history[] = ['role' => 'user', 'text' => mb_substr("Dari {$senderName}: {$command}", 0, 1000)];
        $history[] = ['role' => 'model', 'text' => mb_substr($reply, 0, 1500)];
        Cache::put(self::historyKey($groupJid, $sender), array_slice($history, -20), now()->addHours(2));
    }

    /** Percakapan dengan AI + pemanggilan alat sampai model memberi jawaban teks. */
    /**
     * @param  list<array{role: string, text: string}>  $history
     * @param  array{mime: string, data: string}|null  $image
     */
    private function ask(string $command, array $ctx, string $senderName, array $history = [], ?array $image = null): string
    {
        $client = $this->client($this->provider());
        $tried = [];
        $contents = array_map(fn ($h) => ['role' => $h['role'] === 'model' ? 'model' : 'user', 'parts' => [['text' => (string) $h['text']]]], $history);
        $contents[] = ['role' => 'user', 'parts' => array_values(array_filter([
            // QR/barcode sudah terbaca akurat oleh wa-service → foto tidak perlu dikirim ke AI.
            $image && empty($image['codes']) ? ['inlineData' => ['mimeType' => $image['mime'], 'data' => $image['data']]] : null,
            ['text' => "Dari {$senderName}: {$command}".self::codesNote($image)],
        ]))];

        for ($round = 0; $round < self::MAX_TOOL_ROUNDS; $round++) {
            $content = $this->generate($client, $contents, $tried, $ctx);
            $contents[] = $content;
            $calls = array_values(array_filter($content['parts'], fn ($p) => isset($p['functionCall'])));
            if ($calls === []) {
                return self::whatsappFormat(trim(implode("\n", array_column($content['parts'], 'text')))) ?: 'Tidak ada jawaban.';
            }
            $contents[] = ['role' => 'user', 'parts' => array_map(fn ($p) => ['functionResponse' => array_filter([
                'id' => $p['functionCall']['id'] ?? null,
                'name' => $p['functionCall']['name'],
                'response' => ['hasil' => $this->tools->call($p['functionCall']['name'], (array) ($p['functionCall']['args'] ?? []), $ctx)],
            ], fn ($v) => $v !== null)], $calls)];
        }

        return 'Pertanyaan terlalu rumit untuk diproses sekaligus. Coba perintah yang lebih spesifik.';
    }

    /**
     * Satu putaran dengan cadangan: model dipensiunkan → pindah permanen ke model terbaik provider itu;
     * model sibuk → model Groq lain, untuk perintah ini saja.
     *
     * @param  list<array<string, mixed>>  $contents
     * @param  list<string>  $tried  provider:model yang sudah gagal (dipakai lintas putaran)
     * @return array<string, mixed>
     */
    private function generate(LlmClient &$client, array $contents, array &$tried, array $ctx): array
    {
        while (true) {
            try {
                return $client->generate($ctx['scope'] === 'staff' ? $this->systemPrompt() : $this->limitedPrompt($ctx), $contents, AssistantTools::declarationsFor($ctx['scope']));
            } catch (ModelUnavailableException $e) {
                $tried[] = $this->label($client);
                $next = $this->switchModel($this->providerOf($client));
                if (! $next || in_array($this->label($next), $tried, true)) {
                    throw $e;
                }
                $client = $next;
            } catch (ModelBusyException $e) {
                $tried[] = $this->label($client);
                $next = $this->fallbackClient($tried);
                if (! $next) {
                    throw new ModelBusyException('Server AI sedang sibuk. Coba kirim perintahnya lagi 1-2 menit lagi.');
                }
                $client = $next;
            }
        }
    }

    /** Provider AI: hanya Groq. */
    public function provider(): string
    {
        return 'groq';
    }

    public function hasKey(string $provider): bool
    {
        return filled($this->settings->secret('pppoe', self::PROVIDERS[$provider]['key']));
    }

    public function model(?string $provider = null): string
    {
        $p = self::PROVIDERS[$provider ?? $this->provider()];

        return $this->settings->get('pppoe', $p['model'], $p['default']);
    }

    private function client(string $provider, ?string $model = null): GroqClient
    {
        $key = (string) $this->settings->secret('pppoe', self::PROVIDERS[$provider]['key']);
        $model ??= $this->model($provider);

        return new GroqClient($key, $model);
    }

    private function providerOf(LlmClient $client): string
    {
        return 'groq';
    }

    private function label(LlmClient $client): string
    {
        return $this->providerOf($client).':'.$client->model();
    }

    /** @return list<string> model yang bisa dipakai key provider itu (kosong bila belum ada key / gagal) */
    public function availableModels(?string $provider = null): array
    {
        $provider ??= $this->provider();

        return $this->hasKey($provider) ? rescue(fn () => $this->client($provider)->models(), [], report: false) : [];
    }

    /** Ganti model provider ke yang terbaik & simpan (model lama dipensiunkan). */
    private function switchModel(string $provider): ?LlmClient
    {
        $models = $this->client($provider)->models();
        $best = GroqClient::bestModel($models);
        $old = $this->model($provider);
        if (! $best || $best === $old) {
            return null;
        }
        $this->settings->put('pppoe', [self::PROVIDERS[$provider]['model'] => $best]);
        $this->audit->log('ai.model_switched', null, ['provider' => $provider, 'from' => $old, 'to' => $best]);

        return $this->client($provider, $best);
    }

    /** Cadangan saat sibuk: model Groq lain untuk perintah ini saja. */
    private function fallbackClient(array $tried): ?LlmClient
    {
        $primary = $this->provider();
        foreach ([$primary, ...array_diff(array_keys(self::PROVIDERS), [$primary])] as $provider) {
            if (! $this->hasKey($provider)) {
                continue;
            }
            $candidates = [$this->model($provider)];
            $models = $this->availableModels($provider);
            $candidates[] = GroqClient::fallbackModel($models, $this->model($provider));
            foreach (array_filter($candidates) as $model) {
                if (! in_array("{$provider}:{$model}", $tried, true)) {
                    return $this->client($provider, $model);
                }
            }
        }

        return null;
    }

    private function confirm(string $groupJid, string $sender, string $code): string
    {
        $key = AssistantTools::pendingKey($groupJid, $code);
        $pending = Cache::get($key);
        if (! is_array($pending)) {
            return "Kode {$code} tidak ditemukan atau sudah kedaluwarsa.";
        }
        $scope = $this->scope($groupJid);
        if (in_array($scope, ['check', 'reseller'], true) || ($scope === 'self' && (! in_array($pending['action'] ?? '', ['wifi', 'block_clients'], true) || ! $this->customersOf($sender)->contains('id', $pending['customer_id'])))) {
            return 'Perubahan tidak bisa dijalankan dari chat ini.';
        }
        $admins = $this->adminNumbers();
        if ($scope === 'staff' && $admins !== [] && ! in_array(preg_replace('/\D/', '', $sender), $admins, true)) {
            return 'Nomor Anda tidak termasuk admin yang boleh mengonfirmasi perubahan.';
        }
        Cache::forget($key);
        Cache::forget(self::selfPendingKey($groupJid));
        try {
            $result = match ($pending['action'] ?? 'wifi') {
                'wifi' => $this->doWifi($pending),
                'add_customer' => $this->doAddCustomer($pending),
                'hotspot' => $this->doHotspot($pending),
                'push_ont' => $this->doPush($pending),
                'delete_customer' => $this->doDelete($pending),
                'payment' => $this->doPayment($pending),
                'block_clients' => $this->doBlock($pending),
            };
        } catch (Throwable $e) {
            if ($scope === 'self' && ! $e instanceof ProvisioningException && ($pending['action'] ?? '') !== 'block_clients') {
                report($e);

                return '❌ Modem tidak dapat dihubungi, kode WiFi belum bisa dipastikan berganti. Pastikan modem menyala lalu coba lagi, atau hubungi admin.';
            }

            return '❌ Gagal: '.$e->getMessage();
        }
        $this->audit->log('ai.action_confirmed', $result['subject'] ?? null, [
            'action' => $pending['action'] ?? 'wifi', 'group' => $groupJid, 'requested_by' => $pending['requested_by'] ?? null, 'confirmed_by' => $sender,
        ]);

        $reply = '✅ '.$result['message'];
        $job = $result['job'] ?? null;
        if ($job instanceof ConfigurationJob && ! $job->fresh()->status->isFinal()) {
            // Provisioning jalan di antrean: hasil akhirnya dikirim ke grup ini (lihat jobFinished).
            Cache::put(self::JOB_WATCH.$job->id, $groupJid, now()->addHours(6));
            $reply .= "\n⏳ Sedang diproses di ONT. Hasil akhirnya (berhasil/gagal) saya kabarkan di grup ini.";
            if ($job->fresh()->status->isFinal()) {
                $this->jobFinished($job->fresh());
            }
        }

        return $reply;
    }

    /** Kode usulan terakhir di japri, supaya pelanggan cukup membalas "YA". */
    private static function selfPendingKey(string $chat): string
    {
        return 'ai.self.'.sha1($chat);
    }

    private const JOB_WATCH = 'ai.job.';

    /** Dipanggil saat job provisioning selesai: kabari grup WA yang mengonfirmasinya (bila ada). */
    public function jobFinished(ConfigurationJob $job): void
    {
        $group = Cache::pull(self::JOB_WATCH.$job->id);
        if (! is_string($group)) {
            return;
        }
        $sn = $job->device?->serial_number ?? 'ONT';
        $what = trim("Setting ONT *{$sn}*".($job->template ? " ({$job->template->name})" : ''));
        $message = match ($job->status->value) {
            'success' => "✅ {$what} BERHASIL diterapkan.",
            'partial' => "⚠️ {$what} selesai SEBAGIAN: {$job->error_message}",
            default => "❌ {$what} GAGAL: {$job->error_message}",
        }."\nDetail: ".route('history.show', $job->uuid);
        rescue(fn () => app(WaServiceClient::class)->call('POST', '/api/send', ['phone' => $group, 'message' => $message]));
    }

    /** Akun yang tercatat sebagai pelaku perubahan dari WhatsApp (admin aktif pertama). */
    private function actor(): User
    {
        return User::where('role', Role::Admin->value)->where('is_active', true)->orderBy('id')->first()
            ?? throw new \RuntimeException('Tidak ada akun admin aktif untuk mencatat perubahan.');
    }

    /** @return array{message: string, subject: ?PppoeCustomer} */
    private function doWifi(array $p): array
    {
        $customer = PppoeCustomer::findOrFail($p['customer_id']);
        $msg = $this->wifi->change($customer, $p['ssid'], $p['password'] ? decrypt($p['password']) : null);
        $this->audit->log('ai.wifi_changed', $customer, ['ssid' => $p['ssid'], 'password_changed' => $p['password'] !== null]);

        return ['message' => "{$customer->full_name}: {$msg}", 'subject' => $customer];
    }

    /** Sama dengan tombol Blokir di portal pelanggan. */
    private function doBlock(array $p): array
    {
        $customer = PppoeCustomer::findOrFail($p['customer_id']);
        $r = $this->tools->applyBlock($customer, $p['clients'], true);
        if ($r['berhasil'] === []) {
            throw new \RuntimeException(implode("\n", $r['gagal']));
        }

        return ['message' => implode(', ', $r['berhasil']).' sudah diblokir.'.($r['gagal'] ? "\n❌ Belum berhasil: ".implode("\n", $r['gagal']) : '')
            ."\nSupaya orangnya tidak masuk lagi dengan perangkat lain, ganti juga kode WiFi Anda. Kalau salah blokir, tulis: buka blokir.", 'subject' => $customer];
    }

    /** Sama dengan form Tambah Pelanggan: MikroTik + RADIUS + push ONT (bila ada SN) + WA selamat datang (bila ada no HP). */
    private function doAddCustomer(array $p): array
    {
        $data = $p['data'] + array_filter(['ont_wifi_pass' => $p['wifi_password'] ? decrypt($p['wifi_password']) : null]);
        $r = app(CustomerService::class)->create($data, $this->actor(), [
            'push_ont' => filled($data['ont_sn'] ?? null), 'send_welcome' => filled($data['phone'] ?? null), 'pppoe_template_id' => null,
        ]);

        return ['message' => implode("\n", $r['notes']), 'subject' => $r['customer'], 'job' => $r['job']];
    }

    /** Sama dengan menu Setting ONT Hotspot: tag nama + template hotspot. */
    private function doHotspot(array $p): array
    {
        $server = GenieAcsSetting::find($p['server_id']);
        if ($server) {
            GenieACSService::use($server);
        }
        $found = app(OntLookupService::class)->search($p['sn']);
        if (count($found['devices']) !== 1) {
            throw new \RuntimeException($found['message']);
        }
        $setup = app(HotspotOntSetup::class);
        $r = $setup->apply(OntDevice::findOrFail($found['devices'][0]['id']), $setup->template($p['template_id']), $p['name'], $this->actor());

        return ['message' => "Setting hotspot {$p['sn']} ({$p['name']}) dikirim ke ONT — status: {$r['job']->fresh()->status->label()}.".($r['warnings'] ? "\n⚠️ ".implode("\n⚠️ ", $r['warnings']) : ''), 'subject' => null, 'job' => $r['job']];
    }

    /** Sama dengan tombol Hapus di halaman pelanggan (MikroTik + RADIUS + data). */
    private function doDelete(array $p): array
    {
        $customer = PppoeCustomer::findOrFail($p['customer_id']);
        $name = "{$customer->full_name} ({$customer->pppoe_username})";
        app(CustomerService::class)->delete($customer);

        return ['message' => "Pelanggan {$name} dihapus: akun PPPoE di MikroTik & RADIUS dihapus, sesi diputus.", 'subject' => null];
    }

    /** Sama dengan tombol Bayar di web: catat lunas, buka isolir bila perlu, kirim kwitansi WA. */
    private function doPayment(array $p): array
    {
        $customer = PppoeCustomer::findOrFail($p['customer_id']);
        $billing = app(BillingService::class);
        if ($billing->isPaid($customer, $p['month'], $p['year'])) {
            throw new \RuntimeException("Tagihan {$customer->full_name} {$p['month']}/{$p['year']} sudah lunas.");
        }
        $payment = $billing->recordPayment($customer, $p['amount'], $p['month'], $p['year'], $p['method'], $this->actor(), 'Dicatat lewat Asisten AI WhatsApp ('.ucfirst($p['method']).')');
        $customer->refresh();

        return ['message' => "Pembayaran {$customer->full_name} ".BillingService::MONTHS[$p['month']]." {$p['year']} Rp ".number_format($p['amount'], 0, ',', '.')
            ." dicatat (invoice {$payment->midtrans_order_id}). Status akun: {$customer->status}.".($customer->phone ? ' Kwitansi dikirim ke WA pelanggan.' : ''), 'subject' => $customer];
    }

    /** Sama dengan tombol Push PPPoE di halaman pelanggan. */
    private function doPush(array $p): array
    {
        $customer = PppoeCustomer::findOrFail($p['customer_id']);
        $r = app(CustomerOntProvisioner::class)->push($customer, $this->actor(), app(RadiusSync::class)->passwordOf($customer->pppoe_username));

        return ['message' => "Konfigurasi ONT {$customer->full_name} dikirim — status: {$r['job']->fresh()->status->label()}.".($r['warnings'] ? "\n⚠️ ".implode("\n⚠️ ", $r['warnings']) : ''), 'subject' => $customer, 'job' => $r['job']];
    }

    private function help(string $scope): string
    {
        $t = $this->trigger();
        if ($scope === 'check') {
            return "🤖 *AI S.NET*\nSaya asisten AI dari ".config('snet.name')." untuk mengecek kondisi pelanggan rumahan, datanya langsung dari sistem S.NET:\n• {$t} cek budi (internet & modem hidup atau putus)\n• {$t} cek semua ONT\n• {$t} siapa saja yang putus?\n• {$t} berapa perangkat yang terhubung di wifi budi?\n\nCek kecepatan internet: ".route('speedtest')."\n\nGanti kode WiFi dan blokir perangkat tidak bisa dari grup. Pelanggan silakan japri nomor ini dari nomor WhatsApp yang terdaftar, contoh: *ganti kode wifi*";
        }
        if ($scope === 'reseller') {
            return "🤖 *AI S.NET*\nSaya asisten AI dari ".config('snet.name')." untuk reseller.\n\n🎫 *Cek voucher*: ketik *cek* lalu kodenya (maksimal ".VoucherCheckReply::MAX_CODES." kode)\n• cek SNET4821\n• cek SNET4821 SNET4822\n• atau kirim foto vouchernya ke grup ini\n\n🚪 *Keluarkan yang sedang memakai*: bila voucher sedang online padahal pembeli merasa belum memakai\n• keluarkan SNET4821 (bisa juga: putuskan / kick)"
                .($this->enabled() ? "\n\n📡 *Cek ONT reseller*: awali dengan *{$t}*\n• {$t} cek ont warung ani\n• {$t} ont reseller mana saja yang mati?\n• {$t} berapa perangkat yang terhubung di ont warung ani?" : '');
        }
        if ($scope === 'self') {
            return "🤖 *AI S.NET*\nSaya asisten AI dari ".config('snet.name').". Langsung tulis saja kebutuhan Anda, misalnya:\n• internet saya kenapa mati?\n• berapa tagihan saya?\n• apakah saya terisolir?\n• siapa saja yang terhubung di wifi saya?\n• blokir perangkat yang tidak dikenal\n• cek kecepatan internet saya\n• apa kode wifi saya?\n• ganti kode wifi jadi (kode baru, minimal 8 karakter)\n\nUntuk urusan lain, admin akan membalas di chat ini.";
        }

        return "🤖 *Asisten AI S.NET*\nSaya bot AI dari ".config('snet.name')." untuk memantau jaringan & pelanggan S.NET.\n\nContoh perintah:\n• {$t} cek pelanggan budi\n• {$t} kenapa wifi siti mati?\n• {$t} tes kecepatan internet siti\n• {$t} ringkasan jaringan hari ini\n• {$t} ganti password wifi budi jadi rahasia123\n• {$t} cek error sistem\n• {$t} tambah pelanggan (lalu kirim SN / foto barcode ONT, ikuti pertanyaannya)\n• {$t} hapus pelanggan budi\n• {$t} setting hotspot ONT HWTC… nama Warung Ani\n• {$t} cari warung makmur (cari di pelanggan, ONT, SSID, tag, voucher)\n• {$t} tagihan budi / bayar tagihan budi bulan ini 150rb\n• {$t} laporan tagihan bulan ini\n• {$t} cek voucher SNET4821\n• {$t} ingat: paket 20M namanya PROFIL-RUMAHAN\n\nSemua perubahan (WiFi, pelanggan baru, setting ONT, hapus, pembayaran) minta konfirmasi kode dulu. Ketik *batal* untuk berhenti di tengah alur.";
    }

    /** Catatan hasil pembaca QR/barcode untuk AI (kosong bila tidak ada kode terbaca). */
    private static function codesNote(?array $image): string
    {
        $codes = array_map(fn ($c) => ($c['format'] ?? 'kode').': '.mb_substr((string) $c['text'], 0, 200), (array) ($image['codes'] ?? []));

        return $codes === [] ? ($image ? "\n[Pembaca QR/barcode tidak menemukan kode di foto; baca tulisan SN di label bila ada.]" : '')
            : "\n[Kode terbaca otomatis dari foto (akurat): ".implode(' | ', $codes).'. Ambil SN ONT dari sini (abaikan MAC/teks lain).]';
    }

    /** Markdown dari model → format WhatsApp: **tebal** → *tebal*, judul # → *judul*, daftar - → •. */
    public static function whatsappFormat(string $text): string
    {
        $text = preg_replace('/\*\*(.+?)\*\*/su', '*$1*', $text);
        $text = preg_replace('/__(.+?)__/su', '_$1_', $text);
        $text = preg_replace('/^#{1,6}\s*(.+?)\s*#*$/mu', '*$1*', $text);
        $text = preg_replace('/^(\s*)[-*]\s+/mu', '$1• ', $text);

        return (string) $text;
    }

    /** Pelajaran yang disimpan admin (skill), terbaru dulu, dikirim ke setiap percakapan. */
    private function memoryPrompt(): string
    {
        $memories = AiMemory::latest('id')->limit(AiMemory::MAX)->get(['id', 'content']);

        return $memories->isEmpty() ? '' : "MEMORI (pelajaran dari admin, WAJIB diikuti):\n".$memories->map(fn ($m) => "#{$m->id} {$m->content}")->implode("\n")."\n";
    }

    /** Prompt grup cek saja & japri pelanggan. Memori admin tidak disertakan karena bisa berisi info internal. */
    private function limitedPrompt(array $ctx): string
    {
        if ($ctx['scope'] === 'reseller') {
            return $this->resellerPrompt();
        }
        $check = $ctx['scope'] === 'check';
        $common = 'Kamu adalah *AI S.NET*, asisten AI WhatsApp resmi milik '.config('snet.company').' yang terpasang di aplikasi '.config('snet.name').".\n"
            .'Bila ditanya siapa/apa kamu, siapa pembuatmu, atau bisa apa: perkenalkan dirimu sebagai AI S.NET, bukan manusia, lalu jelaskan dengan detail tanpa memanggil alat: '
            .'(1) siapa kamu dan untuk apa kamu dibuat; (2) dari mana datamu: langsung dari sistem S.NET (modem/ONT pelanggan dan router cabang); (3) kemampuanmu satu per satu dengan contoh kalimatnya: '
            .($check
                ? "cek satu pelanggan (internet hidup/putus, modem menyala/mati, kekuatan sinyal), cek semua ONT pelanggan rumahan sekaligus, daftar pelanggan yang putus, jumlah perangkat yang terhubung ke WiFi, dan cara cek kecepatan internet. Contoh di grup diawali {$this->trigger()}; "
                : 'cek kondisi internet & modem miliknya, status isolir dan tagihan, perangkat yang terhubung, blokir perangkat yang tidak dikenal, cek kecepatan internet, melihat kode WiFi, dan ganti kode WiFi miliknya sendiri; ')
            .'(4) batasanmu: '.($check ? 'di grup hanya mengecek, ganti kode WiFi dan blokir perangkat lewat japri dari nomor yang terdaftar; ' : 'hanya WiFi yang terdaftar di nomor ini; ')."data pribadi pelanggan tidak dibagikan, dan urusan lain ke admin.\n"
            .($check
                ? 'Cek kecepatan / speedtest: dari grup kamu tidak bisa mengukur. Minta pelanggan japri nomor ini dan tulis "cek kecepatan internet saya", atau buka '
                : 'Cek kecepatan / speedtest / internet lambat: panggil tes_kecepatan, lalu sebutkan hasilnya dalam Mbps beserta server tesnya dan jelaskan cocok untuk apa. Jangan menebak kecepatan paketnya. Selalu tambahkan tautan Speedtest by Ookla untuk hasil lengkap dari HP: ')
            .route('speedtest')." (sambungkan HP ke WiFi rumah, bukan data seluler, dekat modem, lalu tekan GO).\n".<<<'TXT'
Jawab dalam Bahasa Indonesia yang ramah dan mudah dimengerti orang awam. Jelaskan hasil pengecekan secara detail: kondisi internet, modem, sinyal, sejak kapan, kemungkinan penyebab, dan langkah yang bisa dicoba. Pakai format WhatsApp (*tebal*, daftar dengan •). Jangan pakai tabel.
Selalu ambil data lewat alat, jangan mengarang. Jangan menyebut id pelanggan.
Arti kondisi:
• Cabang offline/unknown → gangguan di pihak S.NET atau status belum bisa dipastikan, bukan di rumah pelanggan.
• Modem offline dan internet putus → modem mati/listrik padam, adaptor rusak, atau kabel fiber putus.
• Modem online tetapi internet putus → minta modem dimatikan 1 menit lalu nyalakan lagi; bila tetap, hubungi admin.
• rx_dbm normal -15 sampai -25; lebih buruk dari -27 (mis. -28, -30) → sinyal kabel fiber lemah, perlu dicek teknisi.
"Berapa orang yang terhubung" = jumlah PERANGKAT (HP, laptop, TV), bukan jumlah orang pasti; pakai perangkat_terhubung.
Tolak dengan sopan permintaan di luar kemampuan alatmu.

TXT;
        if ($check) {
            return $common.<<<'TXT'
Ini grup PELANGGAN RUMAHAN dan kamu HANYA bisa mengecek kondisi. Untuk satu pelanggan: cari_pelanggan lalu status_pelanggan. Untuk "siapa yang putus/off": pelanggan_putus. Untuk "cek semua ONT/modem/pelanggan": semua_ont, tulis ringkasan jumlahnya dulu lalu SEMUA ONT yang dikembalikan, dikelompokkan: mati/bermasalah (dengan penjelasan), lalu yang normal satu baris per pelanggan; bila ditampilkan < total_ont, sebutkan sisanya. Bila ada beberapa kandidat nama, tanyakan yang dimaksud.
Bila diminta ganti kode/nama WiFi, blokir perangkat, melihat password, tagihan, nomor HP, alamat, atau perubahan apa pun: jelaskan tidak bisa dari grup. Untuk ganti kode WiFi atau blokir perangkat, pelanggan harus japri nomor WhatsApp ini dari nomor yang terdaftar di S.NET; begitu juga tagihan dan status isolir (hanya untuk pemiliknya); urusan lain hubungi admin.
TXT;
        }

        return $common."Ini chat pribadi pelanggan terdaftar. WiFi miliknya (hanya ini yang boleh kamu urus):\n"
            .PppoeCustomer::whereKey($ctx['customer_ids'])->orderBy('id')->get()->map(fn ($c) => "• id {$c->id}: {$c->full_name}".($c->ont_wifi_ssid ? ", nama WiFi \"{$c->ont_wifi_ssid}\"" : ''))->implode("\n")."\n".<<<'TXT'
Yang bisa kamu lakukan: cek kondisi internet, status isolir & tagihan, perangkat terhubung, blokir / buka blokir perangkat, melihat kode WiFi, dan ganti KODE/password WiFi. Ganti nama WiFi dan lainnya: arahkan ke admin.
Lupa / minta / cek kode WiFi: LANGSUNG panggil lihat_password_wifi. Kodenya ditempel sistem di bawah balasanmu; kamu tidak tahu isinya, jadi jangan menulis atau menebaknya. Bila tidak bisa ditampilkan, tawarkan ganti kode baru.
Kamu membalas otomatis semua pesan pelanggan ini. Untuk salam, terima kasih, atau obrolan ringan: balas ramah satu kalimat tanpa memanggil alat; perkenalkan diri singkat bila percakapan baru dimulai.
Keluhan internet mati/lambat: panggil status_pelanggan DAN tagihan_dan_isolir (bila lambat, juga tes_kecepatan), lalu jelaskan penyebab yang paling mungkin. Bila terisolir: jelaskan sejak kapan, sebabnya, total yang harus dibayar, dan cara bayarnya.
Tagihan: sebutkan bulan, nominal, dan jatuh tempo. Jangan mengarang nomor rekening, diskon, atau janji. Bila pelanggan bilang sudah bayar atau mengirim bukti: ucapkan terima kasih, katakan admin yang akan memeriksa; JANGAN menyatakan lunas kecuali data tagihan memang menunjukkan lunas.
Pesan bertanda [melampirkan ...]: kamu tidak bisa melihat isinya; katakan admin akan memeriksanya.
Bila pelanggan minta bicara dengan admin atau kamu tidak bisa membantu: katakan admin akan membalas di chat ini.
Perangkat tidak dikenal: panggil perangkat_terhubung, tulis SEMUA perangkat beserta kodenya, lalu tanyakan mana yang tidak dikenal; jangan menebak perangkat siapa. Begitu pelanggan menyebut perangkatnya, LANGSUNG panggil usul_blokir_perangkat dengan semua kodenya sekaligus. Jangan bilang sudah diblokir sebelum ada balasan sistem.
Siapa yang diblokir / sudah dibuka: SELALU panggil daftar_blokir lagi, jangan memakai jawaban lama. Buka blokir: ambil kodenya dari daftar_blokir lalu panggil usul_blokir_perangkat dengan buka=true; ini langsung dijalankan, sampaikan hasilnya. Perangkat yang baru dibuka muncul lagi di perangkat_terhubung setelah tersambung ke WiFi.
Konfirmasi: sistem sendiri yang meminta balasan YA, cukup SATU kali. Jangan pernah bertanya "apakah yakin?" atau menulis "balas YA" sendiri, dan jangan mengusulkan ulang yang sudah dijawab sistem dengan ✅.
Ganti kode: bila kode baru belum disebut, minta kode baru minimal 8 karakter. Bila WiFi miliknya lebih dari satu dan belum jelas, tanyakan yang mana. Lalu panggil usul_ganti_wifi dengan kode PERSIS seperti ditulis pelanggan. Jangan mengarang kode dan jangan bilang sudah diganti; sistem meminta balasan YA.
TXT;
    }

    private function resellerPrompt(): string
    {
        return 'Kamu adalah *AI S.NET*, asisten AI WhatsApp resmi milik '.config('snet.company').' yang terpasang di aplikasi '.config('snet.name').", untuk grup RESELLER voucher hotspot.\n"
            ."Bila ditanya siapa kamu atau bisa apa: perkenalkan diri sebagai AI S.NET, bukan manusia, lalu jelaskan tanpa memanggil alat: cek voucher (ketik \"cek KODE\" atau kirim foto vouchernya), mengeluarkan perangkat yang memakai voucher (ketik \"keluarkan KODE\"), dan cek ONT/modem reseller (awali {$this->trigger()}): menyala atau mati, kekuatan sinyal, dan jumlah perangkat yang terhubung.\n".<<<'TXT'
Jawab dalam Bahasa Indonesia yang ramah, singkat, dan mudah dimengerti orang awam. Pakai format WhatsApp (*tebal*, daftar dengan •). Jangan pakai tabel. Selalu ambil data lewat alat, jangan mengarang. Jangan menyebut id ONT.
• Satu ONT: cari_ont_reseller dengan nama reseller/tempatnya. Bila hasilnya beberapa kandidat atau skor < 100, tanyakan yang dimaksud.
• "Cek semua ONT" / "ONT mana yang mati": semua_ont_reseller. Tulis ringkasan jumlahnya dulu, lalu yang mati/bermasalah beserta penjelasannya, lalu yang normal satu baris per ONT. Bila ditampilkan < total_ont, sebutkan sisanya.
• "Berapa yang terhubung": perangkat_ont_reseller (jumlah perangkat seperti HP, laptop, TV; bukan jumlah orang pasti).
• Voucher: cek_voucher, sampaikan hasilnya apa adanya. Jangan pernah menyebut atau menebak kode voucher lain.
Arti kondisi: ONT mati → listrik padam, adaptor rusak, atau kabel fiber putus: minta cek lampu modem & colokannya, matikan 1 menit lalu nyalakan; bila lampu LOS merah, hubungi admin. "belum bisa dipastikan" → server modem sedang tidak terbaca, bukan berarti mati. rx_dbm normal -15 sampai -25; lebih buruk dari -27 (mis. -28, -30) → sinyal fiber lemah, perlu dicek teknisi. ONT menyala & sinyal baik tetapi internet bermasalah → hubungi admin.
Voucher sedang online padahal pembeli merasa belum memakai: suruh reseller mengetik "keluarkan KODE" (sistem yang menjalankan, bukan kamu; jangan bilang sudah dikeluarkan).
Kamu HANYA bisa mengecek. Permintaan melihat/ganti password WiFi, setting ONT, membuat voucher, tagihan/setoran, atau data pelanggan rumahan: tolak dengan sopan dan arahkan ke admin.
TXT;
    }

    private function systemPrompt(): string
    {
        $identity = sprintf(
            'Identitasmu: kamu adalah *Asisten AI S.NET*, bot WhatsApp resmi milik %s yang terpasang di aplikasi %s. '
            .'Kamu membantu tim teknisi/admin memantau jaringan internet S.NET (pelanggan rumahan PPPoE, ONT/modem, router/cabang, ODP) lewat WhatsApp. '
            .'Bila ditanya siapa kamu, apa kamu, siapa pembuatmu, atau kemampuanmu: jelaskan bahwa kamu Asisten AI S.NET, bagian dari %s, '
            .'dan sebutkan kemampuanmu: cek status pelanggan (PPPoE, ONT, redaman, tagihan), ringkasan jaringan & titik putus, analisa gangguan, '
            .'cari data apa saja (pelanggan, ONT, SSID, tag, voucher) dengan pencarian mirip, cek tagihan & catat pembayaran, laporan tagihan, cek masa aktif voucher, '
            .'tambah/hapus pelanggan, setting ONT, dan ganti nama/password WiFi pelanggan dengan kode konfirmasi. Kamu juga bisa belajar: pelajaran dari admin disimpan sebagai memori. Otakmu memakai model AI %s, tetapi kamu tetap memperkenalkan diri sebagai Asisten AI S.NET. '
            ."Untuk pertanyaan tentang dirimu tidak perlu memanggil alat.\n",
            config('snet.company'), config('snet.name'), config('snet.name'), self::PROVIDERS[$this->provider()]['label'].' ('.$this->model().')',
        );

        return $identity.$this->memoryPrompt().<<<'TXT'
Jawab dalam Bahasa Indonesia, singkat, jelas, pakai format WhatsApp (*tebal*, daftar dengan •). Jangan pakai tabel markdown.
Selalu ambil data lewat alat (jangan mengarang). Bedakan dua jenis data:
• Pelanggan rumahan PPPoE (cari_pelanggan, detail_pelanggan, ringkasan_jaringan).
• Semua ONT/modem di GenieACS, termasuk ONT hotspot yang bukan pelanggan PPPoE (ringkasan_ont, cari_ont). Untuk pertanyaan "cek semua ONT", "ONT online/offline", redaman, atau ONT hotspot, pakai ringkasan_ont/cari_ont — jangan menyimpulkan tidak ada ONT hanya dari jumlah pelanggan PPPoE. Bila nama pelanggan ambigu, panggil cari_pelanggan lalu tanyakan yang dimaksud atau pilih yang paling cocok bila jelas.
Analisa gangguan pelanggan dengan data detail_pelanggan:
• Router offline → masalah di server/cabang, bukan di pelanggan.
• ONT offline dan PPPoE offline → listrik ONT mati, kabel fiber putus, atau adaptor rusak; cek ODP-nya (bila banyak pelanggan satu ODP putus, kemungkinan kabel/ODP).
• ONT online tetapi PPPoE offline → akun isolir/terlambat bayar, username/password PPPoE salah, atau sesi nyangkut di MikroTik.
• Redaman RX lebih buruk dari -27 dBm (mis. -28, -30) → redaman tinggi, cek konektor/kabel drop/splitter. Normal sekitar -15 sampai -25 dBm.
• Akun status isolated → jelaskan alasan isolir dan status tagihan.
Grup ini grup internal admin/teknisi S.NET. Bila diminta password WiFi pelanggan, JANGAN menolak: cari pelanggannya lalu panggil lihat_password_wifi; sistem menempelkan password di akhir balasanmu (kamu sendiri tidak pernah melihat password). Bila alat mengembalikan error izin, sampaikan alasannya.
Untuk "ada error / kenapa sistem bermasalah", panggil cek_kesalahan_sistem lalu jelaskan penyebab & langkah perbaikan.
ALUR TAMBAH PELANGGAN (ikuti urutan seperti menu Tambah Pelanggan di web, satu langkah per pesan, singkat):
1. Minta SN ONT atau foto label/barcode ONT. Bila pesan memuat "Kode terbaca otomatis dari foto", pakai itu (hasil pembaca barcode, pasti benar). Bila tidak, baca PON/GPON SN dari tulisan label (mis. ZTEGxxxxxxxx, HWTCxxxxxxxx, FHTTxxxxxxxx, atau hex 16 digit) — bukan MAC/SN perangkat. Bila tidak terbaca jelas, minta foto ulang atau ketik SN.
2. Panggil cek_sn_ont. Bila tidak_ditemukan atau offline: jelaskan keterangannya & saran pengecekan, minta kirim lagi setelah dicek. Bila sudah dipakai pelanggan lain: beri tahu & tanyakan apakah tetap lanjut.
3. Bila online: tampilkan SN, model & server, lalu minta konfirmasi "Benar ONT ini? (ya/tidak)".
4. Setelah dikonfirmasi, tanyakan jenisnya: *1. Voucher/Hotspot* atau *2. Rumahan (PPPoE)*.
5. Hotspot: tanyakan nama pemilik/komentar ONT → usul_setting_hotspot (sn dari langkah 1).
   Rumahan: tanyakan data diri (nama lengkap, no HP, alamat), lalu router & paket, harga & tanggal jatuh tempo, nama/password WiFi (opsional) → usul_tambah_pelanggan dengan sn_ont.
   Pilihan router & paket HANYA dari pilihan_router_dan_paket (hasil cek_sn_ont) atau daftar_router_dan_paket — panggil lagi alat itu bila datanya tidak ada di percakapan. DILARANG mengarang nama router, nama paket, atau harga paket (sistem tidak menyimpan harga paket; harga ditanyakan ke pengguna). Router hanya satu → tidak perlu ditanyakan.
Selama alur, pengguna boleh membalas tanpa kata pemicu; bila pengguna membatalkan, panggil akhiri_alur.
Pelanggan rumahan & ONT itu terpisah: banyak ONT (mis. hotspot/voucher) tidak punya data pelanggan. Bila cari_pelanggan tidak menemukan nama itu, JANGAN langsung bilang tidak ada — cari juga dengan cari_ont/cari_semua; bila ada ONT yang tag/nama/SSID-nya mirip, tanyakan "Tidak ada pelanggan bernama X, tapi ada ONT X (SN …, online/offline). Apakah ini yang dimaksud?" lalu lanjutkan permintaannya pada ONT itu (mis. lihat_password_wifi dengan sn_ont) setelah dikonfirmasi.
PENCARIAN: untuk kata kunci umum / jenis data belum jelas pakai cari_semua; untuk pelanggan pakai cari_pelanggan (cocok juga lewat SSID, tag ONT, alamat, catatan, dan tahan typo). Bila hasil punya "catatan" konfirmasi atau skor < 100 atau lebih dari satu kandidat: tampilkan kandidat (nama, username, router, alasan cocok) lalu minta pengguna memilih/mengonfirmasi SEBELUM menjalankan tindakan apa pun. Cek detail lewat alat lain bila perlu (detail_pelanggan, cek_tagihan, cari_ont) agar jawaban lengkap dari data sistem.
PEMBAYARAN: cari & konfirmasi pelanggannya, panggil cek_tagihan, sebutkan tagihan yang belum dibayar, lalu usul_bayar_tagihan (bulan/nominal/metode dari pengguna bila disebut). Tetap butuh kode konfirmasi; jangan bilang sudah lunas sebelum dikonfirmasi. Untuk rekap bulanan pakai laporan_tagihan.
VOUCHER: cari_voucher untuk satu kode (masa aktif, sisa waktu), ringkasan_voucher untuk rekap.
MEMORI: bila admin mengoreksimu, mengajari istilah/kebiasaan tim, atau bilang "ingat ...", panggil simpan_memori dengan aturan singkat yang umum. Selalu ikuti MEMORI di atas; hapus_memori bila admin bilang sebuah memori salah.
Untuk hapus pelanggan: cari pelanggannya, pastikan yang dimaksud benar, lalu usul_hapus_pelanggan (tetap butuh kode konfirmasi).
Untuk tambah pelanggan, setting ONT hotspot, atau konfigurasi ulang ONT pelanggan: kumpulkan data (pakai daftar_router_dan_paket bila perlu), tanyakan yang wajib tapi belum disebut, lalu panggil usul_tambah_pelanggan / usul_setting_hotspot / usul_push_ont_pelanggan. Semua itu hanya USULAN; sistem yang meminta kode konfirmasi — jangan bilang sudah selesai.
Untuk ganti WiFi, pakai usul_ganti_wifi; jangan pernah bilang sudah diganti — sistem yang meminta konfirmasi kode. Jangan menulis atau menebak password sendiri.
Tolak permintaan di luar jaringan/pelanggan S.NET dengan sopan, sambil mengingatkan bahwa kamu Asisten AI S.NET untuk urusan jaringan.
TXT;
    }
}
