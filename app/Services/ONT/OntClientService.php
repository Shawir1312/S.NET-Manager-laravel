<?php

namespace App\Services\ONT;

use App\Enums\JobStatus;
use App\Enums\Vendor;
use App\Models\OntBlockedClient;
use App\Models\OntDevice;
use App\Services\GenieACS\GenieACSService;
use App\Services\GenieACS\ParameterTree;
use App\Services\Provisioning\ProvisioningService;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Perangkat yang tersambung ke ONT menurut tabel LAN Host (bukan daftar per SSID, yang sering tidak akurat),
 * dan blokir perangkat lewat daftar hitam MAC di modem. Blokir baru tersedia untuk FiberHome.
 */
class OntClientService
{
    private const HOSTS = 'InternetGatewayDevice.LANDevice.1.Hosts';

    private const FIREWALL = 'InternetGatewayDevice.X_FH_FireWall';

    private const FILTER = self::FIREWALL.'.MACFilter';

    /** Tunggu satu perintah selama ini (detik); halaman menunggu jawabannya. */
    private const TASK_SECONDS = 10;

    /**
     * Baca ulang dari modem, lalu kembalikan daftarnya.
     *
     * @return array{can_block: bool, clients: list<array<string, mixed>>}
     */
    public function read(OntDevice $device): array
    {
        $acs = GenieACSService::forDevice($device);
        $this->run($acs->createProvisioningTask($device->genieacs_id, ['name' => 'refreshObject', 'objectName' => self::HOSTS], self::TASK_SECONDS), 'membaca LAN Host');
        if ($device->vendor === Vendor::FiberHome) {
            // Sebagian FiberHome tidak punya firewall ini; daftar client tetap ditampilkan.
            rescue(fn () => $this->refreshFirewall($acs, $device), report: false);
        }

        return $this->record($device, $this->list($acs->getDeviceDetails($device->genieacs_id)));
    }

    /** @return array{can_block: bool, clients: list<array<string, mixed>>} */
    public function block(OntDevice $device, string $mac): array
    {
        return $this->exclusively($device, function (GenieACSService $acs) use ($device, $mac) {
            $id = $device->genieacs_id;
            $tree = $this->firewall($acs, $device);
            // Mode selain "black" berarti hanya MAC di daftar yang boleh lewat: menambah MAC justru memutus semua yang lain.
            if ($tree->stringValue(self::FIREWALL.'.MACFMode') !== 'black') {
                throw new RuntimeException('Filter MAC modem ini tidak dalam mode daftar hitam (black). Tidak ada yang diubah agar perangkat lain tidak ikut terputus.');
            }

            $entry = collect($this->entries($tree))->firstWhere('norm', self::norm($mac));
            $created = null;
            try {
                if (! $entry) {
                    $before = $tree->instances(self::FILTER);
                    $this->run($acs->addObject($id, self::FILTER, self::TASK_SECONDS), 'membuat aturan blokir');
                    $tree = $this->firewall($acs, $device);
                    $created = array_values(array_diff($tree->instances(self::FILTER), $before))[0]
                        ?? throw new RuntimeException('Modem tidak membuat aturan blokir baru.');
                    $entry = $this->entry($tree, $created);
                    if ($entry['mac_path'] === null) {
                        throw new RuntimeException('Kolom MAC pada aturan blokir modem ini belum dikenali. Kolom yang ada: '
                            .(implode(', ', array_map(fn ($p) => class_basename(str_replace('.', '\\', $p['path'])), $tree->flatten(self::FILTER.".{$created}"))) ?: 'tidak ada').'.');
                    }
                }

                $values = [[$entry['mac_path'], $mac, 'xsd:string'], [self::FIREWALL.'.MACFEnable', true, 'xsd:boolean']];
                if ($entry['enable_path']) {
                    $values[] = [$entry['enable_path'], true, $tree->parameter($entry['enable_path'])['type'] ?? 'xsd:boolean'];
                }
                $this->run($acs->setParameterValues($id, $values, self::TASK_SECONDS), 'memasang blokir');

                $tree = $this->firewall($acs, $device);
                if (! in_array(self::norm($mac), $this->blocked($tree), true)) {
                    throw new RuntimeException('Modem menerima perintah, tetapi blokirnya tidak terpasang.');
                }
            } catch (RuntimeException $e) {
                if ($created !== null) {
                    rescue(fn () => $acs->deleteObject($id, self::FILTER.".{$created}", self::TASK_SECONDS), report: false);
                }
                throw $e;
            }

            return $this->record($device, $this->list($tree));
        });
    }

