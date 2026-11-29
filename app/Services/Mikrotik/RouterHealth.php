<?php

namespace App\Services\Mikrotik;

use App\Models\Router;
use Illuminate\Support\Str;

/** Cek apakah router benar-benar bisa dihubungi (login API MikroTik), hitung user aktif, lalu simpan hasilnya. */
class RouterHealth
{
    public function __construct(private readonly MikrotikConnector $mikrotik) {}

    /** @return array{online: bool, users: ?int, identity: ?string, message: string} */
    public function probe(Router $router): array
    {
        try {
            [$identity, $users] = $this->mikrotik->with($router, fn (MikrotikConnection $api) => [
                $api->comm('/system/identity/print')[0]['name'] ?? '?',
                count($api->comm('/ppp/active/print')) + count($api->comm('/ip/hotspot/active/print')),
            ]);
            $router->forceFill(['is_online' => true, 'last_checked_at' => now(), 'last_seen' => now(), 'last_error' => null])->save();

            return ['online' => true, 'users' => $users, 'identity' => $identity, 'message' => "Terhubung ke {$router->name} (identity: {$identity})."];
        } catch (MikrotikException $e) {
            $router->forceFill(['is_online' => false, 'last_checked_at' => now(), 'last_error' => Str::limit($e->getMessage(), 250, '')])->save();

            return ['online' => false, 'users' => null, 'identity' => null, 'message' => $e->getMessage()];
        }
    }

    public function check(Router $router): bool
    {
        return $this->probe($router)['online'];
    }
}
