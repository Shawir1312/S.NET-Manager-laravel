<?php

namespace App\Http\Controllers;

use App\Models\Router;
use App\Services\Mikrotik\MikrotikConnection;
use App\Services\Mikrotik\MikrotikConnector;
use App\Services\Mikrotik\MikrotikException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * API AJAX halaman Daftar MAC (port dari ajax/api_mac.php): IP-Binding bypass hotspot
 * + Simple Queue limit per perangkat (IP dicari dari DHCP lease → hotspot host → ARP).
 */
class MacApiController extends Controller
{
    private const POST_ACTIONS = ['add', 'update', 'delete', 'toggle_status', 'sync_all', 'sync_one'];

    /** Lama satu putaran sync_all; di bawah batas 60 detik nginx walau satu perintah terakhir menunggu lama. */
    private const SYNC_SECONDS = 20;

    public function __construct(private readonly MikrotikConnector $mikrotik) {}

    public function __invoke(Request $request): JsonResponse
    {
        Gate::authorize('operate');
        $action = (string) $request->input('action', 'list');
        abort_if(in_array($action, self::POST_ACTIONS, true) && ! $request->isMethod('post'), 405);
        $router = Router::findOrFail($request->integer('router_id'));
        $limit = $this->limit((string) $request->input('limit', '2M/2M'));

        try {
            return $this->mikrotik->with($router, fn (MikrotikConnection $api) => match ($action) {
                'list' => response()->json(['success' => true, 'data' => $this->list($api)]),
                'add' => $this->add($api, $request, $limit),
                'update' => $this->update($api, $request, $limit),
                'delete' => $this->delete($api, $this->id($request)),
                'toggle_status' => $this->toggle($api, $this->id($request), $request->input('status') === 'enable'),
                'sync_all' => $this->syncAll($api, $limit),
                'sync_one' => $this->syncOne($api, $this->id($request), $limit),
                default => $this->fail('Aksi tidak dikenal.'),
            });
        } catch (MikrotikException $e) {
            return $this->fail('Gagal terhubung ke router: '.$e->getMessage());
        }
    }

    /**
     * Online = perangkat ada di host hotspot, atau terlihat di port bridge. ARP dan lease tidak dipakai sebagai bukti:
     * MikroTik menyimpannya berjam-jam setelah perangkat mati (ARP "stale", lease "bound").
     *
     * @return list<array<string, mixed>>
     */
    private function list(MikrotikConnection $api): array
    {
        // Satu MAC bisa punya beberapa baris; yang sedang dipakai diletakkan terakhir agar terpilih oleh keyBy.
        $byMac = fn (array $rows, ?callable $inUse = null) => collect($rows)->filter(fn ($r) => self::norm($r['mac-address'] ?? '') !== '')
            ->sortBy(fn ($r) => $inUse && $inUse($r) ? 1 : 0)->keyBy(fn ($r) => self::norm($r['mac-address']));
        $leases = $byMac($api->comm('/ip/dhcp-server/lease/print'), fn ($l) => ($l['status'] ?? '') === 'bound');
        $hostRows = $api->comm('/ip/hotspot/host/print');
        $hosts = $byMac($hostRows);
        $hostsByIp = collect($hostRows)->keyBy(fn ($h) => $h['address'] ?? '');
        $arps = $byMac(array_filter($api->comm('/ip/arp/print'), fn ($a) => ($a['complete'] ?? 'true') !== 'false' && ($a['disabled'] ?? 'false') === 'false'),
            fn ($a) => in_array($a['status'] ?? '', ['reachable', 'delay', 'probe'], true));
        $bridge = $byMac(array_filter(rescue(fn () => $api->comm('/interface/bridge/host/print'), [], report: false), fn ($r) => ($r['local'] ?? 'false') !== 'true'));
        $queues = [];
        foreach ($api->comm('/queue/simple/print') as $q) {
            $limit = self::readableLimit($q['max-limit'] ?? '');
            if ($limit !== '' && ($q['disabled'] ?? 'false') !== 'true') {
                $queues[explode('/', $q['target'] ?? '')[0]] = $limit;
                $queues['name:'.($q['name'] ?? '')] = $limit;
            }
        }
        unset($queues[''], $queues['name:']);

        return array_map(function (array $b) use ($leases, $hosts, $hostsByIp, $arps, $bridge, $queues) {
            $norm = self::norm($b['mac-address'] ?? '');
            $bindingIp = explode('/', $b['address'] ?? '')[0];
            $l = $leases[$norm] ?? null;
            // Binding boleh hanya berisi IP, tanpa MAC.
            $h = $norm !== '' ? ($hosts[$norm] ?? null) : ($bindingIp !== '' ? ($hostsByIp[$bindingIp] ?? null) : null);
            $ip = $h['address'] ?? $l['active-address'] ?? $arps[$norm]['address'] ?? $l['address'] ?? $bindingIp;
            // Dari sisi router: bytes-in = unggahan perangkat, bytes-out = unduhan.
            $upload = (int) ($h['bytes-in'] ?? 0);
            $download = (int) ($h['bytes-out'] ?? 0);

            return [
                'id' => $b['.id'] ?? '', 'mac' => strtoupper(trim($b['mac-address'] ?? '')), 'type' => $b['type'] ?? 'regular',
                'comment' => $b['comment'] ?? '', 'disabled' => ($b['disabled'] ?? 'false') === 'true',
                'is_static' => $l !== null && ($l['dynamic'] ?? 'false') === 'false', 'is_online' => $h !== null || isset($bridge[$norm]),
                'ip_address' => $ip, 'uptime' => $h['uptime'] ?? '', 'last_seen' => $l['last-seen'] ?? '', 'host_name' => $l['host-name'] ?? '',
                'traffic' => $upload || $download ? '↓ '.format_bytes($download).' · ↑ '.format_bytes($upload) : '',
                'limit' => $queues[$ip] ?? $queues['name:'.($b['comment'] ?? '')] ?? '',
            ];
        }, $api->comm('/ip/hotspot/ip-binding/print'));
    }

