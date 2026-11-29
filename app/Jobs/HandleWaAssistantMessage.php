<?php

namespace App\Jobs;

use App\Services\Ai\WhatsAppAssistant;
use App\Services\WhatsApp\WaServiceClient;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Proses perintah asisten AI dari grup WhatsApp di antrean (webhook harus cepat), lalu balas ke grup.
 * Pesan bisa berisi password WiFi baru -> payload dienkripsi.
 */
class HandleWaAssistantMessage implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public string $groupJid, public string $sender, public string $senderName, public string $text) {}

    public function handle(WhatsAppAssistant $assistant, WaServiceClient $wa): void
    {
        $reply = $assistant->handle($this->groupJid, $this->sender, $this->senderName, $this->text);
        $wa->call('POST', '/api/send', ['phone' => $this->groupJid, 'message' => $reply], 30);
    }
}
