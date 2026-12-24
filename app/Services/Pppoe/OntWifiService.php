<?php

namespace App\Services\Pppoe;

use App\Enums\ServiceType;
use App\Models\OntDevice;
use App\Models\PppoeCustomer;
use App\Services\Audit\AuditLogger;
use App\Services\GenieACS\GenieACSService;
use App\Services\ONT\DeviceContext;
use App\Services\ONT\ONTDetector;
use App\Services\ONT\ONTManager;
use App\Services\Provisioning\ConfigurationRequest;
use App\Services\Provisioning\ProvisioningException;
use App\Services\Provisioning\ProvisioningPlan;
use App\Services\Provisioning\ProvisioningService;

/**
 * Ganti nama & password WiFi dari portal pelanggan memakai driver ONT ont-autoconfig
 * (path parameter per vendor/model yang sudah terverifikasi), tanpa menyentuh WAN.
 */
class OntWifiService
{
    public function __construct(
        private readonly CustomerOntProvisioner $ont,
        private readonly ONTDetector $detector,
        private readonly ONTManager $manager,
        private readonly AuditLogger $audit,
    ) {}

    /** @return string pesan untuk pelanggan */
    public function change(PppoeCustomer $customer, ?string $ssid, ?string $password): string
    {
        $device = $customer->ontDevice() ?? $this->ont->findDevice($customer);
        $acs = GenieACSService::forDevice($device);
        $tree = $acs->getDeviceDetails($device->genieacs_id);
        $ctx = DeviceContext::build($device, $tree, $this->detector->detect($tree));

        // SSID milik pelanggan = WLAN di template PPPoE yang tidak bernama tetap (bukan SSID hotspot).
        $template = $this->ont->templateFor($customer, ServiceType::Pppoe);
        $fixed = collect($template->payload['ssids'] ?? [])->pluck('index')->all();
        $indexes = array_values(array_diff($template->payload['binding']['wlan'] ?? [1], $fixed)) ?: [1];

        $req = ConfigurationRequest::fromArray([
            'service_type' => 'pppoe', 'wan' => ['vlan_id' => 1, 'slot' => 'ppp'],
            'ssids' => array_map(fn ($i) => ['index' => $i, 'ssid_name' => $ssid, 'password' => $password, 'security' => $password ? 'WPAand11i' : null], $indexes),
        ]);
        $plan = new ProvisioningPlan;
        $this->manager->driverFor($ctx->detection)->configureSSID($ctx, $req, $plan);
        if ($plan->hasErrors()) {
            throw new ProvisioningException(implode(' ', $plan->errors));
        }

        $missed = [];
        $silent = false;
        if (ProvisioningService::isProduction()) {
            // Kolom utama semua SSID dulu (2.4G & 5G), baru kolom password tambahan, terakhir mode WPA/WPA2.
            foreach (collect($plan->steps)->sortBy(fn ($s) => match (true) {
                ! ($s['optional'] ?? false) => 0,
                default => str_starts_with($s['description'], 'Mode ') ? 2 : 1,
            }) as $step) {
                $r = $acs->setParameterValues($device->genieacs_id, array_map(fn ($v) => [$v['path'], $v['value'], $v['type']], $step['values']));
                if ($r['state'] === 'done') {
                    continue;
                }
                if (! ($step['optional'] ?? false)) {
                    throw new ProvisioningException($r['state'] === 'fault'
                        ? 'Modem menolak perubahan WiFi.'
                        : 'Modem tidak menjawab, WiFi belum bisa dipastikan berganti. Pastikan modem menyala lalu coba lagi.');
                }
                $missed[] = $step['description'];
                if ($r['state'] === 'timeout') {
                    $silent = true;
                    break; // modem berhenti menjawab: kolom berikutnya hanya akan menunggu sia-sia
                }
            }
            if ($password !== null && ! $silent) {
                $missed = array_values(array_unique([...$missed, ...$this->oldPasswords($acs, $device, $plan)]));
            }
        }
        $modeKept = array_filter($missed, fn ($m) => str_starts_with($m, 'Mode '));

        $customer->forceFill(array_filter(['ont_wifi_ssid' => $ssid, 'ont_wifi_pass' => $password]))->save();
        $this->audit->log('portal.wifi_changed', $customer, ['ssid' => $ssid, 'password_changed' => $password !== null, 'indexes' => $indexes, 'missed' => $missed]);

        return match (true) {
            ! ProvisioningService::isProduction() => 'Mode simulasi: pengaturan WiFi disimpan tapi belum dikirim ke modem.',
            $silent || count($missed) > count($modeKept) => 'WiFi diperbarui, tetapi modem tidak menerima semua kolom password. Bila ada perangkat yang gagal tersambung, ulangi sekali lagi.',
            default => 'WiFi berhasil diperbarui. Perangkat Anda akan terputus sebentar, sambungkan ulang dengan nama/password baru.',
        };
    }

    /**
     * Baca ulang WLAN dari modem: kolom password yang masih berisi nilai lain. Kolom kosong atau
     * bintang-bintang diabaikan karena banyak modem menyembunyikan password.
     *
     * @return list<string>
     */
    private function oldPasswords(GenieACSService $acs, OntDevice $device, ProvisioningPlan $plan): array
    {
        $written = collect($plan->steps)->flatMap(fn ($s) => array_map(fn ($v) => $v + ['description' => $s['description']], $s['values']))->where('key', 'ssid.passphrase');

        return rescue(function () use ($acs, $device, $written) {
            foreach ($written->map(fn ($v) => preg_replace('/(WLANConfiguration\.\d+)\..*$/', '$1', $v['path']))->unique() as $wlan) {
                $acs->createProvisioningTask($device->genieacs_id, ['name' => 'refreshObject', 'objectName' => $wlan]);
            }
            $tree = $acs->getDeviceDetails($device->genieacs_id);

            return $written->reject(fn ($v) => in_array(trim((string) $tree->value($v['path']), '*'), ['', trim((string) $v['value'], '*')], true))->pluck('description')->values()->all();
        }, [], report: false);
    }
}
