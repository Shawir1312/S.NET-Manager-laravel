<?php

namespace App\Services\Mikrotik;

use App\Models\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Cek apakah router benar-benar bisa dihubungi (login API MikroTik), hitung user aktif, lalu simpan hasilnya. */
class RouterHealth
{
    public function __construct(private readonly MikrotikConnector $mikrotik) {}

    /**
     * @param  bool  $record  false = hanya mencoba (isian form belum disimpan), status router tidak diubah
     * @return array{online: bool, users: ?int, identity: ?string, message: string}
     */
    public function probe(Router $router, bool $record = true): array
    {
        try {
            [$identity, $users] = $this->mikrotik->with($router, fn (MikrotikConnection $api) => [
                $api->comm('/system/identity/print')[0]['name'] ?? '?',
                count($api->comm('/ppp/active/print', ['.proplist' => '.id'])) + count($api->comm('/ip/hotspot/active/print', ['.proplist' => '.id'])),
            ]);
            if ($record) {
                $this->record($router, ['is_online' => true, 'last_checked_at' => now(), 'last_seen' => now(), 'last_error' => null]);
                Cache::put(self::usersKey($router), $users, now()->addMinutes(5));
            }

            return ['online' => true, 'users' => $users, 'identity' => $identity, 'message' => "Terhubung ke {$router->name} (identity: {$identity})."];
        } catch (MikrotikException $e) {
            if ($record) {
                $this->record($router, ['is_online' => false, 'last_checked_at' => now(), 'last_error' => Str::limit($e->getMessage(), 250, '')]);
                Cache::put(self::usersKey($router), 0, now()->addMinutes(5));
            }

            return ['online' => false, 'users' => null, 'identity' => null, 'message' => $e->getMessage()];
        }
    }

    /**
     * Status kesehatan hanya milik server ini: updated_at tidak diubah, agar router tidak dianggap
     * berubah (dan dikirim ulang tiap menit) oleh sinkron antar server.
     *
     * @param  array<string, mixed>  $status
     */
    private function record(Router $router, array $status): void
    {
        Router::withoutTimestamps(fn () => $router->forceFill($status)->save());
    }

    private static function usersKey(Router $router): string
    {
        return "snet.router.{$router->id}.users";
    }

    /** Jumlah user aktif (hotspot + PPPoE) dari pengecekan terakhir ke MikroTik; null bila belum dicek. */
    public static function activeUsers(Router $router): ?int
    {
        return Cache::get(self::usersKey($router));
    }

    public function check(Router $router): bool
    {
        return $this->probe($router)['online'];
    }
}
