<?php

namespace Tests\Feature;

use App\Enums\Vendor;
use App\Models\AuditLog;
use App\Models\OntBlockedClient;
use App\Models\OntDevice;
use App\Models\PppoeCustomer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakesGenieAcs;
use Tests\Support\StatefulGenieAcs;
use Tests\TestCase;

class OntClientTest extends TestCase
{
    use FakesGenieAcs, RefreshDatabase;

    private const HP = 'AA:BB:CC:00:00:01';

    private const LAPTOP = 'AA:BB:CC:00:00:02';

    private OntDevice $device;

    private StatefulGenieAcs $acs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useFakeAcsSetting();
        config(['ontconfig.provisioning_mode' => 'production', 'ontconfig.task_poll_interval_ms' => 0]);
        $doc = $this->fiberhomeDoc();
        $doc['InternetGatewayDevice']['LANDevice']['1']['Hosts'] = ['Host' => [
            '1' => $this->fields(['MACAddress' => strtolower(self::HP), 'IPAddress' => '192.168.1.5', 'HostName' => 'HP-Budi', 'InterfaceType' => '802.11',
                'Layer2Interface' => 'InternetGatewayDevice.LANDevice.1.WLANConfiguration.1', 'Active' => true]),
            '2' => $this->fields(['MACAddress' => self::LAPTOP, 'IPAddress' => '192.168.1.6', 'HostName' => '', 'InterfaceType' => 'Ethernet', 'Active' => false]),
        ]];
        $doc['InternetGatewayDevice']['LANDevice']['1']['WLANConfiguration']['1']['SSID']['_value'] = ['RUMAH-BUDI', 'xsd:string'];
        $doc['InternetGatewayDevice']['X_FH_FireWall']['MACFilter'] = ['_object' => true, '_writable' => true];
        $this->acs = (new StatefulGenieAcs($doc))->fake();
        $this->acs->newObjectParams['MACFilter'] = $this->fields(['MACAddress' => '', 'Enable' => false]);
        $this->device = OntDevice::create(['genieacs_id' => $doc['_id'], 'serial_number' => 'FHTT00000001', 'vendor' => Vendor::FiberHome]);
        $this->actingAs(User::factory()->teknisi()->create());
    }

    public function test_clients_are_read_from_the_lan_host_table(): void
    {
        $this->getJson("/ont-monitor/{$this->device->id}/clients")->assertExactJson(['success' => true, 'can_block' => true, 'clients' => [
            ['mac' => self::HP, 'name' => 'HP-Budi', 'ip' => '192.168.1.5', 'via' => 'WiFi RUMAH-BUDI', 'active' => true, 'blocked' => false],
            ['mac' => self::LAPTOP, 'name' => null, 'ip' => '192.168.1.6', 'via' => 'Kabel LAN', 'active' => false, 'blocked' => false],
        ]]);
        $this->assertSame('InternetGatewayDevice.LANDevice.1.Hosts', $this->acs->tasks[0]['objectName'], 'dibaca ulang dari modem, bukan data lama');
    }

    public function test_block_then_unblock_changes_only_that_mac(): void
    {
        $this->block(self::HP)->assertJsonPath('success', true)->assertJsonPath('clients.0.blocked', true)->assertJsonPath('clients.1.blocked', false);
        $this->assertSame([self::HP, true, true], [$this->filter('MACFilter.1.MACAddress'), $this->filter('MACFilter.1.Enable'), $this->filter('MACFEnable')]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'ont.client_blocked', 'subject_id' => $this->device->id]);

        $this->block(self::HP)->assertJsonPath('success', true);
        $this->assertCount(1, $this->tasks('addObject'), 'blokir ulang tidak membuat aturan ganda');

        $this->block(self::LAPTOP)->assertJsonPath('success', true);
        $this->block(self::HP, false)->assertJsonPath('success', true)->assertJsonPath('clients.0.blocked', false)->assertJsonPath('clients.1.blocked', true);
    }

    /** Kasus nyata HG6145D2: penghapusan aturan tidak tersimpan, blokir yang sudah dibuka aktif lagi setelah ONT mati-nyala. */
    public function test_unblocked_device_stays_unblocked_after_the_modem_restores_the_deleted_rule(): void
    {
        $blocked = fn () => collect($this->getJson("/ont-monitor/{$this->device->id}/clients")->json('clients'))->where('blocked', true)->pluck('mac')->all();
        // Modem menyala lagi: aturan yang dihapus kembali dengan nilai terakhir yang pernah ditulis.
        $reboot = function (int $rule, array $rules): void {
            $sent = collect($this->tasks('setParameterValues'))->last()['parameterValues'];
            $rules[$rule]['Enable']['_value'][0] = collect($sent)->firstWhere(0, "InternetGatewayDevice.X_FH_FireWall.MACFilter.{$rule}.Enable")[1];
            $this->acs->doc['InternetGatewayDevice']['X_FH_FireWall']['MACFilter'] = $rules;
        };
        $rules = fn () => $this->acs->doc['InternetGatewayDevice']['X_FH_FireWall']['MACFilter'];
        $this->block(self::HP);
        $this->block(self::LAPTOP);

        $before = $rules();
        $this->block(self::HP, false)->assertJsonPath('success', true);
        $this->assertTrue($this->filter('MACFEnable'), 'blokir perangkat lain tetap berlaku');
        $reboot(1, $before);
        $this->assertSame([self::LAPTOP], $blocked());

        $before = $rules();
        $this->block(self::LAPTOP, false)->assertJsonPath('success', true);
        $this->assertFalse($this->filter('MACFEnable'));
        $reboot(2, $before);
        $this->assertSame([], $blocked());

        $this->block(self::HP)->assertJsonPath('success', true);
        $this->assertSame([self::HP], $blocked(), 'aturan lama yang mati bisa dipakai lagi');
    }

    public function test_blocked_device_stays_listed_after_it_leaves_the_lan_host_table(): void
    {
        $this->block(self::HP)->assertJsonPath('success', true);
        unset($this->acs->doc['InternetGatewayDevice']['LANDevice']['1']['Hosts']['Host']['1']);

        $this->getJson("/ont-monitor/{$this->device->id}/clients")->assertJsonFragment(['mac' => self::HP, 'name' => 'HP-Budi', 'blocked' => true]);
        $row = OntBlockedClient::sole();
        $this->assertSame([self::HP, 'HP-Budi', null], [$row->mac, $row->name, $row->unblocked_at]);

        $this->block(self::HP, false)->assertJsonPath('success', true);
        $this->assertNotNull($row->fresh()->unblocked_at);
        $this->block(self::HP)->assertJsonPath('success', true);
        $this->assertNull(OntBlockedClient::sole()->unblocked_at, 'diblokir lagi memakai catatan yang sama');
    }

    #[DataProvider('unsafeModes')]
    public function test_nothing_is_written_when_the_filter_is_not_a_blacklist(?string $mode): void
    {
        $this->acs->doc['InternetGatewayDevice']['X_FH_FireWall']['MACFMode'] = $mode === null ? ['_writable' => true] : $this->fields(['m' => $mode])['m'];

        $this->block(self::HP)->assertJsonPath('success', false);

        $this->assertSame([], [...$this->tasks('addObject'), ...$this->tasks('setParameterValues')]);
    }

    public static function unsafeModes(): array
    {
        return ['whitelist' => ['white'], 'tidak terbaca' => [null]];
    }

    public function test_unknown_rule_fields_are_reported_and_the_new_rule_is_removed(): void
    {
        $this->acs->newObjectParams['MACFilter'] = $this->fields(['SrcMac' => '', 'DstMac' => '']);

        $message = $this->block(self::HP)->assertJsonPath('success', false)->json('message');

        $this->assertStringContainsString('DstMac, SrcMac', $message);
        $this->assertSame([], $this->tasks('setParameterValues'));
        $this->assertCount(1, $this->tasks('deleteObject'));
    }

    public function test_rule_is_removed_when_the_modem_rejects_or_ignores_it(): void
    {
        $this->acs->ignorePaths = ['InternetGatewayDevice.X_FH_FireWall.MACFilter.1.MACAddress'];
        $this->block(self::HP)->assertJsonPath('success', false);
        $this->acs->faultOn = 'setParameterValues';
        $this->block(self::HP)->assertJsonPath('success', false);

        $this->assertCount(2, $this->tasks('deleteObject'));
        $this->assertDatabaseMissing('audit_logs', ['action' => 'ont.client_blocked']);
    }

    public function test_block_is_refused_for_other_vendors_simulation_and_invalid_mac(): void
    {
        $this->block('bukan-mac')->assertStatus(422);
        config(['ontconfig.provisioning_mode' => 'simulation']);
        $this->block(self::HP)->assertJsonPath('success', false);
        config(['ontconfig.provisioning_mode' => 'production']);
        $this->device->update(['vendor' => Vendor::CData]);
        $this->block(self::HP)->assertJsonPath('success', false);

        $this->assertSame([], $this->acs->tasks);
    }

    public function test_portal_customer_manages_only_their_own_modem(): void
    {
        auth()->logout();
        $other = OntDevice::create(['genieacs_id' => 'LAIN', 'serial_number' => 'FHTT00000002', 'vendor' => Vendor::FiberHome]);
        $customer = PppoeCustomer::factory()->create(['ont_sn' => 'FHTT00000001']);
        $portal = $this->withSession(['portal_customer_id' => $customer->id]);

        $portal->get('/portal')->assertOk()->assertSee('Perangkat Tersambung');
        $portal->getJson('/portal/clients')->assertJsonPath('success', true)->assertJsonPath('clients.0.name', 'HP-Budi');
        $portal->postJson('/portal/clients/block', ['mac' => self::HP, 'block' => true, 'device' => $other->id])
            ->assertJsonPath('success', true)->assertJsonPath('clients.0.blocked', true);

        $this->assertSame($customer->id, AuditLog::where(['action' => 'ont.client_blocked', 'subject_id' => $this->device->id])->sole()->changes['portal_customer_id']);
        $portal->postJson('/portal/clients/block', ['mac' => self::HP, 'block' => false])->assertJsonPath('clients.0.blocked', false);

        $customer->update(['ont_sn' => 'BELUMADA']);
        $portal->getJson('/portal/clients')->assertJsonPath('success', false);
    }

    public function test_portal_clients_require_a_portal_login(): void
    {
        auth()->logout();

        $this->get('/portal/clients')->assertRedirect('/portal/login');
        $this->post('/portal/clients/block', ['mac' => self::HP, 'block' => true])->assertRedirect('/portal/login');
        $this->assertSame([], $this->acs->tasks);
    }

    public function test_guest_cannot_read_or_block_clients(): void
    {
        auth()->logout();

        $this->getJson("/ont-monitor/{$this->device->id}/clients")->assertUnauthorized();
        $this->block(self::HP)->assertUnauthorized();
    }

    private function block(string $mac, bool $block = true)
    {
        return $this->postJson("/ont-monitor/{$this->device->id}/clients/block", ['mac' => $mac, 'block' => $block]);
    }

    private function filter(string $path): mixed
    {
        return data_get($this->acs->doc, "InternetGatewayDevice.X_FH_FireWall.{$path}._value.0");
    }

    /** @return list<array<string, mixed>> */
    private function tasks(string $name): array
    {
        return array_values(array_filter($this->acs->tasks, fn ($t) => $t['name'] === $name));
    }

    /** @param  array<string, mixed>  $values */
    private function fields(array $values): array
    {
        return array_map(function ($v) {
            $type = is_bool($v) ? 'xsd:boolean' : 'xsd:string';

            return ['_value' => [$v, $type], '_type' => $type, '_writable' => true];
        }, $values);
    }
}
