<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Peta jaringan: server → ODC → ODP → pelanggan. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odcs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('router_id')->index();
            $t->string('name', 100);
            $t->decimal('latitude', 10, 7);
            $t->decimal('longitude', 10, 7);
            $t->unsignedSmallInteger('capacity')->nullable();
            $t->string('notes', 255)->nullable();
            $t->timestamps();
        });

        Schema::table('odps', function (Blueprint $t) {
            $t->unsignedBigInteger('odc_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('odps', fn (Blueprint $t) => $t->dropColumn('odc_id'));
        Schema::dropIfExists('odcs');
    }
};
