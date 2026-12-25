<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Nama di kwitansi & pesan WA disamakan dengan nama resmi PT. Setelah ini tetap bisa diubah di pengaturan PPPoE. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('pppoe_settings')->where('setting_key', 'company_name')
            ->update(['setting_value' => 'PT NETWORK INOVATIF SOLUTIONS', 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Nama lama tidak disimpan; ubah lewat pengaturan PPPoE.
    }
};
