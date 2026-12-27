<?php

use App\Models\GenieAcsSetting;
use App\Models\RedundantLog;
use App\Models\Router;
use App\Services\Ai\AiNews;
use App\Services\GenieACS\Exceptions\GenieACSException;
use App\Services\GenieACS\GenieACSService;
use App\Services\Hotspot\VoucherService;
use App\Services\Mikrotik\RouterHealth;
use App\Services\Mikrotik\RouterosAPI;
use App\Services\Network\OntRemoteService;
use App\Services\ONT\OntLookupService;
use App\Services\Pppoe\BillingService;
use App\Services\Pppoe\CustomerService;
use App\Services\Settings\BackupService;
use App\Services\Sync\Redundancy;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('ont:sync', function () {
    // S.NET: semua server GenieACS aktif, ONT dicatat milik server masing-masing.
    $failed = 0;
    foreach (GenieAcsSetting::where('is_active', true)->get() as $server) {
        GenieACSService::use($server);
        try {
            $r = app(OntLookupService::class)->syncAll();
            $this->info("{$server->name}: {$r['synced']} ONT disinkronkan.");
        } catch (GenieACSException $e) {
            $this->error("{$server->name}: {$e->getMessage()}");
            $failed++;
        }
    }

    return $failed ? 1 : 0;
})->purpose('Sinkronkan daftar ONT dari GenieACS ke database aplikasi');

// Jalankan lewat cron: * * * * * php artisan schedule:run
Schedule::command('ont:sync')->everyFifteenMinutes()->withoutOverlapping();

Artisan::command('ont:status', function () {
    foreach (GenieAcsSetting::where('is_active', true)->get() as $server) {
        GenieACSService::use($server);
        try {
            $this->info("{$server->name}: status ".count(app(OntLookupService::class)->refreshStatuses()).' ONT diperbarui.');
        } catch (GenieACSException $e) {
            $this->error("{$server->name}: {$e->getMessage()}");
        }
    }
})->purpose('Perbarui status online ONT (inform terakhir) dari GenieACS — ringan, tiap menit');

Schedule::command('ont:status')->everyMinute()->withoutOverlapping();

// ---- S.NET (pengganti cron/*.php lama) ----

Artisan::command('snet:auto-isolir', function (BillingService $billing, Redundancy $redundancy) {
    if (! $redundancy->runsAutoIsolir()) {
        $this->line('Auto-isolir hanya dijalankan server utama (VPS).');

        return;
    }
    $r = $billing->runAutoIsolir();
    $this->info("Diisolir: {$r['isolated']} | Dibuka isolirnya: {$r['reactivated']}");
})->purpose('Isolir pelanggan PPPoE yang menunggak & buka isolir yang sudah lunas');

Artisan::command('snet:reminders', function (BillingService $billing, Redundancy $redundancy) {
    $r = $billing->sendReminders(null, $redundancy->dutyRouterIds());
    $this->info("Pengingat terkirim: H-3 {$r['reminder_h3']} | H-1 {$r['reminder_h1']} | H-0 {$r['reminder_h0']}");
})->purpose('Kirim pengingat tagihan WhatsApp H-3, H-1 dan hari H');

// Server redundan: hanya VPS yang mengisolir. Pengingat WA diambil alih cabang saat VPS mati.
Artisan::command('snet:retry-status', function (CustomerService $customers) {
    $r = $customers->retryFailedStatus();
    $this->info("Status pelanggan diterapkan ke MikroTik: {$r['done']} | masih gagal: {$r['failed']}");
})->purpose('Ulangi isolir / buka isolir yang gagal karena router sedang putus');

Schedule::command('snet:retry-status')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('snet:auto-isolir')->hourly()->withoutOverlapping()->when(fn () => app(Redundancy::class)->runsAutoIsolir());
Schedule::command('snet:reminders')->dailyAt('08:00')->withoutOverlapping()->when(fn () => app(Redundancy::class)->runsDuties());

Artisan::command('snet:sync {--full : Kirim & ambil semua data dari awal (pertama kali)}', function (Redundancy $redundancy) {
    if (! $redundancy->enabled() || $redundancy->role() !== 'cadangan') {
        $this->line('Sinkron tidak aktif di server ini (hanya dijalankan server cadangan).');

        return 0;
    }
    $s = $redundancy->run((bool) $this->option('full'));
    if ($s['busy']) {
        $this->line('Sinkron lain masih berjalan.');

        return 0;
    }
    $this->info("Kirim {$s['pushed']}, terima {$s['pulled']} (diterapkan {$s['applied']}, dihapus {$s['deleted']}), gagal ".count($s['errors']).'.');
    foreach (array_slice($s['errors'], 0, 10) as $e) {
        $this->warn($e);
    }

    return 0;
})->purpose('Sinkron dua arah dengan server utama (dijalankan di server cadangan)');

// Log berhasil bertambah hampir tiap menit; yang gagal & konflik tetap disimpan.
Schedule::call(fn () => RedundantLog::where('status', 'success')->where('created_at', '<', now()->subDays(30))->delete())->daily()->name('snet.sync-log-cleanup');

