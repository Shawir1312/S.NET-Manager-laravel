<?php

namespace App\Http\Controllers;

use App\Models\Odc;
use App\Models\Odp;
use App\Models\PppoeCustomer;
use App\Models\Router;
use App\Models\Splitter;
use App\Services\Audit\AuditLogger;
use App\Services\Network\MapTileSources;
use App\Services\Network\NetworkCapacity;
use App\Services\Network\NetworkMapData;
use App\Services\Settings\SnetSettings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Peta jaringan (admin/teknisi): server/OLT (PON) → splitter → ODC (bisa berantai) → ODP → pelanggan.
 * Kelola posisi titik, induk tiap titik, jumlah port, dan jalur garis (titik belok mengikuti jalan).
 */
class NetworkMapController extends Controller
{
    /** Jenis titik yang dikelola lewat endpoint yang sama. */
    private const NODES = ['splitter' => Splitter::class, 'odc' => Odc::class, 'odp' => Odp::class];

    /** Pilihan port ODC/ODP. */
    public const PORTS = [2, 4, 8, 16];

    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request, SnetSettings $settings, MapTileSources $sources): View
    {
        Gate::authorize('operate');
        $routers = Router::orderBy('name')->get(['id', 'name', 'latitude', 'longitude']);

        return view('map.index', [
            'routers' => $routers,
            'selected' => $routers->firstWhere('id', $request->integer('router_id')) ?? $routers->first(),
            'publicUrl' => route('public-map.show', self::publicToken($settings)),
            'tileLayers' => $sources->layers(),
            'mapKeys' => array_map('filled', $sources->keys()),
        ]);
    }

    /** Simpan API key sumber satelit tambahan (kosong = dimatikan). */
    public function saveSources(Request $request, MapTileSources $sources): RedirectResponse
    {
        Gate::authorize('manage-settings');
        $d = $request->validate(collect(MapTileSources::KEYS)->mapWithKeys(fn ($s, $p) => [$p => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9._\-]+$/']])->all());
        // Isian kosong = key lama tetap; centang "hapus" = matikan provider.
        $current = $sources->keys();
        foreach (array_keys(MapTileSources::KEYS) as $p) {
            $d[$p] = $request->boolean("remove_{$p}") ? '' : (filled($d[$p] ?? null) ? $d[$p] : $current[$p]);
        }
        $sources->saveKeys($d);
        $this->audit->log('map.sources_updated', null, ['enabled' => array_keys(array_filter($d))]);

        return back()->with('status', 'Sumber peta satelit disimpan.');
    }

    public function data(Router $router, NetworkMapData $map): JsonResponse
    {
        Gate::authorize('operate');
        $data = $map->build($router);
        $data['unplaced_list'] = PppoeCustomer::where('router_id', $router->id)
            ->where(fn ($q) => $q->whereNull('latitude')->orWhereNull('longitude'))->orderBy('full_name')->get(['id', 'full_name'])
            ->map(fn ($c) => ['id' => $c->id, 'name' => $c->full_name]);
        $data['customer_url'] = route('customers.show', '__ID__');

        return response()->json($data);
    }

    /** POST /peta-jaringan/{splitter|odc|odp} */
    public function storeNode(Request $request, string $type): JsonResponse
    {
        Gate::authorize('operate');
        $router = Router::findOrFail($request->validate(['router_id' => ['required', 'exists:routers,id']])['router_id']);
        $model = new (self::NODES[$type]);
        $model->router_id = $router->id;
        $model->fill($this->validatedNode($request, $type, $model, true))->save();
        $this->audit->log("map.{$type}_created", $model, ['name' => $model->name]);

        return response()->json(['id' => $model->id], 201);
    }

    /** PUT /peta-jaringan/{splitter|odc|odp}/{id} */
    public function updateNode(Request $request, string $type, int $id): JsonResponse
    {
        Gate::authorize('operate');
        $model = self::NODES[$type]::findOrFail($id);
        $model->update($this->validatedNode($request, $type, $model, false));

        return response()->json(['ok' => true]);
    }

    /** DELETE /peta-jaringan/{splitter|odc|odp}/{id} — anak-anaknya naik ke server (induk dilepas). */
    public function destroyNode(string $type, int $id): JsonResponse
    {
        Gate::authorize('operate');
        $model = self::NODES[$type]::findOrFail($id);
        match ($type) {
            'splitter' => [Odc::where('splitter_id', $id)->update(['splitter_id' => null]), Odp::where('splitter_id', $id)->update(['splitter_id' => null])],
            'odc' => [Odp::where('odc_id', $id)->update(['odc_id' => null]), Odc::where('parent_odc_id', $id)->update(['parent_odc_id' => null])],
            'odp' => PppoeCustomer::where('odp_id', $id)->update(['odp_id' => null]),
        };
        $model->delete();
        $this->audit->log("map.{$type}_deleted", $model, ['name' => $model->name]);

        return response()->json(['ok' => true]);
    }

    /** Geser/tempatkan pelanggan di peta dan/atau pilih ODP-nya (port ODP dicek). */
    public function updateCustomer(Request $request, PppoeCustomer $customer, NetworkCapacity $capacity): JsonResponse
    {
        Gate::authorize('operate');
        $d = $request->validate([
            'lat' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'], 'lng' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'odp_id' => ['sometimes', 'nullable', Rule::exists('odps', 'id')->where('router_id', $customer->router_id)],
        ]);
        if (filled($d['odp_id'] ?? null) && (int) $d['odp_id'] !== $customer->odp_id && ($full = $capacity->odpFull(Odp::find($d['odp_id'])))) {
            throw ValidationException::withMessages(['odp_id' => $full]);
        }
        $customer->update(array_filter([
            'latitude' => array_key_exists('lat', $d) ? $d['lat'] : false,
            'longitude' => array_key_exists('lng', $d) ? $d['lng'] : false,
            'odp_id' => array_key_exists('odp_id', $d) ? $d['odp_id'] : false,
        ], fn ($v) => $v !== false));

        return response()->json(['ok' => true]);
    }

    /** Letak server dan jumlah port PON OLT (1, 2, 4, 8, 16). */
    public function updateServer(Request $request, Router $router): JsonResponse
    {
        Gate::authorize('manage-settings');
        $d = $request->validate([
            'lat' => ['required_with:lng', 'numeric', 'between:-90,90'], 'lng' => ['required_with:lat', 'numeric', 'between:-180,180'],
            'pon_ports' => ['sometimes', 'integer', Rule::in([1, 2, 4, 8, 16])],
        ]);
        if (isset($d['pon_ports']) && ($used = Splitter::where('router_id', $router->id)->max('pon_port')) > $d['pon_ports']) {
            throw ValidationException::withMessages(['pon_ports' => "Masih ada splitter di PON {$used}. Pindahkan dulu splitternya."]);
        }
        $router->update(array_filter([
            'latitude' => $d['lat'] ?? null, 'longitude' => $d['lng'] ?? null, 'olt_pon_ports' => $d['pon_ports'] ?? null,
        ], fn ($v) => $v !== null));

        return response()->json(['ok' => true]);
    }

    /** Jalur garis ke induk: titik belok (mis. mengikuti jalan). Kosong = garis lurus. */
    public function updatePath(Request $request, string $type, int $id): JsonResponse
    {
        Gate::authorize('operate');
        $d = $request->validate([
            'path' => ['present', 'array', 'max:300'],
            'path.*' => ['array', 'size:2'], 'path.*.0' => ['numeric', 'between:-90,90'], 'path.*.1' => ['numeric', 'between:-180,180'],
        ]);
        $path = array_map(fn ($p) => [round((float) $p[0], 7), round((float) $p[1], 7)], $d['path']) ?: null;
        $type === 'customer'
            ? PppoeCustomer::findOrFail($id)->update(['map_path' => $path])
            : self::NODES[$type]::findOrFail($id)->update(['path' => $path]);

        return response()->json(['ok' => true]);
    }

    /** Ganti link peta publik (link lama langsung tidak berlaku). */
    public function regenerateToken(SnetSettings $settings): RedirectResponse
    {
        Gate::authorize('manage-settings');
        $settings->put('pppoe', ['map_public_token' => Str::random(40)]);
        $this->audit->log('map.public_token_regenerated');

        return back()->with('status', 'Link peta publik diganti. Link lama tidak berlaku lagi.');
    }

    public static function publicToken(SnetSettings $settings): string
    {
        $token = $settings->get('pppoe', 'map_public_token');
        if (blank($token)) {
            $token = Str::random(40);
            $settings->put('pppoe', ['map_public_token' => $token]);
        }

        return $token;
    }

    /**
     * Isian titik: nama, koordinat, port/rasio, dan induknya (cabang sama, port induk belum penuh).
     *
     * @return array<string, mixed>
     */
    private function validatedNode(Request $request, string $type, Model $model, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';
        $router = Router::findOrFail($model->router_id);
        $inRouter = fn (string $table) => Rule::exists($table, 'id')->where('router_id', $router->id);
        $d = $request->validate([
            'name' => [$req, 'string', 'max:100'],
            'lat' => [$req, 'numeric', 'between:-90,90'], 'lng' => [$req, 'numeric', 'between:-180,180'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:255'],
        ] + match ($type) {
            'splitter' => [
                'ratio' => ['sometimes', 'integer', Rule::in(Splitter::RATIOS)],
                'pon_port' => ['sometimes', 'integer', 'between:1,'.max(1, (int) $router->olt_pon_ports)],
            ],
            'odc' => [
                'capacity' => ['sometimes', 'nullable', 'integer', Rule::in(self::PORTS)],
                'splitter_id' => ['sometimes', 'nullable', $inRouter('splitters')],
                'parent_odc_id' => ['sometimes', 'nullable', $inRouter('odcs')],
            ],
            'odp' => [
                'capacity' => ['sometimes', 'nullable', 'integer', Rule::in(self::PORTS)],
                'splitter_id' => ['sometimes', 'nullable', $inRouter('splitters')],
                'odc_id' => ['sometimes', 'nullable', $inRouter('odcs')],
            ],
        }, [], ['pon_port' => 'port PON', 'capacity' => 'jumlah port']);

        foreach (['lat' => 'latitude', 'lng' => 'longitude'] as $in => $col) {
            if (array_key_exists($in, $d)) {
                $d[$col] = $d[$in];
            }
            unset($d[$in]);
        }
        if ($creating) {
            // Default: splitter 1:2 di PON 1, ODC 4 port, ODP 8 port.
            $d += match ($type) {
                'splitter' => ['ratio' => 2, 'pon_port' => 1], 'odc' => ['capacity' => 4], 'odp' => ['capacity' => 8]
            };
        }
        // ODC/ODP hanya punya satu induk: ODC atau splitter.
        $odcKey = ['odc' => 'parent_odc_id', 'odp' => 'odc_id'][$type] ?? null;
        if ($odcKey && filled($d[$odcKey] ?? null)) {
            $d['splitter_id'] = null;
        } elseif ($odcKey && filled($d['splitter_id'] ?? null)) {
            $d[$odcKey] = null;
        }
        $parentOdc = $odcKey && filled($d[$odcKey] ?? null) && (int) $d[$odcKey] !== $model->$odcKey ? Odc::find($d[$odcKey]) : null;
        if ($parentOdc && $type === 'odc' && $model->exists && in_array($parentOdc->id, $model->chainIds(), true)) {
            throw ValidationException::withMessages(['parent_odc_id' => "{$model->name} tidak bisa disambung ke {$parentOdc->name}: jalurnya jadi melingkar."]);
        }

        $capacity = app(NetworkCapacity::class);
        $errors = array_filter([
            'splitter_id' => filled($d['splitter_id'] ?? null) && (int) $d['splitter_id'] !== $model->splitter_id
                ? $capacity->splitterFull(Splitter::find($d['splitter_id'])) : null,
            $odcKey => $parentOdc ? $capacity->odcFull($parentOdc) : null,
            'capacity' => isset($d['capacity']) && $model->exists ? $capacity->shrinkBlocked($model, (int) $d['capacity']) : null,
            'ratio' => isset($d['ratio']) && $model->exists ? $capacity->shrinkBlocked($model, (int) $d['ratio']) : null,
        ]);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $d;
    }
}
