<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Server cabang (multi-cabang): kunci sinkron sendiri (terenkripsi) & router yang diurus cabang itu saat VPS mati. */
    public function up(): void
    {
        Schema::table('redundant_nodes', function (Blueprint $table) {
            $table->text('secret')->nullable();
            $table->json('router_ids')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('redundant_nodes', fn (Blueprint $table) => $table->dropColumn(['secret', 'router_ids']));
    }
};
