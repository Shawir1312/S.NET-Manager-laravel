<?php

namespace App\Services\Pppoe;

use App\Enums\ServiceType;
use App\Jobs\StartQueuedProvisioning;
use App\Models\ConfigurationJob;
use App\Models\ConfigurationTemplate;
use App\Models\GenieAcsSetting;
use App\Models\OntDevice;
use App\Models\PppoeCustomer;
use App\Models\User;
use App\Services\GenieACS\Exceptions\GenieACSException;
use App\Services\GenieACS\GenieACSService;
use App\Services\ONT\HotspotOntSetup;
use App\Services\ONT\OntLookupService;
use App\Services\Provisioning\ProvisioningException;
use App\Services\Provisioning\ProvisioningService;
use Illuminate\Support\Str;

/**
 * Jembatan pelanggan PPPoE S.NET -> mesin provisioning ont-autoconfig.
 * Menggantikan push GenieACS lama di save_pppoe_customer.php.
 */
class CustomerOntProvisioner
{
    public function __construct(private readonly ProvisioningService $provisioning) {}

    /** Cari ONT pelanggan di GenieACS milik router-nya (SN persis) dan simpan ke cache ONT. */
    public function findDevice(PppoeCustomer $customer): OntDevice
    {
        // Server: milik router bila diatur, kalau tidak server GenieACS tempat SN ini benar-benar terdaftar.
        $serverId = $customer->router?->genie_acs_setting_id ?? (OntLookupService::locate($customer->ont_sn)[0]['server_id'] ?? null);
        if ($serverId && ($setting = GenieAcsSetting::find($serverId))) {
            GenieACSService::use($setting);
        }

        $result = app(OntLookupService::class)->search($customer->ont_sn);
        $devices = $result['devices'];
        if ($devices === []) {
            throw new ProvisioningException($result['message'], 'DEVICE_NOT_FOUND', 404);
        }
        if (count($devices) > 1) {
            throw new ProvisioningException('Ada beberapa ONT dengan SN ini. Pilih manual di tab Config ONT.', 'MULTIPLE_DEVICES', 409);
        }

        return OntDevice::findOrFail($devices[0]['id']);
    }

    /** Template yang dipakai: pilihan form -> template default per jenis (menu Template ONT). */
    public function templateFor(PppoeCustomer $customer, ServiceType $type, ?int $templateId = null): ConfigurationTemplate
    {
        $template = ConfigurationTemplate::where('service_type', $type->value)
            ->whereKey($templateId)->first()
            ?? ConfigurationTemplate::where('service_type', $type->value)->orderByDesc('is_default')->orderBy('id')->first();

        if (! $template) {
            throw new ProvisioningException("Belum ada template {$type->label()}. Buat dulu di menu Template.", 'NO_TEMPLATE', 422);
        }

        return $template;
    }

    /**
     * Bangun input wizard (format ConfigureOntRequest) dari template + data pelanggan.
     *
     * @return array<string, mixed>
     */
    public function buildInput(PppoeCustomer $customer, ConfigurationTemplate $template, ?string $pppoePassword): array
    {
        $p = $template->payload;
        $isPppoe = $template->service_type === ServiceType::Pppoe;
        $firstName = Str::before(trim($customer->full_name), ' ') ?: $customer->full_name;
        $fixedNames = collect($p['ssids'] ?? [])->pluck('ssid_name', 'index');
        [$hotspotSecurity, $hotspotPassword] = $isPppoe ? [null, null] : $template->hotspotWifi();

        $ssids = [];
        foreach ($p['binding']['wlan'] ?? [] as $index) {
            // PPPoE: nama & password WiFi selalu dari form pelanggan. Hotspot: nama tetap & keamanan dari template.
            $fixed = $isPppoe ? null : ($fixedNames[$index] ?? null);
            $password = $isPppoe ? ($customer->ont_wifi_pass ?: null) : null;
            $ssids[] = [
                'index' => (int) $index,
                'ssid_name' => $fixed !== null ? str_replace('{nama}', $firstName, $fixed) : ($isPppoe ? ($customer->ont_wifi_ssid ?: null) : null),
                'password' => $isPppoe ? $password : $hotspotPassword,
                'security' => $isPppoe ? ($password ? '11i' : null) : $hotspotSecurity, // WPA2-PSK; mesin wajib tahu mode saat password diubah
                'enabled' => true, 'hidden' => null,
            ];
        }

        return [
            'service_type' => $template->service_type->value,
            'wan' => [
                'mode' => 'new',
                'existing_path' => null,
                'slot' => $isPppoe ? 'ppp' : ($p['wan']['slot'] ?? 'ip'),
                'name' => $p['wan']['name'] ?? null,
                // VLAN PPPoE bisa beda per pelanggan; hotspot selalu dari template.
                'vlan_id' => $isPppoe && $customer->ont_vlan ? (int) $customer->ont_vlan : (int) $p['wan']['vlan_id'],
                'vlan_priority' => $p['wan']['vlan_priority'] ?? null,
                'service_list' => $p['wan']['service_list'] ?? 'INTERNET',
                'nat_enabled' => $isPppoe ? ($p['wan']['nat_enabled'] ?? true) : null,
                'pppoe_username' => $isPppoe ? $customer->pppoe_username : null,
                'pppoe_password' => $isPppoe ? $pppoePassword : null,
            ],
            'ssids' => $ssids,
            'binding' => ['lan' => $p['binding']['lan'] ?? [], 'wlan' => $p['binding']['wlan'] ?? []],
            'idempotency_key' => (string) Str::uuid(),
        ];
    }

