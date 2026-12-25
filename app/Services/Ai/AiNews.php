<?php

namespace App\Services\Ai;

use App\Services\Settings\SnetSettings;
use App\Services\WhatsApp\WaServiceClient;
use Illuminate\Support\Facades\RateLimiter;

/** Pengumuman kemampuan baru asisten AI ke grup pelanggan rumahan ("Cek saja") dan grup reseller, sekali per grup. */
class AiNews
{
    /**
     * Setiap kemampuan baru untuk pelanggan rumahan ditambahkan di baris paling bawah; id (tanggal) tidak boleh diubah.
     * {speedtest} = tautan Speedtest by Ookla.
     */
    public const NEWS = [
        '2026-12-25' => "🚫 *Blokir perangkat yang tidak dikenal*\n"
            ."Japri nomor ini dari nomor WhatsApp yang terdaftar, lalu tulis: *siapa saja yang terhubung di wifi saya?*\n"
            ."Sebutkan perangkat yang tidak Anda kenal, lalu balas *YA*. Bila modem Anda belum mendukung, AI akan memberi tahu.\n\n"
            ."⚡ *Cek kecepatan internet*\n"
            ."Japri nomor ini, lalu tulis: *cek kecepatan internet saya*. AI mengukur lewat modem Anda dan membalas hasilnya, atau memberi tautan tes bila modemnya belum mendukung.\n"
            .'Mau hasil Speedtest by Ookla lengkap dari HP? Buka: {speedtest}',
        '2026-12-26' => "🔑 *Lupa kode WiFi?*\n"
            .'Japri nomor ini dari nomor WhatsApp yang terdaftar, lalu tulis: *apa kode wifi saya?*',
    ];

    /** Sama seperti NEWS, untuk semua grup reseller. */
    public const RESELLER_NEWS = [
        '2026-12-26' => "📷 *Cek voucher cukup dengan foto*\n"
            ."Foto vouchernya, lalu kirim ke grup ini. AI membaca kodenya dan langsung membalas statusnya: belum dipakai, aktif, atau habis, beserta sisa waktunya.\n\n"
            ."Supaya terbaca: foto dari dekat, terang, dan kodenya tidak tertutup. Boleh beberapa voucher dalam satu foto.\n"
            .'Kalau tidak terbaca, ketik saja: *cek KODE*',
    ];

    public function __construct(
        private readonly SnetSettings $settings,
        private readonly WhatsAppAssistant $assistant,
        private readonly WaServiceClient $wa,
    ) {}

    /** @return int jumlah grup yang baru dikirimi */
    public function send(): int
    {
        if (! $this->assistant->enabled()) {
            return 0;
        }
        $resellers = $this->assistant->resellerGroups();

        return $this->sendTo($resellers, self::RESELLER_NEWS, 'ai_reseller_news_sent')
            // Isinya mengajak japri, jadi jangan dikirim selagi balasan japri dimatikan.
            + ($this->assistant->selfServiceEnabled() ? $this->sendTo(array_diff($this->assistant->checkGroups(), $resellers), self::NEWS, 'ai_news_sent') : 0);
    }

    /**
     * @param  array<int, string>  $groups
     * @param  array<string, string>  $all  id => isi
     * @param  string  $setting  catatan id terakhir yang sudah dikirim per grup
     */
    private function sendTo(array $groups, array $all, string $setting): int
    {
        $sent = (array) json_decode((string) $this->settings->get('pppoe', $setting, '[]'), true);
        $latest = array_key_last($all);
        $count = 0;
        foreach ($groups as $group) {
            // Grup yang baru ditandai cukup menerima beberapa kabar terakhir.
            $news = isset($sent[$group]) ? array_filter($all, fn ($id) => $id > $sent[$group], ARRAY_FILTER_USE_KEY) : array_slice($all, -3, preserve_keys: true);
            $unanswered = "{$setting}:{$latest}:".sha1($group);
            if ($news === [] || RateLimiter::tooManyAttempts($unanswered, 3)) {
                continue;
            }
            $message = "🤖 *Kabar baru dari AI S.NET*\n\n".strtr(implode("\n\n", $news), ['{speedtest}' => route('speedtest')]);
            $result = $this->wa->call('POST', '/api/send', ['phone' => $group, 'message' => $message], 30);
            if (($result['success'] ?? false) !== true) {
                // Tanpa jawaban, pesannya bisa saja sudah terkirim: batasi pengulangan supaya grup tidak dibanjiri.
                if (($result['status'] ?? '') === 'offline') {
                    RateLimiter::hit($unanswered, 86400);
                }

                continue;
            }
            $sent[$group] = $latest;
            $this->settings->put('pppoe', [$setting => json_encode($sent)]);
            $count++;
        }

        return $count;
    }
}
