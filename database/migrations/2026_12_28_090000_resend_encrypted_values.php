<?php

use App\Services\Settings\SnetSettings;
use App\Services\Sync\Redundancy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Password WiFi, login API router, dan kunci pembayaran yang terlanjur diterima dalam enkripsi server lain tidak terbaca.
 * Kirim ulang sekali; penerima hanya memperbaiki yang tidak terbaca, data lain yang versinya sama dibiarkan.
 */
return new class extends Migration
{
    public function up(): void
    {
        $redundancy = app(Redundancy::class);
        if (! $redundancy->enabled()) {
            return;
        }
        if ($redundancy->role() === 'utama') {
            foreach (['routers', 'pppoe_customers', 'pppoe_settings'] as $table) {
                DB::table($table)->update(['synced_at' => now()]);
            }

            return;
        }
        $settings = app(SnetSettings::class);
        foreach (['push', 'pull'] as $direction) {
            $cursors = json_decode((string) $settings->get('redundant', "sync_{$direction}_cursors", '{}'), true) ?: [];
            unset($cursors['routers'], $cursors['pppoe_customers'], $cursors['_settings']);
            $settings->put('redundant', ["sync_{$direction}_cursors" => json_encode((object) $cursors)]);
        }
    }
};
