<?php

namespace App\Services\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Klien Groq (console.groq.com, ada paket gratis) lewat API kompatibel OpenAI, dengan tool calling.
 * Menerjemahkan percakapan format internal (role + parts) ⇄ format OpenAI supaya asisten tidak perlu tahu bedanya.
 */
class GroqClient implements LlmClient
{
    public const DEFAULT_MODEL = 'openai/gpt-oss-120b';

    public const BASE = 'https://api.groq.com/openai/v1';

    public function __construct(private readonly string $apiKey, private readonly string $model) {}

    public function model(): string
    {
        return $this->model;
    }

    public function generate(string $system, array $contents, array $functions = []): array
    {
        if (! self::hasImages($contents)) {
            return $this->send($system, $contents, $functions, $this->model);
        }
        // Ada foto: model teks biasa menolak konten gambar → pakai model Groq yang bisa membaca gambar (vision).
        // Bila model gambar tidak ada / gagal, lanjut tanpa foto agar AI tetap menjawab (mis. minta SN diketik).
        try {
            if ($vision = $this->visionModelId()) {
                return $this->send($system, $contents, $functions, $vision);
            }
        } catch (ModelBusyException|ModelUnavailableException|RuntimeException $e) {
            report($e);
        }

        return $this->send($system, self::withoutImages($contents), $functions, $this->model);
    }

    /**
     * Baca satu foto dan kembalikan jawaban teksnya. Berbeda dengan generate(): tidak pernah lanjut tanpa foto, supaya isinya tidak dikarang.
     *
     * @param  array{mime: string, data: string}  $image
     */
    public function readImage(string $prompt, array $image): string
    {
        $vision = $this->visionModelId() ?? throw new RuntimeException('Tidak ada model Groq yang bisa membaca gambar untuk key ini.');
        $reply = $this->send($prompt, [['role' => 'user', 'parts' => [['inlineData' => ['mimeType' => $image['mime'], 'data' => $image['data']]], ['text' => 'Baca foto ini.']]]], [], $vision);

        return implode("\n", array_column($reply['parts'], 'text'));
    }

    private function visionModelId(): ?string
    {
        return self::isVisionModel($this->model) ? $this->model
            : Cache::remember('ai.groq-vision.'.sha1($this->apiKey), 3600, fn () => self::visionModel($this->models()));
    }

    /**
     * Ganti foto dengan catatan teks untuk model yang tidak bisa membaca gambar.
     *
     * @param  list<array<string, mixed>>  $contents
     * @return list<array<string, mixed>>
     */
    public static function withoutImages(array $contents): array
    {
        return array_map(fn ($c) => ['parts' => array_map(fn ($p) => isset($p['inlineData'])
            ? ['text' => '[Foto terlampir tetapi tidak bisa dibaca model AI saat ini. Minta pengirim mengetik SN ONT atau kirim foto QR/barcode yang lebih dekat & jelas.]']
            : $p, $c['parts'] ?? [])] + $c, $contents);
    }

    /** @param  list<array<string, mixed>>  $contents */
    private function send(string $system, array $contents, array $functions, string $model): array
    {
        $body = array_filter([
            'model' => $model,
            'messages' => [['role' => 'system', 'content' => $system], ...self::toMessages($contents)],
            'tools' => $functions ? array_map(fn ($f) => ['type' => 'function', 'function' => [
                'name' => $f['name'], 'description' => $f['description'] ?? '', 'parameters' => self::schema($f['parameters'] ?? ['type' => 'OBJECT']),
            ]], $functions) : null,
            'temperature' => 0.2,
        ]);
        // Batas per menit paket gratis / server sibuk: ulangi dengan jeda 1 dtk lalu 3 dtk.
        foreach ([0, 1000, 3000] as $waitMs) {
            Sleep::for($waitMs)->milliseconds();
            try {
                $res = Http::timeout(60)->connectTimeout(10)->withToken($this->apiKey)->post(self::BASE.'/chat/completions', $body);
            } catch (ConnectionException $e) {
                throw new RuntimeException('Tidak bisa menghubungi Groq: '.$e->getMessage());
            }
            if (! in_array($res->status(), [429, 500, 502, 503], true)) {
                break;
            }
        }
        $error = $res->json('error.message') ?? 'tanpa keterangan';
        if (in_array($res->status(), [429, 500, 502, 503], true)) {
            throw new ModelBusyException("Model Groq {$model} sedang sibuk/kena batas ({$res->status()}): {$error}");
        }
        // Model menolak konten gambar (mis. "content must be a string" / gambar terlalu besar) → lanjut tanpa foto.
        if (self::hasImages($contents) && ! $res->successful()) {
            throw new ModelBusyException("Model Groq {$model} tidak bisa membaca gambar: {$error}");
        }
        if ($res->status() === 404 || $res->json('error.code') === 'model_not_found' || $res->json('error.code') === 'model_decommissioned') {
            throw new ModelUnavailableException("Groq menolak model {$model}: {$error}");
        }
        if (! $res->successful()) {
            throw new RuntimeException("Groq menolak permintaan ({$res->status()}): {$error}");
        }

        $msg = (array) $res->json('choices.0.message');
        $parts = filled($msg['content'] ?? null) ? [['text' => (string) $msg['content']]] : [];
        foreach ((array) ($msg['tool_calls'] ?? []) as $call) {
            $parts[] = ['functionCall' => [
                'id' => $call['id'] ?? null,
                'name' => $call['function']['name'] ?? '',
                'args' => (array) (json_decode((string) ($call['function']['arguments'] ?? '{}'), true) ?: []),
            ]];
        }
        if ($parts === []) {
            throw new RuntimeException('Groq tidak memberi jawaban ('.($res->json('choices.0.finish_reason') ?? 'kosong').').');
        }

        return ['role' => 'model', 'parts' => $parts];
    }

