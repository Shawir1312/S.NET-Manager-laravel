<?php

namespace App\Services\Hotspot;

use App\Models\HotspotProfile;
use App\Models\Router;
use App\Models\SalesLog;
use App\Models\User;
use App\Models\Voucher;
use App\Services\Audit\AuditLogger;
use App\Services\Mikrotik\MikrotikConnection;
use App\Services\Mikrotik\MikrotikConnector;
use App\Services\Mikrotik\MikrotikException;
use App\Services\Radius\SessionMerger;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Voucher hotspot FreeRADIUS: generate batch, tandai aktif saat pertama login (catat penjualan),
 * hitung sisa waktu, kedaluwarsa. Port dari generate_voucher.php & run_auto_expire_vouchers().
 */
class VoucherService
{
    public const MAX_BATCH = 2000;

    /** Karakter mirip (0/O, 1/l/I) sengaja dibuang agar mudah dibaca di kertas. */
    public const CHARSETS = [
        'lower' => 'abcdefghjkmnpqrstuvwxyz',
        'upper' => 'ABCDEFGHJKMNPQRSTUVWXYZ',
        'num' => '23456789',
        'upplow' => 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ',
        'mix' => 'abcdefghjkmnpqrstuvwxyz23456789',
        'mix1' => 'ABCDEFGHJKMNPQRSTUVWXYZ23456789',
        'mix2' => 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789',
    ];

    /** @var array<int, array{router: Router, users: list<string>}> voucher yang sesinya akan diputus setelah halaman terkirim */
    private array $toKick = [];

    public function __construct(private readonly MikrotikConnector $mikrotik, private readonly AuditLogger $audit) {}

    public static function seconds(int $value, string $unit): int
    {
        return $value * match (strtolower(trim($unit))) {
            'minutes', 'minute', 'menit', 'm' => 60,
            'days', 'day', 'hari', 'd' => 86400,
            default => 3600,
        };
    }

    public static function randomString(int $length, string $type): string
    {
        $chars = self::CHARSETS[$type] ?? self::CHARSETS['mix2'];

        return implode('', array_map(fn () => $chars[random_int(0, strlen($chars) - 1)], range(1, $length)));
    }

    /**
     * @param  'vc'|'up'  $mode  vc = username sama dengan password
     * @return array{batch_id: string, count: int}
     */
    public function generate(HotspotProfile $profile, int $qty, string $mode, int $length, string $type, string $prefix, User $by, ?int $routerId = null): array
    {
        $batch = now()->format('ymdHis').'-'.Str::upper(Str::random(4));
        @set_time_limit(300); // 2000 voucher ≈ 14 ribu query
        $codes = [];
        // Cek bentrok per gelombang (satu query per tabel), bukan per kode: generate 2000 tetap cepat.
        for ($round = 0; count($codes) < $qty && $round < 10; $round++) {
            $candidates = [];
            for ($i = 0; $i < ($qty - count($codes)) * 2 && count($candidates) < $qty - count($codes) + 50; $i++) {
                $u = $prefix.self::randomString($length, $type);
                if (! isset($codes[$u])) {
                    $candidates[$u] = true;
                }
            }
            $taken = [];
            foreach (array_chunk(array_keys($candidates), 500) as $chunk) {
                $taken += array_flip(DB::table('radcheck')->whereIn('username', $chunk)->distinct()->pluck('username')->all());
                $taken += array_flip(Voucher::whereIn('username', $chunk)->pluck('username')->all());
            }
            foreach (array_keys($candidates) as $u) {
                if (count($codes) < $qty && ! isset($taken[$u])) {
                    $codes[$u] = $mode === 'vc' ? $u : self::randomString($length, $type);
                }
            }
        }

        // Profil "semua cabang": simpan cabang yang dipilih saat generate agar penjualan & penagihan per cabang tidak tercampur.
        $routerId = $profile->router_id ?? $routerId;
        DB::transaction(function () use ($codes, $profile, $batch, $by, $routerId) {
            foreach ($codes as $u => $p) {
                Voucher::create(['username' => $u, 'password' => $p, 'profile_id' => $profile->id, 'router_id' => $routerId,
                    'batch_id' => $batch, 'status' => 'unused', 'generated_by' => $by->id]);
                $this->writeRadius($u, $p, $profile);
            }
        });
        $this->audit->log('voucher.generated', null, ['batch' => $batch, 'qty' => count($codes), 'profile' => $profile->name]);

        return ['batch_id' => $batch, 'count' => count($codes)];
    }

