<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** HG6145F tidak melaporkan port LAN-nya ke ACS, jadi model yang sudah terdaftar otomatis tercatat tanpa jumlah port. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('ont_capabilities')->whereNull('lan_ports')
            ->whereIn('ont_model_id', DB::table('ont_models')->where('product_class', 'HG6145F')->select('id'))
            ->update(['lan_ports' => 4]);
    }

    public function down(): void {}
};
