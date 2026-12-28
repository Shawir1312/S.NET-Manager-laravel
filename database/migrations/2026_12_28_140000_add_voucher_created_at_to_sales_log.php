<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Waktu voucher dibuat ikut disimpan di penjualan (vouchernya bisa terhapus): "mulai dari 0" hanya menghitung voucher baru. */
    public function up(): void
    {
        Schema::table('sales_log', fn (Blueprint $table) => $table->timestamp('voucher_created_at')->nullable());
        DB::table('sales_log')->whereNotNull('voucher_id')
            ->update(['voucher_created_at' => DB::raw('(select v.created_at from vouchers v where v.id = sales_log.voucher_id)')]);
    }

    public function down(): void
    {
        Schema::table('sales_log', fn (Blueprint $table) => $table->dropColumn('voucher_created_at'));
    }
};