    /** Atribut RADIUS voucher: password, 1 perangkat, batas waktu, kecepatan, kuota. */
    public function writeRadius(string $username, string $password, HotspotProfile $profile): void
    {
        DB::table('radcheck')->where('username', $username)->delete();
        DB::table('radreply')->where('username', $username)->delete();

        DB::table('radcheck')->insert([
            ['username' => $username, 'attribute' => 'Cleartext-Password', 'op' => ':=', 'value' => $password],
            ['username' => $username, 'attribute' => 'Simultaneous-Use', 'op' => ':=', 'value' => '1'],
        ]);
        DB::table('radreply')->insert(array_values(array_filter([
            ($s = self::seconds((int) $profile->duration_value, $profile->duration_unit)) > 0 && $profile->duration_value > 0
                ? ['username' => $username, 'attribute' => 'Session-Timeout', 'op' => ':=', 'value' => (string) $s] : null,
            ($rate = ($profile->rate_up ?: '0').'/'.($profile->rate_down ?: '0')) !== '0/0'
                ? ['username' => $username, 'attribute' => 'Mikrotik-Rate-Limit', 'op' => '=', 'value' => $rate] : null,
            ['username' => $username, 'attribute' => 'Acct-Interim-Interval', 'op' => ':=', 'value' => '120'],
            $profile->quota_mb > 0
                ? ['username' => $username, 'attribute' => 'Mikrotik-Total-Limit', 'op' => ':=', 'value' => (string) ($profile->quota_mb * 1048576)] : null,
        ])));
    }

    /** Perubahan profil diterapkan ke voucher yang belum dipakai. */
    public function syncProfileToUnused(HotspotProfile $profile): int
    {
        $n = 0;
        foreach ($profile->vouchers()->where('status', 'unused')->cursor() as $v) {
            $this->writeRadius($v->username, $v->password, $profile);
            $n++;
        }

        return $n;
    }

    /** Voucher yang baru pertama kali login -> aktif, mulai masa berlaku, catat penjualan. */
    public function activateUsed(): int
    {
        // Cukup voucher dengan sesi baru (mulai / diterima dari cabang sehari terakhir); mencocokkan semua voucher
        // yang belum dipakai ke radacct sangat berat. Pemeriksaan penuh tiap 6 jam untuk sesi yang terlewat.
        $since = now()->subDay();
        $recent = Cache::add('snet.vouchers.full_check', true, now()->addHours(6)) ? null
            : DB::table('radacct')->where('acctstarttime', '>=', $since)->union(DB::table('radacct')->where('synced_at', '>=', $since)->select('username'))
                ->select('username')->pluck('username');

        $rows = DB::table('vouchers as v')->join('radacct as ra', 'ra.username', '=', 'v.username')
            ->where('v.status', 'unused')->when($recent, fn ($q) => $q->whereIn('v.username', $recent))
            // Voucher yang dipulihkan (updated_at > created_at): sesi sebelum dipulihkan tidak dihitung sebagai pemakaian.
            ->where(fn ($q) => $q->whereNull('v.updated_at')->orWhereColumn('v.updated_at', '<=', 'v.created_at')->orWhereColumn('ra.acctstarttime', '>=', 'v.updated_at'))
            ->groupBy('v.id')->selectRaw('v.id, min(ra.acctstarttime) as started')->get();

        foreach ($rows as $row) {
            DB::transaction(function () use ($row) {
                $v = Voucher::with('profile')->lockForUpdate()->find($row->id);
                if (! $v || $v->status !== 'unused') {
                    return;
                }
                $used = $row->started ? Carbon::parse($row->started) : now();
                $v->update(['status' => 'active', 'used_at' => $used, 'expired_at' => $used->copy()->addSeconds(self::seconds((int) $v->profile->validity_value, $v->profile->validity_unit))]);
                // Sudah dicatat server lain: cukup disambungkan, jangan dicatat dua kali.
                SalesLog::withoutTimestamps(fn () => SalesLog::withoutVoucher($v->username, $used)->first()?->update(['voucher_id' => $v->id, 'voucher_created_at' => $v->created_at]));
                if ($v->profile->include_in_sales && ! SalesLog::where('voucher_id', $v->id)->exists()) {
                    SalesLog::create(['voucher_id' => $v->id, 'voucher_username' => $v->username, 'profile_id' => $v->profile_id, 'profile_name' => $v->profile->name,
                        'router_id' => $v->router_id, 'sold_by' => $v->generated_by, 'price' => $v->profile->price, 'sold_at' => $used]);
                }
            });
        }

        return $rows->count();
    }

