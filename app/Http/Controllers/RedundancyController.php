<?php

namespace App\Http\Controllers;

use App\Models\RedundantLog;
use App\Models\RedundantNode;
use App\Models\Router;
use App\Services\Audit\AuditLogger;
use App\Services\Settings\SnetSettings;
use App\Services\Sync\Redundancy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Throwable;

/** Pengaturan & status server redundan multi-cabang (VPS pusat ⇄ server tiap cabang). */
class RedundancyController extends Controller
{
    public function edit(SnetSettings $settings, Redundancy $redundancy): View
    {
        Gate::authorize('manage-settings');

        return view('settings.redundant', [
            's' => $settings->all('redundant'), 'key' => $redundancy->key(), 'role' => $redundancy->role(), 'enabled' => $redundancy->enabled(),
            'runsDuties' => $redundancy->runsDuties(), 'nodeCode' => $redundancy->nodeCode(),
            'nodes' => RedundantNode::orderBy('node_name')->get(),
            'routers' => Router::orderBy('name')->get(['id', 'name', 'sync_uuid']),
            'conflicts' => RedundantLog::where('status', 'conflict')->latest('id')->get(),
            'logs' => RedundantLog::where('status', '!=', 'conflict')->latest('id')->limit(50)->get(),
        ]);
    }

    public function update(Request $request, SnetSettings $settings, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('manage-settings');
        $d = $request->validate([
            'sync_enabled' => ['sometimes', 'boolean'],
            'sync_role' => ['required', 'in:utama,cadangan'],
            'sync_peer_url' => ['nullable', 'string', 'max:300', function ($attr, $value, $fail) {
                $parts = preg_split('/[\s,;]+/', trim((string) $value), -1, PREG_SPLIT_NO_EMPTY);
                if (count(Redundancy::parseAddresses((string) $value)) !== count(array_unique($parts))) {
                    $fail('Alamat server pasangan harus berupa domain atau IP yang valid, mis. sync.domainanda.com atau 10.66.66.1.');
                }
            }],
            'sync_key' => ['nullable', 'string', 'min:32', 'max:128', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'sync_node_code' => ['nullable', 'required_if:sync_role,cadangan', 'string', 'max:50', 'regex:/^[A-Z0-9_\-]+$/i'],
        ], [], ['sync_peer_url' => 'alamat VPS', 'sync_key' => 'kunci cabang', 'sync_node_code' => 'kode cabang']);
        $values = ['sync_enabled' => $request->boolean('sync_enabled') ? '1' : '0', 'sync_role' => $d['sync_role'],
            'sync_peer_url' => implode(', ', Redundancy::parseAddresses($d['sync_peer_url'] ?? '')), 'sync_node_code' => strtoupper($d['sync_node_code'] ?? '')];
        if (filled($d['sync_key'] ?? null)) {
            $values['sync_key'] = $d['sync_key'];
        }
        $settings->put('redundant', $values);
        $audit->log('redundant.settings_updated', null, ['enabled' => $values['sync_enabled'], 'role' => $values['sync_role'], 'peer' => $values['sync_peer_url']]);

        return back()->with('status', 'Pengaturan server redundan disimpan.');
    }

    /** Jalankan sinkron sekarang (server cadangan). */
    public function run(Request $request, Redundancy $redundancy): RedirectResponse
    {
        Gate::authorize('manage-settings');
        try {
            $s = $redundancy->run($request->boolean('full'));
        } catch (Throwable $e) {
            return back()->withErrors(['sync' => 'Sinkron gagal: '.$e->getMessage()]);
        }

        return back()->with('status', "Sinkron selesai: kirim {$s['pushed']}, terima {$s['pulled']} (diterapkan {$s['applied']}, dihapus {$s['deleted']})".($s['errors'] ? ', '.count($s['errors']).' baris gagal (lihat log).' : '.'));
    }

    /** Status online server pasangan (dipanggil halaman tiap 30 detik). */
    public function ping(Redundancy $redundancy): JsonResponse
    {
        Gate::authorize('manage-settings');

        return response()->json($redundancy->ping());
    }

    /** VPS: daftarkan server cabang baru (kunci dibuat otomatis, tampil sekali untuk disalin ke cabang). */
    public function storeNode(Request $request, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('manage-settings');
        $d = $request->validate(['node_name' => ['required', 'string', 'max:100'], 'router_ids' => ['array'], 'router_ids.*' => ['integer', 'exists:routers,id']], [], ['node_name' => 'nama cabang']);
        $node = RedundantNode::register($d['node_name'], $d['router_ids'] ?? []);
        $audit->log('redundant.node_created', null, ['node' => $node->node_code]);

        return back()->with('status', "Cabang {$node->node_name} didaftarkan (kode {$node->node_code}).")->with('node_key', ['code' => $node->node_code, 'key' => $node->secret]);
    }

    /** VPS: ubah nama, router milik cabang, atau aktif/nonaktif. */
    public function updateNode(Request $request, RedundantNode $node, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('manage-settings');
        $d = $request->validate(['node_name' => ['required', 'string', 'max:100'], 'router_ids' => ['array'], 'router_ids.*' => ['integer', 'exists:routers,id'], 'status' => ['required', 'in:active,inactive']]);
        $node->update(['node_name' => $d['node_name'], 'router_ids' => array_values(array_map('intval', $d['router_ids'] ?? [])), 'status' => $d['status']]);
        $audit->log('redundant.node_updated', null, ['node' => $node->node_code, 'status' => $d['status']]);

        return back()->with('status', "Cabang {$node->node_name} diperbarui.");
    }

    /** VPS: buat kunci baru (kunci lama langsung tidak berlaku). */
    public function regenerateNodeKey(RedundantNode $node, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('manage-settings');
        $node->update(RedundantNode::freshKey());
        $audit->log('redundant.node_key_regenerated', null, ['node' => $node->node_code]);

        return back()->with('status', "Kunci baru untuk {$node->node_name} dibuat. Tempel ke server cabang itu.")->with('node_key', ['code' => $node->node_code, 'key' => $node->secret]);
    }

    public function destroyNode(RedundantNode $node, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('manage-settings');
        $node->delete();
        $audit->log('redundant.node_deleted', null, ['node' => $node->node_code]);

        return back()->with('status', "Cabang {$node->node_name} dihapus; server cabang itu tidak bisa sinkron lagi.");
    }

    public function resolveConflict(RedundantLog $log): RedirectResponse
    {
        Gate::authorize('manage-settings');
        $log->delete();

        return back()->with('status', 'Konflik ditandai sudah dicek.');
    }
}
