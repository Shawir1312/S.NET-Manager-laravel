<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Catatan perangkat yang diblokir di modem: nama perangkat hilang dari modem begitu diblokir. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ont_blocked_clients', function (Blueprint $t) {
            $t->id();
            $t->foreignId('ont_device_id')->constrained()->cascadeOnDelete();
            $t->string('mac', 17);
            $t->string('name', 100)->nullable();
            $t->dateTime('blocked_at');
            $t->dateTime('unblocked_at')->nullable();
            $t->timestamps();
            $t->unique(['ont_device_id', 'mac']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ont_blocked_clients');
    }
};