    /** "2000000/2000000" (jawaban API) → "2M/2M"; "" bila tanpa batas. */
    private static function readableLimit(string $limit): string
    {
        $parts = array_map(fn (string $n) => match (true) {
            ! ctype_digit($n) || $n === '0' => $n,
            (int) $n % 1_000_000 === 0 => ((int) $n / 1_000_000).'M',
            (int) $n % 1_000 === 0 => ((int) $n / 1_000).'k',
            default => $n,
        }, explode('/', $limit));

        return array_filter($parts, fn (string $n) => $n !== '' && $n !== '0') === [] ? '' : implode('/', $parts);
    }

    private function add(MikrotikConnection $api, Request $request, ?string $limit): JsonResponse
    {
        [$mac, $name] = $this->macAndName($request);
        foreach ($api->comm('/ip/hotspot/ip-binding/print') as $b) {
            if (self::norm($b['mac-address'] ?? '') === self::norm($mac)) {
                return $this->fail("MAC {$mac} sudah terdaftar sebelumnya di MikroTik (".($b['comment'] ?? 'Bypass').')');
            }
        }
        $api->comm('/ip/hotspot/ip-binding/add', ['mac-address' => $mac, 'type' => 'bypassed', 'comment' => $name]);
        $tables = $limit === null ? null : $this->tables($api);
        $synced = $tables === null || $this->syncQueue($api, $tables, $mac, $name, $limit) !== 'no_ip';

        return $this->ok($synced ? "MAC {$mac} berhasil didaftarkan." : "MAC {$mac} didaftarkan. Limit akan diterapkan setelah perangkat mendapat IP (klik ⚡ Limit).");
    }

    private function update(MikrotikConnection $api, Request $request, ?string $limit): JsonResponse
    {
        [$mac, $name] = $this->macAndName($request);
        $api->comm('/ip/hotspot/ip-binding/set', ['.id' => $this->id($request), 'mac-address' => $mac, 'comment' => $name]);
        if ($limit !== null) {
            $tables = $this->tables($api);
            $this->syncQueue($api, $tables, $mac, $name, $limit);
        } else {
            $this->removeQueues($api, $mac, $name);
        }

        return $this->ok('Data berhasil diubah.');
    }

    private function delete(MikrotikConnection $api, string $id): JsonResponse
    {
        $b = $api->comm('/ip/hotspot/ip-binding/print', ['?.id' => $id])[0] ?? null;
        if ($b) {
            $this->removeQueues($api, $b['mac-address'] ?? '', $b['comment'] ?? '');
        }
        $api->comm('/ip/hotspot/ip-binding/remove', ['.id' => $id]);

        return $this->ok('MAC berhasil dihapus.');
    }

