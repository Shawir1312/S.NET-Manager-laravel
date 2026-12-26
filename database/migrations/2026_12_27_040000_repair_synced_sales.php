<?php

use App\Services\Sync\Redundancy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Samakan penjualan cabang dengan VPS.
 * VPS: kirim ulang voucher & penjualan lama (hasil impor v1 bertanggal lama tidak pernah terkirim ke cabang).
 * Cabang: hapus penjualan yang tercatat dua kali untuk voucher yang sama.
 */
return new class extends Migration
{
    public function up(): void
    {
        $redundancy = app(Redundancy::class);
        if (! $redundancy->enabled()) {
            return;
        }
        if ($redundancy->role() === 'utama') {
            foreach (['profiles', 'vouchers', 'sales_log'] as $table) {
                DB::table($table)->update(['synced_at' => now()]);
            }

            return;
        }

        $kept = $double = [];
        // Baris yang tersambung ke voucher didahulukan supaya itu yang dipertahankan.
        foreach (DB::table('sales_log')->whereNotNull('voucher_username')->orderByRaw('voucher_id is null')->orderBy('id')->get() as $sale) {
            $same = collect($kept[mb_strtolower($sale->voucher_username)] ?? [])->contains(fn ($k) => ($sale->voucher_id !== null && $k->voucher_id === $sale->voucher_id)
                || ($sale->voucher_id === null && abs(Carbon::parse($k->sold_at)->diffInSeconds($sale->sold_at)) <= ($k->voucher_id === null ? 0 : 86400)));
            $same ? $double[] = $sale : $kept[mb_strtolower($sale->voucher_username)][] = $sale;
        }
        if ($double === []) {
            return;
        }
        Storage::disk('local')->put('penjualan-ganda-'.now()->format('Ymd-His').'.json', json_encode($double));
        // Tanpa tombstone: penjualan yang benar di VPS tidak boleh ikut terhapus.
        foreach (array_chunk(array_column($double, 'id'), 500) as $ids) {
            DB::table('sales_log')->whereIn('id', $ids)->delete();
        }
    }
};
