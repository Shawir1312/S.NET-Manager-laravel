<?php

namespace App\Services\Ai;

use App\Services\Settings\SnetSettings;
use App\Services\WhatsApp\WaServiceClient;
use Illuminate\Support\Facades\RateLimiter;

/** Pengumuman kemampuan baru asisten AI ke grup pelanggan rumahan ("Cek saja"), sekali per grup. */
class AiNews
{
    private const SETTING = 'ai_news_sent';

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

    public function __construct(
        private readonly SnetSettings $settings,
        private readonly WhatsAppAssistant $assistant,
        private readonly WaServiceClient $wa,
    ) {}

    /** @return int jumlah grup yang baru dikirimi */
    public function send(): int
    {
        // Isi pengumuman mengajak japri, jadi jangan dikirim selagi AI atau balasan japri dimatikan.
        if (! $this->assistant->enabled() || ! $this->assistant->selfServiceEnabled()) {
            return 0;
        }
        $sent = (array) json_decode((string) $this->settings->get('pppoe', self::SETTING, '[]'), true);
        $latest = array_key_last(self::NEWS);
        $count = 0;
        foreach (array_diff($this->assistant->checkGroups(), $this->assistant->resellerGroups()) as $group) {
            // Grup yang baru ditandai cukup menerima beberapa kabar terakhir.
            $news = isset($sent[$group]) ? array_filter(self::NEWS, fn ($id) => $id > $sent[$group], ARRAY_FILTER_USE_KEY) : array_slice(self::NEWS, -3, preserve_keys: true);
            $unanswered = "ai-news:{$latest}:".sha1($group);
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
            $this->settings->put('pppoe', [self::SETTING => json_encode($sent)]);
            $count++;
        }

        return $count;
    }
}
