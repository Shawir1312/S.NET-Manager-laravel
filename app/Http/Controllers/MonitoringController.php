<?php

namespace App\Http\Controllers;

use App\Models\Router;
use App\Services\Hotspot\VoucherService;
use App\Services\Mikrotik\MikrotikConnection;
use App\Services\Mikrotik\MikrotikConnector;
use App\Services\Mikrotik\MikrotikException;
use Carbon\CarbonInterval;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Sesi aktif (radacct) dan daftar MAC bypass/blokir (IP-Binding hotspot). */
class MonitoringController extends Controller
{
    public function __construct(private readonly MikrotikConnector $mikrotik) {}

    public function active(Request $request): View|JsonResponse
    {
        Gate::authorize('operate');
        $routers = Router::orderBy('name')->get();
        // Halaman terpisah: User Aktif hotspot (bawaan) dan User Aktif PPPoE.
        $type = $request->query('type') === 'pppoe' ? 'pppoe' : 'hotspot';
        if (! $request->wantsJson() && $request->query('format') !== 'json') {
            return view('monitoring.active', ['all_routers' => $routers, 'filter_router' => $request->integer('router_id'), 'type' => $type]);
        }
        $pppoeUsers = DB::table('pppoe_customers')->pluck('pppoe_username');
        $router = $routers->firstWhere('id', $request->integer('router_id'));
        $rows = DB::table('radacct as ra')
            ->leftJoin('vouchers as v', 'v.username', '=', 'ra.username')
            ->leftJoin('profiles as p', 'p.id', '=', 'v.profile_id')
            ->leftJoin('pppoe_customers as c', 'c.pppoe_username', '=', 'ra.username')
            ->whereNull('ra.acctstoptime')
            ->when($router, fn ($q) => $q->whereIn('ra.nasipaddress', $this->nasIps($router)))
            // PPPoE = framed-protocol PPP dari NAS, atau username milik pelanggan PPPoE.
            ->when($type === 'pppoe', fn ($q) => $q->where(fn ($w) => $w->where('ra.framedprotocol', 'PPP')->orWhereIn('ra.username', $pppoeUsers)))
            ->when($type === 'hotspot', fn ($q) => $q->where(fn ($w) => $w->whereNull('ra.framedprotocol')->orWhere('ra.framedprotocol', '!=', 'PPP'))->whereNotIn('ra.username', $pppoeUsers))
            ->orderByDesc('ra.acctstarttime')->limit(1000)
            ->get(['ra.radacctid', 'ra.username', 'ra.framedipaddress', 'ra.callingstationid', 'ra.nasipaddress', 'ra.acctstarttime',
                'ra.acctinputoctets', 'ra.acctoutputoctets', 'v.expired_at', 'p.name as profile_name', 'p.duration_value', 'p.duration_unit', 'c.profile as pppoe_profile']);
        $routerByIp = [];
        foreach ($routers as $r) {
            foreach ($this->nasIps($r) as $ip) {
                $routerByIp[$ip] = $r->name;
            }
        }
        $used = DB::table('radacct')->whereIn('username', $rows->pluck('username')->filter(fn ($u, $i) => $rows[$i]->duration_value > 0))
            ->groupBy('username')->selectRaw('username, sum(acctsessiontime) as used')->pluck('used', 'username');
        $human = fn (int $sec) => CarbonInterval::seconds($sec)->cascade()->forHumans(short: true, parts: 2);

        $users = $rows->map(function ($row) use ($routerByIp, $used, $human) {
            $sisa = '';
            if ($row->duration_value > 0) {
                $rem = VoucherService::seconds((int) $row->duration_value, $row->duration_unit) - (int) ($used[$row->username] ?? 0);
                $sisa .= '<div style="font-size:0.7rem;margin-bottom:2px;" title="Sisa Kuota Waktu (Durasi)"><i class="bi bi-hourglass-split"></i> '.($rem <= 0 ? 'Habis' : $human($rem)).'</div>';
            }
            if ($row->expired_at) {
                $rem = Carbon::parse($row->expired_at)->getTimestamp() - time();
                $sisa .= '<div style="font-size:0.7rem;color:var(--red);" title="Sisa Masa Aktif (Validity)"><i class="bi bi-calendar-x"></i> '.($rem <= 0 ? 'Habis' : $human($rem)).'</div>';
            }

            return [
                'radacctid' => (string) $row->radacctid, 'username' => $row->username, 'nasipaddress' => $row->nasipaddress,
                'router_name' => $routerByIp[$row->nasipaddress] ?? $row->nasipaddress, 'callingstationid' => $row->callingstationid,
                'framedipaddress' => $row->framedipaddress, 'duration' => $human(max(0, time() - Carbon::parse($row->acctstarttime)->getTimestamp())),
                'sisa_waktu' => $sisa ?: '<span style="font-size:0.75rem;">Unlimited</span>',
                'dl' => format_bytes((int) $row->acctoutputoctets), 'ul' => format_bytes((int) $row->acctinputoctets),
                'profile' => $row->profile_name ?? $row->pppoe_profile,
            ];
        });

        // Sesi yang aktif di MikroTik tetapi tidak tercatat di radacct (secret/user lokal, atau accounting RADIUS mati).
        $known = $users->pluck('username')->flip();
        $liveRows = $this->liveSessions($router ? collect([$router]) : $routers->where('status', 'active'));
        $profiles = $this->profilesFor(array_column($liveRows, 'username'));
        foreach ($liveRows as $live) {
            if ($known->has($live['username']) || $live['type'] !== $type) {
                continue;
            }
            $users->push([
                'radacctid' => '', 'router_id' => $live['router_id'], 'source' => 'mikrotik', 'type' => $live['type'],
                'username' => $live['username'], 'nasipaddress' => $live['router_ip'], 'router_name' => $live['router_name'],
                'callingstationid' => $live['mac'], 'framedipaddress' => $live['ip'],
                'duration' => $live['uptime'] !== null ? $human($live['uptime']) : '-',
                'sisa_waktu' => '<span style="font-size:0.75rem;" title="Langsung dari MikroTik (tidak tercatat di RADIUS)">MikroTik</span>',
                'dl' => $live['dl'] !== null ? format_bytes($live['dl']) : '-', 'ul' => $live['ul'] !== null ? format_bytes($live['ul']) : '-',
                'profile' => $profiles[$live['username']] ?? ($live['type'] === 'pppoe' ? 'PPPoE' : 'Hotspot'),
            ]);
        }

        return response()->json(['count' => $users->count(), 'users' => $users->values()]);
    }

