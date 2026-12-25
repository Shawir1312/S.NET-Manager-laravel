<?php

namespace App\Http\Controllers;

use App\Jobs\HandleWaAssistantMessage;
use App\Models\PppoeCustomer;
use App\Models\WaInbox;
use App\Services\Ai\WhatsAppAssistant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Pesan masuk dari wa-service. Diterima dari mesin lokal / jaringan privat, atau dengan token rahasia
 * (wa-service mengirim ke domain publik, jadi IP-nya IP publik server sendiri).
 * Pesan grup hanya diteruskan ke asisten AI bila grupnya ditandai dan diawali kata pemicu; grup lain diabaikan.
 * Chat pribadi selalu masuk inbox; pesan pelanggan terdaftar juga dijawab otomatis oleh asisten AI.
 */
class WaInboxWebhookController extends Controller
{
    public function __invoke(Request $request, WhatsAppAssistant $assistant): JsonResponse
    {
        $token = (string) $request->header('X-Webhook-Token');
        abort_unless(($token !== '' && hash_equals(self::token(), $token))
            || IpUtils::checkIp((string) $request->ip(), ['127.0.0.1', '::1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16']), 403);
        $d = $request->validate(['sender_phone' => ['required', 'string', 'max:40'], 'is_group' => ['nullable'], 'group_jid' => ['nullable', 'string', 'max:100']]);
        if ($request->boolean('is_group')) {
            $group = (string) ($d['group_jid'] ?? $request->input('raw_jid', ''));
            $text = (string) $request->input('text', '');
            $sender = preg_replace('/\D/', '', $d['sender_phone']);
            if ($request->boolean('from_me') || ! $assistant->accepts($group, $text, $sender, $request->input('message_type') === 'image')) {
                return response()->json(['success' => true, 'skipped' => 'group']);
            }
            HandleWaAssistantMessage::dispatch($group, $sender, mb_substr((string) $request->input('sender_name', ''), 0, 100), mb_substr($text, 0, 2000),
                mb_substr((string) $request->input('message_id', ''), 0, 100), mb_substr((string) $request->input('participant', ''), 0, 100),
                $request->input('message_type') === 'image');

            return response()->json(['success' => true, 'queued' => 'assistant']);
        }

        $phone = preg_replace('/\D/', '', $d['sender_phone']);
        $out = ($request->input('direction') ?? ($request->boolean('from_me') ? 'out' : 'in')) === 'out';
        $tail = substr($phone, -9);

        WaInbox::create([
            'message_id' => (string) $request->input('message_id', ''),
            'sender_phone' => $phone,
            'sender_name' => mb_substr((string) $request->input('sender_name', ''), 0, 150),
            'message_text' => (string) $request->input('text', ''),
            'message_type' => (string) $request->input('message_type', 'text'),
            'direction' => $out ? 'out' : 'in',
            'is_read' => $out,
            'customer_id' => $tail !== '' ? PppoeCustomer::where('phone', 'like', "%{$tail}")->value('id') : null,
            'created_at' => now(),
        ]);

        // Nomor pengirim menentukan data & WiFi siapa yang dibuka, jadi wajib token wa-service (IP lokal saja tidak cukup).
        if (! hash_equals(self::token(), $token)) {
            return response()->json(['success' => true]);
        }
        $chat = (string) $request->input('raw_jid', '');
        $chat = preg_match('/@(s\.whatsapp\.net|lid)$/', $chat) ? mb_substr($chat, 0, 100) : "{$phone}@s.whatsapp.net";
        if ($out) {
            WhatsAppAssistant::pauseFor($chat, $phone); // admin membalas dari HP

            return response()->json(['success' => true]);
        }
        $text = mb_substr(self::describe($request), 0, 2000);
        if ($this->isFresh($request) && $assistant->acceptsPrivate($chat, $phone, $text)) {
            HandleWaAssistantMessage::dispatch($chat, $phone, mb_substr((string) $request->input('sender_name', ''), 0, 100), $text, mb_substr((string) $request->input('message_id', ''), 0, 100));

            return response()->json(['success' => true, 'queued' => 'assistant']);
        }

        return response()->json(['success' => true]);
    }

    /** Isi pesan untuk AI; lampiran disebut jenisnya. Stiker, kontak, dan reaksi tanpa teks tidak dijawab. */
    private static function describe(Request $request): string
    {
        $media = ['image' => 'foto', 'video' => 'video', 'audio' => 'pesan suara', 'document' => 'dokumen'][$request->input('message_type')] ?? null;

        return trim(($media ? "[melampirkan {$media}] " : '').$request->input('text', ''));
    }

    /** Pesan lama yang baru masuk setelah WhatsApp tersambung lagi, atau pesan yang terkirim dua kali, tidak dijawab otomatis. */
    private function isFresh(Request $request): bool
    {
        $at = rescue(fn () => Carbon::parse((string) $request->input('timestamp', 'now')), now(), report: false);
        $id = (string) $request->input('message_id', '');

        return $at->gt(now()->subMinutes(10)) && ($id === '' || Cache::add('ai.msg.'.sha1($id), true, now()->addHour()));
    }

    /** Token webhook wa-service (setup-server.sh menurunkannya dari APP_KEY yang sama). */
    public static function token(): string
    {
        return hash('sha256', config('app.key').'wa-webhook');
    }
}
