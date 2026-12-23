<?php

namespace App\Services\ONT\Drivers\CData;

/**
 * Mapping C-Data, dibaca dari ONT asli FD511GD (FW V3.3.12 dan V3.3.26) lewat GenieACS 2026-12-23.
 * Tetap "unverified" sampai MappingVerifier menemukan path-nya di ONT yang dicari.
 */
final class CDataParameters
{
    /** @return array<string, array{0: string, 1: string}> */
    public static function unverified(): array
    {
        $wan = 'InternetGatewayDevice.WANDevice.1.WANConnectionDevice.{wcd}';
        $map = [
            'optical.rx_power' => ['InternetGatewayDevice.DeviceInfo.XponInterface.RXPower', 'xsd:string'],
        ];
        foreach (['ip' => 'WANIPConnection', 'ppp' => 'WANPPPConnection'] as $slot => $object) {
            $p = "{$wan}.{$object}.{i}";
            $map["wan.{$slot}.service_list"] = [$p.'.X_GC_ServiceList', 'xsd:string'];
            $map["wan.{$slot}.vlan_enable"] = [$p.'.X_GC_VLANMode', 'xsd:unsignedInt'];
            $map["wan.{$slot}.vlan_id"] = [$p.'.X_GC_VLANIDMark', 'xsd:unsignedInt'];
            $map["wan.{$slot}.vlan_priority"] = [$p.'.X_GC_802-1pMark', 'xsd:unsignedInt'];
            $map["wan.{$slot}.binding"] = [$p.'.X_GC_LanInterface', 'xsd:string'];
        }

        return $map;
    }

    /** @return array<string, string> */
    public static function serviceListValues(): array
    {
        return ['INTERNET' => 'INTERNET', 'Other' => 'OTHER'];
    }
}