    /**
     * Perbarui sisa waktu pakai & kedaluwarsakan voucher yang habis masa berlaku/waktunya.
     *
     * @return array{activated: int, expired: int}
     */
    public function expire(): array
    {
        app(SessionMerger::class)->merge();
        $activated = $this->activateUsed();

        Voucher::with('profile')->where('status', 'active')->whereHas('profile', fn ($q) => $q->where('duration_value', '>', 0))->chunkById(500, function ($batch) {
            $names = $batch->pluck('username');
            $usage = DB::table('radacct')->whereIn('username', $names)->groupBy('username')
                ->selectRaw('username, sum(acctsessiontime) as secs, min(acctstarttime) as first')->get()
                ->keyBy(fn ($u) => strtolower($u->username)); // pembeli boleh mengetik kode dengan huruf besar/kecil berbeda
            $timeouts = DB::table('radreply')->whereIn('username', $names)->where('attribute', 'Session-Timeout')->pluck('value', 'username');
            foreach ($batch as $v) {
                $u = $usage[strtolower($v->username)] ?? null;
                $used = (int) ($u->secs ?? 0);
                // Voucher yang pernah dipulihkan: pemakaian sebelum dipulihkan tidak ikut dihitung.
                $since = $v->used_at?->copy()->subMinutes(10);
                if ($used > 0 && $since && $since->gt($u->first)) {
                    $used = (int) DB::table('radacct')->where('username', $v->username)->where('acctstarttime', '>=', $since)->sum('acctsessiontime');
                }
                $remaining = self::seconds((int) $v->profile->duration_value, $v->profile->duration_unit) - $used;
                if ($remaining <= 0) {
                    $v->update(['expired_at' => now()]);
                } elseif (isset($timeouts[$v->username]) && $timeouts[$v->username] !== (string) $remaining) {
                    DB::table('radreply')->where('username', $v->username)->where('attribute', 'Session-Timeout')->update(['value' => (string) $remaining]);
                }
            }
        });

        $expired = 0;
        foreach (Voucher::where('status', 'active')->whereNotNull('expired_at')->where('expired_at', '<=', now())->cursor() as $v) {
            $this->retire($v, 'expired');
            $expired++;
        }

        return ['activated' => $activated, 'expired' => $expired];
    }

