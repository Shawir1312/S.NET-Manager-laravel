<?php

namespace App\Http\Controllers;

use App\Models\GenieAcsSetting;
use App\Models\OntDevice;
use App\Models\OntRemote;
use App\Models\PppoeCustomer;
use App\Services\Audit\AuditLogger;
use App\Services\GenieACS\GenieACSService;
use App\Services\Network\OntRemoteService;
use App\Services\ONT\OntClientService;
use App\Services\ONT\OntLookupService;
use App\Services\Provisioning\ProvisioningService;
use App\Support\SerialNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use RuntimeException;
use Throwable;

/** Monitor ONT S.NET: semua ONT dari semua cabang (server GenieACS) + nama pelanggan + remote & reboot. */
class OntMonitorController extends Controller
{
    /** Jeda minimum membaca status dari satu server, dipakai bersama semua orang yang membuka halaman. */
    private const POLL_SECONDS = 15;

    /** Server yang tidak menjawab dicoba lagi setelah ini, agar cabang lain tidak ikut lambat. */
    private const RETRY_SECONDS = 60;

    /** Data lengkap (ONT baru, IP, SSID, sinyal) dibaca ulang bila lebih tua dari ini. */
    private const FULL_SYNC_SECONDS = 120;

    public function index(Request $request): View
    {
        Gate::authorize('operate');
        $servers = $this->servers();

        return view('ont-monitor.index', [
            'servers' => $servers, 'search' => (string) $request->query('q', ''), 'branch' => $request->integer('server_id'),
            'initial' => ['now' => now()->toIso8601String(), 'servers' => $servers->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'error' => null])->values(), 'devices' => $this->rows($servers)],
        ]);
    }

    /** GET data terbaru semua cabang (dipanggil halaman tiap 20 dtk, tanpa muat ulang). */
    public function status(): JsonResponse
    {
        Gate::authorize('operate');
        $servers = $this->servers();
        $states = $servers->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'error' => $this->poll($s)])->values();

        return response()->json(['now' => now()->toIso8601String(), 'servers' => $states, 'devices' => $this->rows($servers)]);
    }

    /** @return Collection<int, GenieAcsSetting> */
    private function servers(): Collection
    {
        return GenieAcsSetting::where('is_active', true)->orderBy('name')->get();
    }

    /** Baca status online satu cabang; data lengkap menyusul setelah jawaban terkirim. Mengembalikan pesan bila cabang tidak terjangkau. */
    private function poll(GenieAcsSetting $server): ?string
    {
        $key = "ont-monitor:poll:{$server->id}";
        if (is_array($last = Cache::get($key))) {
            return $last['error'];
        }
        $error = null;
        try {
            GenieACSService::use($server);
            app(OntLookupService::class)->refreshStatuses();
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
        Cache::put($key, ['error' => $error], $error ? self::RETRY_SECONDS : self::POLL_SECONDS);

        $stale = (int) Cache::get(OntLookupService::syncKey($server->id)) < now()->subSeconds(self::FULL_SYNC_SECONDS)->getTimestamp();
        if (! $error && $stale && Cache::add("ont-monitor:syncing:{$server->id}", true, self::FULL_SYNC_SECONDS)) {
            defer(fn () => rescue(function () use ($server) {
                GenieACSService::use($server);
                app(OntLookupService::class)->syncAll(audit: false);
            }, report: false));
        }

        return $error;
    }

    /**
     * @param  Collection<int, GenieAcsSetting>  $servers
     * @return list<array<string, mixed>>
     */
    private function rows(Collection $servers): array
    {
        $since = now()->subSeconds((int) config('ontconfig.online_threshold_seconds'));
        $remoteService = app(OntRemoteService::class);
        $remotes = OntRemote::where('is_active', true)->where('expires_at', '>', now())->get()->keyBy('ont_sn');
        // SN pelanggan bisa ditulis dalam bentuk lain dari yang dilaporkan ONT (HWTC… = 48575443…).
        $customers = [];
        foreach (PppoeCustomer::where('ont_sn', '!=', '')->with('router:id,name')->get(['id', 'router_id', 'full_name', 'pppoe_username', 'status', 'ont_sn']) as $customer) {
            foreach (SerialNumber::variants($customer->ont_sn) as $sn) {
                $customers[strtoupper($sn)] = $customer;
            }
        }

        return OntDevice::whereIn('genie_acs_setting_id', $servers->pluck('id'))->get()->map(function (OntDevice $d) use ($since, $remoteService, $remotes, $customers, $servers) {
            $snap = (array) ($d->parameters_snapshot ?? []);
            $tags = array_values((array) ($snap['tags'] ?? []));
            $customer = $customers[strtoupper((string) $d->serial_number)] ?? null;
            $remote = $remotes[$d->serial_number] ?? null;

            return [
                'id' => $d->id, 'server_id' => $d->genie_acs_setting_id, 'server' => $servers->firstWhere('id', $d->genie_acs_setting_id)->name,
                // Prioritas judul (sama dengan S.NET lama): tag ACS → nama pelanggan PPPoE → SSID → SN.
                'name' => $tags[0] ?? $customer?->full_name ?: ($snap['ssid_24'] ?? $snap['ssid_5g'] ?? $d->serial_number),
                'sn' => $d->serial_number, 'model' => trim($d->vendor?->label().' '.$d->product_class), 'ip' => $d->ip_address,
                'online' => (bool) $d->last_inform_at?->gte($since), 'last_inform' => $d->last_inform_at?->toIso8601String(),
                'rx' => is_numeric($snap['rx'] ?? null) ? (float) $snap['rx'] : null, 'tx' => is_numeric($snap['tx'] ?? null) ? (float) $snap['tx'] : null,
                'ssid_24' => $snap['ssid_24'] ?? null, 'ssid_5g' => $snap['ssid_5g'] ?? null, 'tags' => $tags,
                'hardware' => $d->hardware_version, 'software' => $d->software_version,
                'customer' => $customer ? ['name' => $customer->full_name, 'username' => $customer->pppoe_username, 'status' => $customer->status, 'router' => $customer->router?->name, 'url' => route('customers.show', $customer)] : null,
                'url' => route('devices.show', $d), 'remote_url' => route('ont-monitor.remote', $d), 'clients_url' => route('ont-monitor.clients', $d),
                'remote' => $remote ? ['url' => $remoteService->url($remote), 'close_url' => route('ont-monitor.remote.close', $remote), 'expires_at' => $remote->expires_at->toIso8601String()] : null,
            ];
        })->all();
    }

    public function remote(Request $request, OntDevice $device, OntRemoteService $remotes): RedirectResponse|JsonResponse
    {
        Gate::authorize('configure-ont');
        $port = (int) ($request->validate(['port' => ['nullable', 'in:80,443,8080']])['port'] ?? 80);
        try {
            $r = $remotes->start($device, $port);
        } catch (RuntimeException $e) {
            return $request->wantsJson() ? response()->json(['success' => false, 'error' => $e->getMessage()]) : back()->withErrors(['remote' => $e->getMessage()]);
        }

        return $request->wantsJson()
            ? response()->json(['success' => true, 'remote_url' => $remotes->url($r), 'remaining_seconds' => max(0, now()->diffInSeconds($r->expires_at, false)), 'close_url' => route('ont-monitor.remote.close', $r)])
            : back()->with('status', "Remote {$device->serial_number} aktif sampai ".$r->expires_at->format('H:i').': '.$remotes->url($r));
    }

    public function closeRemote(Request $request, OntRemote $remote, OntRemoteService $remotes): RedirectResponse|JsonResponse
    {
        Gate::authorize('configure-ont');
        $remotes->close($remote);

        return $request->wantsJson() ? response()->json(['success' => true]) : back()->with('status', 'Akses remote ditutup.');
    }

    public function closeAllRemotes(OntRemoteService $remotes): JsonResponse
    {
        Gate::authorize('configure-ont');
        $active = OntRemote::where('is_active', true)->get();
        $active->each(fn (OntRemote $r) => $remotes->close($r));

        return response()->json(['success' => true, 'message' => "{$active->count()} sesi remote ONT ditutup."]);
    }

    /** GET perangkat yang tersambung ke ONT, dibaca langsung dari modem saat diminta. */
    public function clients(OntDevice $device, OntClientService $clients): JsonResponse
    {
        Gate::authorize('operate');
        try {
            return response()->json(['success' => true] + $clients->read($device));
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    /** Blokir / buka blokir satu MAC di modem (hanya mode produksi). */
    public function blockClient(Request $request, OntDevice $device, OntClientService $clients, AuditLogger $audit): JsonResponse
    {
        Gate::authorize('configure-ont');
        $d = $request->validate(['mac' => ['required', 'regex:/^([0-9A-Fa-f]{2}[:-]){5}[0-9A-Fa-f]{2}$/'], 'block' => ['required', 'boolean']]);
        if (! ProvisioningService::isProduction()) {
            return response()->json(['success' => false, 'message' => 'Mode SIMULASI: perintah blokir tidak dikirim ke ONT.']);
        }
        $block = $request->boolean('block');
        try {
            $result = $block ? $clients->block($device, $d['mac']) : $clients->unblock($device, $d['mac']);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()]);
        }
        $audit->log($block ? 'ont.client_blocked' : 'ont.client_unblocked', $device, ['mac' => $d['mac']]);

        return response()->json(['success' => true] + $result);
    }

    /** Reboot ONT (hanya mode produksi; di mode simulasi tidak ada perintah yang dikirim). */
    public function reboot(OntDevice $device): RedirectResponse
    {
        Gate::authorize('configure-ont');
        if (! ProvisioningService::isProduction()) {
            return back()->withErrors(['reboot' => 'Mode SIMULASI: perintah reboot tidak dikirim ke ONT.']);
        }
        $r = GenieACSService::forDevice($device)->createTask($device->genieacs_id, ['name' => 'reboot']);

        return back()->with('status', "Perintah reboot dikirim ke {$device->serial_number}".($r['completed'] ? '.' : ' (antre, dijalankan saat ONT inform berikutnya).'));
    }
}
