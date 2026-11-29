<?php

namespace App\Services\Ai;

/**
 * Penyedia AI untuk asisten (Gemini, Groq). Percakapan memakai format Gemini (role user/model + parts:
 * text / functionCall / functionResponse); klien lain menerjemahkannya sendiri.
 */
interface LlmClient
{
    /**
     * @param  list<array<string, mixed>>  $contents
     * @param  list<array<string, mixed>>  $functions  deklarasi alat (skema gaya Gemini: OBJECT/STRING/INTEGER)
     * @return array<string, mixed> balasan model dalam format Gemini (role model + parts)
     *
     * @throws ModelUnavailableException model tidak ada / dipensiunkan
     * @throws ModelBusyException sibuk / kena batas setelah diulang
     */
    public function generate(string $system, array $contents, array $functions = []): array;

    public function model(): string;

    /** @return list<string> model yang bisa dipakai key ini */
    public function models(): array;
}
