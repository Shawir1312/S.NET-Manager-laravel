<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\PppoeCustomer;
use App\Models\Router;
use App\Services\Radius\RadiusSync;
use App\Services\Settings\BackupService;
use App\Services\Settings\SnetSettings;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Gabungkan data S.NET lama (koneksi `legacy`) ke database ini.
 *
 * - Baris dicocokkan lewat kunci alami (username voucher, IP router, …), bukan ID. ID lama dipakai bila masih
 *   kosong, selain itu diberi ID baru dan semua relasinya ikut disesuaikan, jadi data v2 tidak tertimpa.
 * - WireGuard & server redundan tidak diimpor: kunci, IP, dan jalur LAN-nya milik VPS lama, dan bisa merebut
 *   jalur tunnel yang sudah jalan di server ini.
 * - Semua dalam satu transaksi: gagal di tengah = tidak ada yang berubah. Aman diulang.
 */
class SnetImport extends Command
{
    protected $signature = 'snet:import {--source=legacy : Nama koneksi DB lama} {--dry-run : Uji coba, tidak ada yang disimpan} {--skip-acct : Lewati radacct (sisa waktu voucher aktif akan terhitung ulang dari awal)}';

    protected $description = 'Impor data S.NET Manager lama (PHP native) ke aplikasi Laravel';

    private const VOUCHER_RANK = ['unused' => 0, 'active' => 1, 'expired' => 2];

    private Connection $src;

    /** @var array<string, array<int, int>> tabel lama => [id lama => id baru] */
    private array $map = [];

    /** @var list<int> */
    private array $newUsers = [];

    /** @var list<int> id pelanggan yang barisnya baru / diperbarui */
    private array $changedCustomers = [];

    /** @var list<list<string>> */
    private array $summary = [];

    public function handle(BackupService $backups): int
    {
        $this->src = DB::connection($this->option('source'));
        if (! $this->exists('admins')) {
            $this->error('Koneksi "'.$this->option('source').'" bukan database S.NET lama (tabel admins tidak ada). Cek LEGACY_DB_* di .env.');

            return self::FAILURE;
        }
        // File backup v1 berurutan abjad; wg_settings tabel terakhir. Tidak ada = proses import file .sql berhenti di tengah.
        $missing = array_filter(['penagihan', 'pppoe_customers', 'profiles', 'radcheck', 'routers', 'sales_log', 'vouchers', 'wg_settings'], fn ($t) => ! $this->exists($t));
        if ($missing) {
            $this->error('Database S.NET lama belum termuat lengkap, tabel tidak ada: '.implode(', ', $missing).'.');
            $this->line('Biasanya file .sql berhenti di "Unknown collation utf8mb4_0900_ai_ci". Muat ulang ke database lama (bukan database aplikasi ini):');
            $this->line("  sed 's/utf8mb4_0900_ai_ci/utf8mb4_general_ci/g' /root/v1.sql | mysql -u USER_LAMA -p DATABASE_LAMA");

            return self::FAILURE;
        }
        $this->line('Zona waktu aplikasi: '.config('app.timezone').' (harus sama dengan server lama).');
        $dry = (bool) $this->option('dry-run');
        if (! $dry && ! app()->runningUnitTests()) {
            $this->line('Backup database sebelum impor: '.$backups->create());
        }

        DB::beginTransaction();
        try {
            $this->import();
            $dry ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('Impor dibatalkan, tidak ada data yang berubah: '.Str::limit($e->getMessage(), 500));

            return self::FAILURE;
        }

        $this->table(['Data', 'v1', 'Baru', 'Diperbarui', 'Dilewati (sudah ada / dobel)'], $this->summary);
        $this->info($dry ? 'Uji coba selesai, tidak ada yang disimpan.' : 'Impor selesai. Jalankan ulang FreeRADIUS agar daftar router terbaru dibaca.');

        return self::SUCCESS;
    }

