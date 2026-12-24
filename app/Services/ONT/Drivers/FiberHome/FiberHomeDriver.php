<?php

namespace App\Services\ONT\Drivers\FiberHome;

use App\Services\ONT\Drivers\AbstractDriver;

/**
 * FiberHome: binding berupa string list di X_FH_LanInterface, VLAN di WANIPConnection.VLANEnable/VLANID,
 * service list X_FH_ServiceList. Path lengkap: FiberHomeParameters / tabel ont_parameter_mappings.
 */
class FiberHomeDriver extends AbstractDriver
{
    /**
     * Terbukti di HG6145D2: kolom ini berisi password biasa dan tidak ikut berubah saat KeyPassphrase diganti.
     * Di kebanyakan modem nilainya belum pernah dibaca GenieACS, jadi kosong tidak boleh berarti "lewati".
     */
    protected const PLAIN_PRESHARED_KEY = true;
}
