<?php

namespace App\Jobs;

use App\Services\Ai\WhatsAppAssistant;
use App\Services\WhatsApp\WaServiceClient;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Proses perintah asisten AI dari grup atau japri WhatsApp di antrean (webhook harus cepat), lalu balas ke chat itu:
 * tampilkan "sedang mengetik…" selama AI bekerja, dan balas dengan mengutip pesan pertanyaannya.
 * Pesan bisa berisi password WiFi baru -> payload dienkripsi.
 */
class HandleWaAssistantMessage implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(
        public string $groupJid,
        public string $sender,
        public string $senderName,
        public string $text,
        public string $messageId = '',
        public string $participant = '',
        public bool $hasImage = false,
    ) {}

    public function handle(WhatsAppAssistant $assistant, WaServiceClient $wa): void
    {
        // Foto tanpa keterangan di grup reseller belum tentu voucher: jangan tampak mengetik lalu diam.
        if (! $this->hasImage || trim($this->text) !== '') {
            $wa->call('POST', '/api/typing', ['jid' => $this->groupJid, 'state' => 'composing', 'seconds' => 150], 5);
        }
        try {
            // Foto (mis. label/barcode ONT) diunduh dari wa-service lalu dikirim ke AI untuk dibaca.
            $media = $this->hasImage && $this->messageId !== '' ? $wa->call('POST', '/api/media', ['message_id' => $this->messageId], 30) : [];
            $image = filled($media['base64'] ?? null) ? [
                'mime' => (string) ($media['mimetype'] ?? 'image/jpeg'), 'data' => (string) $media['base64'],
                // QR/barcode yang sudah dibaca pasti oleh wa-service (zxing), lebih akurat dari tebakan AI.
                'codes' => array_values(array_filter((array) ($media['codes'] ?? []), fn ($c) => is_array($c) && filled($c['text'] ?? null))),
            ] : null;
            $reply = $assistant->handle($this->groupJid, $this->sender, $this->senderName, $this->text, $image);
        } catch (\Throwable $e) {
            // Gagal sebelum ada balasan: matikan indikatornya (mengirim pesan juga otomatis mematikannya).
            $wa->call('POST', '/api/typing', ['jid' => $this->groupJid, 'state' => 'paused'], 5);

            throw $e;
        }
        if ($reply === '') {
            $wa->call('POST', '/api/typing', ['jid' => $this->groupJid, 'state' => 'paused'], 5);

            return;
        }
        $wa->call('POST', '/api/send', array_filter([
            // Japri dikirim ke nomornya supaya balasan tercatat di percakapan WhatsApp Web yang sama.
            'phone' => str_ends_with($this->groupJid, '@g.us') ? $this->groupJid : $this->sender,
            'message' => $reply,
            'quoted_id' => $this->messageId,
            'quoted_participant' => $this->participant,
            'quoted_text' => mb_substr($this->text, 0, 300),
        ]), 30);
    }
}
