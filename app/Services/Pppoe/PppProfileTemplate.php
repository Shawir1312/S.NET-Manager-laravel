<?php

namespace App\Services\Pppoe;

use App\Models\PppoeCustomer;
use App\Models\Router;
use App\Services\Audit\AuditLogger;
use App\Services\Mikrotik\MikrotikConnection;
use App\Services\Mikrotik\MikrotikConnector;
use App\Services\Mikrotik\MikrotikException;
use App\Services\Settings\SnetSettings;

/**
 * Template paket PPPoE yang sama untuk semua router, plus profil isolir.
 * Hanya menambah yang belum ada: profil & pool yang sudah ada di MikroTik tidak pernah diubah.
 * Selalu meminta kolom seperlunya (.proplist): print profil lengkap di Lusuo pernah terukur 12-29 detik, kolom terbatas < 0,5 detik.
 */
class PppProfileTemplate
{
    private const POOL = 'pool-pppoe-snet';

    /** Dipakai bila di router lain belum ada profil isolir untuk dicontoh. */
    private const ISOLIR_RATE = '10k/10k';

    public function __construct(private readonly MikrotikConnector $mikrotik, private readonly SnetSettings $settings, private readonly AuditLogger $audit) {}

    public function isolirName(): string
    {
        return (string) $this->settings->get('pppoe', 'isolir_profile', 'isolir');
    }

    /**
     * Paket yang bisa dijual di satu router (tanpa profil isolir & bawaan terenkripsi).
     *
     * @return list<array{name: string, rate: string}>
     *
     * @throws MikrotikException
     */
    public function packages(Router $router): array
    {
        return $this->sellable($this->mikrotik->with($router, fn (MikrotikConnection $api) => $api->comm('/ppp/profile/print', ['.proplist' => 'name,rate-limit'])));
    }

    /** @return list<array{name: string, rate: string}> */
    private function sellable(array $profiles): array
    {
        return collect($profiles)->reject(fn ($p) => in_array($p['name'] ?? '', ['', 'default-encryption', $this->isolirName()], true))
            ->map(fn ($p) => ['name' => $p['name'], 'rate' => $p['rate-limit'] ?? ''])
            // "default" tidak punya kecepatan & IP sendiri: tetap bisa dipilih, tapi paling akhir.
            ->sortBy(fn ($p) => $p['name'] === 'default')->values()->all();
    }

    /**
     * Keadaan semua router dan isi template: yang tersimpan, atau gabungan paket yang sudah ada di router-router.
     *
     * @return array{packages: list<array{name: string, rate: string}>, routers: list<array{router: Router, error: ?string, missing: list<string>, orphans: list<string>, small_pools: list<string>}>}
     */
    public function overview(): array
    {
        $found = [];
        $states = Router::where('status', 'active')->orderBy('name')->get()->map(function (Router $router) use (&$found) {
            try {
                [$profiles, $pools] = $this->mikrotik->with($router, fn (MikrotikConnection $api) => [
                    $api->comm('/ppp/profile/print', ['.proplist' => 'name,rate-limit,remote-address']), $api->comm('/ip/pool/print', ['.proplist' => 'name,ranges']),
                ]);
            } catch (MikrotikException $e) {
                return ['router' => $router, 'error' => $e->getMessage(), 'profiles' => [], 'pools' => []];
            }
            foreach ($this->sellable($profiles) as $p) {
                $found[$p['name']] ??= $p;
            }

            return ['router' => $router, 'error' => null, 'profiles' => $profiles, 'pools' => $pools];
        });
        $saved = json_decode((string) $this->settings->get('pppoe', 'ppp_profile_template', ''), true);
        $packages = is_array($saved) ? $saved : array_values(array_filter($found, fn ($p) => $p['name'] !== 'default'));

        return ['packages' => $packages, 'routers' => $states->map(function (array $s) use ($packages) {
            $names = array_column($s['profiles'], 'name');
            $used = array_column($s['profiles'], 'remote-address');

            return [
                'router' => $s['router'], 'error' => $s['error'],
                'missing' => $s['error'] ? [] : array_values(array_diff([...array_column($packages, 'name'), $this->isolirName()], $names)),
                // Dipakai pelanggan di aplikasi, tapi profilnya tidak ada di MikroTik ini.
                'orphans' => $s['error'] ? [] : PppoeCustomer::where('router_id', $s['router']->id)->where('profile', '!=', '')->distinct()->pluck('profile')->diff($names)->values()->all(),
                'small_pools' => collect($s['pools'])->filter(fn ($p) => in_array($p['name'] ?? '', $used, true) && self::size($p['ranges'] ?? '') < 5)
                    ->map(fn ($p) => $p['name'].' ('.self::size($p['ranges'] ?? '').' IP)')->values()->all(),
            ];
        })->all()];
    }

