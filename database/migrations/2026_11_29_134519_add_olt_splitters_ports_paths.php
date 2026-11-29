<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Peta jaringan lengkap: server/OLT (jumlah PON) → splitter (1:2, 1:4, …) → ODC/ODP → pelanggan,
 * port ODC/ODP (kolom capacity = jumlah port), dan jalur garis yang bisa diatur (titik belok, JSON [[lat,lng], …]).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('routers', function (Blueprint $t) {
            $t->unsignedTinyInteger('olt_pon_ports')->default(1);
        });

        Schema::create('splitters', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('router_id')->index();
            $t->unsignedTinyInteger('pon_port')->default(1);
            $t->string('name', 100);
            $t->unsignedTinyInteger('ratio')->default(2);
            $t->decimal('latitude', 10, 7);
            $t->decimal('longitude', 10, 7);
            $t->json('path')->nullable();
            $t->string('notes', 255)->nullable();
            $t->timestamps();
        });

        foreach (['odcs', 'odps'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->unsignedBigInteger('splitter_id')->nullable()->index();
                $t->json('path')->nullable();
            });
        }

        Schema::table('pppoe_customers', function (Blueprint $t) {
            $t->json('map_path')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pppoe_customers', fn (Blueprint $t) => $t->dropColumn('map_path'));
        foreach (['odcs', 'odps'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn(['splitter_id', 'path']));
        }
        Schema::dropIfExists('splitters');
        Schema::table('routers', fn (Blueprint $t) => $t->dropColumn('olt_pon_ports'));
    }
};