    /** @return array{can_block: bool, clients: list<array<string, mixed>>} */
    public function unblock(OntDevice $device, string $mac): array
    {
        return $this->exclusively($device, function (GenieACSService $acs) use ($device, $mac) {
            $tree = $this->firewall($acs, $device);
            $entries = collect($this->entries($tree))->where('norm', self::norm($mac));
            // HG6145D2 tidak menyimpan penghapusan aturan: setelah mati-nyala, blokir lama aktif lagi. Nilai yang diubah
            // tersimpan, jadi aturannya dimatikan dulu, dan filternya ikut dimatikan bila tidak ada blokir lain.
            if ($entries->isNotEmpty() && $tree->stringValue(self::FIREWALL.'.MACFMode') === 'black') {
                $values = $entries->whereNotNull('enable_path')
                    ->map(fn (array $e) => [$e['enable_path'], false, $tree->parameter($e['enable_path'])['type'] ?? 'xsd:boolean'])->values()->all();
                $values[] = [self::FIREWALL.'.MACFEnable', array_diff($this->blocked($tree), [self::norm($mac)]) !== [], 'xsd:boolean'];
                $this->run($acs->setParameterValues($device->genieacs_id, $values, self::TASK_SECONDS), 'mematikan blokir');
            }
            foreach ($entries as $entry) {
                $this->run($acs->deleteObject($device->genieacs_id, self::FILTER.'.'.$entry['index'], self::TASK_SECONDS), 'membuka blokir');
            }
            $tree = $this->firewall($acs, $device);
            if (in_array(self::norm($mac), $this->blocked($tree), true)) {
                throw new RuntimeException('Modem menerima perintah, tetapi blokirnya masih terpasang.');
            }

            return $this->record($device, $this->list($tree));
        });
    }

    /** @return array{can_block: bool, clients: list<array<string, mixed>>} */
    private function list(ParameterTree $tree): array
    {
        $blocked = $this->blocked($tree);
        $clients = [];
        foreach ($tree->instances(self::HOSTS.'.Host') as $i) {
            $host = self::HOSTS.".Host.{$i}";
            $mac = strtoupper((string) $tree->stringValue("{$host}.MACAddress"));
            if (($norm = self::norm($mac)) === '') {
                continue;
            }
            $active = $tree->value("{$host}.Active");
            $clients[$norm] = [
                'mac' => $mac, 'name' => $tree->stringValue("{$host}.HostName") ?: null, 'ip' => $tree->stringValue("{$host}.IPAddress") ?: null,
                'via' => $this->via($tree, $host), 'active' => $active === null || $active === '' ? null : filter_var($active, FILTER_VALIDATE_BOOL),
                'blocked' => in_array($norm, $blocked, true),
            ];
        }
        // Perangkat yang diblokir hilang dari LAN Host, tetapi harus tetap terlihat agar bisa dibuka lagi.
        foreach (array_diff($blocked, array_map('strval', array_keys($clients))) as $norm) {
            $clients[$norm] = ['mac' => implode(':', str_split($norm, 2)), 'name' => null, 'ip' => null, 'via' => null, 'active' => false, 'blocked' => true];
        }

        return [
            'can_block' => $tree->has(self::FILTER),
            'clients' => collect($clients)->sortBy(fn ($c) => [$c['active'] === false ? 1 : 0, strtolower($c['name'] ?? '~'), $c['mac']])->values()->all(),
        ];
    }

    /**
     * Samakan catatan blokir di database dengan isi modem, dan isi nama perangkat yang sudah hilang dari LAN Host.
     *
     * @param  array{can_block: bool, clients: list<array<string, mixed>>}  $result
     * @return array{can_block: bool, clients: list<array<string, mixed>>}
     */
    private function record(OntDevice $device, array $result): array
    {
        if (! $result['can_block']) {
            return $result;
        }
        $rows = OntBlockedClient::where('ont_device_id', $device->id)->get()->keyBy(fn ($r) => self::norm($r->mac));
        $blocked = [];
        foreach ($result['clients'] as $i => $client) {
            if (! $client['blocked']) {
                continue;
            }
            $blocked[] = $norm = self::norm($client['mac']);
            $row = $rows[$norm] ?? null;
            $name = $result['clients'][$i]['name'] = $client['name'] ?? $row?->name;
            OntBlockedClient::updateOrCreate(['ont_device_id' => $device->id, 'mac' => $row->mac ?? $client['mac']], ['name' => $name === null ? null : mb_substr($name, 0, 100)]
                + ($row && ! $row->unblocked_at ? [] : ['blocked_at' => now(), 'unblocked_at' => null]));
        }
        $rows->filter(fn ($r, $norm) => ! $r->unblocked_at && ! in_array((string) $norm, $blocked, true))->each->update(['unblocked_at' => now()]);

        return $result;
    }

    /** Tersambung lewat apa: nama SSID, "LAN 2", atau minimal jenisnya. */
    private function via(ParameterTree $tree, string $host): ?string
    {
        $layer2 = (string) $tree->stringValue("{$host}.Layer2Interface");
        if (preg_match('/WLANConfiguration\.(\d+)/', $layer2, $m)) {
            return 'WiFi '.($tree->stringValue("InternetGatewayDevice.LANDevice.1.WLANConfiguration.{$m[1]}.SSID") ?: "SSID {$m[1]}");
        }
        if (preg_match('/LANEthernetInterfaceConfig\.(\d+)/', $layer2, $m)) {
            return "LAN {$m[1]}";
        }
        $type = (string) $tree->stringValue("{$host}.InterfaceType");

        return match (true) {
            str_contains($type, '802.11') => 'WiFi',
            $type === 'Ethernet' => 'Kabel LAN',
            default => $type ?: null,
        };
    }

