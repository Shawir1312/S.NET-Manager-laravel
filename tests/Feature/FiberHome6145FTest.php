<?php

namespace Tests\Feature;

use App\Enums\BindingMethod;
use App\Enums\ModelSupportStatus;
use App\Enums\Vendor;
use App\Models\OntDevice;
use App\Models\OntModel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\FakesGenieAcs;
use Tests\Support\StatefulGenieAcs;
use Tests\TestCase;

class FiberHome6145FTest extends TestCase
{
    use FakesGenieAcs, RefreshDatabase;

    private const LAN = 'InternetGatewayDevice.LANDevice.1.';

    private User $tech;

    private OntDevice $device;

    private StatefulGenieAcs $acs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useFakeAcsSetting();
        config(['ontconfig.provisioning_mode' => 'production', 'ontconfig.task_poll_interval_ms' => 0, 'ontconfig.task_timeout_seconds' => 1]);
        $this->tech = User::factory()->teknisi()->create();
        $this->device = OntDevice::create(['genieacs_id' => '000AC2-HG6145F-FHTT00000001', 'serial_number' => 'FHTT00000001']);
        $this->acs = (new StatefulGenieAcs($this->fiberhome6145fDoc()))->fake();
        $this->acs->skipsReadOnlyObjects = true;
    }

    private function model(): OntModel
    {
        return OntModel::where(['vendor' => Vendor::FiberHome, 'product_class' => 'HG6145F'])->sole();
    }

    public function test_modem_is_registered_with_the_lan_ports_it_does_not_report(): void
    {
        $this->artisan('ont:sync')->assertSuccessful();

        $this->assertSame([4, 8], [$this->model()->capability->lan_ports, $this->model()->capability->ssid_count]);
        $this->assertSame('-15.36', $this->device->fresh()->parameters_snapshot['rx']);
        $this->actingAs($this->tech)->getJson("/api/ont/{$this->device->id}")->assertOk()
            ->assertJsonPath('detection.supported', true)->assertJsonPath('info.counts.lan', 4);
    }

    /** Kasus nyata: model dibuat manual sebelum sinkron, isinya kosong dan pendaftaran otomatis dilewati. */
    public function test_model_created_by_hand_without_mappings_is_completed(): void
    {
        $model = OntModel::create(['vendor' => Vendor::FiberHome, 'model_name' => 'HG6145F', 'product_class' => 'HG6145F', 'firmware_pattern' => '*', 'status' => ModelSupportStatus::Supported]);
        $model->capability()->create(['lan_ports' => 4, 'binding_method' => BindingMethod::Unknown, 'vlan_min' => 1, 'vlan_max' => 4094, 'extra' => ['pppoe_slot' => 'ip', 'wan_name_auto' => false]]);

        $this->artisan('ont:sync')->assertSuccessful();

        $model = $this->model();
        $this->assertSame(ModelSupportStatus::Supported, $model->status);
        $this->assertSame([4, 8, BindingMethod::StringList, 'ppp'], [$model->capability->lan_ports, $model->capability->ssid_count, $model->capability->binding_method, $model->capability->extra['pppoe_slot']]);
        $this->assertTrue($model->parameterMappings()->where('key', 'ssid.passphrase')->value('verified'));

        // Setelah lengkap, perubahan admin tidak ditimpa sinkron berikutnya.
        $model->parameterMappings()->where('key', 'wan.ppp.username')->update(['path_template' => 'X']);
        $this->artisan('ont:sync')->assertSuccessful();
        $this->assertSame('X', $model->parameterMappings()->where('key', 'wan.ppp.username')->value('path_template'));
    }

    public function test_migration_fills_the_ports_of_a_model_registered_earlier(): void
    {
        $this->artisan('ont:sync')->assertSuccessful();
        $this->model()->capability->update(['lan_ports' => null]);

        (require database_path('migrations/2026_12_26_110000_fill_hg6145f_lan_ports.php'))->up();

        $this->assertSame(4, $this->model()->capability->lan_ports);
    }

    #[TestWith(['pppoe', 'ppp', 'INTERNET', 'WANPPPConnection'])]
    #[TestWith(['bridge', 'ip', 'Other', 'WANIPConnection'])]
    public function test_wan_and_wifi_are_pushed(string $service, string $slot, string $serviceList, string $object): void
    {
        $this->artisan('ont:sync')->assertSuccessful();
        $this->model()->update(['status' => ModelSupportStatus::Supported]);
        // Parameter PPPoE belum ada di dump modem ini; di produksi admin harus memverifikasinya dulu.
        $this->model()->parameterMappings()->update(['verified' => true]);

        $id = $this->actingAs($this->tech)->postJson('/api/ont/configure', $this->payload($service, $slot, $serviceList, [1, 4]))->assertStatus(202)->json('id');

        $status = $this->actingAs($this->tech)->getJson("/api/configuration/{$id}/status")->json();
        $this->assertSame('success', $status['status'], json_encode($status));
        $sent = collect($this->acs->tasks)->where('name', 'setParameterValues')->flatMap(fn (array $t) => $t['parameterValues'])->mapWithKeys(fn (array $v) => [$v[0] => $v[1]]);
        $wan = "InternetGatewayDevice.WANDevice.1.WANConnectionDevice.2.{$object}.1.";
        $this->assertSame(200, $sent[$wan.'VLANID']);
        $this->assertSame(self::LAN.'LANEthernetInterfaceConfig.1,'.self::LAN.'LANEthernetInterfaceConfig.4,'.self::LAN.'WLANConfiguration.1', $sent[$wan.'X_FH_LanInterface']);
        // SSID utama menyimpan password di dua kolom; keduanya harus ikut berganti.
        $this->assertSame('wifiaman123', $sent[self::LAN.'WLANConfiguration.1.PreSharedKey.1.KeyPassphrase']);
        $this->assertSame('wifiaman123', $sent[self::LAN.'WLANConfiguration.1.KeyPassphrase']);
        // WAN manajemen (TR-069) tidak boleh tersentuh: modem akan hilang dari ACS.
        $this->assertFalse($sent->keys()->contains(fn (string $path) => str_contains($path, 'WANConnectionDevice.1.')));
    }

    public function test_port_beyond_the_real_ones_is_refused(): void
    {
        $this->artisan('ont:sync')->assertSuccessful();

        $preview = $this->actingAs($this->tech)->postJson("/api/ont/{$this->device->id}/preview", $this->payload('bridge', 'ip', 'Other', [5]))->content();

        $this->assertStringContainsString('LAN 5 tidak tersedia', $preview);
    }

    /** @return array<string, mixed> */
    private function payload(string $service, string $slot, string $serviceList, array $lan): array
    {
        return [
            'device_id' => $this->device->id, 'idempotency_key' => (string) Str::uuid(), 'service_type' => $service,
            'wan' => ['mode' => 'new', 'slot' => $slot, 'vlan_id' => 200, 'vlan_priority' => null, 'service_list' => $serviceList]
                + ($service === 'pppoe' ? ['pppoe_username' => 'budi', 'pppoe_password' => 'rahasia1'] : []),
            'ssids' => [['index' => 1, 'ssid_name' => 'RUMAH-BUDI', 'security' => '11i', 'password' => 'wifiaman123', 'enabled' => true]],
            'binding' => ['lan' => $lan, 'wlan' => [1]],
        ];
    }
}
