<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Klaim voucher rusak dari reseller saat penagihan, beserta bukti pemakaian dari RADIUS. */
    public function up(): void
    {
        Schema::create('voucher_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('penagihan_id')->nullable()->constrained('penagihan')->nullOnDelete();
            $table->unsignedBigInteger('voucher_id')->nullable()->index();
            $table->string('voucher_username', 64);
            $table->foreignId('router_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('profile_id')->nullable();
            $table->string('status', 10); // disetujui | ditolak
            $table->json('evidence')->nullable();
            $table->unsignedBigInteger('claimed_by')->nullable();
            $table->timestamps();
        });
        Schema::table('penagihan', function (Blueprint $table) {
            $table->integer('voucher_rusak')->default(0)->after('voucher_aktual');
        });
    }

    public function down(): void
    {
        Schema::table('penagihan', fn (Blueprint $table) => $table->dropColumn('voucher_rusak'));
        Schema::dropIfExists('voucher_claims');
    }
};
