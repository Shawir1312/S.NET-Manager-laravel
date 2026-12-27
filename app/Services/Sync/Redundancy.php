<?php

namespace App\Services\Sync;

use App\Models\RedundantLog;
use App\Models\Router;
use App\Services\Settings\SnetSettings;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Server redundan multi-cabang: VPS = server utama (pusat), tiap cabang = server cadangan dengan kode & kunci sendiri.
 * Cabang yang memulai sinkron tiap menit ke VPS (cukup koneksi keluar, tanpa IP publik): kirim perubahannya, lalu ambil perubahan pusat.
 * Data antar cabang bertukar lewat VPS.
 */
class Redundancy
{
    /** Cursor dimundurkan sedikit tiap putaran agar transaksi yang telat tersimpan tidak terlewat (baris sama aman dikirim ulang). */
    public const OVERLAP_SECONDS = 60;

    /** Data dianggap baru (posisi masih dimundurkan) selama ini; lebih besar dari selisih jam maksimum kedua server. */
    private const FRESH_MINUTES = 10;

    /** Selisih jam lokal maksimum antara VPS & cabang. */
    public const MAX_CLOCK_DIFF_MINUTES = 5;

    /** Server cadangan mengambil alih pengingat WA bila utama tak terhubung selama ini. */
    public const PEER_DOWN_MINUTES = 10;

    /** Pesan lebih tua dari ini ditolak (mencegah pengiriman ulang pesan lama). */
    private const MAX_AGE_SECONDS = 300;

    /** Satu putaran berhenti setelah selama ini dan dilanjutkan putaran berikutnya dari posisi terakhir. */
    private const MAX_RUN_SECONDS = 480;

    /** Kunci "sedang berjalan" lepas sendiri setelah ini bila prosesnya mati; harus lebih lama dari satu putaran. */
    private const LOCK_SECONDS = 900;

    public function __construct(private readonly SnetSettings $settings, private readonly SyncService $sync) {}

    public function enabled(): bool
    {
        return $this->settings->get('redundant', 'sync_enabled') === '1'
            && ($this->role() === 'utama' || (filled($this->key()) && filled($this->nodeCode()) && $this->peerUrls() !== []));
    }

    /** Kode cabang ini (diberikan VPS saat cabang didaftarkan). */
    public function nodeCode(): string
    {
        return (string) $this->settings->get('redundant', 'sync_node_code', '');
    }

    public function role(): string
    {
        return $this->settings->get('redundant', 'sync_role', 'utama') === 'cadangan' ? 'cadangan' : 'utama';
    }

    public function key(): ?string
    {
        return $this->settings->secret('redundant', 'sync_key');
    }

    /**
     * Alamat server pasangan (domain atau IP), dicoba berurutan: mis. domain publik lalu IP WireGuard.
     *
     * @return list<string>
     */
    public function peerUrls(): array
    {
        return self::parseAddresses((string) $this->settings->get('redundant', 'sync_peer_url', ''));
    }

