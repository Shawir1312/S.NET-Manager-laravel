<?php

namespace App\Services\ONT\Drivers\CData;

use App\Enums\ServiceType;
use App\Services\ONT\Drivers\AbstractDriver;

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
}
