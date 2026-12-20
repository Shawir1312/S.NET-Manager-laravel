<?php

namespace Tests\Feature;

use App\Models\ConfigurationJob;
use App\Models\GenieAcsSetting;
use App\Models\OntDevice;
use App\Models\PppoeCustomer;
use App\Models\User;
use App\Services\GenieACS\ParameterTree;
use App\Services\ONT\OntLiveInfo;
use App\Services\ONT\OntLookupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class OntSyncTest extends TestCase
{
    use RefreshDatabase;

    private function doc(string $sn, array $extra = []): array
    {
        return array_replace_recursive([
            '_id' => "OUI-F670L-{$sn}",
            '_deviceId' => ['_SerialNumber' => $sn, '_Manufacturer' => 'ZTE', '_OUI' => 'C4741E', '_ProductClass' => 'F670L'],
            '_lastInform' => now()->toIso8601String(),
        ], $extra);
    }

    public function test_live_info_reads_ip_ssid_and_normalises_optical_units(): void
    {
        $tree = ParameterTree::fromDocument($this->doc('ZTEG00000001', ['InternetGatewayDevice' => [
            'WANDevice' => ['1' => [
                'WANConnectionDevice' => ['1' => ['WANPPPConnection' => ['1' => ['ExternalIPAddress' => ['_value' => '10.20.30.44']]]]],
                'X_ZTE-COM_WANPONInterfaceConfig' => ['RXPower' => ['_value' => '-215'], 'TXPower' => ['_value' => '22']],
            ]],
            'LANDevice' => ['1' => ['WLANConfiguration' => ['1' => ['SSID' => ['_value' => 'RUMAH-BUDI']], '5' => ['SSID' => ['_value' => 'RUMAH-BUDI-5G']]]]],
        ]]));

        $this->assertSame(['ip_address' => '10.20.30.44', 'ssid_24' => 'RUMAH-BUDI', 'ssid_5g' => 'RUMAH-BUDI-5G', 'rx' => '-21.5', 'tx' => '-2.2'], OntLiveInfo::fromTree($tree));
        $this->assertSame(-27.0, OntLiveInfo::toDbm('1995.26')); // satuan µW (Huawei) → dBm
        $this->assertSame(-19.5, OntLiveInfo::toDbm('-19.5'));
        $this->assertNull(OntLiveInfo::toDbm('0'));
    }

    public function test_sync_after_switching_acs_removes_old_onts_and_keeps_ones_with_history(): void
    {
        $server = GenieAcsSetting::create(['name' => 'ACS', 'nbi_url' => 'http://acs-baru.test:7557', 'is_active' => true]);
        $old = OntDevice::create(['genie_acs_setting_id' => $server->id, 'genieacs_id' => 'LAMA-1', 'serial_number' => 'OLDSN0000001', 'synced_at' => now()->subDay()]);
        $withHistory = OntDevice::create(['genie_acs_setting_id' => $server->id, 'genieacs_id' => 'LAMA-2', 'serial_number' => 'OLDSN0000002', 'synced_at' => now()->subDay()]);
        ConfigurationJob::forceCreate(['uuid' => (string) Str::uuid(), 'ont_device_id' => $withHistory->id, 'service_type' => 'pppoe', 'request_payload' => '{}', 'status' => 'success', 'idempotency_key' => 'k1']);

        Http::fake(['acs-baru.test:7557/devices/*' => Http::response([$this->doc('ZTEGNEW00001', ['_tags' => ['Warung Ani'], 'VirtualParameters' => ['RXPower' => ['_value' => '-18.2']]])])]);
        $admin = User::factory()->admin()->create();

        $this->artisan('ont:sync')->assertSuccessful();

        $this->assertModelMissing($old);
        $this->assertNull($withHistory->fresh()->genie_acs_setting_id, 'ONT berriwayat dilepas dari server, tidak dihapus');
        $new = OntDevice::where('serial_number', 'ZTEGNEW00001')->firstOrFail();
        $this->assertSame('-18.2', $new->parameters_snapshot['rx']);
        $this->actingAs($admin)->get('/ont-monitor')->assertOk()->assertSee('ZTEGNEW00001')->assertDontSee('OLDSN0000001')
            ->assertViewHas('initial', fn (array $i) => $i['devices'][0]['name'] === 'Warung Ani');
    }

    public function test_live_status_updates_online_without_full_sync(): void
    {
        $server = GenieAcsSetting::create(['name' => 'ACS', 'nbi_url' => 'http://acs.test:7557', 'is_active' => true]);
        $mk = fn (string $sn, $at) => OntDevice::create(['genie_acs_setting_id' => $server->id, 'genieacs_id' => "OUI-F670L-{$sn}", 'serial_number' => $sn, 'last_inform_at' => $at]);
        $mk('ZTEG00000001', now()->subHours(3)); // basi di DB, tapi sebenarnya baru inform
        $mk('ZTEG00000002', now()->subMinute());
        Http::fake(['acs.test:7557/devices/*' => Http::response([
            ['_id' => 'OUI-F670L-ZTEG00000001', '_lastInform' => now()->subSeconds(20)->toIso8601String()],
            ['_id' => 'OUI-F670L-ZTEG00000002', '_lastInform' => now()->subHours(2)->toIso8601String()],
        ])]);

        Cache::put(OntLookupService::syncKey($server->id), now()->getTimestamp());

        $res = $this->actingAs(User::factory()->teknisi()->create())->getJson('/ont-monitor/status')->assertOk();

        $this->assertSame(['ZTEG00000001' => true, 'ZTEG00000002' => false], collect($res->json('devices'))->pluck('online', 'sn')->sortKeys()->all());
        $this->assertTrue(OntDevice::where('serial_number', 'ZTEG00000001')->first()->last_inform_at->gt(now()->subMinute()), 'DB ikut diperbarui');
        $this->artisan('ont:status')->assertSuccessful();
    }

    public function test_monitor_shows_every_branch_and_keeps_data_fresh_without_manual_sync(): void
    {
        [$lusuo, $pangeo, $inactive] = [$this->server('LUSUO'), $this->server('PANGEO'), $this->server('LAMA', false)];
        OntDevice::create(['genie_acs_setting_id' => $pangeo->id, 'genieacs_id' => 'P-1', 'serial_number' => 'HWTC00000009', 'last_inform_at' => now()->subDay()]);
        OntDevice::create(['genie_acs_setting_id' => $inactive->id, 'genieacs_id' => 'L-1', 'serial_number' => 'ZTEGTIDAKADA', 'last_inform_at' => now()]);
        PppoeCustomer::factory()->create(['full_name' => 'Budi', 'ont_sn' => '4857544300000009']);
        Http::fake([
            'acs-lusuo.test:7557/*' => Http::response([$this->doc('ZTEG00000001', ['_tags' => ['Masjid'], 'VirtualParameters' => ['RXPower' => ['_value' => '-28.1']]])]),
            'acs-pangeo.test:7557/*' => Http::failedConnection(),
        ]);
        $teknisi = User::factory()->teknisi()->create();

        // Panggilan pertama membaca status; data lengkap (ONT baru, sinyal) terisi sendiri setelahnya.
        $first = $this->actingAs($teknisi)->getJson('/ont-monitor/status')->assertOk();
        $this->assertSame(['HWTC00000009'], array_column($first->json('devices'), 'sn'));
        $this->assertSame('Budi', $first->json('devices.0.customer.name'), 'SN pelanggan bentuk hex tetap cocok');
        $this->assertNull($first->json('servers.0.error'));
        $this->assertNotNull($first->json('servers.1.error'), 'cabang yang mati dilaporkan, cabang lain tetap jalan');

        $devices = collect($this->actingAs($teknisi)->getJson('/ont-monitor/status')->json('devices'))->keyBy('server');
        $this->assertSame(['LUSUO', 'PANGEO'], $devices->keys()->sort()->values()->all());
        $this->assertSame(['Masjid', true, -28.1], [$devices['LUSUO']['name'], $devices['LUSUO']['online'], $devices['LUSUO']['rx']]);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'ont.sync']);

        // Status dipakai bersama: membuka halaman berkali-kali tidak menambah beban ACS.
        $sent = count(Http::recorded());
        $this->actingAs($teknisi)->getJson('/ont-monitor/status');
        $this->assertCount($sent, Http::recorded());
    }

    private function server(string $name, bool $active = true): GenieAcsSetting
    {
        return GenieAcsSetting::create(['name' => $name, 'nbi_url' => 'http://acs-'.strtolower($name).'.test:7557', 'is_active' => $active]);
    }
}
