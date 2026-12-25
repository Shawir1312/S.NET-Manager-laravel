<?php

namespace Tests\Feature;

use App\Models\GenieAcsSetting;
use App\Models\OntDevice;
use App\Models\OntRemote;
use App\Models\User;
use App\Services\Network\OntRemoteService;
use App\Services\Settings\SnetSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class OntMonitorTest extends TestCase
{
    use RefreshDatabase;

    public function test_grid_lists_server_devices_and_remote_json_flow(): void
    {
        Process::fake(['sudo iptables *' => Process::result()]);
        $this->modemReachable(true);
        $server = GenieAcsSetting::create(['name' => 'ACS-1', 'nbi_url' => 'http://127.0.0.1:7557', 'is_active' => true]);
        $device = OntDevice::create(['genie_acs_setting_id' => $server->id, 'genieacs_id' => 'X-1', 'serial_number' => 'ZTEG00000001',
            'product_class' => 'F670L', 'ip_address' => '10.20.0.5', 'last_inform_at' => now(), 'parameters_snapshot' => ['ssid_24' => 'RUMAH-BUDI', 'rx' => '-28.1']]);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get('/ont-monitor')->assertOk()
            ->assertSee('ZTEG00000001')->assertSee('RUMAH-BUDI');

        $res = $this->actingAs($admin)->postJson("/ont-monitor/{$device->id}/remote")->assertJsonPath('success', true);
        $this->assertGreaterThan(0, $res->json('remaining_seconds'));
        $this->actingAs($admin)->get('/ont-monitor')->assertViewHas('initial', fn (array $i) => $i['devices'][0]['remote']['url'] === $res->json('remote_url'));

        $this->actingAs($admin)->deleteJson('/ont-monitor/remote-all')->assertJsonPath('success', true);
        $remote = OntRemote::firstOrFail();
        $this->assertFalse($remote->is_active);
        // Di luar Linux perintah ini memang tidak dijalankan.
        if (PHP_OS_FAMILY === 'Linux') {
            Process::assertRan("sudo iptables -I INPUT 1 -p tcp --dport {$remote->public_port} -j ACCEPT");
            Process::assertRan("sudo iptables -D INPUT -p tcp --dport {$remote->public_port} -j ACCEPT");
        }
    }

    public function test_remote_is_refused_when_the_modem_cannot_be_reached(): void
    {
        $this->modemReachable(false);
        $server = GenieAcsSetting::create(['name' => 'ACS-1', 'nbi_url' => 'http://127.0.0.1:7557', 'is_active' => true]);
        $device = OntDevice::create(['genie_acs_setting_id' => $server->id, 'genieacs_id' => 'X-1', 'serial_number' => 'ZTEG00000001', 'ip_address' => '10.20.0.5']);

        $res = $this->actingAs(User::factory()->admin()->create())->postJson("/ont-monitor/{$device->id}/remote")->assertJsonPath('success', false);
        $this->assertStringContainsString('Subnet LAN', $res->json('error'));
        $this->assertSame(0, OntRemote::count());
    }

    private function modemReachable(bool $reachable): void
    {
        $this->app->instance(OntRemoteService::class, new class(app(SnetSettings::class), $reachable) extends OntRemoteService
        {
            public function __construct(SnetSettings $settings, private readonly bool $answer)
            {
                parent::__construct($settings);
            }

            protected function reachable(string $ip, int $port): bool
            {
                return $this->answer;
            }
        });
    }
}
