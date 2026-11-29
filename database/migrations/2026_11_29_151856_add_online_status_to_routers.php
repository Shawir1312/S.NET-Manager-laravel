<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Status koneksi nyata router (dicek tiap menit lewat API MikroTik), terpisah dari setelan Aktif/Nonaktif. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('routers', function (Blueprint $t) {
            $t->boolean('is_online')->nullable(); // null = belum pernah dicek
            $t->timestamp('last_checked_at')->nullable();
            $t->string('last_error', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('routers', fn (Blueprint $t) => $t->dropColumn(['is_online', 'last_checked_at', 'last_error']));
    }
};