    private function import(): void
    {
        $this->importUsers();
        $this->importGenieServers();
        $this->importSettings();

        $nasIp = $this->exists('nas') ? $this->src->table('nas')->pluck('nasname', 'id') : collect();
        // Router sama bila IP-nya sama, atau namanya sama (IP boleh beda per server).
        $nameByIp = DB::table('routers')->pluck('name', 'ip_address');
        $new = $this->merge('routers', fn ($r) => [
            'genie_acs_setting_id' => $this->ref('genie_config', $r['genie_server_id'] ?? null),
            'api_password' => $this->enc($r['api_password'] ?? null), 'nas_id' => null,
            // v1 menyimpan 0.0.0.0/0 di router dan IP asli di tabel nas; v2 menulis nas dari kolom ini.
            'nas_ip' => ($r['nas_ip'] ?? '0.0.0.0/0') !== '0.0.0.0/0' ? $r['nas_ip'] : ($nasIp[$r['nas_id'] ?? 0] ?? $r['ip_address']),
        ] + $r, fn ($r) => $nameByIp[$r['ip_address']] ?? $r['name']);
        Router::whereIn('id', $new)->get()->each->syncNas();
        $this->mapRouterAccess();

        // Nilai v1 dipakai kecuali barisnya sudah diedit di v2.
        $unlessEdited = fn ($r, $legacy) => $legacy ? 1 : ($r['updated_at'] > $r['created_at'] ? 2 : 0);
        $newest = fn ($r) => (string) ($r['updated_at'] ?? '');

        $this->merge('profiles', fn ($r) => ['router_id' => $this->ref('routers', $r['router_id'])] + $r, fn ($r) => $r['name'].'|'.$r['router_id'], $unlessEdited);
        $this->merge('vouchers', fn ($r) => ['profile_id' => $this->ref('profiles', $r['profile_id']), 'router_id' => $this->ref('routers', $r['router_id']),
            'generated_by' => $this->ref('admins', $r['generated_by'])] + $r, fn ($r) => $r['username'], fn ($r) => self::VOUCHER_RANK[$r['status']] ?? 3);
        $this->importSales();
        $this->merge('penagihan', fn ($r) => ['router_id' => $this->ref('routers', $r['router_id']), 'profile_id' => $this->ref('profiles', $r['profile_id']),
            'ditagih_oleh' => $this->ref('admins', $r['ditagih_oleh']) ?? 0] + $r,
            fn ($r) => implode('|', [$r['router_id'], $r['profile_id'], substr((string) $r['tanggal'], 0, 10), (float) $r['total_pendapatan'], $r['created_at']]));

        $this->changedCustomers = $this->merge('pppoe_customers', fn ($r) => $this->customer($r), fn ($r) => $r['router_id'].'|'.$r['pppoe_username'], $newest);
        $this->merge('pppoe_payments', fn ($r) => ['customer_id' => $this->ref('pppoe_customers', $r['customer_id']), 'created_by' => $this->ref('admins', $r['created_by'] ?? null),
            'created_at' => $r['paid_at'] ?? now()] + $r,
            fn ($r) => ($r['midtrans_order_id'] ?? '') ?: implode('|', [$r['customer_id'], $r['period_month'], $r['period_year'], $r['paid_at']]),
            fn ($r) => $r['midtrans_status'] === 'paid' ? 1 : 0);
        $this->merge('pppoe_bandwidth_snapshots', fn ($r) => ['router_id' => $this->ref('routers', $r['router_id'])] + $r,
            fn ($r) => implode('|', [$r['router_id'], $r['username'], $r['month_year']]), $newest);

        $this->merge('wa_templates', fn ($r) => $r, fn ($r) => $r['code'], $unlessEdited);
        $this->merge('wa_logs', fn ($r) => ['customer_id' => $this->ref('pppoe_customers', $r['customer_id'])] + $r, fn ($r) => implode('|', [$r['phone'], $r['message_type'], $r['created_at'], md5($r['message_text'])]));
        $this->merge('wa_inbox', fn ($r) => ['customer_id' => $this->ref('pppoe_customers', $r['customer_id'])] + $r, fn ($r) => implode('|', [$r['sender_phone'], $r['message_id'], $r['created_at']]));
        $this->merge('announcements', fn ($r) => ['created_by' => $this->ref('admins', $r['created_by'] ?? null)] + $r, fn ($r) => $r['title'].'|'.$r['created_at']);

        $this->importRadius();
        $this->importAudit();
    }

    private function exists(string $table): bool
    {
        return $this->src->getSchemaBuilder()->hasTable($table);
    }

