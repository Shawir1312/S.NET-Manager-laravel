<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Penjualan lama: isi "dijual oleh" dengan petugas pembuat voucher (seperti aplikasi lama). */
    public function up(): void
    {
        DB::table('sales_log')->whereNull('sold_by')->whereNotNull('voucher_id')->orderBy('id')->chunkById(500, function ($rows) {
            $owners = DB::table('vouchers')->whereIn('id', $rows->pluck('voucher_id'))->whereNotNull('generated_by')->pluck('generated_by', 'id');
            foreach ($rows as $row) {
                if (isset($owners[$row->voucher_id])) {
                    DB::table('sales_log')->where('id', $row->id)->update(['sold_by' => $owners[$row->voucher_id]]);
                }
            }
        });
    }

    public function down(): void {}
};