    private function toggle(MikrotikConnection $api, string $id, bool $enable): JsonResponse
    {
        $api->comm('/ip/hotspot/ip-binding/'.($enable ? 'enable' : 'disable'), ['.id' => $id]);

        return $this->ok($enable ? 'Rule MAC diaktifkan.' : 'Rule MAC dinonaktifkan.');
    }

    /**
     * Hanya mengerjakan yang belum beres: perangkat yang sudah statik dan sudah punya limit tidak disentuh.
     * Berhenti sebelum batas waktu web server; halaman memanggil lagi selama "remaining" masih ada.
     */
    private function syncAll(MikrotikConnection $api, ?string $limit): JsonResponse
    {
        $deadline = now()->addSeconds(self::SYNC_SECONDS);
        $tables = $this->tables($api);
        $bindings = array_values(array_filter($tables['bindings'], fn ($b) => ($b['type'] ?? '') === 'bypassed'));
        $count = ['done' => 0, 'already' => 0, 'no_ip' => 0, 'failed' => 0];
        $remaining = 0;
        foreach ($bindings as $i => $b) {
            if (now()->gte($deadline)) {
                $remaining = count($bindings) - $i;
                break;
            }
            try {
                $count[$this->syncQueue($api, $tables, $b['mac-address'] ?? '', $b['comment'] ?? '', $limit ?? '2M/2M', $b['address'] ?? '', onlyMissing: true)]++;
            } catch (MikrotikException $e) {
                // Satu perangkat ditolak router tidak menghentikan yang lain; koneksi putus menghentikan semuanya.
                if (! $api->alive()) {
                    throw $e;
                }
                $count['failed']++;
            }
        }

        return response()->json(['success' => true, 'remaining' => $remaining] + $count);
    }

    private function syncOne(MikrotikConnection $api, string $id, ?string $limit): JsonResponse
    {
        $b = $api->comm('/ip/hotspot/ip-binding/print', ['?.id' => $id])[0] ?? null;
        if (! $b) {
            return $this->fail('Binding tidak ditemukan.');
        }

        $tables = $this->tables($api);

        return match ($this->syncQueue($api, $tables, $b['mac-address'] ?? '', $b['comment'] ?? '', $limit ?? '2M/2M', $b['address'] ?? '')) {
            'no_ip' => $this->fail('Perangkat belum punya IP (belum aktif di jaringan).'),
            'failed' => $this->fail('Limit terpasang, tetapi MikroTik menolak menjadikan IP-nya statik.'),
            default => $this->ok('Limit & IP statik berhasil disinkronkan.'),
        };
    }

    /**
     * Semua tabel yang dibutuhkan sinkron, diambil sekali saja dan dengan kolom seperlunya.
     *
     * @return array{bindings: list<array<string, string>>, leases: array<string, array<string, string>>, ips: array<string, string>, queues: list<array<string, string>>}
     */
    private function tables(MikrotikConnection $api): array
    {
        $ips = [];
        foreach (['/ip/arp/print', '/ip/hotspot/host/print'] as $path) {
            foreach ($api->comm($path, ['.proplist' => 'mac-address,address']) as $r) {
                if (! empty($r['address'])) {
                    $ips[self::norm($r['mac-address'] ?? '')] = $r['address'];
                }
            }
        }
        unset($ips['']);

        return [
            'bindings' => $api->comm('/ip/hotspot/ip-binding/print', ['.proplist' => '.id,mac-address,address,type,comment']),
            'leases' => collect($api->comm('/ip/dhcp-server/lease/print', ['.proplist' => '.id,mac-address,address,active-address,status,dynamic']))
                ->filter(fn ($l) => self::norm($l['mac-address'] ?? '') !== '')
                ->sortBy(fn ($l) => ($l['status'] ?? '') === 'bound' ? 1 : 0)->keyBy(fn ($l) => self::norm($l['mac-address']))->all(),
            'ips' => $ips,
            'queues' => array_values(array_filter($api->comm('/queue/simple/print', ['.proplist' => '.id,name,target,max-limit,comment,dynamic']),
                fn ($q) => ($q['dynamic'] ?? 'false') !== 'true')),
        ];
    }