    /**
     * Simpan template lalu pasang yang belum ada ke semua router aktif.
     *
     * @param  list<array{name: string, rate: string}>  $packages
     * @return list<array{router: string, created: list<string>, notes: list<string>, error: ?string}>
     */
    public function install(array $packages): array
    {
        $this->settings->put('pppoe', ['ppp_profile_template' => json_encode($packages)]);
        $results = Router::where('status', 'active')->orderBy('name')->get()->map(fn (Router $r) => $this->installOn($r, $packages))->all();
        $this->audit->log('pppoe.profile_template_installed', null, ['results' => $results]);

        return $results;
    }

    /** @return array{router: string, created: list<string>, notes: list<string>, error: ?string} */
    private function installOn(Router $router, array $packages): array
    {
        $result = ['router' => $router->name, 'created' => [], 'notes' => [], 'error' => null];
        try {
            $this->mikrotik->with($router, function (MikrotikConnection $api) use ($packages, &$result) {
                $names = array_column($api->comm('/ppp/profile/print', ['.proplist' => 'name']), 'name');
                $missing = array_filter($packages, fn ($p) => ! in_array($p['name'], $names, true));
                $isolir = $this->isolirName();
                if ($missing === [] && in_array($isolir, $names, true)) {
                    return;
                }
                $pools = $api->comm('/ip/pool/print', ['.proplist' => 'name,ranges']);
                $busy = $this->busyRanges($api, $pools);

                if ($missing) {
                    $gateway = $this->ensurePool($api, $pools, self::POOL, [...array_map(fn (int $i) => "10.50.{$i}", range(1, 254)), ...array_map(fn (int $i) => "172.30.{$i}", range(1, 254))], $busy, $result);
                    foreach ($missing as $p) {
                        $api->comm('/ppp/profile/add', array_filter(['name' => $p['name'], 'local-address' => $gateway, 'remote-address' => self::POOL, 'rate-limit' => $p['rate'],
                            'only-one' => 'yes', 'dns-server' => '8.8.8.8,1.1.1.1', 'comment' => 'S.NET Manager']));
                        $result['created'][] = $p['name'];
                    }
                }
                if (! in_array($isolir, $names, true)) {
                    $gateway = $this->ensurePool($api, $pools, 'pool-isolir', ['10.10.99', ...array_map(fn (int $i) => "10.51.{$i}", range(1, 254))], $busy, $result);
                    $api->comm('/ppp/profile/add', ['name' => $isolir, 'local-address' => $gateway, 'remote-address' => 'pool-isolir', 'rate-limit' => self::ISOLIR_RATE,
                        'only-one' => 'yes', 'dns-server' => $gateway, 'address-list' => 'ISOLIR', 'comment' => 'S.NET Manager: profil isolir']);
                    $result['created'][] = $isolir;
                }
                if ($missing && ! $this->hasGeneralMasquerade($api)) {
                    $result['notes'][] = 'Tidak ada aturan NAT masquerade umum. Pastikan IP pool '.self::POOL.' ikut di-NAT, kalau tidak pelanggan dapat IP tapi tidak bisa internet.';
                }
            });
        } catch (MikrotikException $e) {
            $result['error'] = $e->getMessage();
        }

        return $result;
    }