    /** Hapus/kedaluwarsakan voucher: cabut dari RADIUS, tutup sesi, kick dari hotspot. */
    public function retire(Voucher $voucher, string $status = 'deleted'): void
    {
        DB::transaction(function () use ($voucher, $status) {
            $voucher->update(['status' => $status]);
            DB::table('radcheck')->where('username', $voucher->username)->delete();
            DB::table('radreply')->where('username', $voucher->username)->delete();
            DB::table('radacct')->where('username', $voucher->username)->whereNull('acctstoptime')
                ->update(['acctstoptime' => now(), 'acctterminatecause' => $status === 'expired' ? 'Session-Timeout' : 'Admin-Reset']);
        });

        // Kick dijalankan setelah halaman terkirim: router lambat / tak terjangkau (mis. VPS lewat WireGuard) tidak membuat hapus voucher menggantung.
        if ($router = $voucher->router ?? Router::where('status', 'active')->first()) {
            $this->toKick[$router->id] ??= ['router' => $router, 'users' => []];
            $this->toKick[$router->id]['users'][] = $voucher->username;
            defer(fn () => $this->kickRetired(), 'snet.kick-vouchers')->always();
        }
    }

    /**
     * Keluarkan perangkat yang sedang memakai voucher ini supaya pembelinya bisa login (1 voucher = 1 perangkat).
     * Voucher dan masa berlakunya tidak berubah.
     *
     * @return bool false bila ternyata tidak ada yang sedang online
     *
     * @throws MikrotikException router tidak bisa dihubungi; sesi dibiarkan tercatat apa adanya
     */
    public function kick(Voucher $voucher): bool
    {
        $open = fn () => DB::table('radacct')->where('username', $voucher->username)->whereNull('acctstoptime');
        $nas = $open()->pluck('nasipaddress')->unique();
        $routers = Router::where('status', 'active')->get()
            ->filter(fn (Router $r) => $r->id === $voucher->router_id || $nas->contains($r->ip_address) || $nas->contains(explode('/', (string) $r->nas_ip)[0]));
        if ($routers->isEmpty() && $nas->isNotEmpty()) {
            throw new MikrotikException('Router tempat voucher ini online tidak dikenal.');
        }
        $mine = fn (array $rows) => array_filter($rows, fn ($r) => strcasecmp((string) ($r['user'] ?? ''), $voucher->username) === 0);
        $kicked = 0;
        foreach ($routers as $router) {
            $kicked += $this->mikrotik->with($router, function (MikrotikConnection $api) use ($mine) {
                // Cookie dulu: kalau tidak, perangkat yang dikeluarkan langsung masuk lagi sendiri.
                foreach ($mine($api->comm('/ip/hotspot/cookie/print', ['.proplist' => '.id,user'])) as $c) {
                    $api->comm('/ip/hotspot/cookie/remove', ['.id' => $c['.id']]);
                }
                $active = $mine($api->comm('/ip/hotspot/active/print', ['.proplist' => '.id,user']));
                foreach ($active as $a) {
                    $api->comm('/ip/hotspot/active/remove', ['.id' => $a['.id']]);
                }

                return count($active);
            });
        }
        // Termasuk sesi nyangkut (sudah tidak ada di router) yang membuat login pembeli ditolak.
        $closed = $open()->update(['acctstoptime' => now(), 'acctterminatecause' => 'Admin-Reset']);

        return $kicked + $closed > 0;
    }

    /** Putus sesi semua voucher yang baru dihapus: satu koneksi per router, bukan satu per voucher. */
    private function kickRetired(): void
    {
        [$pending, $this->toKick] = [$this->toKick, []];
        foreach ($pending as ['router' => $router, 'users' => $users]) {
            rescue(fn () => $this->mikrotik->with($router, function (MikrotikConnection $api) use ($users) {
                $users = array_flip(array_map(strtolower(...), $users));
                foreach ($api->comm('/ip/hotspot/active/print', ['.proplist' => '.id,user']) as $s) {
                    if (isset($users[strtolower($s['user'] ?? '')])) {
                        $api->comm('/ip/hotspot/active/remove', ['.id' => $s['.id']]);
                    }
                }
            }), report: false);
        }
    }
}
