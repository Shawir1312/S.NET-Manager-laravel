<?php

namespace App\Http\Controllers;

use App\Services\Settings\SnetSettings;
use App\Services\Sync\Redundancy;
use App\Services\Sync\SyncService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/** Endpoint sinkron di server utama; isi pesan dienkripsi & diautentikasi dengan kunci sinkron bersama. */
class SyncWebhookController extends Controller
{
    public function __construct(private readonly Redundancy $redundancy, private readonly SyncService $sync, private readonly SnetSettings $settings) {}

    /** Server cadangan mengambil perubahan dari server ini. */
    public function pull(Request $request): Response
    {
        $data = $this->open($request);

        return $this->reply($this->sync->export((array) ($data['cursors'] ?? [])));
    }

    /** Server cadangan mengirim perubahannya ke server ini. */
    public function push(Request $request): Response
    {
        $result = $this->sync->import($this->open($request));
        if ($result['errors']) {
            $this->redundancy->log('failed', 'Terima dari cadangan: '.count($result['errors']).' baris gagal', implode("\n", array_slice($result['errors'], 0, 50)));
        }

        return $this->reply($result);
    }

    /** Cek online dari server pasangan (dua arah: utama maupun cadangan bisa dicek). */
    public function ping(Request $request): Response
    {
        abort_unless($this->redundancy->enabled(), 404);
        try {
            Redundancy::open($request->getContent(), (string) $this->redundancy->key());
        } catch (Throwable) {
            abort(403, 'Kunci sinkron tidak cocok atau pesan kedaluwarsa.');
        }

        return $this->reply(['role' => $this->redundancy->role(), 'time' => time()]);
    }

    /** @return array<string, mixed> */
    private function open(Request $request): array
    {
        abort_unless($this->redundancy->enabled() && $this->redundancy->role() === 'utama', 404);
        try {
            $data = Redundancy::open($request->getContent(), (string) $this->redundancy->key());
        } catch (Throwable) {
            abort(403, 'Kunci sinkron tidak cocok atau pesan kedaluwarsa.');
        }
        $this->settings->put('redundant', ['sync_last_ok_at' => now()->toDateTimeString(), 'sync_last_error' => '']);

        return $data;
    }

    private function reply(array $data): Response
    {
        return response(Redundancy::seal($data, (string) $this->redundancy->key()), 200, ['Content-Type' => 'text/plain']);
    }
}