    /** Pakai pool yang sudah ada, atau buat di subnet /24 yang belum terpakai. Mengembalikan alamat gateway-nya. */
    private function ensurePool(MikrotikConnection $api, array $pools, string $name, array $candidates, array &$busy, array &$result): string
    {
        if ($existing = collect($pools)->firstWhere('name', $name)) {
            [$start] = self::ranges($existing['ranges'] ?? '')[0] ?? throw new MikrotikException("Pool {$name} kosong. Isi rentang IP-nya di MikroTik dulu.");

            return long2ip(($start & 0xFFFFFF00) + 1);
        }
        foreach ($candidates as $net) {
            [$from, $to] = [ip2long("{$net}.0"), ip2long("{$net}.255")];
            if (collect($busy)->contains(fn (array $r) => $r[0] <= $to && $r[1] >= $from)) {
                continue;
            }
            $api->comm('/ip/pool/add', ['name' => $name, 'ranges' => "{$net}.2-{$net}.254"]);
            $busy[] = [$from, $to];
            $result['notes'][] = "Pool baru {$name}: {$net}.2-{$net}.254.";

            return "{$net}.1";
        }
        throw new MikrotikException("Tidak ada subnet kosong untuk pool {$name}.");
    }

    /** @return list<array{0: int, 1: int}> semua rentang IP yang sudah dipakai router: alamat, pool, dan rute */
    private function busyRanges(MikrotikConnection $api, array $pools): array
    {
        $texts = [...array_column($pools, 'ranges'), ...array_column($api->comm('/ip/address/print', ['.proplist' => 'address']), 'address'), ...array_column($api->comm('/ip/route/print', ['.proplist' => 'dst-address']), 'dst-address')];

        // Rute bawaan (0.0.0.0/0) mencakup semua IP, jadi bukan tanda terpakai.
        return array_values(array_filter(array_merge(...array_map([self::class, 'ranges'], $texts ?: [''])), fn (array $r) => $r !== [0, 0xFFFFFFFF]));
    }

    private function hasGeneralMasquerade(MikrotikConnection $api): bool
    {
        return collect($api->comm('/ip/firewall/nat/print', ['.proplist' => 'chain,action,disabled,src-address,src-address-list,dst-address']))->contains(fn ($n) => ($n['chain'] ?? '') === 'srcnat' && ($n['action'] ?? '') === 'masquerade'
            && ($n['disabled'] ?? 'false') !== 'true' && blank($n['src-address'] ?? null) && blank($n['src-address-list'] ?? null) && blank($n['dst-address'] ?? null));
    }

    /**
     * "10.0.0.2-10.0.0.9,10.1.0.1/24" → pasangan awal-akhir.
     *
     * @return list<array{0: int, 1: int}>
     */
    private static function ranges(string $text): array
    {
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', $text))) as $part) {
            if (str_contains($part, '/')) {
                [$ip, $bits] = explode('/', $part, 2);
                $size = 2 ** (32 - max(0, min(32, (int) $bits)));
                $start = ip2long($ip);
                $start = $start === false ? false : intdiv($start, $size) * $size;
                $end = $start === false ? false : $start + $size - 1;
            } else {
                [$from, $to] = array_pad(explode('-', $part, 2), 2, $part);
                [$start, $end] = [ip2long(trim($from)), ip2long(trim($to))];
            }
            if ($start !== false && $end !== false) {
                $out[] = [$start, $end];
            }
        }

        return $out;
    }

    private static function size(string $ranges): int
    {
        return array_sum(array_map(fn (array $r) => $r[1] - $r[0] + 1, self::ranges($ranges)));
    }
}
