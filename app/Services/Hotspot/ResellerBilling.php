<?php

namespace App\Services\Hotspot;

use App\Models\HotspotProfile;
use App\Models\Penagihan;
use App\Models\Router;
use App\Models\SalesLog;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherClaim;
use App\Services\Settings\SnetSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Penagihan reseller voucher: uang setoran dibandingkan voucher yang laku dan belum ditagih.
 * Voucher laku diambil dari sales_log — sumber yang SAMA dengan Laporan Penjualan Hotspot, supaya
 * angka penjualan dan penagihan selalu cocok. Semua uang di sini bersih (sudah dipotong bagian reseller).
 * Setiap penagihan membuat tagihan kembali 0; kekurangannya dicatat sebagai tekor yang terpisah.
 */
class ResellerBilling
{
    public function __construct(private readonly SnetSettings $settings) {}

    /** Kunci memakai sync_uuid karena ID router berbeda di tiap server; tanpa router = berlaku untuk semua cabang (pengaturan lama). */
    private static function startKey(?Router $router): string
    {
        return 'pendapatan_mulai'.($router ? ':'.$router->sync_uuid : '');
    }

    /** Pendapatan & tagihan cabang hanya dari voucher yang dibuat setelah waktu ini; data sebelumnya tetap tersimpan. */
    public function startedAt(?Router $router): ?CarbonImmutable
    {
        $at = ($router ? $this->settings->get('pppoe', self::startKey($router)) : null) ?? $this->settings->get('pppoe', self::startKey(null));

        return $at ? CarbonImmutable::parse($at) : null;
    }

    public function startFromZero(Router $router, CarbonImmutable $at): void
    {
        if (! $router->sync_uuid) { // sama seperti sinkron: tanpa mengubah updated_at
            $router->sync_uuid = (string) Str::uuid();
            Router::whereKey($router->id)->toBase()->update(['sync_uuid' => $router->sync_uuid]);
        }
        $this->settings->put('pppoe', [self::startKey($router) => $at->toDateTimeString()]);
    }

    /**
     * Buang data sebelum "mulai dari 0" cabangnya. Periode yang seluruhnya sebelum waktu mulai ($until) tetap menampilkan data lama.
     *
     * @template T of \Illuminate\Contracts\Database\Query\Builder
     *
     * @param  T  $query
     * @param  string  $time  kolom / ekspresi SQL yang dibandingkan dengan waktu mulai
     * @return T
     */
    public function sinceStart($query, string $time, string $routerColumn, CarbonImmutable $until)
    {
        foreach ([null, ...Router::all()] as $router) {
            $start = $this->startedAt($router);
            if ($start && $start->lte($until)) {
                $query->where(fn ($q) => ($router ? $q->where($routerColumn, '!=', $router->id)->orWhereNull($routerColumn) : $q->whereNotNull($routerColumn))
                    ->orWhereRaw("{$time} > ?", [$start->toDateTimeString()]));
            }
        }

        return $query;
    }

    /**
     * Tagihan = semua voucher laku dikurangi yang sudah pernah ditagih, bukan "laku setelah jam penagihan":
     * penjualan yang terlambat tiba (sinkron dari server lain) tetap ikut tertagih.
     *
     * @return array{last: ?Penagihan, since: ?CarbonImmutable, vouchers: int, gross: float, target: float, tekor: float, stock: int, old_sold: int, old_stock: int}
     */
    public function summary(Router $router, HotspotProfile $profile): array
    {
        $rows = Penagihan::where('router_id', $router->id)->where('profile_id', $profile->id)->orderBy('created_at')->orderBy('id')->get();
        $start = $since = $this->startedAt($router);
        $current = $since ? $rows->filter(fn (Penagihan $p) => $p->created_at?->gt($since))->values() : $rows;
        $closed = $current->keys()->last(fn (int $i) => $current[$i]->target_bersih === null);
        if ($closed !== null) {
            $current = $current->slice($closed);
            $since = $current->first()->created_at?->toImmutable() ?? $since;
        }
        $billed = $current->whereNotNull('target_bersih');
        $sales = SalesLog::where('profile_id', $profile->id)
            ->where(fn ($q) => $q->where('router_id', $router->id)->orWhereNull('router_id'))
            ->when($since, fn ($q) => $q->where('sold_at', '>', $since));
        // Voucher lama yang baru laku setelah "mulai dari 0" tidak ditagih, hanya ditampilkan.
        $oldSold = $start ? (clone $sales)->whereRaw(SalesLog::MADE_AT.' <= ?', [$start->toDateTimeString()])->count() : 0;
        $sold = $sales->when($start, fn ($q) => $q->whereRaw(SalesLog::MADE_AT.' > ?', [$start->toDateTimeString()]))
            ->selectRaw('count(*) as cnt, coalesce(sum(price), 0) as gross, coalesce(sum('.SalesLog::NET.'), 0) as net')->toBase()->first();

        $unused = Voucher::where('profile_id', $profile->id)->where('status', 'unused')
            ->where(fn ($q) => $q->where('router_id', $router->id)->orWhereNull('router_id'));
        $oldStock = $start ? (clone $unused)->where('created_at', '<=', $start)->count() : 0;

        return [
            // Kunjungan yang hanya membayar tekor bukan penagihan.
            'last' => $rows->last(fn (Penagihan $p) => $p->target_bersih === null || $p->target_bersih > 0 || $p->pendapatan_bersih > 0),
            'since' => $since,
            'vouchers' => max(0, (int) $sold->cnt - (int) $billed->sum('voucher_aktual')),
            'gross' => max(0.0, round($sold->gross - $billed->sum('target_kotor'))),
            'target' => max(0.0, round($sold->net - $billed->sum('target_bersih'))),
            'tekor' => max(0.0, round((float) $current->sum('tekor_perubahan'))),
            // Voucher yang sudah dibuat tapi belum dipakai = stok yang masih dipegang reseller.
            'stock' => $unused->count() - $oldStock,
            'old_sold' => $oldSold,
            'old_stock' => $oldStock,
        ];
    }

