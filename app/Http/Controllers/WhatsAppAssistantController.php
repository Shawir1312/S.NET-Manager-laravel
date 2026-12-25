<?php

namespace App\Http\Controllers;

use App\Models\AiMemory;
use App\Services\Ai\AssistantTools;
use App\Services\Ai\GroqClient;
use App\Services\Ai\WhatsAppAssistant;
use App\Services\Audit\AuditLogger;
use App\Services\Settings\SnetSettings;
use App\Services\WhatsApp\WaServiceClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Pengaturan asisten AI WhatsApp: key Groq, model, kata pemicu, grup yang ditandai, nomor admin. */
class WhatsAppAssistantController extends Controller
{
    public function edit(SnetSettings $settings, WaServiceClient $wa, WhatsAppAssistant $assistant): View
    {
        Gate::authorize('manage-settings');
        $res = $wa->call('GET', '/api/groups', [], 8);

        return view('whatsapp.assistant', [
            's' => $settings->all('pppoe'),
            // Per provider: key tersimpan?, model aktif, dan daftar model yang bisa dipakai key-nya.
            'providers' => collect(WhatsAppAssistant::PROVIDERS)->map(fn ($p, $id) => $p + [
                'hasKey' => $assistant->hasKey($id), 'current' => $assistant->model($id), 'models' => $assistant->availableModels($id),
            ])->all(),
            'groups' => collect($res['groups'] ?? [])->map(fn ($g) => ['jid' => (string) ($g['jid'] ?? ''), 'subject' => (string) ($g['subject'] ?? '')])->filter(fn ($g) => str_ends_with($g['jid'], '@g.us'))->values(),
            'waError' => isset($res['groups']) ? null : ($res['message'] ?? 'Daftar grup tidak bisa diambil dari wa-service.'),
            'selected' => $assistant->groups(),
            'checkSelected' => $assistant->checkGroups(),
            'resellerSelected' => $assistant->resellerGroups(),
            'trigger' => $assistant->trigger(),
            'memories' => AiMemory::latest('id')->get(),
        ]);
    }

    public function update(Request $request, SnetSettings $settings, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('manage-settings');
        $d = $request->validate([
            'ai_enabled' => ['sometimes', 'boolean'],
            'ai_show_wifi_pass' => ['sometimes', 'boolean'],
            'ai_groq_key' => ['nullable', 'string', 'max:200', 'regex:/^[A-Za-z0-9._\-]+$/'],
            'ai_groq_model' => ['nullable', 'string', 'max:80', 'regex:/^[A-Za-z0-9.\/_\-]+$/'],
            'ai_trigger' => ['required', 'string', 'max:20', 'regex:/^\S+$/u'],
            'ai_groups' => ['array'], 'ai_groups.*' => ['string', 'max:100', 'regex:/@g\.us$/'],
            'ai_check_groups' => ['array'], 'ai_check_groups.*' => ['string', 'max:100', 'regex:/@g\.us$/'],
            'ai_reseller_groups' => ['array'], 'ai_reseller_groups.*' => ['string', 'max:100', 'regex:/@g\.us$/'],
            'ai_self_service' => ['sometimes', 'boolean'],
            'ai_ookla_server' => ['nullable', 'digits_between:1,7'],
            'ai_admin_numbers' => ['nullable', 'string', 'max:500', 'regex:/^[0-9,\s+\-]*$/'],
        ], [], ['ai_groq_key' => 'API key Groq', 'ai_trigger' => 'kata pemicu', 'ai_admin_numbers' => 'nomor admin', 'ai_ookla_server' => 'ID server Ookla']);

        $values = [
            'ai_enabled' => $request->boolean('ai_enabled') ? '1' : '0',
            'ai_show_wifi_pass' => $request->boolean('ai_show_wifi_pass', true) ? '1' : '0',
            'ai_groq_model' => $d['ai_groq_model'] ?? GroqClient::DEFAULT_MODEL,
            'ai_trigger' => mb_strtolower($d['ai_trigger']),
            'ai_ookla_server' => $d['ai_ookla_server'] ?? '',
            // Ditandai di beberapa kolom = hak terkecil: reseller, lalu cek saja, lalu admin/teknisi.
            'ai_groups' => json_encode(array_values(array_unique(array_diff($d['ai_groups'] ?? [], $d['ai_check_groups'] ?? [], $d['ai_reseller_groups'] ?? [])))),
            'ai_check_groups' => json_encode(array_values(array_unique(array_diff($d['ai_check_groups'] ?? [], $d['ai_reseller_groups'] ?? [])))),
            'ai_reseller_groups' => json_encode(array_values(array_unique($d['ai_reseller_groups'] ?? []))),
            'ai_self_service' => $request->boolean('ai_self_service', true) ? '1' : '0',
            'ai_admin_numbers' => implode(',', array_filter(array_map(fn ($n) => preg_replace('/\D/', '', $n), explode(',', (string) ($d['ai_admin_numbers'] ?? ''))))),
        ];
        // Key kosong = tetap; dicentang "hapus" = dihapus.
        if ($request->boolean('remove_groq_key')) {
            $values['ai_groq_key'] = '';
        } elseif (filled($d['ai_groq_key'] ?? null)) {
            $values['ai_groq_key'] = $d['ai_groq_key'];
        }
        $settings->put('pppoe', $values);
        $audit->log('ai.settings_updated', null, ['enabled' => $values['ai_enabled'], 'groups' => count($d['ai_groups'] ?? [])]);

        return back()->with('status', 'Pengaturan asisten AI disimpan.');
    }

    /** Tambah pelajaran (skill) untuk asisten dari web. */
    public function storeMemory(Request $request, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('manage-settings');
        $content = $request->validate(['content' => ['required', 'string', 'min:5', 'max:300']])['content'];
        $memory = AiMemory::firstOrCreate(['content' => trim($content)], ['created_by' => $request->user()->name]);
        $audit->log('ai.memory_saved', null, ['id' => $memory->id, 'by' => $request->user()->name]);

        return back()->with('status', 'Memori asisten disimpan.');
    }

    public function destroyMemory(AiMemory $memory, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('manage-settings');
        $memory->delete();
        $audit->log('ai.memory_deleted', null, ['id' => $memory->id]);

        return back()->with('status', 'Memori asisten dihapus.');
    }

    /** Coba asisten langsung dari halaman ini (tanpa WhatsApp) untuk memastikan key & model jalan. */
    public function test(Request $request, WhatsAppAssistant $assistant): RedirectResponse
    {
        Gate::authorize('manage-settings');
        $q = $request->validate(['question' => ['required', 'string', 'max:500']])['question'];
        $reply = $assistant->handle(AssistantTools::WEB_TEST_CHAT, (string) $request->user()->id, $request->user()->name, $assistant->trigger().' '.$q);

        return back()->with('ai_reply', $reply)->withInput();
    }
}
