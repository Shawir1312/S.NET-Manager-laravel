<?php

namespace App\Http\Controllers;

use App\Services\Ai\GroqClient;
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
            'provider' => $assistant->provider(),
            // Per provider: key tersimpan?, model aktif, dan daftar model yang bisa dipakai key-nya.
            'providers' => collect(WhatsAppAssistant::PROVIDERS)->map(fn ($p, $id) => $p + [
                'hasKey' => $assistant->hasKey($id), 'current' => $assistant->model($id), 'models' => $assistant->availableModels($id),
            ])->all(),
            'groups' => collect($res['groups'] ?? [])->map(fn ($g) => ['jid' => (string) ($g['jid'] ?? ''), 'subject' => (string) ($g['subject'] ?? '')])->filter(fn ($g) => str_ends_with($g['jid'], '@g.us'))->values(),
            'waError' => isset($res['groups']) ? null : ($res['message'] ?? 'Daftar grup tidak bisa diambil dari wa-service.'),
            'selected' => $assistant->groups(),
            'trigger' => $assistant->trigger(),
        ]);
    }

    public function update(Request $request, SnetSettings $settings, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('manage-settings');
        $d = $request->validate([
            'ai_enabled' => ['sometimes', 'boolean'],
            'ai_show_wifi_pass' => ['sometimes', 'boolean'],
            'ai_provider' => ['sometimes', 'in:'.implode(',', array_keys(WhatsAppAssistant::PROVIDERS))],
            'ai_gemini_key' => ['nullable', 'string', 'max:200', 'regex:/^[A-Za-z0-9._\-]+$/'], // format lama AIza… dan baru AQ.…
            'ai_groq_key' => ['nullable', 'string', 'max:200', 'regex:/^[A-Za-z0-9._\-]+$/'],
            'ai_model' => ['nullable', 'string', 'max:80', 'regex:/^[a-z0-9.\-]+$/'],
            'ai_groq_model' => ['nullable', 'string', 'max:80', 'regex:/^[A-Za-z0-9.\/_\-]+$/'],
            'ai_trigger' => ['required', 'string', 'max:20', 'regex:/^\S+$/u'],
            'ai_groups' => ['array'], 'ai_groups.*' => ['string', 'max:100', 'regex:/@g\.us$/'],
            'ai_admin_numbers' => ['nullable', 'string', 'max:500', 'regex:/^[0-9,\s+\-]*$/'],
        ], [], ['ai_gemini_key' => 'API key Gemini', 'ai_groq_key' => 'API key Groq', 'ai_trigger' => 'kata pemicu', 'ai_admin_numbers' => 'nomor admin']);

        $values = [
            'ai_enabled' => $request->boolean('ai_enabled') ? '1' : '0',
            'ai_show_wifi_pass' => $request->boolean('ai_show_wifi_pass', true) ? '1' : '0',
            'ai_provider' => $d['ai_provider'] ?? 'gemini',
            'ai_model' => $d['ai_model'] ?? WhatsAppAssistant::DEFAULT_MODEL,
            'ai_groq_model' => $d['ai_groq_model'] ?? GroqClient::DEFAULT_MODEL,
            'ai_trigger' => mb_strtolower($d['ai_trigger']),
            'ai_groups' => json_encode(array_values(array_unique($d['ai_groups'] ?? []))),
            'ai_admin_numbers' => implode(',', array_filter(array_map(fn ($n) => preg_replace('/\D/', '', $n), explode(',', (string) ($d['ai_admin_numbers'] ?? ''))))),
        ];
        // Key kosong = tetap; dicentang "hapus" = dihapus.
        foreach (['gemini' => 'ai_gemini_key', 'groq' => 'ai_groq_key'] as $p => $field) {
            if ($request->boolean("remove_{$p}_key") || ($p === 'gemini' && $request->boolean('remove_key'))) {
                $values[$field] = '';
            } elseif (filled($d[$field] ?? null)) {
                $values[$field] = $d[$field];
            }
        }
        $settings->put('pppoe', $values);
        $audit->log('ai.settings_updated', null, ['enabled' => $values['ai_enabled'], 'provider' => $values['ai_provider'], 'groups' => count($d['ai_groups'] ?? [])]);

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
