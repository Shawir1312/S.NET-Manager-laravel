<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Pendapatan bersih per penjualan, dan tekor reseller sebagai catatan rupiah yang terpisah dari tagihan. */
    public function up(): void
    {
        Schema::table('sales_log', function (Blueprint $table) {
            $table->decimal('reseller_percent', 5, 2)->nullable()->after('price');
            $table->index(['profile_id', 'sold_at']);
        });
        Schema::table('penagihan', function (Blueprint $table) {
            // Kosong = penagihan cara lama / tutup buku: tagihan sebelum baris ini dianggap selesai.
            $table->decimal('target_kotor', 15, 2)->nullable();
            $table->decimal('target_bersih', 15, 2)->nullable();
            $table->decimal('bayar_tekor', 15, 2)->default(0);
            $table->decimal('tekor_perubahan', 15, 2)->default(0);
        });

        foreach (DB::table('profiles')->get(['id', 'reseller_percent']) as $profile) {
            DB::table('sales_log')->where('profile_id', $profile->id)->update(['reseller_percent' => $profile->reseller_percent]);
        }

        // Tunggakan voucher dari penagihan terakhir tiap reseller menjadi tekor rupiah.
        $last = DB::table('penagihan')->selectRaw('max(id) as id')->groupBy('router_id', 'profile_id')->pluck('id');
        $rows = DB::table('penagihan as p')->join('profiles as pr', 'pr.id', '=', 'p.profile_id')->whereIn('p.id', $last)->where('p.status_kecocokan', 'tekor')
            ->get(['p.id', 'p.voucher_aktual', 'p.estimasi_voucher', 'pr.price', 'pr.reseller_percent']);
        foreach ($rows as $row) {
            DB::table('penagihan')->where('id', $row->id)->update(['tekor_perubahan' => round(max(0, $row->voucher_aktual - $row->estimasi_voucher) * $row->price * (1 - $row->reseller_percent / 100))]);
        }
    }

    public function down(): void
    {
        Schema::table('sales_log', function (Blueprint $table) {
            $table->dropIndex(['profile_id', 'sold_at']);
            $table->dropColumn('reseller_percent');
        });
        Schema::table('penagihan', fn (Blueprint $table) => $table->dropColumn(['target_kotor', 'target_bersih', 'bayar_tekor', 'tekor_perubahan']));
    }
};
