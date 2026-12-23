<?php

namespace App\Services\ONT\Drivers\CData;

use App\Enums\ServiceType;
use App\Services\ONT\DeviceContext;
use App\Services\ONT\Drivers\AbstractDriver;
use App\Services\ONT\Validators\WANValidator;
use App\Services\Provisioning\ConfigurationRequest;
use App\Services\Provisioning\ProvisioningPlan;
use App\Services\Provisioning\WanTarget;

/**
 * C-Data (Manufacturer "CDTC"): VLAN, service list, dan binding (string list) ada di parameter X_GC_* pada tiap WAN.
 * Path lengkap: CDataParameters / tabel ont_parameter_mappings.
 */
class CDataDriver extends AbstractDriver
{
    /** X_GC_VLANMode bukan boolean. Nilai dari 9 FD511GD yang sudah berjalan: 2 di WAN routed, 0 di WAN bridge. */
    protected function vlanEnableValue(ServiceType $service): int
    {
        return $service === ServiceType::Bridge ? 0 : 2;
    }

    /** Semua WAN bridge di FD511GD yang sudah berjalan ada di slot PPP (PPPoE_Bridged), jadi bridge baru mengikutinya. */
    public function buildPlan(DeviceContext $ctx, ConfigurationRequest $req): ProvisioningPlan
    {
        $usePpp = $req->serviceType === ServiceType::Bridge && $req->wan['mode'] === 'new' && $req->wan['slot'] === 'ip';
        if ($usePpp) {
            $req = new ConfigurationRequest($req->serviceType, ['slot' => 'ppp'] + $req->wan, $req->ssids, $req->binding, $req->confirmOverwrite);
        }

        $plan = parent::buildPlan($ctx, $req);
        if ($usePpp) {
            $plan->warn('WAN bridge C-Data dibuat di slot PPP (PPPoE_Bridged), sama seperti modem C-Data yang sudah berjalan.');
        }

        return $plan;
    }

    /**
     * FD511GD menandai WANConnectionDevice tidak bisa ditambah, dan GenieACS melewati AddObject seperti itu tanpa error.
     * WAN baru dibuat di WANConnectionDevice yang kosong, atau yang sudah berisi WAN selain manajemen TR-069.
     */
    protected function newWanTarget(DeviceContext $ctx, string $slot, ProvisioningPlan $plan): WanTarget
    {
        $base = $ctx->root().'.WANDevice.1.WANConnectionDevice';
        if ($ctx->tree->writable($base) !== false) {
            return parent::newWanTarget($ctx, $slot, $plan);
        }

        $wans = collect($this->getWANConnections($ctx))->groupBy('wcd');
        $usable = collect($ctx->tree->instances($base))
            ->reject(fn (int $wcd) => $wans->get($wcd, collect())->contains(fn (array $wan) => WANValidator::isManagementWan($wan)))
            ->sortBy(fn (int $wcd) => $wans->has($wcd));
        if ($usable->isEmpty()) {
            $plan->error('Modem ini hanya punya WAN manajemen TR-069 dan tidak mengizinkan WAN baru dibuat dari ACS. Tambahkan satu WAN lewat halaman web modem, lalu ulangi.');
        }

        return WanTarget::new($slot, $ctx->root(), $usable->first());
    }
}
