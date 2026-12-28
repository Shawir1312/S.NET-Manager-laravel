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
     * @param  ?string  $interface  sekalian ukur kecepatan interface ini (grafik dashboard) dalam login yang sama
     * @return array{online: bool, users: ?int, identity: ?string, message: string, rx?: ?int, tx?: ?int}
     */
    public function probe(Router $router, bool $record = true, ?string $interface = null): array
    {
        try {
            [$identity, $users, $speed] = $this->mikrotik->with($router, fn (MikrotikConnection $api) => [
                $api->comm('/system/identity/print')[0]['name'] ?? '?',
                count($api->comm('/ppp/active/print', ['.proplist' => '.id'])) + count($api->comm('/ip/hotspot/active/print', ['.proplist' => '.id'])),
                $interface === null ? [] : $this->speed($api, $interface),
            ]);
            if ($record) {
                $this->record($router, ['is_online' => true, 'last_checked_at' => now(), 'last_seen' => now(), 'last_error' => null]);
                Cache::put(self::usersKey($router), $users, now()->addMinutes(5));
            }

            return ['online' => true, 'users' => $users, 'identity' => $identity, 'message' => "Terhubung ke {$router->name} (identity: {$identity})."] + $speed;
        } catch (MikrotikException $e) {
            // Satu kali tidak menjawab belum berarti mati (paket hilang di tunnel): Offline bila sudah 90 detik tanpa jawaban.
            $brief = $router->is_online && $router->last_seen?->gt(now()->subSeconds(90));
            if ($record && ! $brief) {
                $this->record($router, ['is_online' => false, 'last_checked_at' => now(), 'last_error' => Str::limit($e->getMessage(), 250, '')]);
                Cache::put(self::usersKey($router), 0, now()->addMinutes(5));
            }

            return ['online' => false, 'users' => null, 'identity' => null, 'message' => $e->getMessage()];
        }
    }

    /** @return array{rx: ?int, tx: ?int} bit/detik; null bila interface sudah tidak ada di router */
    private function speed(MikrotikConnection $api, string $interface): array
    {
        try {
            $now = $api->comm('/interface/monitor-traffic', ['interface' => $interface, 'once' => ''])[0] ?? [];
        } catch (MikrotikException $e) {
            if (! $api->alive()) {
                throw $e;
            }
            $now = [];
        }

        return ['rx' => isset($now['rx-bits-per-second']) ? (int) $now['rx-bits-per-second'] : null, 'tx' => isset($now['tx-bits-per-second']) ? (int) $now['tx-bits-per-second'] : null];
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