    /** Batas "kemungkinan rusak": total pemakaian sangat kecil. */
    public const BROKEN_MAX_SECONDS = 120;

    public const BROKEN_MAX_BYTES = 5 * 1048576;

    /**
     * Bukti pemakaian voucher dari RADIUS: login pertama/terakhir, perangkat (MAC), lama & data terpakai.
     *
     * @return array{sesi: int, login_pertama: ?string, terakhir: ?string, detik: int, bytes: int, perangkat: list<string>, kesimpulan: string}
     */
    public function evidence(Voucher $voucher): array
    {
        $rows = DB::table('radacct')->where('username', $voucher->username)
            ->get(['acctstarttime', 'acctstoptime', 'acctsessiontime', 'acctinputoctets', 'acctoutputoctets', 'callingstationid']);
        $seconds = (int) $rows->sum('acctsessiontime');
        $bytes = (int) $rows->sum(fn ($r) => (int) $r->acctinputoctets + (int) $r->acctoutputoctets);

        return [
            'sesi' => $rows->count(), 'login_pertama' => $rows->min('acctstarttime'), 'terakhir' => $rows->max(fn ($r) => $r->acctstoptime ?? $r->acctstarttime),
            'detik' => $seconds, 'bytes' => $bytes, 'perangkat' => $rows->pluck('callingstationid')->filter()->unique()->values()->all(),
            'kesimpulan' => match (true) {
                $rows->isEmpty() => 'tidak_pernah_login',
                $seconds < self::BROKEN_MAX_SECONDS && $bytes < self::BROKEN_MAX_BYTES => 'kemungkinan_rusak',
                default => 'terbukti_dipakai',
            },
        ];
    }

    /**
     * Cek kode voucher yang diklaim rusak oleh reseller: milik reseller ini?, sudah laku (ditagih)?, sudah pernah diklaim?, bukti pemakaian.
     *
     * @param  list<string>  $codes
     * @return list<array<string, mixed>>
     */
    public function checkClaims(Router $router, HotspotProfile $profile, array $codes): array
    {
        $codes = array_values(array_unique(array_filter(array_map('trim', $codes))));

        return array_map(function (string $code) use ($router, $profile) {
            $v = Voucher::where('username', $code)->first();
            $start = $this->startedAt($router);
            $error = match (true) {
                ! $v => 'Kode voucher tidak ditemukan.',
                $v->profile_id !== $profile->id || ($v->router_id && $v->router_id !== $router->id) => 'Bukan voucher reseller/cabang ini.',
                VoucherClaim::where('voucher_id', $v->id)->where('status', 'disetujui')->exists() => 'Sudah pernah diklaim rusak & disetujui.',
                $start && $v->created_at?->lte($start) => 'Voucher lama (dibuat sebelum mulai dari 0), jadi tidak ditagih.',
                $v->status === 'unused' => 'Belum pernah dipakai, jadi tidak ditagih (tidak perlu diklaim).',
                default => null,
            };

            return ['kode' => $code, 'voucher_id' => $v?->id, 'error' => $error] + ($error ? [] : ['bukti' => $this->evidence($v)]);
        }, $codes);
    }

