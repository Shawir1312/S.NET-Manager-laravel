<?php

namespace App\Http\Controllers;

use App\Models\RedundantNode;
use App\Services\Settings\SnetSettings;
use App\Services\Sync\Redundancy;
use App\Services\Sync\SyncService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/**
 * Endpoint sinkron di VPS (server utama). Tiap cabang mengirim kodenya (header X-Sync-Node);
 * isi pesan dienkripsi & diautentikasi dengan kunci cabang itu.
 */
class SyncWebhookController extends Controller
{
    public function __construct(private readonly Redundancy $redundancy, private readonly SyncService $sync, private readonly SnetSettings $settings) {}

    /** Cabang mengambil perubahan dari pusat. */
    public function pull(Request $request): Response
    {
        [$node, $data] = $this->open($request);

        return $this->reply($node, $this->sync->export((array) ($data['cursors'] ?? [])));
    }

    /** Cabang mengirim perubahannya ke pusat. */
    public function push(Request $request): Response
    {
        [$node, $data] = $this->open($request);
        $result = $this->sync->import($data);
        $failed = count($result['errors']);
        if ($failed || $result['applied'] || $result['deleted']) {
            $this->redundancy->log($failed ? 'failed' : 'success', "Terima dari {$node->node_name}: diterapkan {$result['applied']}, dihapus {$result['deleted']}".($failed ? ", {$failed} baris gagal" : ''),
                implode("\n", array_slice($result['errors'], 0, 50)));
        }

        return $this->reply($node, $result);
    }

    /** Cabang membandingkan isi satu tabel dengan pusat (snet:sync-cek). */
    public function versions(Request $request): Response
    {
        [$node, $data] = $this->open($request);

        return $this->reply($node, ['versions' => $this->sync->versions((string) ($data['table'] ?? ''))]);
    }

    /** Cabang mengecek pusat online. */
    public function ping(Request $request): Response
    {
        [$node] = $this->open($request);

        return $this->reply($node, ['role' => 'utama', 'time' => time()]);
    }

    /** @return array{0: RedundantNode, 1: array<string, mixed>} */
    private function open(Request $request): array
    {
        abort_unless($this->redundancy->enabled() && $this->redundancy->role() === 'utama', 404);
        $node = RedundantNode::where('node_code', (string) $request->header('X-Sync-Node'))->where('status', 'active')->first();
        abort_unless($node && filled($node->secret), 403, 'Cabang tidak dikenal atau dinonaktifkan.');
        try {
            $data = Redundancy::open($request->getContent(), $node->secret);
        } catch (Throwable) {
            abort(403, 'Kunci cabang tidak cocok atau pesan kedaluwarsa.');
        }
        $node->forceFill(['last_sync_at' => now(), 'node_ip' => $request->ip(), 'last_sync_status' => 'ok'])->save();
        $this->settings->put('redundant', ['sync_last_ok_at' => now()->toDateTimeString(), 'sync_last_error' => '']);

        return [$node, $data];
    }

    private function reply(RedundantNode $node, array $data): Response
    {
        $data['node'] = ['name' => $node->node_name];
        // Jam lokal VPS (bukan unix time): cabang menolak sinkron bila zona waktu / jam berbeda.
        $data['clock'] = ['now' => now()->toDateTimeString(), 'tz' => config('app.timezone')];

        return response(Redundancy::seal($data, $node->secret), 200, ['Content-Type' => 'text/plain']);
    }
}
