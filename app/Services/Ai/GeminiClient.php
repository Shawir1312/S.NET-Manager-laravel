<?php

namespace App\Services\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Klien Gemini API (Google AI Studio) dengan function calling.
 * Key dibuat di aistudio.google.com → Get API key (bukan langganan Google AI Plus / Gemini app).
 */
class GeminiClient
{
    public function __construct(private readonly string $apiKey, private readonly string $model) {}

    /**
     * Satu putaran generateContent.
     *
     * @param  list<array<string, mixed>>  $contents  riwayat percakapan (role user/model + parts)
     * @param  list<array<string, mixed>>  $functions  deklarasi fungsi (alat) yang boleh dipanggil model
     * @return array<string, mixed> konten balasan model (role + parts), apa adanya agar bisa dikirim balik
     */
    public function generate(string $system, array $contents, array $functions = []): array
    {
        try {
            $res = Http::timeout(60)->connectTimeout(10)->withHeaders(['x-goog-api-key' => $this->apiKey])
                ->post('https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($this->model).':generateContent', array_filter([
                    'systemInstruction' => ['parts' => [['text' => $system]]],
                    'contents' => $contents,
                    'tools' => $functions ? [['functionDeclarations' => $functions]] : null,
                    'generationConfig' => ['temperature' => 0.2],
                ]));
        } catch (ConnectionException $e) {
            throw new RuntimeException('Tidak bisa menghubungi Gemini API: '.$e->getMessage());
        }

        if (! $res->successful()) {
            throw new RuntimeException('Gemini API menolak permintaan ('.$res->status().'): '.($res->json('error.message') ?? 'tanpa keterangan'));
        }
        $content = $res->json('candidates.0.content');
        if (! is_array($content) || empty($content['parts'])) {
            throw new RuntimeException('Gemini tidak memberi jawaban ('.($res->json('candidates.0.finishReason') ?? $res->json('promptFeedback.blockReason') ?? 'kosong').').');
        }

        return $content + ['role' => 'model'];
    }
}
