<?php

namespace App\Services\Sync;

use App\Models\RedundantLog;
use App\Services\Settings\SnetSettings;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Server redundan: pengaturan, enkripsi pengiriman, dan putaran sinkron.
 * Server "cadangan" (lokal) yang memulai sinkron tiap menit ke server "utama" (VPS): kirim perubahannya, lalu ambil perubahan utama.
 */
class Redundancy
{
    /** Cursor dimundurkan sedikit tiap putaran agar transaksi yang telat tersimpan tidak terlewat (baris sama aman dikirim ulang). */
    public const OVERLAP_SECONDS = 60;

    /** Server cadangan mengambil alih tugas otomatis (pengingat WA, auto-isolir) bila utama tak terhubung selama ini. */
    public const PEER_DOWN_MINUTES = 10;

    /** Pesan lebih tua dari ini ditolak (mencegah pengiriman ulang pesan lama). */
    private const MAX_AGE_SECONDS = 300;

    public function __construct(private readonly SnetSettings $settings, private readonly SyncService $sync) {}

    public function enabled(): bool
    {
        return $this->settings->get('redundant', 'sync_enabled') === '1' && filled($this->key()) && filled($this->peerUrl());
    }

    public function role(): string
    {
        return $this->settings->get('redundant', 'sync_role', 'utama') === 'cadangan' ? 'cadangan' : 'utama';
    }

    public function key(): ?string
    {
        return $this->settings->secret('redundant', 'sync_key');
    }

    public function peerUrl(): string
    {
        return rtrim((string) $this->settings->get('redundant', 'sync_peer_url', ''), '/');
    }

    /**
     * Tugas yang mengirim WA ke pelanggan / mengubah MikroTik cukup jalan di satu server: utama, atau cadangan bila utama tak terhubung.
     */
    public function runsDuties(): bool
    {
        if (! $this->enabled() || $this->role() === 'utama') {
            return true;
        }
        $last = $this->settings->get('redundant', 'sync_last_ok_at');

        return ! $last || Carbon::parse($last)->lt(now()->subMinutes(self::PEER_DOWN_MINUTES));
    }

    /** Enkripsi + autentikasi isi pesan dengan kunci sinkron bersama (AES-256 + MAC). */
    public static function seal(array $data, string $key): string
    {
        return self::encrypter($key)->encryptString(json_encode(['ts' => time(), 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** @return array<string, mixed> */
    public static function open(string $body, string $key): array
    {
        $msg = json_decode(self::encrypter($key)->decryptString($body), true);
        if (! is_array($msg) || abs(time() - (int) ($msg['ts'] ?? 0)) > self::MAX_AGE_SECONDS) {
            throw new RuntimeException('Pesan sinkron kedaluwarsa (cek jam kedua server).');
        }

        return (array) $msg['data'];
    }

    private static function encrypter(string $key): Encrypter
    {
        return new Encrypter(hash('sha256', $key, true), 'aes-256-cbc');
    }

    /**
     * Satu putaran sinkron dua arah (dijalankan server cadangan). $full = kirim & ambil semuanya dari awal.
     *
     * @return array{pushed: int, pulled: int, applied: int, deleted: int, errors: list<string>}
     */
    public function run(bool $full = false): array
    {
        if (! $this->enabled() || $this->role() !== 'cadangan') {
            throw new RuntimeException('Sinkron hanya dijalankan dari server cadangan yang sudah diaktifkan.');
        }
        $stats = ['pushed' => 0, 'pulled' => 0, 'applied' => 0, 'deleted' => 0, 'errors' => []];
        try {
            foreach (['push', 'pull'] as $direction) {
                $cursors = $full ? [] : $this->overlap(json_decode((string) $this->settings->get('redundant', "sync_{$direction}_cursors", '{}'), true) ?: []);
                for ($round = 0; $round < 500; $round++) {
                    if ($direction === 'push') {
                        $payload = $this->sync->export($cursors);
                        if ($payload['count'] > 0) {
                            $res = $this->call('push', $payload);
                            $stats['pushed'] += $payload['count'];
                            $stats['errors'] = [...$stats['errors'], ...($res['errors'] ?? [])];
                        }
                    } else {
                        $payload = $this->call('pull', ['cursors' => $cursors]);
                        $res = $this->sync->import($payload);
                        $stats['pulled'] += (int) ($payload['count'] ?? 0);
                        $stats['applied'] += $res['applied'];
                        $stats['deleted'] += $res['deleted'];
                        $stats['errors'] = [...$stats['errors'], ...$res['errors']];
                    }
                    $cursors = $payload['cursors'];
                    $this->settings->put('redundant', ["sync_{$direction}_cursors" => json_encode($cursors)]);
                    if (! ($payload['more'] ?? false)) {
                        break;
                    }
                }
            }
            $this->settings->put('redundant', ['sync_last_ok_at' => now()->toDateTimeString(), 'sync_last_error' => '']);
            if ($stats['pushed'] + $stats['pulled'] > 0 || $stats['errors']) {
                $this->log($stats['errors'] ? 'failed' : 'success', "Kirim {$stats['pushed']}, terima {$stats['pulled']} (diterapkan {$stats['applied']}, dihapus {$stats['deleted']})", implode("\n", array_slice($stats['errors'], 0, 50)));
            }
        } catch (Throwable $e) {
            $this->settings->put('redundant', ['sync_last_error' => mb_substr($e->getMessage(), 0, 250)]);
            $this->log('failed', 'Sinkron gagal: '.mb_substr($e->getMessage(), 0, 200));
            throw $e;
        }

        return $stats;
    }

    /** @param  array<string, mixed>  $cursors */
    private function overlap(array $cursors): array
    {
        return collect($cursors)->map(function ($c, $name) {
            $back = fn (string $t) => Carbon::parse($t)->subSeconds(self::OVERLAP_SECONDS)->toDateTimeString();

            return match (true) {
                is_array($c) => ['t' => $back($c['t']), 'u' => ''],
                $name === '_settings' => $back((string) $c),
                default => $c,
            };
        })->all();
    }

    /** @return array<string, mixed> */
    private function call(string $endpoint, array $data): array
    {
        $res = Http::timeout(90)->connectTimeout(10)->withBody(self::seal($data, $this->key()), 'text/plain')
            ->post($this->peerUrl().'/webhooks/sync/'.$endpoint);
        if (! $res->successful()) {
            throw new RuntimeException("Server utama menolak sinkron ({$res->status()}).");
        }

        return self::open($res->body(), $this->key());
    }

    public function log(string $status, string $summary, ?string $details = null): void
    {
        RedundantLog::create(['node_code' => $this->role(), 'direction' => 'sync', 'status' => $status, 'summary' => mb_substr($summary, 0, 250), 'details' => $details ?: null, 'created_at' => now()]);
    }
}
