<?php

namespace Tests\Feature;

use App\Enums\ModelSupportStatus;
use App\Enums\Vendor;
use App\Models\OntDevice;
use App\Models\OntModel;
use App\Models\User;
use App\Services\GenieACS\ParameterTree;
use App\Services\ONT\OntLiveInfo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakesGenieAcs;
use Tests\Support\StatefulGenieAcs;
use Tests\TestCase;

class CDataOntTest extends TestCase
{
    use FakesGenieAcs, RefreshDatabase;

    private const WAN = 'InternetGatewayDevice.WANDevice.1.WANConnectionDevice.';

    private User $tech;

    private OntDevice $device;

    private StatefulGenieAcs $acs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useFakeAcsSetting();
        config(['ontconfig.provisioning_mode' => 'production', 'ontconfig.task_poll_interval_ms' => 0, 'ontconfig.task_timeout_seconds' => 1]);
        $this->tech = User::factory()->teknisi()->create();
        $this->device = OntDevice::create(['genieacs_id' => 'D05FAF-FD511GD-CDTC00000001', 'serial_number' => 'CDTC00000001']);
        $this->acs = (new StatefulGenieAcs($this->cdataDoc()))->fake();
        $this->acs->skipsReadOnlyObjects = true;
    }

    private function registerModel(): OntModel
    {
        $this->actingAs($this->tech)->getJson("/api/ont/{$this->device->id}")->assertOk()
            ->assertJsonPath('detection.vendor', 'cdata')->assertJsonPath('detection.auto_registered', true)->assertJsonPath('detection.supported', true);

        return OntModel::where(['vendor' => Vendor::CData, 'product_class' => 'FD511GD'])->sole();
    }

    public function test_modem_is_registered_automatically_with_its_real_parameters_verified(): void
    {
        $model = $this->registerModel();

        $this->assertSame(ModelSupportStatus::Testing, $model->status);
        $this->assertSame([2, 8], [$model->capability->lan_ports, $model->capability->ssid_count]);
        $verified = $model->parameterMappings()->where('verified', true)->pluck('key')->all();
        foreach (['ip', 'ppp'] as $slot) {
            foreach (['service_list', 'vlan_enable', 'vlan_id', 'vlan_priority', 'binding'] as $field) {
                $this->assertContains("wan.{$slot}.{$field}", $verified);
            }
        }
    }

    public function test_scheduled_sync_registers_the_new_model_once(): void
    {
        $this->artisan('ont:sync')->assertSuccessful();
        $this->artisan('ont:sync')->assertSuccessful();

        $model = OntModel::where(['vendor' => Vendor::CData, 'product_class' => 'FD511GD'])->sole();
        $this->assertSame($model->id, $this->device->fresh()->ont_model_id);
        $this->assertTrue($model->parameterMappings()->where('key', 'wan.ppp.vlan_id')->value('verified'));
        $this->assertSame('-18.86', $this->device->fresh()->parameters_snapshot['rx']);
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: int, 5: string}> */
    public static function services(): array
    {
        return [
            'PPPoE pelanggan' => ['pppoe', 'ppp', 'INTERNET', 'IP_Routed', 2, 'INTERNET'],
            'hotspot bridge' => ['bridge', 'ppp', 'Other', 'PPPoE_Bridged', 0, 'OTHER'],
            'hotspot bridge dari template slot IP' => ['bridge', 'ip', 'Other', 'PPPoE_Bridged', 0, 'OTHER'],
        ];
    }

    #[DataProvider('services')]
    public function test_new_wan_is_pushed_with_the_vlan_mode_used_by_working_modems(string $service, string $slot, string $serviceList, string $connectionType, int $vlanMode, string $sentServiceList): void
    {
        $this->registerModel()->update(['status' => ModelSupportStatus::Supported]);

        $id = $this->actingAs($this->tech)->postJson('/api/ont/configure', [
            'device_id' => $this->device->id, 'idempotency_key' => (string) Str::uuid(), 'service_type' => $service,
            'wan' => ['mode' => 'new', 'slot' => $slot, 'vlan_id' => 200, 'vlan_priority' => null, 'service_list' => $serviceList]
                + ($service === 'pppoe' ? ['pppoe_username' => 'budi', 'pppoe_password' => 'rahasia1'] : []),
            'ssids' => [['index' => 1, 'ssid_name' => 'RUMAH-BUDI', 'security' => '11i', 'password' => 'wifiaman123', 'enabled' => true]],
            'binding' => ['lan' => [1], 'wlan' => [1, 5]],
        ])->assertStatus(202)->json('id');

        $status = $this->actingAs($this->tech)->getJson("/api/configuration/{$id}/status")->json();
        $this->assertSame('success', $status['status'], json_encode($status));
        $sent = collect($this->acs->tasks)->where('name', 'setParameterValues')->flatMap(fn (array $t) => $t['parameterValues'])->mapWithKeys(fn (array $v) => [$v[0] => $v[1]]);
        $wan = self::WAN.'2.WANPPPConnection.2.';
        $this->assertSame($connectionType, $sent[$wan.'ConnectionType']);
        $this->assertSame($vlanMode, $sent[$wan.'X_GC_VLANMode']);
        $this->assertSame(200, $sent[$wan.'X_GC_VLANIDMark']);
        $this->assertSame($sentServiceList, $sent[$wan.'X_GC_ServiceList']);
        $this->assertSame('InternetGatewayDevice.LANDevice.1.LANEthernetInterfaceConfig.1,InternetGatewayDevice.LANDevice.1.WLANConfiguration.1,InternetGatewayDevice.LANDevice.1.WLANConfiguration.5', $sent[$wan.'X_GC_LanInterface']);
        $this->assertSame('wifiaman123', $sent['InternetGatewayDevice.LANDevice.1.WLANConfiguration.1.PreSharedKey.1.KeyPassphrase']);
        // WAN manajemen (TR-069) tidak boleh tersentuh: modem akan hilang dari ACS.
        $this->assertFalse($sent->keys()->contains(fn (string $path) => str_starts_with($path, self::WAN.'1.')));
    }

    /** @return array<string, mixed> */
    private function previewBridge(): array
    {
        return $this->actingAs($this->tech)->postJson("/api/ont/{$this->device->id}/preview", [
            'device_id' => $this->device->id, 'idempotency_key' => (string) Str::uuid(), 'service_type' => 'bridge',
            'wan' => ['mode' => 'new', 'slot' => 'ppp', 'vlan_id' => 200, 'service_list' => 'Other'],
            'ssids' => [], 'binding' => ['lan' => [1], 'wlan' => []],
        ])->json();
    }

    public function test_new_wan_prefers_an_empty_connection_device(): void
    {
        $this->registerModel();
        $this->acs->doc['InternetGatewayDevice']['WANDevice']['1']['WANConnectionDevice']['3'] = ['_object' => true, '_writable' => true, 'WANPPPConnection' => ['_object' => true, '_writable' => true]];

        $this->assertStringContainsString('WANConnectionDevice.3.WANPPPConnection', json_encode($this->previewBridge()));
    }

    public function test_new_wan_is_refused_when_only_the_management_connection_exists(): void
    {
        $this->registerModel();
        unset($this->acs->doc['InternetGatewayDevice']['WANDevice']['1']['WANConnectionDevice']['2']);

        $this->assertStringContainsString('hanya punya WAN manajemen TR-069', json_encode($this->previewBridge()));
    }

    public function test_optical_power_with_unit_is_read_as_dbm(): void
    {
        $live = OntLiveInfo::fromTree(ParameterTree::fromDocument($this->cdataDoc()));

        $this->assertSame(['-18.86', '2.12'], [$live['rx'], $live['tx']]);
    }
}