    /**
     * "sync.domain.com, 10.66.66.1:8080" → ["https://sync.domain.com", "http://10.66.66.1:8080"].
     * Tanpa skema: IP / localhost memakai http, domain memakai https. Alamat yang tidak valid diabaikan.
     *
     * @return list<string>
     */
    public static function parseAddresses(string $raw): array
    {
        return collect(preg_split('/[\s,;]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY))->map(function (string $a) {
            if (! preg_match('#^https?://#i', $a)) {
                $host = strtolower((string) parse_url('http://'.$a, PHP_URL_HOST));
                $a = (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) || $host === 'localhost' ? 'http://' : 'https://').$a;
            }
            $a = rtrim($a, '/');

            return filter_var($a, FILTER_VALIDATE_URL) && parse_url($a, PHP_URL_HOST) ? $a : null;
        })->filter()->unique()->values()->all();
    }

    /**
     * Auto-isolir tidak pernah diambil alih cabang: selama VPS putus, pembayaran di VPS / gateway / cabang lain
     * tidak sampai ke sini, jadi pelanggan yang sudah bayar bisa ikut terisolir.
     */
    public function runsAutoIsolir(): bool
    {
        return ! $this->enabled() || $this->role() === 'utama';
    }

    /** Pengingat WA dijalankan server ini (untuk sebagian / semua pelanggan)? */
    public function runsDuties(): bool
    {
        return $this->dutyRouterIds() !== [];
    }

    /**
     * Router yang pelanggannya diurus server ini untuk pengingat WA:
     * null = semua (server utama / sinkron mati / cabang saat VPS tak terhubung > PEER_DOWN_MINUTES);
     * [] = tidak ada (cabang selagi VPS terhubung).
     *
     * @return list<int>|null
     */
    public function dutyRouterIds(): ?array
    {
        if (! $this->enabled() || $this->role() === 'utama') {
            return null;
        }
        $last = $this->settings->get('redundant', 'sync_last_ok_at');
        if ($last && Carbon::parse($last)->gt(now()->subMinutes(self::PEER_DOWN_MINUTES))) {
            return [];
        }

        return null;
    }

    /** Simpan info cabang dari VPS (nama cabang). */
    private function rememberNode(mixed $node): void
    {
        if (is_array($node)) {
            $this->settings->put('redundant', ['sync_node_name' => (string) ($node['name'] ?? '')]);
        }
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
     * Posisi disimpan tiap kiriman, jadi putaran yang terputus dilanjutkan, bukan diulang.
     * "unfinished" = masih ada sisa untuk putaran berikutnya; "busy" = putaran lain masih berjalan, tidak ada yang dikerjakan.
     *
     * @return array{pushed: int, pulled: int, applied: int, deleted: int, errors: list<string>, unfinished: bool, busy: bool}
     */
    public function run(bool $full = false): array
    {
        if (! $this->enabled() || $this->role() !== 'cadangan') {
            throw new RuntimeException('Sinkron hanya dijalankan dari server cadangan yang sudah diaktifkan.');
        }
        $stats = ['pushed' => 0, 'pulled' => 0, 'applied' => 0, 'deleted' => 0, 'errors' => [], 'unfinished' => false, 'busy' => false];
        // Dua putaran bersamaan (jadwal + tombol) saling menimpa posisi sinkron.
        $lock = Cache::lock('snet.sync.run', self::LOCK_SECONDS);
        if (! $lock->get()) {
            return ['busy' => true] + $stats;
        }
        $deadline = now()->addSeconds(self::MAX_RUN_SECONDS);
        try {
            foreach (['push', 'pull'] as $direction) {
                $cursors = $full ? [] : $this->startCursors($direction);
                for ($round = 0; $round < 500; $round++) {
                    if ($direction === 'push') {
                        $payload = $this->sync->export($cursors, skipReceived: ! $full);
                        if ($payload['count'] > 0) {
                            $res = $this->call('push', $payload);
                            $stats['pushed'] += $payload['count'];
                            $stats['errors'] = [...$stats['errors'], ...($res['errors'] ?? [])];
                        }
                    } else {
                        $payload = $this->call('pull', ['cursors' => $cursors]);
                        $this->rememberNode($payload['node'] ?? null);
                        $res = $this->sync->import($payload);
                        $stats['pulled'] += (int) ($payload['count'] ?? 0);
                        $stats['applied'] += $res['applied'];
                        $stats['deleted'] += $res['deleted'];
                        $stats['errors'] = [...$stats['errors'], ...$res['errors']];
                    }
                    $cursors = $payload['cursors'];
                    $more = (bool) ($payload['more'] ?? false);
                    $this->settings->put('redundant', ["sync_{$direction}_cursors" => json_encode($cursors), "sync_{$direction}_saved_at" => now()->toDateTimeString()]
                        + (($payload['count'] ?? 0) > 0 ? ['sync_last_ok_at' => now()->toDateTimeString()] : []));
                    if (! $more) {
                        break;
                    }
                    if (now()->gte($deadline)) {
                        $stats['unfinished'] = true;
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
        } finally {
            $lock->release();
        }

        return $stats;
    }

    /**
     * Bandingkan isi tiap tabel dengan VPS, tanpa mengubah apa pun. Baris yang berubah beberapa menit terakhir mungkin
     * masih dalam perjalanan, jadi tidak dihitung.
     *
     * @return array<string, array{here: int, there: int, missing_here: int, missing_there: int, different: int}>
     */
    public function compare(): array
    {
        $settled = now()->subMinutes(self::PEER_DOWN_MINUTES)->toDateTimeString();
        $result = [];
        foreach (array_keys(SyncService::TABLES) as $table) {
            $there = $this->call('versions', ['table' => $table])['versions'];
            $here = $this->sync->versions($table);
            $old = fn (array $rows): int => count(array_filter($rows, fn (?string $at) => $at === null || $at < $settled));
            $result[$table] = ['here' => count($here), 'there' => count($there),
                'missing_here' => $old(array_diff_key($there, $here)), 'missing_there' => $old(array_diff_key($here, $there)),
                'different' => $old(array_filter(array_intersect_key($here, $there), fn (?string $at, string $uuid) => $at !== $there[$uuid] && ($there[$uuid] ?? '') < $settled, ARRAY_FILTER_USE_BOTH))];
        }

        return $result;
    }

    /**
     * Posisi awal putaran. Dimundurkan sedikit (lihat OVERLAP_SECONDS) hanya bila datanya masih baru saat posisi disimpan.
     * Data lama tidak mungkin tersusul transaksi yang telat, dan ribuan baris yang masuk sekaligus punya waktu yang sama:
     * mundur berarti mengirim ulang semuanya tiap putaran, dan pada koneksi yang sering putus tidak pernah selesai.
     *
     * @return array<string, mixed>
     */
    private function startCursors(string $direction): array
    {
        $saved = json_decode((string) $this->settings->get('redundant', "sync_{$direction}_cursors", '{}'), true) ?: [];
        $savedAt = $this->settings->get('redundant', "sync_{$direction}_saved_at");
        if (! $savedAt) {
            return $this->overlap($saved);
        }
        $fresh = Carbon::parse($savedAt)->subMinutes(self::FRESH_MINUTES);
        [$old, $recent] = collect($saved)->partition(fn ($c) => is_array($c) && Carbon::parse($c['t'])->lt($fresh));

        return $old->all() + $this->overlap($recent->all());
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

    /**
     * Cek apakah server pasangan online: dicoba tiap alamat, berhenti di yang pertama menjawab.
     *
     * @return array{online: bool, url: ?string, ms: ?int, role: ?string, clock_diff: ?int, message: string}
     */
    public function ping(): array
    {
        $key = (string) $this->key();
        if ($key === '' || $this->peerUrls() === []) {
            return ['online' => false, 'url' => null, 'ms' => null, 'role' => null, 'clock_diff' => null, 'message' => 'Isi alamat server pasangan & kunci sinkron dulu.'];
        }
        $failures = [];
        foreach ($this->peerUrls() as $url) {
            $start = microtime(true);
            try {
                $res = Http::timeout(10)->connectTimeout(5)->withHeaders(['X-Sync-Node' => $this->nodeCode()])
                    ->withBody(self::seal(['ping' => true], $key), 'text/plain')->post($url.'/webhooks/sync/ping');
            } catch (ConnectionException) {
                $failures[] = "{$url}: tidak bisa dihubungi";

                continue;
            }
            $ms = (int) round((microtime(true) - $start) * 1000);
            $problem = match (true) {
                $res->status() === 404 => 'sinkron di VPS belum aktif / VPS belum di-update (jalankan s up)',
                $res->status() === 403 => 'kode/kunci cabang tidak cocok, cabang dinonaktifkan, atau jam kedua server berbeda',
                ! $res->successful() => "error {$res->status()}",
                default => null,
            };
            if ($problem) {
                return ['online' => false, 'url' => $url, 'ms' => $ms, 'role' => null, 'clock_diff' => null, 'message' => "Server pasangan menjawab, tapi {$problem}."];
            }
            $peer = self::open($res->body(), $key);
            $this->rememberNode($peer['node'] ?? null);
            if ($clockProblem = self::clockProblem($peer['clock'] ?? null)) {
                return ['online' => true, 'url' => $url, 'ms' => $ms, 'role' => $peer['role'] ?? null, 'clock_diff' => null, 'message' => "Online, tapi {$clockProblem}"];
            }

            return ['online' => true, 'url' => $url, 'ms' => $ms, 'role' => $peer['role'] ?? null, 'clock_diff' => isset($peer['time']) ? (int) $peer['time'] - time() : null,
                'message' => ($peer['role'] ?? null) === $this->role() ? 'Online, tapi peran kedua server sama — satu harus Utama, satu Cadangan.' : 'Online.'];
        }

        return ['online' => false, 'url' => null, 'ms' => null, 'role' => null, 'clock_diff' => null, 'message' => 'Offline: '.implode('; ', $failures)];
    }

    /** Kirim ke alamat pertama yang bisa dihubungi; alamat berikutnya dicoba bila koneksi gagal / server error. */
    private function call(string $endpoint, array $data): array
    {
        $body = self::seal($data, $this->key());
        $failures = [];
        foreach ($this->peerUrls() as $url) {
            try {
                $res = Http::timeout(90)->connectTimeout(10)->withHeaders(['X-Sync-Node' => $this->nodeCode()])
                    ->withBody($body, 'text/plain')->post($url.'/webhooks/sync/'.$endpoint);
            } catch (ConnectionException $e) {
                $failures[] = "{$url}: tidak bisa dihubungi";

                continue;
            }
            if ($res->serverError()) {
                $failures[] = "{$url}: error {$res->status()}";

                continue;
            }
            if (! $res->successful()) {
                throw new RuntimeException("Server utama ({$url}) menolak sinkron ({$res->status()}). Cek kode & kunci cabang, status cabang di VPS, dan peran server.");
            }

            $reply = self::open($res->body(), $this->key());
            if ($clockProblem = self::clockProblem($reply['clock'] ?? null)) {
                throw new RuntimeException("Sinkron dihentikan: {$clockProblem}");
            }

            return $reply;
        }

        throw new RuntimeException('Server utama tidak bisa dihubungi: '.implode('; ', $failures));
    }

    /**
     * Jam lokal VPS vs cabang. Waktu ubah data dibandingkan apa adanya, jadi zona waktu berbeda (mis. WIB vs WIT)
     * membuat perubahan di satu server selalu dianggap lebih lama dan dilewati.
     *
     * @param  array{now?: string, tz?: string}|null  $clock
     */
    public static function clockProblem(?array $clock): ?string
    {
        if (! isset($clock['now'])) {
            return null;
        }
        $diff = (int) round(abs(Carbon::parse($clock['now'])->diffInMinutes(now())));
        if ($diff <= self::MAX_CLOCK_DIFF_MINUTES) {
            return null;
        }
        $tz = config('app.timezone');

        return "jam VPS ({$clock['now']}, ".($clock['tz'] ?? '?').") beda {$diff} menit dengan server ini ({$tz}). Samakan APP_TIMEZONE & jam kedua server, lalu tekan Sinkron penuh.";
    }

    public function log(string $status, string $summary, ?string $details = null): void
    {
        RedundantLog::create(['node_code' => $this->role(), 'direction' => 'sync', 'status' => $status, 'summary' => mb_substr($summary, 0, 250), 'details' => $details ?: null, 'created_at' => now()]);
    }
}