    /**
     * Sesi aktif langsung dari MikroTik (PPP & hotspot), di-cache 10 detik (halaman me-refresh berkala).
     *
     * @param  Collection<int, Router>  $routers
     * @return list<array{router_id: int, router_name: string, router_ip: string, type: string, username: string, ip: ?string, mac: ?string, uptime: ?int, dl: ?int, ul: ?int}>
     */
    private function liveSessions(Collection $routers): array
    {
        $version = (int) Cache::get('snet.live.active_users.v', 0); // dinaikkan saat disconnect agar daftar langsung segar

        return Cache::remember("snet.live.active_users.{$version}.".md5($routers->pluck('id')->implode(',')), 10, function () use ($routers) {
            $out = [];
            foreach ($routers->reject->knownOffline() as $r) {
                $res = rescue(fn () => $this->mikrotik->with($r, fn (MikrotikConnection $api) => [
                    $api->comm('/ppp/active/print'), $api->comm('/ip/hotspot/active/print'),
                ]), null, report: false);
                if (! $res) {
                    continue;
                }
                [$ppp, $hs] = $res;
                $base = ['router_id' => $r->id, 'router_name' => $r->name, 'router_ip' => $r->ip_address];
                foreach ((array) $ppp as $a) {
                    if (filled($a['name'] ?? null)) {
                        $out[] = $base + ['type' => 'pppoe', 'username' => $a['name'], 'ip' => $a['address'] ?? null, 'mac' => $a['caller-id'] ?? null,
                            'uptime' => self::uptimeSeconds($a['uptime'] ?? null), 'dl' => null, 'ul' => null];
                    }
                }
                foreach ((array) $hs as $a) {
                    if (filled($a['user'] ?? null)) {
                        $out[] = $base + ['type' => 'hotspot', 'username' => $a['user'], 'ip' => $a['address'] ?? null, 'mac' => $a['mac-address'] ?? null,
                            'uptime' => self::uptimeSeconds($a['uptime'] ?? null),
                            // bytes-out router = unduhan pengguna.
                            'dl' => isset($a['bytes-out']) ? (int) $a['bytes-out'] : null, 'ul' => isset($a['bytes-in']) ? (int) $a['bytes-in'] : null];
                    }
                }
            }

            return $out;
        });
    }

    /** @return array<string, string> username => nama profil (voucher hotspot atau paket PPPoE) */
    private function profilesFor(array $usernames): array
    {
        if ($usernames === []) {
            return [];
        }

        return DB::table('vouchers as v')->join('profiles as p', 'p.id', '=', 'v.profile_id')->whereIn('v.username', $usernames)->pluck('p.name', 'v.username')
            ->union(DB::table('pppoe_customers')->whereIn('pppoe_username', $usernames)->pluck('profile', 'pppoe_username'))->all();
    }

