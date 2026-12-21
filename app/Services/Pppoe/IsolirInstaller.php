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
 * Memasang isolir lengkap di MikroTik: profil isolir, lalu semua situs HTTP pelanggan terisolir dialihkan ke halaman tagihan.
 * Hanya mengatur baris buatannya sendiri (dikenali dari komentar), jadi aman diulang dan aturan lain tidak disentuh.
 */
class IsolirInstaller
{
    private const TAG = 'SNET-ISOLIR';

    /** Diisi otomatis oleh profil isolir: IP pelanggan yang sedang terisolir. */
    private const ISOLATED = 'ISOLIR';

    private const ALLOWED = 'SNET-ISOLIR-IZIN';

    /** Cukup untuk membuka halaman tagihan; situs lain sudah ditutup firewall. */
    private const RATE = '256k/256k';

    private const PROXY_PORT = '8080';

    /** Menu yang berisi baris buatan kelas ini. */
    private const MENUS = ['/ip/firewall/nat', '/ip/firewall/filter', '/ip/proxy/access'];

    public function __construct(
        private readonly MikrotikConnector $mikrotik,
        private readonly PppProfileTemplate $template,
        private readonly SnetSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    /** Halaman yang dibuka pelanggan terisolir. Selalu http: web proxy MikroTik bisa merusak alamat https menjadi "http://https//...". */
    public function pageUrl(): string
    {
        $custom = (string) $this->settings->get('pppoe', 'isolir_redirect_url', '');

        // Pengaturan dari aplikasi lama hanya berisi path (/portal/isolir.php) dan tidak bisa dipakai.
        return preg_replace('#^https://#i', 'http://', filter_var($custom, FILTER_VALIDATE_URL) ? $custom : route('isolir'));
    }

    /**
     * @return array{router: string, done: list<string>, moved: int, error: ?string}
     */
    public function install(Router $router): array
    {
        $result = ['router' => $router->name, 'done' => [], 'moved' => 0, 'error' => null];
        try {
            $this->mikrotik->with($router, function (MikrotikConnection $api) use ($router, &$result) {
                $proxy = $api->comm('/ip/proxy/print', ['.proplist' => 'enabled,port'])[0] ?? [];
                $ours = $this->ours($api);
                if (($proxy['enabled'] ?? 'false') === 'true' && $ours['/ip/proxy/access'] === []) {
                    throw new MikrotikException('Web proxy di router ini sudah dipakai untuk keperluan lain, jadi tidak diubah.');
                }

                [$note, $changed] = $this->ensureProfile($api);
                // Urutan penting: proxy baru dinyalakan setelah tertutup dari luar, dan internet baru ditutup setelah pengalihan siap.
                $this->ensureRule($api, $ours, '/ip/firewall/filter', 'tutup proxy dari luar', ['chain' => 'input', 'protocol' => 'tcp', 'dst-port' => self::PROXY_PORT,
                    'src-address-list' => '!'.self::ISOLATED, 'action' => 'drop']);
                $this->allowBillingHosts($api);
                $this->ensureRule($api, $ours, '/ip/proxy/access', 'ke halaman tagihan', ['src-address' => $this->isolirSubnet($api), 'action' => 'redirect', 'action-data' => $this->pageUrl()]);
                $api->comm('/ip/proxy/set', ['enabled' => 'yes', 'port' => self::PROXY_PORT, 'max-cache-size' => 'none']);
                $this->ensureRule($api, $ours, '/ip/firewall/nat', 'alihkan HTTP', ['chain' => 'dstnat', 'protocol' => 'tcp', 'dst-port' => '80', 'src-address-list' => self::ISOLATED,
                    'dst-address-list' => '!'.self::ALLOWED, 'action' => 'redirect', 'to-ports' => self::PROXY_PORT]);
                $forward = ['chain' => 'forward', 'src-address-list' => self::ISOLATED];
                foreach ([
                    'izinkan DNS UDP' => ['protocol' => 'udp', 'dst-port' => '53', 'action' => 'accept'],
                    'izinkan DNS TCP' => ['protocol' => 'tcp', 'dst-port' => '53', 'action' => 'accept'],
                    'izinkan halaman tagihan' => ['dst-address-list' => self::ALLOWED, 'action' => 'accept'],
                    'tolak HTTPS agar HP membuka halaman login jaringan' => ['protocol' => 'tcp', 'dst-port' => '443', 'action' => 'reject', 'reject-with' => 'tcp-reset'],
                    'tutup internet' => ['action' => 'drop'],
                ] as $name => $rule) {
                    $this->ensureRule($api, $ours, '/ip/firewall/filter', $name, $forward + $rule);
                }
                $result['done'][] = 'pengalihan ke halaman tagihan aktif';
                $result['done'][] = $note;
                $result['moved'] = $this->moveIsolatedCustomers($api, $router, reconnectAll: $changed);
            });
        } catch (MikrotikException $e) {
            $result['error'] = $e->getMessage();
        }
        $this->audit->log('pppoe.isolir_installed', $router, $result);

        return $result;
    }

    /** Matikan pengalihan (tidak menghapus apa pun): pelanggan terisolir kembali hanya dibatasi kecepatannya. */
    public function disable(Router $router): void
    {
        $this->mikrotik->with($router, function (MikrotikConnection $api) {
            $ours = $this->ours($api);
            // NAT & filter dulu, baru proxy, supaya tidak ada yang diarahkan ke proxy mati. Penutup proxy dari luar dibiarkan aktif.
            foreach (self::MENUS as $menu) {
                foreach ($ours[$menu] as $row) {
                    if (($row['chain'] ?? '') !== 'input' && ($row['disabled'] ?? 'false') !== 'true') {
                        $api->comm($menu.'/set', ['.id' => $row['.id'], 'disabled' => 'yes']);
                    }
                }
            }
            if ($ours['/ip/proxy/access'] !== []) {
                $api->comm('/ip/proxy/set', ['enabled' => 'no']);
            }
        });
        $this->audit->log('pppoe.isolir_disabled', $router);
    }

    /** Profil isolir ada dan pengalihannya aktif. */
    public function isActive(Router $router): bool
    {
        return $this->mikrotik->with($router, fn (MikrotikConnection $api) => in_array($this->template->isolirName(), array_column($api->comm('/ppp/profile/print', ['.proplist' => 'name']), 'name'), true)
            && collect($this->ours($api)['/ip/firewall/nat'])->contains(fn ($r) => ($r['disabled'] ?? 'false') !== 'true'));
    }

    /** @return array<string, list<array<string, string>>> menu => baris buatan kelas ini */
    private function ours(MikrotikConnection $api): array
    {
        return collect(self::MENUS)->mapWithKeys(fn (string $menu) => [$menu => array_values(array_filter(
            $api->comm($menu.'/print', ['.proplist' => '.id,comment,disabled'.($menu === '/ip/proxy/access' ? '' : ',chain')]),
            fn ($r) => str_starts_with($r['comment'] ?? '', self::TAG),
        ))])->all();
    }

    /** Buat atau perbarui satu baris. Baris baru diletakkan paling atas agar tidak didahului aturan lain. */
    private function ensureRule(MikrotikConnection $api, array $ours, string $menu, string $name, array $rule): void
    {
        $comment = self::TAG.': '.$name;
        if ($existing = collect($ours[$menu])->firstWhere('comment', $comment)) {
            $api->comm($menu.'/set', ['.id' => $existing['.id'], 'disabled' => 'no'] + $rule);

            return;
        }
        $rule += ['comment' => $comment];
        // Baris bawaan hotspot (dynamic) tidak bisa dijadikan patokan. Baris sendiri dilewati agar urutannya tetap seperti dibuat.
        $anchor = collect($api->comm($menu.'/print', ['.proplist' => '.id,comment,dynamic']))
            ->first(fn ($r) => ($r['dynamic'] ?? 'false') !== 'true' && ! str_starts_with($r['comment'] ?? '', self::TAG));
        $rule += $anchor ? ['place-before' => $anchor['.id']] : [];
        $api->comm($menu.'/add', $rule);
    }

    /** Hanya IP dari pool isolir yang dialihkan proxy; pelanggan hotspot bisa ikut melewati proxy yang sama. */
    private function isolirSubnet(MikrotikConnection $api): string
    {
        $profile = collect($api->comm('/ppp/profile/print', ['.proplist' => 'name,remote-address']))->firstWhere('name', $this->template->isolirName());
        $pool = collect($api->comm('/ip/pool/print', ['.proplist' => 'name,ranges']))->firstWhere('name', $profile['remote-address'] ?? '');
        if (! preg_match('/^(\d+\.\d+\.\d+)\.\d+/', $pool['ranges'] ?? '', $m)) {
            throw new MikrotikException('Profil isolir di router ini tidak memakai IP pool. Isi Remote Address-nya dengan pool dulu.');
        }

        return $m[1].'.0/24';
    }

    /** Halaman tagihan & pembayaran tetap bisa dibuka. Nama domain dicari IP-nya oleh MikroTik sendiri. */
    private function allowBillingHosts(MikrotikConnection $api): void
    {
        $have = collect($api->comm('/ip/firewall/address-list/print', ['.proplist' => 'list,address']))->where('list', self::ALLOWED)->pluck('address')->all();
        $hosts = [parse_url($this->pageUrl(), PHP_URL_HOST), 'app.midtrans.com', 'api.midtrans.com', 'tripay.co.id'];
        foreach (array_diff(array_unique($hosts), $have) as $host) {
            $api->comm('/ip/firewall/address-list/add', ['list' => self::ALLOWED, 'address' => $host, 'comment' => self::TAG]);
        }
    }

    /** @return array{0: string, 1: bool} catatan, dan apakah profil yang sudah dipakai berubah */
    private function ensureProfile(MikrotikConnection $api): array
    {
        $name = $this->template->isolirName();
        $profile = collect($api->comm('/ppp/profile/print', ['.proplist' => '.id,name,rate-limit,address-list']))->firstWhere('name', $name);
        if ($profile) {
            if (($profile['rate-limit'] ?? '') === self::RATE && ($profile['address-list'] ?? '') === self::ISOLATED) {
                return ["profil {$name} sudah sesuai", false];
            }
            $api->comm('/ppp/profile/set', ['.id' => $profile['.id'], 'rate-limit' => self::RATE, 'address-list' => self::ISOLATED]);

            return ["profil {$name} disesuaikan (kecepatan ".(($profile['rate-limit'] ?? '') ?: 'tanpa batas').' → '.self::RATE.')', true];
        }
        $gateway = $this->template->ensurePool($api, 'pool-isolir', ['10.10.99', ...array_map(fn (int $i) => "10.51.{$i}", range(1, 254))]);
        $api->comm('/ppp/profile/add', ['name' => $name, 'local-address' => $gateway, 'remote-address' => 'pool-isolir', 'rate-limit' => self::RATE, 'only-one' => 'yes',
            'dns-server' => '8.8.8.8,1.1.1.1', 'address-list' => self::ISOLATED, 'comment' => self::TAG]);

        return ["profil {$name} dibuat", false];
    }

    /** Pelanggan berstatus isolir yang masih memakai paket normal dipindah; sesinya diputus agar modem menyambung ulang dengan profil baru. */
    private function moveIsolatedCustomers(MikrotikConnection $api, Router $router, bool $reconnectAll): int
    {
        $name = $this->template->isolirName();
        $moved = 0;
        foreach (PppoeCustomer::where('router_id', $router->id)->where('status', 'isolated')->pluck('pppoe_username') as $username) {
            $secret = $api->comm('/ppp/secret/print', ['.proplist' => '.id,name,profile', '?name' => $username])[0] ?? null;
            $wrong = $secret && ($secret['profile'] ?? '') !== $name;
            if ($wrong) {
                $api->comm('/ppp/secret/set', ['.id' => $secret['.id'], 'profile' => $name]);
                $moved++;
            }
            if ($wrong || $reconnectAll) {
                $api->kickActive($username);
            }
        }

        return $moved;
    }
}
