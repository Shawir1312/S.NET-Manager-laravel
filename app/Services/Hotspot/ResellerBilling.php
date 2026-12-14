<?php

namespace App\Services\Hotspot;

use App\Models\HotspotProfile;
use App\Models\Penagihan;
use App\Models\Router;
use App\Models\SalesLog;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherClaim;
use Illuminate\Support\Facades\DB;

/**
 * Penagihan reseller voucher: uang setoran dibandingkan voucher yang laku sejak penagihan terakhir.
 * Voucher laku diambil dari sales_log — sumber yang SAMA dengan Laporan Penjualan Hotspot, supaya
 * angka penjualan dan penagihan selalu cocok. Selisih (tekor/lebih) dibawa ke penagihan berikutnya.
 */
class ResellerBilling
{
    /** @return array{last: ?Penagihan, new_vouchers: int, new_value: float, carry: int, actual: int, target_value: float, stock: int} */
    public function summary(Router $router, HotspotProfile $profile, bool $ignorePrevious = false): array
    {
        $last = Penagihan::where('router_id', $router->id)->where('profile_id', $profile->id)->latest('id')->first();
        $carry = match (true) {
            ! $last || $ignorePrevious => 0,
            $last->status_kecocokan === 'tekor' => max(0, $last->voucher_aktual - $last->estimasi_voucher),
            $last->status_kecocokan === 'lebih' => -max(0, $last->estimasi_voucher - $last->voucher_aktual),
            default => 0,
        };
        $sold = SalesLog::where('profile_id', $profile->id)
            ->where(fn ($q) => $q->where('router_id', $router->id)->orWhereNull('router_id'))
            ->when($last, fn ($q) => $q->where('sold_at', '>', $last->created_at));
        [$new, $value] = ($ignorePrevious && ! $last) ? [0, 0.0] : [(clone $sold)->count(), (float) (clone $sold)->sum('price')];
        $actual = max(0, $new + $carry);

        return [
            'last' => $last, 'new_vouchers' => $new, 'new_value' => $value, 'carry' => $carry, 'actual' => $actual,
            'target_value' => $value + $carry * (float) $profile->price,
            // Voucher yang sudah dibuat tapi belum dipakai = stok yang masih dipegang reseller.
            'stock' => Voucher::where('profile_id', $profile->id)->where('status', 'unused')
                ->where(fn ($q) => $q->where('router_id', $router->id)->orWhereNull('router_id'))->count(),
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
            $error = match (true) {
                ! $v => 'Kode voucher tidak ditemukan.',
                $v->profile_id !== $profile->id || ($v->router_id && $v->router_id !== $router->id) => 'Bukan voucher reseller/cabang ini.',
                VoucherClaim::where('voucher_id', $v->id)->where('status', 'disetujui')->exists() => 'Sudah pernah diklaim rusak & disetujui.',
                $v->status === 'unused' => 'Belum pernah dipakai, jadi tidak ditagih (tidak perlu diklaim).',
                default => null,
            };

            return ['kode' => $code, 'voucher_id' => $v?->id, 'error' => $error] + ($error ? [] : ['bukti' => $this->evidence($v)]);
        }, $codes);
    }

    /**
     * Catat penagihan. Voucher rusak yang disetujui dikeluarkan dari tagihan (dan dari laporan penjualan, agar keduanya tetap sama)
     * lalu dicabut dari RADIUS; klaim yang ditolak dicatat beserta buktinya.
     *
     * @param  list<string>  $approved  kode voucher rusak yang disetujui
     * @param  list<string>  $rejected  kode voucher yang klaimnya ditolak
     */
    public function record(Router $router, HotspotProfile $profile, float $amount, User $by, string $notes = '', bool $ignorePrevious = false, array $approved = [], array $rejected = []): Penagihan
    {
        return DB::transaction(function () use ($router, $profile, $amount, $by, $notes, $ignorePrevious, $approved, $rejected) {
            $last = Penagihan::where('router_id', $router->id)->where('profile_id', $profile->id)->latest('id')->first();
            $claims = [];
            $deduct = 0;
            foreach ([['disetujui', $approved], ['ditolak', $rejected]] as [$status, $codes]) {
                foreach ($this->checkClaims($router, $profile, $codes) as $c) {
                    if ($c['error']) {
                        continue;
                    }
                    if ($status === 'disetujui') {
                        $sale = SalesLog::where('voucher_id', $c['voucher_id']);
                        // Penjualan di periode ini cukup dihapus; yang sudah ditagih sebelumnya dikurangkan dari tunggakan.
                        $inWindow = (clone $sale)->when($last, fn ($q) => $q->where('sold_at', '>', $last->created_at))->exists() && ! ($ignorePrevious && ! $last);
                        $deduct += $inWindow ? 0 : 1;
                        $sale->get()->each->delete();
                        app(VoucherService::class)->retire(Voucher::find($c['voucher_id']), 'rusak');
                    }
                    $claims[] = ['voucher_id' => $c['voucher_id'], 'voucher_username' => $c['kode'], 'status' => $status, 'evidence' => $c['bukti']];
                }
            }

            $price = (float) $profile->price;
            $estimate = $price > 0 ? (int) floor($amount / $price) : 0;
            $actual = max(0, $this->summary($router, $profile, $ignorePrevious)['actual'] - $deduct);
            if ($ignorePrevious && $actual === 0) {
                $actual = $estimate;
            }
            $share = $amount * ((float) $profile->reseller_percent / 100);
            $rusak = count(array_filter($claims, fn ($c) => $c['status'] === 'disetujui'));

            $penagihan = Penagihan::create([
                'router_id' => $router->id, 'profile_id' => $profile->id, 'total_pendapatan' => $amount,
                'bagian_reseller' => $share, 'pendapatan_bersih' => $amount - $share,
                'estimasi_voucher' => $estimate, 'voucher_aktual' => $actual, 'voucher_rusak' => $rusak,
                'status_kecocokan' => $estimate === $actual ? 'sesuai' : ($estimate < $actual ? 'tekor' : 'lebih'),
                'catatan' => $notes, 'ditagih_oleh' => $by->id, 'tanggal' => now()->toDateString(),
            ]);
            foreach ($claims as $c) {
                VoucherClaim::create($c + ['penagihan_id' => $penagihan->id, 'router_id' => $router->id, 'profile_id' => $profile->id, 'claimed_by' => $by->id]);
            }

            return $penagihan;
        });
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
