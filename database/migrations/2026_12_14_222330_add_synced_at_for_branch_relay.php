<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['users', 'routers', 'profiles', 'splitters', 'odcs', 'odps', 'pppoe_customers', 'vouchers', 'sales_log', 'pppoe_payments', 'penagihan', 'voucher_claims', 'pppoe_settings', 'radacct'];

    /**
     * Waktu baris diterima dari server lain. VPS meneruskan perubahan antar cabang berdasarkan waktu ini,
     * karena updated_at asli dari cabang bisa lebih lama dari cursor cabang lain (data datang terlambat).
     */
    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->timestamp('synced_at')->nullable()->index());
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('synced_at'));
        }
    }
};