    private static function uuidFor(string $table, int $id): string
    {
        $h = md5("snet-v1:{$table}:{$id}");

        return sprintf('%s-%s-5%s-a%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3), substr($h, 17, 3), substr($h, 20, 12));
    }

    /** Kemajuan: tanpa ini impor besar di VPS lambat terlihat seperti macet. */
    private function progress(string $table, int $done = 0): void
    {
        if ($done % 10000 === 0) {
            $this->line('  ['.now()->format('H:i:s')."] {$table}".($done ? ': '.number_format($done, 0, ',', '.') : ' …'));
        }
    }

    private function enc(?string $v): ?string
    {
        return $v === null || $v === '' ? null : Crypt::encryptString($v);
    }

    private function ref(string $table, mixed $legacyId): ?int
    {
        return $this->map[$table][(int) $legacyId] ?? null;
    }

    private function lazy(string $table): iterable
    {
        return $this->src->table($table)->orderBy('id')->lazyById(1000)->map(fn ($r) => (array) $r);
    }

    /**
     * Gabungkan satu tabel. $key = kunci alami (dihitung dari baris yang relasinya sudah ID baru).
     * Baris yang sudah ada hanya diperbarui bila $rank baris v1 lebih tinggi; tanpa $rank dibiarkan.
     *
     * @return list<int> ID (baru) dari baris yang ditambah / diperbarui
     */
    private function merge(string $table, callable $map, callable $key, ?callable $rank = null, ?callable $skip = null): array
    {
        $this->map[$table] = [];
        if (! $this->exists($table)) {
            return [];
        }
        $this->progress($table);
        // Perbandingan unik MySQL tidak membedakan huruf besar/kecil.
        $keyOf = fn (array $r) => mb_strtolower((string) $key($r));
        $existing = $used = [];
        foreach (DB::table($table)->orderBy('id')->lazyById(1000) as $row) {
            $row = (array) $row;
            $used[$row['id']] = true;
            $existing[$keyOf($row)] ??= [(int) $row['id'], $rank ? $rank($row, false) : null];
        }
        $next = max($used ? max(array_keys($used)) : 0, (int) $this->src->table($table)->max('id')) + 1;
        $columns = array_flip(Schema::getColumnListing($table));
        $batch = $changed = [];
        $count = ['new' => 0, 'updated' => 0, 'same' => 0];

        foreach ($this->lazy($table) as $legacy) {
            $this->progress($table, array_sum($count) + 1);
            if ($skip && $skip($legacy)) {
                $count['same']++;

                continue;
            }
            $row = $map($legacy);
            $row['updated_at'] ??= $row['created_at'] ?? $row['sold_at'] ?? now();
            $row['created_at'] ??= $row['sold_at'] ?? $row['updated_at'];
            $k = $keyOf($row);
            if (isset($existing[$k])) {
                [$id, $current] = $existing[$k];
                $values = array_diff_key(array_intersect_key($row, $columns), ['id' => 1, 'created_at' => 1, 'updated_at' => 1]);
                // Nilai sama tidak ditulis ulang, agar tidak dianggap "sudah diedit di v2" pada impor berikutnya.
                if ($rank && $rank($row, true) > $current && array_diff_assoc($values, (array) DB::table($table)->find($id)) !== []) {
                    // updated_at = sekarang supaya sinkron meneruskannya ke server cabang.
                    DB::table($table)->where('id', $id)->update(['updated_at' => now()] + $values);
                    $changed[] = $id;
                    $count['updated']++;
                } else {
                    $count['same']++;
                }
            } else {
                $id = isset($used[$legacy['id']]) ? $next++ : (int) $legacy['id'];
                $used[$id] = true;
                $existing[$k] = [$id, $rank ? $rank($row, true) : null];
                // synced_at: tanpa ini baris bertanggal lama dianggap sudah pernah dikirim dan tidak sampai ke cabang.
                // UUID dari ID v1: server lain yang mengimpor database yang sama mendapat UUID yang sama.
                $batch[] = array_intersect_key(['id' => $id, 'sync_uuid' => self::uuidFor($table, (int) $legacy['id']), 'synced_at' => now()] + $row, $columns);
                $changed[] = $id;
                $count['new']++;
                if (count($batch) >= 500) {
                    DB::table($table)->insert($batch);
                    $batch = [];
                }
            }
            $this->map[$table][(int) $legacy['id']] = $id;
        }
        $batch && DB::table($table)->insert($batch);
        $this->summary[] = [$table, array_sum($count), $count['new'], $count['updated'], $count['same']];

        return $changed;
    }

    private function importUsers(): void
    {
        $new = 0;
        foreach ($this->src->table('admins')->get() as $a) {
            // Akun yang sudah ada di v2 (password, peran) tidak diubah.
            $id = DB::table('users')->where('username', $a->username)->value('id');
            if (! $id) {
                $id = DB::table('users')->insertGetId([
                    'username' => $a->username, 'email' => Str::slug($a->username).'@snet.local', 'name' => $a->full_name ?: $a->username,
                    // Hash bcrypt PHP (password_hash) langsung kompatibel dengan Laravel.
                    'password' => str_starts_with((string) $a->password, '$2y$') ? $a->password : Hash::make((string) $a->password),
                    'role' => $a->role === 'superadmin' ? Role::Admin->value : Role::Teknisi->value,
                    'is_active' => (bool) $a->is_active, 'router_access' => $a->router_access ?? null,
                    'created_at' => $a->created_at ?? now(), 'updated_at' => now(),
                ]);
                $this->newUsers[] = $id;
                $new++;
            }
            $this->map['admins'][(int) $a->id] = (int) $id;
        }
        $this->summary[] = ['admins → users', count($this->map['admins'] ?? []), $new, 0, count($this->map['admins'] ?? []) - $new];
    }

    /** Hak akses router user baru memakai ID router lama → ganti ke ID baru. */
    private function mapRouterAccess(): void
    {
        foreach (DB::table('users')->whereIn('id', $this->newUsers)->whereNotNull('router_access')->pluck('router_access', 'id') as $id => $json) {
            $ids = collect(json_decode($json, true) ?: [])->map(fn ($r) => $this->ref('routers', $r))->filter()->values();
            DB::table('users')->where('id', $id)->update(['router_access' => $ids->toJson()]);
        }
    }

    private function importGenieServers(): void
    {
        $hasServer = DB::table('genieacs_settings')->exists();
        foreach ($this->exists('genie_config') ? $this->src->table('genie_config')->get() : [] as $g) {
            $url = rtrim((string) $g->url, '/');
            $id = DB::table('genieacs_settings')->where('nbi_url', $url)->value('id');
            if (! $id && ! $hasServer) {
                $id = DB::table('genieacs_settings')->insertGetId(['name' => $g->name ?: 'GenieACS', 'nbi_url' => $url, 'username' => $this->enc($g->username), 'password' => $this->enc($g->password),
                    'is_active' => (bool) $g->is_active, 'connect_timeout' => 5, 'request_timeout' => 30, 'connection_request_timeout' => 10, 'verify_tls' => false, 'created_at' => now(), 'updated_at' => now()]);
            }
            if ($id) {
                $this->map['genie_config'][(int) $g->id] = (int) $id;
            }
        }
    }

    /** Pengaturan v2 yang sudah diisi tetap dipakai; v1 hanya mengisi yang kosong. */
    private function importSettings(): void
    {
        $settings = app(SnetSettings::class);
        if ($this->exists('pppoe_settings')) {
            $legacy = $this->src->table('pppoe_settings')->pluck('setting_value', 'setting_key');
            $fill = $legacy->filter(fn ($v, $k) => filled($v) && blank($settings->get('pppoe', $k)));
            $settings->put('pppoe', $fill->all());
            $this->summary[] = ['pppoe_settings', $legacy->count(), $fill->count(), 0, $legacy->count() - $fill->count()];
        }
        if ($this->exists('wa_config') && ! DB::table('wa_config')->exists()) {
            foreach ($this->src->table('wa_config')->get() as $w) {
                DB::table('wa_config')->insert(['provider' => $w->provider, 'api_url' => $w->api_url, 'api_token' => $this->enc($w->api_token), 'device_id' => (string) $w->device_id,
                    'is_active' => (bool) $w->is_active, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    private function importSales(): void
    {
        if (! $this->exists('sales_log')) {
            return;
        }
        $owner = DB::table('vouchers')->whereNotNull('generated_by')->pluck('generated_by', 'id')->all();
        $vouchers = DB::table('vouchers')->pluck('status', 'id')->all();
        // Satu voucher = satu penjualan; voucher yang sudah dihapus di v1 dikenali dari username + waktu jual.
        $this->merge('sales_log', function ($r) use ($owner) {
            $voucher = $this->ref('vouchers', $r['voucher_id']);

            return ['voucher_id' => $voucher, 'profile_id' => $this->ref('profiles', $r['profile_id']), 'router_id' => $this->ref('routers', $r['router_id']),
                'sold_by' => $this->ref('admins', $r['sold_by']) ?? $owner[$voucher] ?? null] + $r;
        }, fn ($r) => isset($vouchers[$r['voucher_id']]) ? 'v'.$r['voucher_id'] : $r['voucher_username'].'|'.$r['sold_at'],
            // Voucher yang di v2 sudah dinyatakan rusak: penjualannya memang dihapus, jangan dimunculkan lagi.
            skip: fn ($r) => ($vouchers[$this->ref('vouchers', $r['voucher_id'])] ?? null) === 'rusak');
        foreach (DB::table('profiles')->get(['id', 'reseller_percent']) as $profile) {
            DB::table('sales_log')->where('profile_id', $profile->id)->whereNull('reseller_percent')->update(['reseller_percent' => $profile->reseller_percent]);
        }
        DB::table('sales_log')->whereNull('voucher_created_at')->whereNotNull('voucher_id')
            ->update(['voucher_created_at' => DB::raw('(select v.created_at from vouchers v where v.id = sales_log.voucher_id)')]);
        // Sisa impor versi lama: tanpa updated_at penjualan tidak pernah terkirim ke server cabang.
        DB::table('sales_log')->whereNull('updated_at')->update(['created_at' => DB::raw('sold_at'), 'updated_at' => DB::raw('sold_at')]);
    }

    /** @param  array<string, mixed>  $r */
    private function customer(array $r): array
    {
        $hash = (string) ($r['portal_password'] ?? '');
        $plain = (string) ($r['portal_password_plain'] ?? '');
        $sn = strtoupper(trim((string) ($r['ont_sn'] ?? '')));

        return [
            'router_id' => $this->ref('routers', $r['router_id']),
            'portal_username' => ($r['portal_username'] ?? '') ?: null,
            'portal_password' => str_starts_with($hash, '$2y$') ? $hash : (($plain ?: $hash) !== '' ? Hash::make($plain ?: $hash) : null),
            'ont_wifi_pass' => $this->enc($r['ont_wifi_pass'] ?? null),
            'ont_sn' => $sn === '0' ? '' : $sn,
            'created_by' => $this->ref('admins', $r['created_by'] ?? null),
        ] + $r;
    }

    private function importRadius(): void
    {
        // Pelanggan: atribut ditulis ulang dari data pelanggan (radusergroup v1 tidak selalu cocok dengan statusnya).
        foreach (PppoeCustomer::whereIn('id', $this->changedCustomers)->get() as $c) {
            $password = $this->exists('radcheck') ? $this->src->table('radcheck')->where('username', $c->pppoe_username)->where('attribute', 'Cleartext-Password')->value('value') : null;
            app(RadiusSync::class)->syncCustomer($c, $password);
        }
        // Voucher: salin atribut v1 untuk yang masih berlaku dan belum ada di v2; yang sudah selesai dicabut.
        $valid = DB::table('vouchers')->whereIn('status', ['unused', 'active'])->pluck('username')->mapWithKeys(fn ($u) => [mb_strtolower($u) => true])->all();
        foreach (['radcheck', 'radreply'] as $table) {
            $this->progress($table);
            foreach (DB::table('vouchers')->whereNotIn('status', ['unused', 'active'])->orderBy('id')->select('id', 'username')->lazyById(1000)->chunk(1000) as $chunk) {
                DB::table($table)->whereIn('username', $chunk->pluck('username'))->delete();
            }
            if (! $this->exists($table)) {
                continue;
            }
            $have = DB::table($table)->distinct()->pluck('username')->mapWithKeys(fn ($u) => [mb_strtolower($u) => true])->all();
            $seen = $batch = [];
            $total = $new = 0;
            foreach ($this->lazy($table) as $r) {
                $this->progress($table, ++$total);
                $u = mb_strtolower($r['username']);
                // v1 menyimpan sebagian atribut dobel (nilai sama).
                if (! isset($valid[$u]) || isset($have[$u]) || isset($seen[$u.'|'.$r['attribute']])) {
                    continue;
                }
                $seen[$u.'|'.$r['attribute']] = true;
                $batch[] = collect($r)->except('id')->all();
                $new++;
                if (count($batch) >= 500) {
                    DB::table($table)->insert($batch);
                    $batch = [];
                }
            }
            $batch && DB::table($table)->insert($batch);
            $this->summary[] = [$table, $total, $new, 0, $total - $new];
        }
        // Tabel yang tidak diolah aplikasi: disalin hanya bila di sini masih kosong.
        foreach (['radgroupcheck', 'radgroupreply', 'radpostauth'] as $table) {
            if ($this->exists($table) && ! DB::table($table)->exists()) {
                $this->progress($table);
                foreach ($this->lazy($table)->chunk(1000) as $chunk) {
                    DB::table($table)->insert($chunk->values()->all());
                }
            }
        }
        if ($this->exists('radacct') && ! $this->option('skip-acct')) {
            $this->importSessions();
        }
    }

    private function importSessions(): void
    {
        $columns = array_flip(array_diff(Schema::getColumnListing('radacct'), ['radacctid']));
        $total = $new = $closed = 0;
        // IP router bisa berbeda di VPS ini (tunnel lain): riwayat sesi ikut IP router yang baru agar laporan per cabang tetap cocok.
        $nasMap = [];
        $here = DB::table('routers')->get(['id', 'ip_address', 'nas_ip'])->keyBy('id');
        foreach ($this->exists('routers') ? $this->src->table('routers')->pluck('ip_address', 'id') : [] as $id => $ip) {
            $router = $here[$this->ref('routers', $id)];
            $nas = explode('/', (string) $router->nas_ip)[0];
            $nasMap[$ip] = $nas === '' || $nas === '0.0.0.0' ? $router->ip_address : $nas;
        }
        $convert = function (array $r) use ($nasMap): array {
            if (isset($r['nasipaddress'])) {
                $r['nasipaddress'] = $nasMap[$r['nasipaddress']] ?? $r['nasipaddress'];
            }
            // Sesi yang masih terbuka di v1 tidak akan pernah ditutup di sini, dan menahan login berikutnya (Simultaneous-Use 1).
            $r['acctstoptime'] ??= $r['acctupdatetime'] ?? $r['acctstarttime'];

            return $r;
        };
        foreach ($this->src->table('radacct')->lazyById(500, 'radacctid')->chunk(500) as $chunk) {
            $rows = $chunk->collect()->map(fn ($r) => $convert(array_intersect_key((array) $r, $columns)))->keyBy('acctuniqueid');
            $here = DB::table('radacct')->whereIn('acctuniqueid', $rows->keys())->get(['acctuniqueid', 'acctstoptime', 'acctsessiontime'])->keyBy('acctuniqueid');
            $fresh = $rows->diffKeys($here);
            DB::table('radacct')->insert($fresh->values()->all());
            // Masih terbuka di sini, atau berlanjut di v1 sejak impor sebelumnya (pemakaian di v1 lebih besar).
            foreach ($here->filter(fn ($h, $uid) => $h->acctstoptime === null || (int) ($rows[$uid]['acctsessiontime'] ?? 0) > (int) $h->acctsessiontime) as $uid => $_) {
                DB::table('radacct')->where('acctuniqueid', $uid)->update($rows[$uid]);
                $closed++;
            }
            $total += $rows->count();
            $this->progress('radacct', $total);
            $new += $fresh->count();
        }
        $this->summary[] = ['radacct', $total, $new, $closed, $total - $new - $closed];
    }

    private function importAudit(): void
    {
        if (! $this->exists('audit_log')) {
            return;
        }
        $this->progress('audit_log');
        $last = DB::table('audit_logs')->where('action', 'like', 'legacy.%')->max('created_at');
        $this->src->table('audit_log')->when($last, fn ($q) => $q->where('created_at', '>', $last))->orderBy('id')->chunk(1000, function ($rows) {
            DB::table('audit_logs')->insert($rows->map(fn ($r) => [
                'user_id' => $this->ref('admins', $r->admin_id), 'action' => 'legacy.'.Str::limit((string) $r->action, 90, ''),
                'ip_address' => Str::limit((string) $r->ip_address, 45, ''), 'created_at' => $r->created_at,
                'changes' => json_encode(['admin' => $r->admin_name, 'target' => $r->target, 'detail' => $r->detail]),
            ])->all());
        });
    }
}