    /** Uptime MikroTik (mis. "1w2d3h4m5s") → detik. */
    public static function uptimeSeconds(?string $uptime): ?int
    {
        if (! $uptime || ! preg_match_all('/(\d+)([wdhms])/', $uptime, $m, PREG_SET_ORDER)) {
            return null;
        }

        return array_sum(array_map(fn ($x) => (int) $x[1] * ['w' => 604800, 'd' => 86400, 'h' => 3600, 'm' => 60, 's' => 1][$x[2]], $m));
    }

    /**
     * sync_mikrotik: tutup sesi radacct yang tidak lagi aktif di router (hotspot & PPP).
     * clear_offline_ghosts: tutup semua sesi terbuka milik router yang tidak bisa dihubungi.
     */
    public function activeAction(Request $request): JsonResponse
    {
        Gate::authorize('operate');
        $action = $request->validate(['action' => ['required', 'in:sync_mikrotik,clear_offline_ghosts']])['action'];
        $routers = Router::where('status', 'active')->when($request->integer('router_id'), fn ($q, $id) => $q->whereKey($id))->get();
        $active = $closed = 0;

        foreach ($routers as $router) {
            $open = DB::table('radacct')->whereNull('acctstoptime')->whereIn('nasipaddress', $this->nasIps($router));
            try {
                $names = $this->mikrotik->with($router, fn (MikrotikConnection $api) => array_merge(
                    array_column($api->comm('/ip/hotspot/active/print'), 'user'),
                    array_column($api->comm('/ppp/active/print'), 'name'),
                ));
            } catch (MikrotikException) {
                if ($action === 'clear_offline_ghosts') {
                    $closed += $open->update(['acctstoptime' => now(), 'acctterminatecause' => 'NAS-Reboot']);
                }

                continue;
            }
            if ($action === 'sync_mikrotik') {
                $active += count($names);
                $closed += (clone $open)->whereNotIn('username', $names)->update(['acctstoptime' => now(), 'acctterminatecause' => 'Lost-Carrier']);
            }
        }

        return response()->json(['success' => true, 'active_count' => $active, 'restored' => 0, 'created' => 0, 'closed' => $closed, 'closed_count' => $closed]);
    }

    /** @return list<string> */
    private function nasIps(Router $router): array
    {
        return array_values(array_filter([$router->ip_address, explode('/', (string) $router->nas_ip)[0]]));
    }

    /** Putus sesi: kick dari MikroTik (hotspot & PPP) lalu tutup baris radacct. */
    public function disconnect(Request $request): RedirectResponse|JsonResponse
    {
        Gate::authorize('operate');
        // Sesi yang hanya ada di MikroTik (tanpa baris radacct): putus berdasarkan username + router.
        if (! $request->filled('radacctid')) {
            $d = $request->validate(['username' => ['required', 'string', 'max:100'], 'router_id' => ['required', 'exists:routers,id']]);
            $ok = (bool) rescue(fn () => $this->mikrotik->with(Router::findOrFail($d['router_id']), function (MikrotikConnection $api) use ($d) {
                foreach ($api->comm('/ip/hotspot/active/print', ['?user' => $d['username']]) as $a) {
                    $api->comm('/ip/hotspot/active/remove', ['.id' => $a['.id']]);
                }
                $api->kickActive($d['username']);

                return true;
            }), false, report: false);
            Cache::forever('snet.live.active_users.v', (int) Cache::get('snet.live.active_users.v', 0) + 1);

            return $request->wantsJson() ? response()->json(['success' => $ok]) : back()->with('status', $ok ? "Sesi {$d['username']} diputus." : 'Router tidak bisa dihubungi.');
        }
        $id = $request->validate(['radacctid' => ['required', 'integer']])['radacctid'];
        $s = DB::table('radacct')->where('radacctid', $id)->firstOrFail();
        $router = Router::where('ip_address', $s->nasipaddress)->orWhere('nas_ip', 'like', $s->nasipaddress.'%')->first();

        if ($router) {
            rescue(fn () => $this->mikrotik->with($router, function (MikrotikConnection $api) use ($s) {
                foreach ($api->comm('/ip/hotspot/active/print', ['?user' => $s->username]) as $a) {
                    $api->comm('/ip/hotspot/active/remove', ['.id' => $a['.id']]);
                }
                $api->kickActive($s->username);
            }), report: false);
        }
        DB::table('radacct')->where('radacctid', $id)->update(['acctstoptime' => now(), 'acctterminatecause' => 'Admin-Reset']);

        return $request->wantsJson() ? response()->json(['success' => true]) : back()->with('status', "Sesi {$s->username} diputus.");
    }

    public function mac(Request $request): View
    {
        Gate::authorize('operate');

        return view('monitoring.mac', ['all_routers' => Router::orderBy('name')->get(['id', 'name', 'ip_address']), 'router_id' => $request->integer('router_id')]);
    }
}
