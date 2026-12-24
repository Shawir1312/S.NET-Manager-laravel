<?php

namespace Tests\Feature;

use App\Enums\JobStatus;
use App\Enums\ModelSupportStatus;
use App\Enums\ServiceType;
use App\Models\ConfigurationJob;
use App\Models\ConfigurationTemplate;
use App\Models\OntDevice;
use App\Models\OntModel;
use App\Models\User;
use App\Services\Ai\AssistantTools;
use App\Services\Ai\WhatsAppAssistant;
use App\Services\ONT\HotspotOntSetup;
use App\Services\Settings\SnetSettings;
use Database\Seeders\OntModelSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakesGenieAcs;
use Tests\Support\StatefulGenieAcs;
use Tests\TestCase;

class HotspotOntSetupTest extends TestCase
{
    use FakesGenieAcs, RefreshDatabase;

    private function templateData(array $override = []): array
    {
        return array_merge([
            'name' => 'Hotspot S.NET', 'service_type' => 'bridge', 'slot' => 'ip', 'vlan_id' => 300, 'service_list' => 'INTERNET',
            'lan' => [1, 2], 'wlan' => [1], 'ssid_names' => [1 => 'S.NET - {nama}'], 'is_default' => 1,
        ], $override);
    }

    public function test_template_wifi_security_is_stored_encrypted_and_kept_on_edit(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->post('/templates', $this->templateData(['wifi_security' => 'password', 'wifi_key' => 'rahasia123']))->assertRedirect();
        $t = ConfigurationTemplate::firstOrFail();

        $this->assertStringNotContainsString('rahasia123', json_encode($t->getAttributes()), 'password tidak boleh tersimpan teks biasa');
        $this->assertSame(['WPAand11i', 'rahasia123'], $t->hotspotWifi());

        // Edit tanpa mengisi password: password lama tetap dipakai.
        $this->actingAs($admin)->put("/templates/{$t->id}", $this->templateData(['wifi_security' => 'password', 'wifi_key' => '']))->assertRedirect();
        $this->assertSame(['WPAand11i', 'rahasia123'], $t->fresh()->hotspotWifi());

        $this->actingAs($admin)->put("/templates/{$t->id}", $this->templateData(['wifi_security' => 'open']))->assertRedirect();
        $this->assertSame(['None', null], $t->fresh()->hotspotWifi());

        // Mode password tanpa password tersimpan ditolak.
        $this->actingAs($admin)->post('/templates', $this->templateData(['name' => 'Baru', 'wifi_security' => 'password']))->assertSessionHasErrors('wifi_key');
    }

    public function test_build_input_follows_template_with_name_placeholder(): void
    {
        $t = ConfigurationTemplate::create(['name' => 'H', 'service_type' => ServiceType::Bridge, 'payload' => [
            'wan' => ['slot' => 'ip', 'vlan_id' => 300, 'service_list' => 'INTERNET'], 'binding' => ['lan' => [1], 'wlan' => [1, 2]],
            'ssids' => [['index' => 1, 'ssid_name' => 'S.NET - {nama}']], 'wifi' => ['security' => 'open'],
        ]]);

        $input = app(HotspotOntSetup::class)->buildInput($t, '  Warung   Bu Ani ');

        $this->assertSame(300, $input['wan']['vlan_id']);
        $this->assertSame(['index' => 1, 'ssid_name' => 'S.NET - Warung Bu Ani', 'password' => null, 'security' => 'None', 'enabled' => true, 'hidden' => null], $input['ssids'][0]);
        $this->assertNull($input['ssids'][1]['ssid_name'], 'SSID tanpa nama di template tidak diganti namanya');
    }

