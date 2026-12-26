<?php

use App\Services\Settings\SnetSettings;
use App\Services\Sync\Redundancy;
use App\Services\Sync\SyncService;
use Illuminate\Database\Migrations\Migration;

/**
 * Cabang mengambil ulang semua tabel dari VPS supaya relasi yang putus tersambung lagi
 * (penjualan tanpa profil membuat laporan & penagihan terpecah). Data yang lebih baru di cabang tidak ditimpa.
 */
return new class extends Migration
{
    public function up(): void
    {
        $redundancy = app(Redundancy::class);
        if (! $redundancy->enabled() || $redundancy->role() !== 'cadangan') {
            return;
        }
        $settings = app(SnetSettings::class);
        $cursors = json_decode((string) $settings->get('redundant', 'sync_pull_cursors', '{}'), true) ?: [];
        // Sesi RADIUS, penghapusan & pengaturan tetap dilanjutkan dari posisi terakhir.
        $settings->put('redundant', ['sync_pull_cursors' => json_encode((object) array_diff_key($cursors, SyncService::TABLES))]);
    }
};
