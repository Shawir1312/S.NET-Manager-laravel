<?php

namespace App\Services\Network;

use App\Models\Odc;
use App\Models\Odp;
use App\Models\PppoeCustomer;
use App\Models\Router;
use App\Models\Splitter;
use App\Services\Pppoe\CustomerLiveStatus;
use Illuminate\Support\Facades\DB;

/**
 * Data peta satu cabang: server/OLT (PON) → splitter → ODC (bisa berantai) → ODP → pelanggan, dengan status koneksi langsung.
 * Pelanggan "online" = sesi PPPoE aktif (MikroTik /ppp/active atau radacct).
 * Titik (ODP/ODC/splitter) "up" bila ada turunannya yang terhubung; "down" bila punya pelanggan tetapi semuanya putus
 * (kemungkinan kabel ke titik itu putus); "empty" bila belum ada pelanggan di bawahnya.
 * `path` = titik belok garis ke induk (mis. mengikuti jalan); kosong = garis lurus.
 */
class NetworkMapData
{
    public function __construct(private readonly CustomerLiveStatus $live) {}

    /**
     * @param  bool  $public  halaman tanpa login: tanpa IP, username, alamat, no. HP
     * @return array<string, mixed>
     */
    public function build(Router $router, bool $public = false): array
    {
        $online = collect($this->live->pppoeSessions())->keys()
            ->merge(DB::table('radacct')->whereNull('acctstoptime')->pluck('username'))->flip();

        $customers = PppoeCustomer::where('router_id', $router->id)->whereNotNull('latitude')->whereNotNull('longitude')
            ->get(['id', 'full_name', 'pppoe_username', 'status', 'odp_id', 'latitude', 'longitude', 'map_path']);

        $rows = $customers->map(fn (PppoeCustomer $c) => [
            'id' => $c->id,
            'name' => $c->full_name,
            'username' => $public ? null : $c->pppoe_username,
            'odp_id' => $c->odp_id,
            'lat' => $c->latitude, 'lng' => $c->longitude, 'path' => $c->map_path ?? [],
            'status' => $c->status === 'isolated' ? 'isolated' : ($online->has($c->pppoe_username) ? 'online' : 'offline'),
        ])->values();
        $active = $rows->where('status', '!=', 'isolated');
        $usedPorts = PppoeCustomer::where('router_id', $router->id)->whereNotNull('odp_id')->selectRaw('odp_id, count(*) as n')->groupBy('odp_id')->pluck('n', 'odp_id');

        $odps = Odp::where('router_id', $router->id)->orderBy('name')->get()->map(function (Odp $o) use ($active, $usedPorts) {
            $mine = $active->where('odp_id', $o->id);

            return $this->node($o, ['odc_id' => $o->odc_id, 'splitter_id' => $o->splitter_id, 'ports' => $o->capacity, 'used' => (int) ($usedPorts[$o->id] ?? 0)],
                $mine->count(), $mine->where('status', 'online')->count());
        })->values();

        $odcRows = Odc::where('router_id', $router->id)->orderBy('name')->get();
        $odcs = $odcRows->map(function (Odc $c) use ($odps, $odcRows) {
            // Pelanggan dihitung sampai ujung rantai: ODC-1 ikut "terhubung" bila pelanggan di ODC-3 online.
            $chain = $level = [$c->id];
            while ($level !== []) {
                $level = $odcRows->whereIn('parent_odc_id', $level)->whereNotIn('id', $chain)->pluck('id')->all();
                $chain = [...$chain, ...$level];
            }
            $below = $odps->whereIn('odc_id', $chain);
            $used = $odps->where('odc_id', $c->id)->count() + $odcRows->where('parent_odc_id', $c->id)->count();

            return $this->node($c, ['splitter_id' => $c->splitter_id, 'parent_odc_id' => $c->parent_odc_id, 'ports' => $c->capacity, 'used' => $used], $below->sum('total'), $below->sum('online'));
        })->values();

        $splitters = Splitter::where('router_id', $router->id)->orderBy('pon_port')->orderBy('name')->get()->map(function (Splitter $s) use ($odps, $odcs) {
            $children = $odcs->where('splitter_id', $s->id)->concat($odps->where('splitter_id', $s->id));

            return $this->node($s, ['pon_port' => $s->pon_port, 'ratio' => $s->ratio, 'ports' => $s->ratio, 'used' => $children->count()],
                $children->sum('total'), $children->sum('online'));
        })->values();

        return [
            'server' => ['id' => $router->id, 'name' => $router->name, 'lat' => $router->latitude, 'lng' => $router->longitude, 'pon_ports' => $router->olt_pon_ports ?: 1],
            'splitters' => $splitters,
            'odcs' => $odcs,
            'odps' => $odps,
            'customers' => $rows,
            'summary' => [
                'online' => $rows->where('status', 'online')->count(),
                'offline' => $rows->where('status', 'offline')->count(),
                'isolated' => $rows->where('status', 'isolated')->count(),
                'odp_down' => $odps->where('status', 'down')->count(),
                'odc_down' => $odcs->where('status', 'down')->count(),
                'splitter_down' => $splitters->where('status', 'down')->count(),
                'unplaced' => PppoeCustomer::where('router_id', $router->id)->where(fn ($q) => $q->whereNull('latitude')->orWhereNull('longitude'))->count(),
            ],
            'updated_at' => now()->toIso8601String(),
        ];
    }

    /** @param  array<string, mixed>  $extra */
    private function node(Odp|Odc|Splitter $m, array $extra, int $total, int $online): array
    {
        return [
            'id' => $m->id, 'name' => $m->name, 'lat' => $m->latitude, 'lng' => $m->longitude, 'path' => $m->path ?? [],
            'total' => $total, 'online' => $online,
            'status' => $total === 0 ? 'empty' : ($online > 0 ? 'up' : 'down'),
        ] + $extra;
    }
}