    /**
     * Cari IP perangkat, jadikan lease statik bila belum, lalu buat/ubah Simple Queue.
     * $onlyMissing: limit yang sudah terpasang dipertahankan.
     *
     * @param  array{bindings: list<array<string, string>>, leases: array<string, array<string, string>>, ips: array<string, string>, queues: list<array<string, string>>}  $tables
     * @return 'done'|'already'|'no_ip'|'failed' failed = lease ditolak menjadi statik
     */
    private function syncQueue(MikrotikConnection $api, array &$tables, string $mac, string $name, string $limit, string $bindingIp = '', bool $onlyMissing = false): string
    {
        $norm = self::norm($mac);
        $lease = $tables['leases'][$norm] ?? null;
        $address = explode('/', $lease['active-address'] ?? $lease['address'] ?? $tables['ips'][$norm] ?? $bindingIp)[0];
        if ($address === '') {
            return 'no_ip';
        }

        $result = 'already';
        if ($lease && ($lease['dynamic'] ?? 'false') === 'true') {
            $result = rescue(function () use ($api, $lease) {
                $api->comm('/ip/dhcp-server/lease/make-static', ['.id' => $lease['.id']]);

                return 'done';
            }, 'failed', report: false);
        }

        // Queue milik perangkat lain yang masih terdaftar tidak boleh diambil (nama binding bisa kembar).
        $comment = 'Bypass MAC - '.$mac;
        $name = $name !== '' ? $name : 'Bypass MAC';
        $others = array_diff(array_map(fn ($b) => 'Bypass MAC - '.($b['mac-address'] ?? ''), $tables['bindings']), [$comment]);
        $free = array_filter($tables['queues'], fn ($q) => ! in_array($q['comment'] ?? '', $others, true));
        $target = fn (array $q): string => explode('/', $q['target'] ?? '')[0];
        $key = array_find_key($free, fn ($q) => $target($q) === $address)
            ?? ($mac !== '' ? array_find_key($free, fn ($q) => ($q['comment'] ?? '') === $comment) : null)
            ?? array_find_key($free, fn ($q) => ($q['name'] ?? '') === $name);
        $queue = $key === null ? null : $tables['queues'][$key];

        $keepLimit = $onlyMissing && $queue && self::readableLimit($queue['max-limit'] ?? '') !== '';
        if ($keepLimit && $target($queue) === $address) {
            return $result;
        }
        // Nama Simple Queue harus unik di MikroTik.
        if (array_any($tables['queues'], fn ($q, $k) => $k !== $key && ($q['name'] ?? '') === $name)) {
            $name .= ' '.($mac !== '' ? $mac : $address);
        }
        $params = ['name' => $name, 'target' => $address.'/32', 'max-limit' => $keepLimit ? $queue['max-limit'] : $limit, 'comment' => $comment];
        $api->comm($queue ? '/queue/simple/set' : '/queue/simple/add', $queue ? ['.id' => $queue['.id']] + $params : $params);
        $tables['queues'][$key ?? count($tables['queues'])] = $params + ($queue ?? []);

        return $result === 'failed' ? 'failed' : 'done';
    }

    private function removeQueues(MikrotikConnection $api, string $mac, string $name): void
    {
        foreach ($api->comm('/queue/simple/print') as $q) {
            if (($q['comment'] ?? '') === 'Bypass MAC - '.$mac || ($name !== '' && ($q['name'] ?? '') === $name)) {
                $api->comm('/queue/simple/remove', ['.id' => $q['.id']]);
            }
        }
    }

    /** @return array{0: string, 1: string} */
    private function macAndName(Request $request): array
    {
        $d = $request->validate([
            'mac' => ['required', 'regex:/^([0-9A-Fa-f]{2}[:-]){5}[0-9A-Fa-f]{2}$/'],
            'name' => ['required', 'string', 'max:100'],
        ]);

        return [strtoupper(str_replace('-', ':', $d['mac'])), $d['name']];
    }

    private function id(Request $request): string
    {
        return $request->validate(['id' => ['required', 'regex:/^\*[0-9A-Fa-f]+$/']])['id'];
    }

    /** null = unlimited (tanpa queue). */
    private function limit(string $limit): ?string
    {
        return $limit === 'unlimited' ? null : (preg_match('/^[0-9]+[kKmMgG]?\/[0-9]+[kKmMgG]?$/', $limit) ? $limit : '2M/2M');
    }

    private static function norm(string $mac): string
    {
        return strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $mac));
    }

    private function ok(string $message): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message]);
    }

    private function fail(string $message): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message]);
    }
}