Artisan::command('snet:sync-cek', function (Redundancy $redundancy) {
    if (! $redundancy->enabled() || $redundancy->role() !== 'cadangan') {
        $this->line('Jalankan di server cabang (cadangan).');

        return 0;
    }
    $rows = $redundancy->compare();
    $this->table(['Tabel', 'Cabang', 'VPS', 'Kurang di cabang', 'Kurang di VPS', 'Beda isi'], collect($rows)->map(fn (array $r, string $table) => [$table, ...array_values($r)])->all());
    $problems = collect($rows)->sum(fn (array $r) => $r['missing_here'] + $r['missing_there'] + $r['different']);
    $problems === 0 ? $this->info('Database cabang sama dengan VPS.') : $this->warn("{$problems} baris belum sama.");

    return $problems === 0 ? 0 : 1;
})->purpose('Bandingkan isi database cabang dengan VPS (hanya membaca)');

Schedule::command('snet:sync')->everyMinute()->withoutOverlapping(15)->when(fn () => app(Redundancy::class)->enabled() && app(Redundancy::class)->role() === 'cadangan');

Artisan::command('snet:vouchers-expire', function (VoucherService $vouchers) {
    $r = $vouchers->expire();
    $this->info("Voucher baru aktif: {$r['activated']} | kedaluwarsa: {$r['expired']}");
})->purpose('Aktifkan voucher yang mulai dipakai & kedaluwarsakan yang habis masa berlakunya');

Schedule::command('snet:vouchers-expire')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('snet:ont-remote-cleanup', function (OntRemoteService $remotes) {
    $this->info('Remote kedaluwarsa ditutup: '.$remotes->cleanupExpired());
})->purpose('Tutup port-forward remote ONT yang sudah lewat 15 menit');

Schedule::command('snet:ont-remote-cleanup')->everyMinute()->withoutOverlapping();

Artisan::command('snet:routers-check', function (RouterHealth $health) {
    $routers = Router::where('status', 'active')->get();
    $online = $routers->filter(fn (Router $r) => $health->check($r))->count();
    $this->info("Router online: {$online}/{$routers->count()}");
})->purpose('Cek koneksi API tiap router aktif (status Online/Offline di dashboard & daftar router)');

Schedule::command('snet:routers-check')->everyMinute()->withoutOverlapping();

Artisan::command('snet:mikrotik-check {router? : id router (kosong = semua)}', function (?string $router = null) {
    // Diagnosa API MikroTik: tampilkan jawaban mentah perintah daftar, untuk kasus "terhubung tapi daftar kosong".
    foreach (Router::when($router, fn ($q) => $q->whereKey($router))->orderBy('id')->get() as $r) {
        $this->line("== #{$r->id} {$r->name} ({$r->ip_address}:{$r->api_port}, user API: {$r->api_user})");
        $api = new RouterosAPI;
        $api->timeout = 5;
        $api->attempts = 1;
        if (! $api->connect($r->ip_address, $r->api_user, (string) $r->api_password, (int) $r->api_port)) {
            $this->error("   Gagal login API: {$api->error_str} ({$api->error_no})");

            continue;
        }
        foreach (['/system/identity/print', '/system/resource/print', '/user/group/print', '/ppp/profile/print', '/ppp/active/print', '/ip/hotspot/active/print'] as $cmd) {
            $api->write($cmd);
            $raw = $api->read(false);
            $records = collect($raw)->filter(fn ($w) => $w === '!re')->count();
            $trap = collect($raw)->first(fn ($w) => str_starts_with((string) $w, '=message='));
            $this->line(sprintf('   %-26s %3d baris%s', $cmd, $records, $trap ? ' · TRAP '.substr($trap, 9) : ''));
            if ($cmd === '/system/resource/print') {
                $this->line('      versi: '.(collect($raw)->first(fn ($w) => str_starts_with((string) $w, '=version=')) ?? '?'));
            }
            if (in_array($cmd, ['/ppp/profile/print', '/user/group/print'], true)) {
                $this->line('      '.collect($raw)->filter(fn ($w) => str_starts_with((string) $w, '=name=') || str_starts_with((string) $w, '=policy='))->take(12)->implode('  '));
            }
            if ($records === 0) {
                $this->line('      mentah: '.collect($raw)->take(8)->implode(' | '));
            }
        }
        $api->disconnect();
    }
})->purpose('Diagnosa API MikroTik: login, versi, hak akses, dan jumlah profil/sesi yang terbaca');

Artisan::command('snet:ai-news', function (AiNews $news) {
    $this->info('Pengumuman pembaruan AI terkirim ke '.$news->send().' grup.');
})->purpose('Umumkan kemampuan baru asisten AI ke grup pelanggan rumahan dan reseller (sekali per grup)');

Schedule::command('snet:ai-news')->everyTenMinutes()->between('8:00', '20:00')->withoutOverlapping();

Artisan::command('snet:backup', function (BackupService $backups) {
    $this->info('Backup dibuat: '.$backups->create());
})->purpose('Backup database (simpan 14 terakhir)');

Schedule::command('snet:backup')->dailyAt('02:00')->withoutOverlapping();