    public function test_apply_endpoint_runs_simulation_job_with_template(): void
    {
        $this->seed(OntModelSeeder::class);
        $this->useFakeAcsSetting();
        config(['ontconfig.task_poll_interval_ms' => 0, 'ontconfig.task_timeout_seconds' => 1]);
        $acs = (new StatefulGenieAcs($this->fiberhomeDoc(['_tags' => ['PRESET-X']])))->fake();
        $device = OntDevice::create(['genieacs_id' => '000AC2-HG6145D2-FHTT9D34CF80', 'serial_number' => 'FHTT9D34CF80']);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->post('/templates', $this->templateData(['wifi_security' => 'password', 'wifi_key' => 'rahasia123']));
        $tech = User::factory()->teknisi()->create();

        $this->actingAs($tech)->get('/ont-hotspot')->assertOk()->assertSee(json_encode(route('customers.add')), false)->assertSee('Scan QR / Barcode SN')->assertSee('Hotspot S.NET')
            ->assertHeader('Permissions-Policy', 'camera=(self), microphone=(), geolocation=()');
        $this->actingAs($tech)->get('/dashboard')->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $this->actingAs($tech)->get('/dashboard')->assertOk()->assertSee('Tambah Pelanggan')->assertSee(route('customers.add'), false);

        $res = $this->actingAs($tech)->postJson('/ont-hotspot/apply', ['device_id' => $device->id, 'name' => 'Warung Ani'])
            ->assertStatus(202)->assertJsonPath('is_simulation', true)->assertJsonPath('warnings', []);
        $this->assertSame(['Warung Ani'], $acs->doc['_tags'], 'nama jadi tag ONT di GenieACS; tag lama diganti');

        // Push baru dengan nama lain: semua tag lama diganti tag baru.
        $this->actingAs($tech)->postJson('/ont-hotspot/apply', ['device_id' => $device->id, 'name' => 'Toko Pak Budi'])->assertStatus(202);
        $this->assertSame(['Toko Pak Budi'], $acs->doc['_tags']);
        $this->assertSame('Toko Pak Budi', $device->fresh()->parameters_snapshot['acs_tag']);
        $job = ConfigurationJob::where('uuid', $res->json('id'))->firstOrFail();
        $this->assertSame(ConfigurationTemplate::firstOrFail()->id, $job->configuration_template_id);
        $this->assertStringNotContainsString('rahasia123', json_encode($job->plan), 'password tidak muncul di rencana');

        $this->actingAs($tech)->postJson('/ont-hotspot/apply', ['device_id' => $device->id, 'name' => '<script>'])->assertUnprocessable();
        $this->actingAs(User::factory()->viewer()->create())->postJson('/ont-hotspot/apply', ['device_id' => $device->id, 'name' => 'X'])->assertForbidden();
    }

    public function test_missing_ports_and_ssids_are_skipped_instead_of_failing(): void
    {
        $this->seed(OntModelSeeder::class);
        $this->useFakeAcsSetting();
        config(['ontconfig.task_poll_interval_ms' => 0, 'ontconfig.task_timeout_seconds' => 1]);
        // Tiru ONT pengguna: LAN 3/4 dan SSID 2/6 tidak ada.
        $doc = $this->fiberhomeDoc();
        foreach ([3, 4] as $n) {
            unset($doc['InternetGatewayDevice']['LANDevice']['1']['LANEthernetInterfaceConfig'][$n]);
        }
        foreach ([2, 6] as $n) {
            unset($doc['InternetGatewayDevice']['LANDevice']['1']['WLANConfiguration'][$n]);
        }
        (new StatefulGenieAcs($doc))->fake();
        $device = OntDevice::create(['genieacs_id' => '000AC2-HG6145D2-FHTT9D34CF80', 'serial_number' => 'FHTT9D34CF80']);
        ConfigurationTemplate::create(['name' => 'SETTING VOUCHERAN', 'service_type' => ServiceType::Bridge, 'is_default' => true, 'payload' => [
            'wan' => ['slot' => 'ip', 'vlan_id' => 300, 'service_list' => 'Other'], 'binding' => ['lan' => [1, 3, 4], 'wlan' => [1, 2, 6]],
            'ssids' => [['index' => 1, 'ssid_name' => 'S.NET'], ['index' => 2, 'ssid_name' => 'S.NET'], ['index' => 6, 'ssid_name' => 'S.NET']],
            'wifi' => ['security' => 'open'],
        ]]);

        $res = $this->actingAs(User::factory()->teknisi()->create())->postJson('/ont-hotspot/apply', ['device_id' => $device->id, 'name' => 'Warung Ani']);
        $res->assertStatus(202);

        // Port LAN tidak bisa dibuat → dilewati; SSID 2/6 yang belum ada dibuat (AddObject), bukan dilewati.
        $this->assertSame(['Dilewati karena tidak ada di ONT ini: LAN 3, LAN 4.'], $res->json('warnings'));
        $job = ConfigurationJob::where('uuid', $res->json('id'))->firstOrFail();
        $this->assertNotSame('failed', $job->fresh()->status->value, (string) $job->fresh()->error_message);
        $payload = json_encode($job->plan);
        $this->assertStringContainsString('ensure_instance', $payload);
    }

