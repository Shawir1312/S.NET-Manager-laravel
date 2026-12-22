<?php

namespace App\Services\ONT\Mappers;

final class SSIDMapper
{
    /** Mode keamanan yang diizinkan (spesifikasi): 11i, WPAand11i, None (open system). */
    public const SECURITY_MODES = ['11i', 'WPAand11i', 'None'];

    /** Mode keamanan dari BeaconType modem; ejaannya beda per merek (FiberHome "WPA/WPA2", CMDC "WPA2"). */
    public static function securityOf(string $beaconType): ?string
    {
        return match ($beaconType) {
            '11i', 'WPA2' => '11i',
            'WPAand11i', 'WPA/WPA2' => 'WPAand11i',
            'None' => 'None',
            default => null,
        };
    }

    /** @return list<string> */
    public static function validate(array $ssid): array
    {
        $errors = [];
        $n = 'SSID '.$ssid['index'];

        if ($ssid['ssid_name'] !== null && (mb_strlen($ssid['ssid_name']) < 1 || mb_strlen($ssid['ssid_name']) > 32)) {
            $errors[] = "{$n}: nama WiFi harus 1-32 karakter.";
        }
        if ($ssid['security'] !== null && ! in_array($ssid['security'], self::SECURITY_MODES, true)) {
            $errors[] = "{$n}: mode keamanan tidak valid.";
        }
        if ($ssid['security'] === 'None' && $ssid['password'] !== null) {
            $errors[] = "{$n}: Open System tidak memakai password. Kosongkan password.";
        }
        if (in_array($ssid['security'], ['11i', 'WPAand11i'], true) && $ssid['password'] !== null) {
            $len = strlen($ssid['password']);
            if ($len < 8 || $len > 63) {
                $errors[] = "{$n}: password WiFi (WPA) harus 8-63 karakter.";
            }
        }
        if ($ssid['password'] !== null && $ssid['security'] === null) {
            $errors[] = "{$n}: pilih mode keamanan WPA untuk mengubah password.";
        }

        return $errors;
    }
}
