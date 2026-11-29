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
     * Model yang bisa dipakai key ini untuk generateContent (nama tanpa awalan "models/").
     *
     * @return list<string>
     */
    public function models(): array
    {
        try {
            $res = Http::timeout(15)->withHeaders(['x-goog-api-key' => $this->apiKey])
                ->get('https://generativelanguage.googleapis.com/v1beta/models', ['pageSize' => 200]);
        } catch (ConnectionException $e) {
            throw new RuntimeException('Tidak bisa menghubungi Gemini API: '.$e->getMessage());
        }
        if (! $res->successful()) {
            throw new RuntimeException('Daftar model Gemini tidak bisa diambil ('.$res->status().'): '.($res->json('error.message') ?? 'tanpa keterangan'));
        }

        return collect($res->json('models', []))
            ->filter(fn ($m) => in_array('generateContent', (array) ($m['supportedGenerationMethods'] ?? []), true))
            ->map(fn ($m) => preg_replace('#^models/#', '', (string) ($m['name'] ?? '')))
            ->filter()->values()->all();
    }

    /**
     * Pilihan terbaik untuk asisten: model "flash" stabil dengan versi tertinggi (mis. gemini-3.8-flash),
     * bukan varian preview/experimental/lite/image/tts; bila tidak ada, flash apa pun lalu model pertama.
     *
     * @param  list<string>  $models
     */
    public static function bestModel(array $models): ?string
    {
        $version = fn (string $m) => preg_match('/gemini-(\d+(?:\.\d+)?)/', $m, $v) ? (float) $v[1] : 0.0;
        $sorted = collect($models)->sortByDesc($version)->values();

        return $sorted->first(fn ($m) => preg_match('/^gemini-[\d.]+-flash$/', $m))
            ?? $sorted->first(fn ($m) => str_contains($m, 'flash') && ! preg_match('/(image|tts|audio|live|embedding)/', $m))
            ?? $sorted->first();
    }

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

        if ($res->status() === 404) {
            throw new ModelUnavailableException('Gemini API menolak permintaan (404): '.($res->json('error.message') ?? "model {$this->model} tidak tersedia"));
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