    /**
     * Push PPPoE ke ONT pelanggan; bila template PPPoE punya seksi Hotspot, WAN hotspot ikut dipasang.
     * Job hotspot diantrekan setelah job PPPoE karena mesin hanya mengizinkan satu job aktif per ONT.
     *
     * @return array{job: ConfigurationJob, warnings: list<string>}
     */
    public function push(PppoeCustomer $customer, User $user, ?string $pppoePassword, ?int $pppoeTemplateId = null): array
    {
        $device = $this->findDevice($customer);
        $pppoeTemplate = $this->templateFor($customer, ServiceType::Pppoe, $pppoeTemplateId);
        $tagWarning = $this->tagWithName($device, $customer);
        // PPPoE + Hotspot dalam satu template: port/SSID keduanya sudah dicek tidak bentrok saat template disimpan.
        $hotspotTemplate = $pppoeTemplate->hotspotPart();

        // Port/SSID template yang tidak ada di ONT ini dilewati; yang ada tetap diterapkan.
        [$pppoeInput, $skipped] = $this->provisioning->fitInterfaces($device, $this->buildInput($customer, $pppoeTemplate, $pppoePassword));
        $job = $this->provisioning->start($device, $pppoeInput, $user, $pppoeTemplate->id);
        $warnings = array_values(array_filter([$tagWarning, $skipped === [] ? null : 'PPPoE — dilewati karena tidak ada di ONT ini: '.implode(', ', $skipped).'.']));

        if ($hotspotTemplate) {
            [$input, $skipped] = $this->provisioning->fitInterfaces($device, $this->buildInput($customer, $hotspotTemplate, null));
            if ($skipped !== []) {
                $warnings[] = 'Hotspot — dilewati karena tidak ada di ONT ini: '.implode(', ', $skipped).'.';
            }
            // Cek dulu sekarang: kalau ditolak (mis. VLAN bentrok) admin langsung tahu, bukan gagal diam-diam di antrean.
            $errors = $this->provisioning->preview($device, $input)['errors'] ?? [];
            if ($errors !== []) {
                $warnings[] = 'Hotspot tidak diantrekan: '.implode(' ', $errors);
            } else {
                // Reset cukup sekali di job PPPoE; reset lagi akan menghapus PPPoE yang baru dipasang.
                StartQueuedProvisioning::dispatch($device->id, ['reset_first' => false] + $input, $user->id, $hotspotTemplate->id)->delay(now()->addSeconds(5));
            }
        }

        return ['job' => $job, 'warnings' => $warnings];
    }

    /** Nama pelanggan jadi tag/komentar ONT di GenieACS (tag lama diganti), sama seperti setting ONT hotspot. */
    public function tagWithName(OntDevice $device, PppoeCustomer $customer): ?string
    {
        try {
            app(HotspotOntSetup::class)->tagDevice($device, $customer->full_name);

            return null;
        } catch (GenieACSException $e) {
            return 'Nama belum tersimpan sebagai tag di GenieACS: '.$e->getMessage();
        }
    }
}