    public function models(): array
    {
        try {
            $res = Http::timeout(15)->withToken($this->apiKey)->get(self::BASE.'/models');
        } catch (ConnectionException $e) {
            throw new RuntimeException('Tidak bisa menghubungi Groq: '.$e->getMessage());
        }
        if (! $res->successful()) {
            throw new RuntimeException('Daftar model Groq tidak bisa diambil ('.$res->status().'): '.($res->json('error.message') ?? 'tanpa keterangan'));
        }

        // Hanya model chat (bukan suara/whisper/tts/guard).
        return collect($res->json('data', []))->filter(fn ($m) => ($m['active'] ?? true) !== false)
            ->pluck('id')->filter(fn ($id) => is_string($id) && ! preg_match('/(whisper|tts|playai|guard|prompt-guard|distil)/i', $id))
            ->values()->all();
    }

    /** @param  list<array<string, mixed>>  $contents */
    public static function hasImages(array $contents): bool
    {
        return collect($contents)->contains(fn ($c) => collect($c['parts'] ?? [])->contains(fn ($p) => isset($p['inlineData'])));
    }

    public static function isVisionModel(string $model): bool
    {
        return (bool) preg_match('/(llama-4|scout|maverick|vision|-vl|gemma-3|qwen3\.(?:[89]|\d{2})|muse-spark)/i', $model);
    }

    /** Model vision Groq yang tersedia untuk key ini. Qwen 3.8 didahulukan: pengganti Llama 4 Scout yang ditutup Groq 17-07-2026. */
    public static function visionModel(array $models): ?string
    {
        $vision = array_values(array_filter($models, [self::class, 'isVisionModel']));
        usort($vision, fn ($a, $b) => (int) str_contains($b, 'qwen') <=> (int) str_contains($a, 'qwen'));

        return $vision[0] ?? null;
    }

    /** Model utama yang disarankan; urutan preferensi model yang kuat untuk tool calling. */
    public static function bestModel(array $models): ?string
    {
        foreach ([self::DEFAULT_MODEL, 'moonshotai/kimi-k2-instruct', 'llama-3.3-70b-versatile', 'openai/gpt-oss-20b'] as $preferred) {
            if (in_array($preferred, $models, true)) {
                return $preferred;
            }
        }

        return $models[0] ?? null;
    }

    public static function fallbackModel(array $models, string $current): ?string
    {
        return self::bestModel(array_values(array_diff($models, [$current])));
    }

    /**
     * Percakapan format internal → pesan OpenAI.
     *
     * @param  list<array<string, mixed>>  $contents
     * @return list<array<string, mixed>>
     */
    public static function toMessages(array $contents): array
    {
        $messages = [];
        foreach ($contents as $i => $content) {
            $text = trim(implode("\n", array_filter(array_column($content['parts'] ?? [], 'text'))));
            $calls = array_values(array_filter($content['parts'] ?? [], fn ($p) => isset($p['functionCall'])));
            $results = array_values(array_filter($content['parts'] ?? [], fn ($p) => isset($p['functionResponse'])));

            if (($content['role'] ?? 'user') === 'model') {
                $messages[] = ['role' => 'assistant', 'content' => $text !== '' ? $text : null] + ($calls ? ['tool_calls' => array_map(fn ($p, $k) => [
                    'id' => $p['functionCall']['id'] ?? "call_{$i}_{$k}", 'type' => 'function',
                    'function' => ['name' => $p['functionCall']['name'], 'arguments' => json_encode((object) ($p['functionCall']['args'] ?? []))],
                ], $calls, array_keys($calls))] : []);
            } elseif ($results) {
                foreach ($results as $k => $p) {
                    $messages[] = ['role' => 'tool', 'tool_call_id' => $p['functionResponse']['id'] ?? 'call_'.($i - 1)."_{$k}",
                        'content' => json_encode($p['functionResponse']['response'] ?? [], JSON_UNESCAPED_UNICODE)];
                }
            } else {
                // Foto (inlineData) → format gambar OpenAI; butuh model Groq yang mendukung vision.
                $images = array_values(array_filter($content['parts'] ?? [], fn ($p) => isset($p['inlineData'])));
                $messages[] = ['role' => 'user', 'content' => $images === [] ? $text : [
                    ['type' => 'text', 'text' => $text],
                    ...array_map(fn ($p) => ['type' => 'image_url', 'image_url' => ['url' => 'data:'.$p['inlineData']['mimeType'].';base64,'.$p['inlineData']['data']]], $images),
                ]];
            }
        }

        return $messages;
    }

    /** Skema gaya internal (OBJECT/STRING, properties kosong = stdClass) → JSON Schema huruf kecil. */
    public static function schema(mixed $s): mixed
    {
        if (! is_array($s)) {
            return $s;
        }
        $out = [];
        foreach ($s as $k => $v) {
            $out[$k] = match (true) {
                $k === 'type' && is_string($v) => strtolower($v),
                $k === 'properties' => (object) array_map([self::class, 'schema'], (array) $v),
                default => self::schema($v),
            };
        }

        return $out;
    }
}