    /**
     * Catat uang yang diterima dari reseller (setelah bagian reseller). Voucher rusak yang disetujui dikeluarkan dari tagihan
     * (dan dari laporan penjualan, agar keduanya tetap sama) lalu dicabut dari RADIUS; klaim yang ditolak dicatat beserta buktinya.
     *
     * @param  array{target: float, vouchers: int}|null  $shown  tagihan yang dilihat petugas; voucher yang laku setelahnya masuk tagihan berikutnya
     * @param  list<string>  $approved  kode voucher rusak yang disetujui
     * @param  list<string>  $rejected  kode voucher yang klaimnya ditolak
     */
    public function record(Router $router, HotspotProfile $profile, float $received, User $by, string $notes = '', float $tekorPaid = 0, ?array $shown = null, array $approved = [], array $rejected = []): Penagihan
    {
        return DB::transaction(function () use ($router, $profile, $received, $by, $notes, $tekorPaid, $shown, $approved, $rejected) {
            HotspotProfile::whereKey($profile->id)->lockForUpdate()->first(); // dua kiriman bersamaan diproses bergantian
            $before = $this->summary($router, $profile);
            $shown ??= $before;
            if ($before['target'] < $shown['target'] || $before['vouchers'] < $shown['vouchers']) {
                throw ValidationException::withMessages(['uang_diterima' => "Tagihan {$profile->name} sudah berubah (mungkin baru saja ditagih). Periksa lagi angkanya lalu isi ulang."]);
            }
            if ($tekorPaid > $before['tekor']) {
                throw ValidationException::withMessages(['bayar_tekor' => "Tekor {$profile->name} tinggal ".format_price($before['tekor']).'.']);
            }

            $claims = [];
            foreach ([['disetujui', $approved], ['ditolak', $rejected]] as [$status, $codes]) {
                foreach ($this->checkClaims($router, $profile, $codes) as $c) {
                    if ($c['error']) {
                        continue;
                    }
                    if ($status === 'disetujui') {
                        SalesLog::where('voucher_id', $c['voucher_id'])->get()->each->delete();
                        app(VoucherService::class)->retire(Voucher::find($c['voucher_id']), 'rusak');
                    }
                    $claims[] = ['voucher_id' => $c['voucher_id'], 'voucher_username' => $c['kode'], 'status' => $status, 'evidence' => $c['bukti']];
                }
            }
            $rusak = count(array_filter($claims, fn ($c) => $c['status'] === 'disetujui'));

            $now = $rusak ? $this->summary($router, $profile) : $before;
            $target = max(0.0, $shown['target'] - ($before['target'] - $now['target']));
            $vouchers = max(0, $shown['vouchers'] - ($before['vouchers'] - $now['vouchers']));
            $percent = (float) $profile->reseller_percent;
            $ratio = $now['target'] > 0 ? $now['gross'] / $now['target'] : ($percent < 100 ? 100 / (100 - $percent) : 1);
            $gross = round($received * $ratio);
            $price = (float) $profile->price;

            $penagihan = Penagihan::create([
                'router_id' => $router->id, 'profile_id' => $profile->id, 'total_pendapatan' => $gross,
                'bagian_reseller' => $gross - $received, 'pendapatan_bersih' => $received,
                'estimasi_voucher' => $price > 0 ? (int) round($gross / $price) : 0, 'voucher_aktual' => $vouchers, 'voucher_rusak' => $rusak,
                'target_kotor' => $target === $now['target'] ? $now['gross'] : round($target * $ratio), 'target_bersih' => $target,
                // Kurang bayar menambah tekor; bayar tekor & kelebihan menguranginya, paling banyak sampai lunas.
                'bayar_tekor' => $tekorPaid, 'tekor_perubahan' => max(-$before['tekor'], $target - $received - $tekorPaid),
                'status_kecocokan' => $received < $target ? 'tekor' : ($received > $target ? 'lebih' : 'sesuai'),
                'catatan' => $notes, 'ditagih_oleh' => $by->id, 'tanggal' => now()->toDateString(),
            ]);
            foreach ($claims as $c) {
                VoucherClaim::create($c + ['penagihan_id' => $penagihan->id, 'router_id' => $router->id, 'profile_id' => $profile->id, 'claimed_by' => $by->id]);
            }

            return $penagihan;
        });
    }

    public static function describe(Penagihan $p): string
    {
        $parts = array_filter([
            $p->target_bersih > 0 || $p->pendapatan_bersih > 0 ? 'uang diterima '.format_price((float) $p->pendapatan_bersih).' dari '.format_price((float) $p->target_bersih) : null,
            $p->bayar_tekor > 0 ? 'bayar tekor '.format_price((float) $p->bayar_tekor) : null,
            $p->tekor_perubahan > 0 ? 'tekor bertambah '.format_price((float) $p->tekor_perubahan) : null,
            $p->voucher_rusak ? "{$p->voucher_rusak} voucher rusak dikeluarkan" : null,
        ]);

        return implode(', ', $parts) ?: 'tidak ada tagihan';
    }

    /** Tutup buku satu reseller: tagihan & tunggakan dimulai dari 0 lagi (riwayat lama tetap tersimpan). */
    public function closeBook(Router $router, HotspotProfile $profile, User $by, string $reason): Penagihan
    {
        return Penagihan::create([
            'router_id' => $router->id, 'profile_id' => $profile->id, 'total_pendapatan' => 0, 'bagian_reseller' => 0, 'pendapatan_bersih' => 0,
            'estimasi_voucher' => 0, 'voucher_aktual' => 0, 'status_kecocokan' => 'sesuai', 'catatan' => 'TUTUP BUKU: '.$reason,
            'ditagih_oleh' => $by->id, 'tanggal' => now()->toDateString(),
        ]);
    }
}
