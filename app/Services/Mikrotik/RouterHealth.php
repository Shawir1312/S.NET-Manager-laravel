<?php

namespace App\Services\Mikrotik;

use App\Models\Router;
use Illuminate\Support\Str;

/** Cek apakah router benar-benar bisa dihubungi (login API MikroTik), lalu simpan hasilnya. */
class RouterHealth
{
    public function __construct(private readonly MikrotikConnector $mikrotik) {}

    public function check(Router $router): bool
    {
        try {
            $this->mikrotik->with($router, fn (MikrotikConnection $api) => $api->comm('/system/identity/print'));
            $router->forceFill(['is_online' => true, 'last_checked_at' => now(), 'last_seen' => now(), 'last_error' => null])->save();

            return true;
        } catch (MikrotikException $e) {
            $router->forceFill(['is_online' => false, 'last_checked_at' => now(), 'last_error' => Str::limit($e->getMessage(), 250, '')])->save();

            return false;
        }
    }
}
