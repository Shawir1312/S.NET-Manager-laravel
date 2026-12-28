<?php

namespace App\Http\Controllers;

use App\Models\GenieAcsSetting;
use App\Models\HotspotProfile;
use App\Models\PppoeCustomer;
use App\Models\Router;
use App\Services\Audit\AuditLogger;
use App\Services\Hotspot\VoucherService;
use App\Services\Mikrotik\MikrotikConnection;
use App\Services\Mikrotik\MikrotikConnector;
use App\Services\Mikrotik\MikrotikException;
use App\Services\Mikrotik\RouterHealth;
use App\Services\Radius\FreeRadiusService;
use App\Services\Radius\RadiusSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Router MikroTik + baris `nas` FreeRADIUS-nya. */
class RouterController extends Controller
{
    public function __construct(private readonly AuditLogger $audit, private readonly FreeRadiusService $freeRadius) {}

    public function index(): View
    {
        Gate::authorize('manage-settings');

        return view('routers.index', ['routers' => Router::with('genieAcsSetting')->withCount('customers')->orderBy('name')->get()]);
    }

    public function create(): View
    {
        Gate::authorize('manage-settings');

        return view('routers.form', ['router' => new Router(['api_port' => 8728, 'api_user' => 'admin', 'status' => 'active', 'nas_ip' => '0.0.0.0/0'])] + $this->options());
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manage-settings');
        $router = DB::transaction(function () use ($request) {
            $router = Router::create($this->validated($request));
            $router->syncNas();

            return $router;
        });
        $this->freeRadius->restart();
        $this->audit->log('router.created', $router, ['name' => $router->name]);

        return redirect()->route('routers.index')->with('status', "Router {$router->name} ditambahkan.");
    }

    public function edit(Router $router): View
    {
        Gate::authorize('manage-settings');

        return view('routers.form', compact('router') + $this->options());
    }

    public function update(Request $request, Router $router): RedirectResponse
    {
        Gate::authorize('manage-settings');
        $nasChanged = DB::transaction(function () use ($request, $router) {
            $router->update($this->validated($request, $router));

            return $router->syncNas();
        });
        if ($nasChanged) {
            $this->freeRadius->restart();
        }
        $this->audit->log('router.updated', $router, ['name' => $router->name]);

        return redirect()->route('routers.index')->with('status', "Router {$router->name} diperbarui.");
    }

    public function destroy(Router $router): RedirectResponse
    {
        Gate::authorize('manage-settings');
        if ($router->customers()->exists()) {
            return back()->withErrors(['router' => 'Router masih punya pelanggan PPPoE. Pindahkan/hapus pelanggan dulu.']);
        }
        DB::transaction(function () use ($router) {
            DB::table('nas')->where('id', $router->nas_id)->delete();
            $router->delete();
        });
        $this->freeRadius->restart();
        $this->audit->log('router.deleted', null, ['name' => $router->name]);

        return redirect()->route('routers.index')->with('status', "Router {$router->name} dihapus.");
    }

    /** Uji koneksi API MikroTik (tombol Test API) dengan isian form yang belum disimpan; yang kosong memakai data tersimpan. */
    public function test(Request $request, RouterHealth $health, ?Router $router = null): RedirectResponse|JsonResponse
    {
        Gate::authorize('manage-settings');
        $router ??= new Router(['name' => 'baru']);
        $need = $router->exists ? 'nullable' : 'required';
        $typed = $request->validate([
            'ip_address' => [$need, 'ip'],
            'api_user' => [$need, 'string', 'max:64'],
            'api_password' => [$need, 'string', 'max:128'],
            'api_port' => [$need, 'integer', 'between:1,65535'],
        ], [], ['ip_address' => 'Router IP Address', 'api_user' => 'API Username', 'api_password' => 'API Password', 'api_port' => 'API Port']);
        $router->fill(array_filter($typed, filled(...)));
        $r = $health->probe($router, record: $router->exists && $router->isClean());
        if ($request->wantsJson()) {
            return response()->json(['success' => $r['online']] + $r);
        }

        return $r['online'] ? back()->with('status', $r['message']) : back()->withErrors(['router' => $r['message']]);
    }

    /** GET status realtime (dipanggil dashboard & daftar router tiap 10 detik, seperti S.NET lama). */
    public function status(Router $router, RouterHealth $health): JsonResponse
    {
        Gate::authorize('operate');
        if (! $router->isActive()) {
            return response()->json(['state' => 'disabled', 'online' => false, 'users' => null, 'message' => 'Router dinonaktifkan di setelan']);
        }
        // Banyak tab / petugas membuka dashboard bersamaan: cukup satu pengecekan ke MikroTik per 8 detik.
        $r = Cache::remember("snet.router.{$router->id}.status", 8, fn () => $health->probe($router));

        return response()->json($r + [
            'state' => $r['online'] ? 'online' : 'offline',
            'last_seen' => $router->last_seen?->diffForHumans(),
        ]);
    }

