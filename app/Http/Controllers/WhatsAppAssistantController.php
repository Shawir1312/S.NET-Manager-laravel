<?php

namespace App\Http\Controllers;

use App\Services\Ai\WhatsAppAssistant;
use App\Services\Audit\AuditLogger;
use App\Services\Settings\SnetSettings;
use App\Services\WhatsApp\WaServiceClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Pengaturan asisten AI WhatsApp: key Gemini, model, kata pemicu, grup yang ditandai, nomor admin. */
class WhatsAppAssistantController extends Controller
{
    public function edit(SnetSettings $settings, WaServiceClient $wa, WhatsAppAssistant $assistant): View
    {
        Gate::authorize('manage-settings');
        $res = $wa->call('GET', '/api/groups', [], 8);

        return view('whatsapp.assistant', [
            's' => $settings->all('pppoe'),
            'hasKey' => filled($settings->secret('pppoe', 'ai_gemini_key')),
            'groups' => collect($res['groups'] ?? [])->map(fn ($g) => ['jid' => (string) ($g['jid'] ?? ''), 'subject' => (string) ($g['subject'] ?? '')])->filter(fn ($g) => str_ends_with($g['jid'], '@g.us'))->values(),
            'waError' => isset($res['groups']) ? null : ($res['message'] ?? 'Daftar grup tidak bisa diambil dari wa-service.'),
            'selected' => $assistant->groups(),
            'trigger' => $assistant->trigger(),
            'model' => $assistant->model(),
            'models' => $assistant->availableModels(),
        ]);
    }

    public function update(Request $request, SnetSettings $settings, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('manage-settings');
        $d = $request->validate([
            'ai_enabled' => ['sometimes', 'boolean'],
            'ai_gemini_key' => ['nullable', 'string', 'max:200', 'regex:/^[A-Za-z0-9._\-]+$/'], // format lama AIza… dan baru AQ.…
            'ai_model' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9.\-]+$/'],
            'ai_trigger' => ['required', 'string', 'max:20', 'regex:/^\S+$/u'],
            'ai_groups' => ['array'], 'ai_groups.*' => ['string', 'max:100', 'regex:/@g\.us$/'],
            'ai_admin_numbers' => ['nullable', 'string', 'max:500', 'regex:/^[0-9,\s+\-]*$/'],
        ], [], ['ai_gemini_key' => 'API key Gemini', 'ai_trigger' => 'kata pemicu', 'ai_admin_numbers' => 'nomor admin']);

        $values = [
            'ai_enabled' => $request->boolean('ai_enabled') ? '1' : '0',
            'ai_model' => $d['ai_model'],
            'ai_trigger' => mb_strtolower($d['ai_trigger']),
            'ai_groups' => json_encode(array_values(array_unique($d['ai_groups'] ?? []))),
            'ai_admin_numbers' => implode(',', array_filter(array_map(fn ($n) => preg_replace('/\D/', '', $n), explode(',', (string) ($d['ai_admin_numbers'] ?? ''))))),
        ];
        // Key kosong = tetap; dicentang "hapus" = dihapus.
        if ($request->boolean('remove_key')) {
            $values['ai_gemini_key'] = '';
        } elseif (filled($d['ai_gemini_key'] ?? null)) {
            $values['ai_gemini_key'] = $d['ai_gemini_key'];
        }
        $settings->put('pppoe', $values);
        $audit->log('ai.settings_updated', null, ['enabled' => $values['ai_enabled'], 'groups' => count($d['ai_groups'] ?? []), 'model' => $values['ai_model']]);

        return back()->with('status', 'Pengaturan asisten AI disimpan.');
    }

    /** Coba asisten langsung dari halaman ini (tanpa WhatsApp) untuk memastikan key & model jalan. */
    public function test(Request $request, WhatsAppAssistant $assistant): RedirectResponse
    {
        Gate::authorize('manage-settings');
        $q = $request->validate(['question' => ['required', 'string', 'max:500']])['question'];
        $reply = $assistant->handle('admin-test@g.us', (string) $request->user()->id, $request->user()->name, $assistant->trigger().' '.$q);

        return back()->with('ai_reply', $reply)->withInput();
    }
}
