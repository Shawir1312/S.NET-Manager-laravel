<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ODC berantai: ODC bisa mengambil jalur dari ODC sebelumnya (ODC-1 → ODC-2 → ODC-3). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('odcs', function (Blueprint $t) {
            $t->unsignedBigInteger('parent_odc_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('odcs', function (Blueprint $t) {
            $t->dropIndex(['parent_odc_id']);
            $t->dropColumn('parent_odc_id');
        });
    }
};