    /** GET grafik internet dashboard: tanpa `interface` = daftar interface, dengan `interface` = kecepatan saat ini (bit/detik). */
    public function traffic(Request $request, Router $router, MikrotikConnector $mikrotik): JsonResponse
    {
        Gate::authorize('operate');
        $interface = $request->validate(['interface' => ['nullable', 'string', 'max:100']])['interface'] ?? null;
        if (! $router->isActive() || $router->knownOffline()) {
            return response()->json(['online' => false, 'message' => $router->isActive() ? 'Router offline' : 'Router nonaktif']);
        }

        // Banyak tab / petugas membuka dashboard bersamaan: cukup satu pengecekan ke MikroTik per 4 detik.
        return response()->json(Cache::remember("snet.router.{$router->id}.traffic.".md5((string) $interface), 4, function () use ($router, $mikrotik, $interface) {
            try {
                return $mikrotik->with($router, function (MikrotikConnection $api) use ($interface) {
                    if ($interface !== null) {
                        $now = $api->comm('/interface/monitor-traffic', ['interface' => $interface, 'once' => ''])[0] ?? [];

                        return ['online' => true, 'rx' => (int) ($now['rx-bits-per-second'] ?? 0), 'tx' => (int) ($now['tx-bits-per-second'] ?? 0)];
                    }
                    // Interface sesi pelanggan (pppoe-in) bisa ratusan: tidak ditampilkan.
                    $list = collect($api->comm('/interface/print', ['.proplist' => 'name,type,disabled,rx-byte']))
                        ->filter(fn (array $i) => ($i['disabled'] ?? 'false') === 'false' && ($i['type'] ?? '') !== 'pppoe-in');

                    // Port internet = port fisik yang paling banyak menerima data; petugas bisa memilih yang lain.
                    return ['online' => true, 'interfaces' => $list->pluck('name')->values()->all(),
                        'default' => $list->where('type', 'ether')->sortByDesc(fn (array $i) => (int) ($i['rx-byte'] ?? 0))->first()['name'] ?? null];
                });
            } catch (MikrotikException $e) {
                return ['online' => false, 'message' => $e->getMessage()];
            }
        }));
    }

    /** Tulis ulang tabel nas, akun PPPoE, dan voucher belum terpakai ke FreeRADIUS. */
    public function syncRadius(RadiusSync $radius, VoucherService $vouchers): RedirectResponse
    {
        Gate::authorize('manage-settings');
        if (Router::all()->filter(fn (Router $r) => $r->syncNas())->isNotEmpty()) {
            $this->freeRadius->restart();
        }
        $customers = 0;
        PppoeCustomer::query()->each(function (PppoeCustomer $c) use ($radius, &$customers) {
            $radius->syncCustomer($c);
            $customers++;
        });
        $voucherCount = HotspotProfile::all()->sum(fn (HotspotProfile $p) => $vouchers->syncProfileToUnused($p));
        $this->audit->log('radius.synced', null, ['customers' => $customers, 'vouchers' => $voucherCount]);

        return back()->with('status', "Sinkronisasi FreeRADIUS selesai: router NAS, {$customers} akun PPPoE, {$voucherCount} voucher.");
    }

    /** @return array<string, mixed> */
    private function options(): array
    {
        return [
            'genieServers' => GenieAcsSetting::orderBy('name')->get(['id', 'name', 'nbi_url']),
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Router $router = null): array
    {
        $d = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'ip_address' => ['required', 'ip', Rule::unique('routers')->ignore($router?->id)],
            'nas_ip' => ['required', 'string', 'max:128'],
            'api_user' => ['required', 'string', 'max:64'],
            'api_password' => [$router ? 'nullable' : 'required', 'string', 'max:128'],
            'api_port' => ['required', 'integer', 'between:1,65535'],
            'radius_secret' => ['required', 'string', 'max:60'],
            'location' => ['nullable', 'string', 'max:500'],
            'olt_pon_ports' => ['sometimes', 'integer', Rule::in([1, 2, 4, 8, 16])],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'status' => ['required', 'in:active,inactive'],
            'genie_acs_setting_id' => ['nullable', 'exists:genieacs_settings,id'],
        ]);
        if (blank($d['api_password'] ?? null)) {
            unset($d['api_password']); // edit: kosong = tidak diubah
        }

        return $d;
    }
}