    public function test_single_band_ont_uses_only_24ghz_ssid_from_template(): void
    {
        $this->seed(OntModelSeeder::class);
        $this->useFakeAcsSetting();
        config(['ontconfig.task_poll_interval_ms' => 0, 'ontconfig.task_timeout_seconds' => 1, 'ontconfig.provisioning_mode' => 'production']);
        $model = OntModel::where('product_class', 'HG6145D2')->first();
        $model->update(['status' => ModelSupportStatus::Supported]);
        $model->parameterMappings()->update(['verified' => true]);
        // ONT single-band: hanya SSID 1 (tanpa radio 5 GHz / SSID 5-8).
        $doc = $this->fiberhomeDoc();
        foreach (range(2, 8) as $n) {
            unset($doc['InternetGatewayDevice']['LANDevice']['1']['WLANConfiguration'][$n]);
        }
        $acs = (new StatefulGenieAcs($doc))->fake();
        $acs->addObjectNumbering = 'lowest';
        $device = OntDevice::create(['genieacs_id' => '000AC2-HG6145D2-FHTT9D34CF80', 'serial_number' => 'FHTT9D34CF80']);
        ConfigurationTemplate::create(['name' => 'VOUCHERAN', 'service_type' => ServiceType::Bridge, 'is_default' => true, 'payload' => [
            'wan' => ['slot' => 'ip', 'vlan_id' => 300, 'service_list' => 'Other'], 'binding' => ['lan' => [1], 'wlan' => [2, 6]],
            'ssids' => [['index' => 2, 'ssid_name' => 'S.NET'], ['index' => 6, 'ssid_name' => 'S.NET']], 'wifi' => ['security' => 'open'],
        ]]);

        $res = $this->actingAs(User::factory()->teknisi()->create())->postJson('/ont-hotspot/apply', ['device_id' => $device->id, 'name' => 'Warung Ani'])
            ->assertStatus(202);

        $this->assertSame(['Dilewati karena tidak ada di ONT ini: SSID 6 (5 GHz, ONT single-band).'], $res->json('warnings'));
        $job = ConfigurationJob::where('uuid', $res->json('id'))->firstOrFail()->fresh();
        $this->assertSame('success', $job->status->value, (string) $job->error_message);
        $wlan = $acs->doc['InternetGatewayDevice']['LANDevice']['1']['WLANConfiguration'];
        $this->assertSame(['1', '2'], array_map('strval', array_values(array_filter(array_keys($wlan), 'is_numeric'))), 'hanya SSID 2 yang dibuat');
        $this->assertSame('S.NET', $wlan['2']['SSID']['_value'][0]);
    }

    public function test_ai_assistant_sets_up_hotspot_ont_after_confirmation(): void
    {
        $this->seed(OntModelSeeder::class);
        $this->useFakeAcsSetting();
        config(['ontconfig.task_poll_interval_ms' => 0, 'ontconfig.task_timeout_seconds' => 1]);
        $acs = (new StatefulGenieAcs($this->fiberhomeDoc()))->fake();
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->post('/templates', $this->templateData());
        $ctx = ['group' => 'G1@g.us', 'sender' => '6281'];

        $tools = app(AssistantTools::class);
        $r = $tools->call('usul_setting_hotspot', ['sn_ont' => 'fhtt9d34cf80', 'nama' => 'Warung Ani'], $ctx);
        $this->assertTrue($r['usulan_dibuat'], json_encode($r));
        $this->assertStringContainsString('Template: Hotspot S.NET', $r['ringkasan']);
        $this->assertSame(0, ConfigurationJob::count(), 'belum dijalankan sebelum konfirmasi');

        app(SnetSettings::class)->put('pppoe', ['ai_admin_numbers' => '']);
        $ok = app(WhatsAppAssistant::class)->handle('G1@g.us', '6281', 'Admin', '/ai ya '.$tools->proposals[0]['code']);

        $this->assertStringStartsWith('✅ Setting hotspot FHTT9D34CF80 (Warung Ani) dikirim ke ONT', $ok);
        $this->assertSame(1, ConfigurationJob::where('service_type', ServiceType::Bridge->value)->count());
        $this->assertSame(['Warung Ani'], $acs->doc['_tags'], 'nama jadi tag ONT');
    }

    public function test_ai_reports_final_provisioning_result_back_to_the_group(): void
    {
        $this->seed(OntModelSeeder::class);
        $this->useFakeAcsSetting();
        (new StatefulGenieAcs($this->fiberhomeDoc()))->fake();
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->post('/templates', $this->templateData());
        Queue::fake(); // job provisioning tetap di antrean seperti di server
        $tools = app(AssistantTools::class);
        $tools->call('usul_setting_hotspot', ['sn_ont' => 'fhtt9d34cf80', 'nama' => 'Warung Ani'], ['group' => 'G1@g.us', 'sender' => '6281']);

        $ok = app(WhatsAppAssistant::class)->handle('G1@g.us', '6281', 'Admin', '/ai ya '.$tools->proposals[0]['code']);
        $this->assertStringContainsString('kabarkan di grup ini', $ok);

        $job = ConfigurationJob::sole();
        $job->update(['status' => JobStatus::Failed, 'error_message' => 'ONT offline: tidak merespons.']);
        $job->update(['error_message' => 'x']); // update berikutnya tidak mengirim ulang

        $sent = collect(Http::recorded())->map(fn ($r) => $r[0])->filter(fn ($r) => str_ends_with($r->url(), '/api/send'))->values();
        $this->assertCount(1, $sent);
        $this->assertSame('G1@g.us', $sent[0]['phone']);
        $this->assertStringContainsString('❌ Setting ONT *FHTT9D34CF80* (Hotspot S.NET) GAGAL: ONT offline: tidak merespons.', $sent[0]['message']);
    }
}