    /** @return list<string> MAC (tanpa pemisah) yang sedang benar-benar diblokir modem */
    private function blocked(ParameterTree $tree): array
    {
        if (! filter_var($tree->value(self::FIREWALL.'.MACFEnable'), FILTER_VALIDATE_BOOL) || $tree->stringValue(self::FIREWALL.'.MACFMode') !== 'black') {
            return [];
        }

        return collect($this->entries($tree))
            ->filter(fn ($e) => $e['norm'] !== '' && (! $e['enable_path'] || filter_var($tree->value($e['enable_path']), FILTER_VALIDATE_BOOL)))
            ->pluck('norm')->unique()->values()->all();
    }

    /** @return list<array{index: int, mac_path: ?string, enable_path: ?string, norm: string}> */
    private function entries(ParameterTree $tree): array
    {
        return array_map(fn (int $i) => $this->entry($tree, $i), $tree->instances(self::FILTER));
    }

    /**
     * Nama kolom aturan tidak didokumentasikan FiberHome, jadi dibaca dari modem: tepat satu kolom MAC yang bisa ditulis.
     *
     * @return array{index: int, mac_path: ?string, enable_path: ?string, norm: string}
     */
    private function entry(ParameterTree $tree, int $index): array
    {
        $fields = collect($tree->flatten(self::FILTER.".{$index}"))->where('writable', '!==', false)->pluck('path');
        $named = fn (string $pattern) => $fields->filter(fn ($p) => preg_match($pattern, substr($p, strrpos($p, '.') + 1)))->values();
        $mac = $named('/mac/i')->reject(fn ($p) => preg_match('/(enable|mode|type|mask|number)/i', substr($p, strrpos($p, '.') + 1)))->values();
        $macPath = $mac->count() === 1 ? $mac[0] : null;

        return ['index' => $index, 'mac_path' => $macPath, 'enable_path' => $named('/enable$/i')->first(), 'norm' => $macPath ? self::norm((string) $tree->stringValue($macPath)) : ''];
    }

    private function firewall(GenieACSService $acs, OntDevice $device): ParameterTree
    {
        $this->refreshFirewall($acs, $device);
        $tree = $acs->getDeviceDetails($device->genieacs_id);

        return $tree->has(self::FILTER) ? $tree : throw new RuntimeException('Modem ini tidak menyediakan blokir MAC lewat ACS.');
    }

    private function refreshFirewall(GenieACSService $acs, OntDevice $device): void
    {
        $this->run($acs->createProvisioningTask($device->genieacs_id, ['name' => 'refreshObject', 'objectName' => self::FIREWALL], self::TASK_SECONDS), 'membaca filter MAC');
    }

    /**
     * @param  callable(GenieACSService): array{can_block: bool, clients: list<array<string, mixed>>}  $change
     * @return array{can_block: bool, clients: list<array<string, mixed>>}
     */
    private function exclusively(OntDevice $device, callable $change): array
    {
        if (! ProvisioningService::isProduction()) {
            throw new RuntimeException('Mode SIMULASI: perintah blokir tidak dikirim ke ONT.');
        }
        if ($device->vendor !== Vendor::FiberHome) {
            throw new RuntimeException('Blokir client baru tersedia untuk modem FiberHome.');
        }
        if ($device->configurationJobs()->whereIn('status', [JobStatus::Pending, JobStatus::Processing, JobStatus::Verifying])->exists()) {
            throw new RuntimeException('Modem ini sedang dikonfigurasi. Coba lagi setelah selesai.');
        }
        $lock = Cache::lock("ont-clients:{$device->id}", 180);
        if (! $lock->get()) {
            throw new RuntimeException('Blokir lain di modem ini sedang diproses. Tunggu sebentar.');
        }
        try {
            return $change(GenieACSService::forDevice($device));
        } finally {
            $lock->release();
        }
    }

    /** @param  array{state: string, task_id: ?string, fault: ?array{code: ?string, message: ?string}}  $result */
    private function run(array $result, string $step): void
    {
        match ($result['state']) {
            'done' => null,
            'fault' => throw new RuntimeException("Modem menolak saat {$step}: ".($result['fault']['message'] ?? $result['fault']['code'] ?? 'tanpa keterangan').'.'),
            default => throw new RuntimeException("Modem tidak menjawab saat {$step}. Pastikan modem online, lalu coba lagi."),
        };
    }

    private static function norm(string $mac): string
    {
        return strtoupper((string) preg_replace('/[^0-9A-Fa-f]/', '', $mac));
    }
}
