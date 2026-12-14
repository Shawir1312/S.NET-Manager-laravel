<?php

namespace App\Http\Controllers;

use App\Models\RedundantLog;
use App\Services\Audit\AuditLogger;
use App\Services\Settings\SnetSettings;
use App\Services\Sync\Redundancy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Throwable;

/** Pengaturan & status server redundan (sinkron dua arah VPS ⇄ server lokal). */
class RedundancyController extends Controller
{
    public function edit(SnetSettings $settings, Redundancy $redundancy): View
    {
        Gate::authorize('manage-settings');

        return view('settings.redundant', [
            's' => $settings->all('redundant'), 'key' => $redundancy->key(), 'role' => $redundancy->role(), 'enabled' => $redundancy->enabled(),
            'runsDuties' => $redundancy->runsDuties(),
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
        ], [], ['sync_peer_url' => 'alamat server pasangan', 'sync_key' => 'kunci sinkron']);
        $values = ['sync_enabled' => $request->boolean('sync_enabled') ? '1' : '0', 'sync_role' => $d['sync_role'], 'sync_peer_url' => implode(', ', Redundancy::parseAddresses($d['sync_peer_url'] ?? ''))];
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

    public function resolveConflict(RedundantLog $log): RedirectResponse
    {
        Gate::authorize('manage-settings');
        $log->delete();

        return back()->with('status', 'Konflik ditandai sudah dicek.');
    }
}
