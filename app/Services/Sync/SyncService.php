<?php

namespace App\Services\Sync;

use App\Models\HotspotProfile;
use App\Models\PppoeCustomer;
use App\Models\RedundantLog;
use App\Models\Router;
use App\Models\SyncTombstone;
use App\Models\Voucher;
use App\Services\Hotspot\VoucherService;
use App\Services\Radius\FreeRadiusService;
use App\Services\Radius\RadiusSync;
use App\Services\Radius\SessionMerger;
use App\Services\Settings\SnetSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sinkron dua arah antar server (VPS ⇄ server lokal).
 *
 * - Baris dicocokkan lewat UUID global (sync_uuid); relasi (router_id, profile_id, …) dikirim sebagai UUID
 *   lalu dikembalikan ke ID lokal penerima, karena ID tiap server bisa berbeda.
 * - Konflik: perubahan dengan updated_at terbaru yang menang.
 * - Penghapusan dikirim lewat tombstone. Data RADIUS tidak disalin mentah: dibuat ulang dari voucher/pelanggan.
 */
class SyncService
{
    /**
     * Urutan = induk sebelum anak. refs: kolom → tabel induk. local: kolom khusus server ini (tidak dikirim).
     * natural: kunci alami untuk mengadopsi baris yang sudah ada tapi belum punya UUID yang sama.
     * insert_only: dikirim, tapi tidak menimpa baris yang sudah ada di penerima.
     * encrypted: terenkripsi dengan APP_KEY server ini, jadi isinya dikirim terpisah (_plain) dan dienkripsi ulang oleh penerima.
     *
     * @var array<string, array{refs?: array<string, string>, local?: list<string>, natural?: list<string>, insert_only?: list<string>, encrypted?: list<string>}>
     */
    public const TABLES = [
        'users' => ['local' => ['remember_token', 'last_login_at', 'last_login_ip', 'router_access'], 'natural' => ['email']],
        'routers' => ['local' => ['nas_id', 'genie_acs_setting_id', 'pppoe_template_id', 'hotspot_template_id', 'is_online', 'last_checked_at', 'last_error', 'last_seen'], 'natural' => ['ip_address'],
            // Koneksi router (IP lewat WireGuard / LAN, login API, secret RADIUS) bisa beda per server: hanya dipakai saat router belum ada.
            'insert_only' => ['ip_address', 'nas_ip', 'api_user', 'api_password', 'api_port', 'radius_secret'], 'encrypted' => ['api_password']],
        'profiles' => ['refs' => ['router_id' => 'routers'], 'natural' => ['name', 'router_id']],
        'splitters' => ['refs' => ['router_id' => 'routers']],
        'odcs' => ['refs' => ['router_id' => 'routers', 'splitter_id' => 'splitters', 'parent_odc_id' => 'odcs']],
        'odps' => ['refs' => ['router_id' => 'routers', 'odc_id' => 'odcs', 'splitter_id' => 'splitters']],
        'pppoe_customers' => ['refs' => ['router_id' => 'routers', 'odp_id' => 'odps', 'created_by' => 'users'], 'natural' => ['router_id', 'pppoe_username'], 'encrypted' => ['ont_wifi_pass']],
        'vouchers' => ['refs' => ['profile_id' => 'profiles', 'router_id' => 'routers', 'generated_by' => 'users'], 'local' => ['synced_to_master'], 'natural' => ['username']],
        'sales_log' => ['refs' => ['voucher_id' => 'vouchers', 'profile_id' => 'profiles', 'router_id' => 'routers', 'sold_by' => 'users'], 'local' => ['synced_to_master'], 'natural' => ['voucher_id']],
        'pppoe_payments' => ['refs' => ['customer_id' => 'pppoe_customers', 'created_by' => 'users'], 'natural' => ['midtrans_order_id']],
        'penagihan' => ['refs' => ['router_id' => 'routers', 'profile_id' => 'profiles', 'ditagih_oleh' => 'users']],
        'voucher_claims' => ['refs' => ['penagihan_id' => 'penagihan', 'voucher_id' => 'vouchers', 'router_id' => 'routers', 'profile_id' => 'profiles', 'claimed_by' => 'users']],
    ];

    /** Cursor awal: kirim semuanya. */
    public const START = ['t' => '1970-01-01 00:00:00', 'u' => ''];

    /** Pengaturan yang tetap per server (asisten AI tidak boleh aktif ganda di dua server). */
    private const LOCAL_SETTING_PREFIXES = ['ai_'];

    /** @var array<string, array<int|string, string>> cache id lokal → uuid per tabel */
    private array $uuidOf = [];

    /** @var array<string, list<string>> */
    private array $columns = [];

    /** Data NAS di tabel `nas` berubah / router dihapus → FreeRADIUS perlu di-restart agar daftar NAS terbaru dibaca. */
    private bool $radiusClientsChanged = false;

    // ------------------------------------------------------------------ ekspor

    /**
     * Perubahan sejak cursor, maksimal $limit baris per bagian. "more" = masih ada sisa (minta lagi dengan cursor baru).
     *
     * $skipReceived = lewati baris yang diterima dari server pasangan dan belum diubah lagi di sini (dipakai cabang saat
     * mengirim: tanpa ini semua data kiriman VPS dikirim balik ke VPS). VPS tidak memakainya karena meneruskan data antar cabang.
     *
     * @param  array<string, mixed>  $cursors
     * @return array{tables: array<string, list<array<string, mixed>>>, tombstones: list<array<string, mixed>>, settings: list<array<string, mixed>>, radacct: list<array<string, mixed>>, cursors: array<string, mixed>, more: bool, count: int}
     */
    public function export(array $cursors, int $limit = 500, bool $skipReceived = false): array
    {
        $out = ['tables' => [], 'tombstones' => [], 'settings' => [], 'radacct' => [], 'cursors' => $cursors, 'more' => false, 'count' => 0];

        foreach (array_keys(self::TABLES) as $table) {
            $this->assignMissingUuids($table);
            $c = $cursors[$table] ?? self::START;
            $changed = self::changedAt('updated_at');
            $rows = DB::table($table)->selectRaw("*, {$changed} as _changed")
                ->where(fn ($q) => $q->where('updated_at', '>=', $c['t'])->orWhere('synced_at', '>=', $c['t']))
                ->where(fn ($q) => $q->whereRaw("{$changed} > ?", [$c['t']])
                    ->orWhere(fn ($w) => $w->whereRaw("{$changed} = ?", [$c['t']])->where('sync_uuid', '>', $c['u'])))
                ->when($skipReceived, fn ($q) => $q->whereRaw(self::changedHere('updated_at')))
                ->whereNotNull('updated_at')->orderByRaw($changed)->orderBy('sync_uuid')->limit($limit)->get();
            if ($rows->isNotEmpty()) {
                $last = $rows->last();
                $out['cursors'][$table] = ['t' => (string) $last->_changed, 'u' => $last->sync_uuid];
                $out['tables'][$table] = $this->pack($table, $rows);
                $out['count'] += $rows->count();
            }
            // Anak menunggu putaran berikutnya bila induknya belum terkirim semua.
            if ($rows->count() >= $limit) {
                $out['more'] = true;

                return $out;
            }
        }

        $tc = (int) ($cursors['_tombstones'] ?? 0);
        $tombs = DB::table('sync_tombstones')->where('id', '>', $tc)->orderBy('id')->limit($limit)->get();
        if ($tombs->isNotEmpty()) {
            $out['tombstones'] = $tombs->map(fn ($t) => ['table' => $t->table_name, 'uuid' => $t->sync_uuid, 'at' => (string) $t->deleted_at])->all();
            $out['cursors']['_tombstones'] = (int) $tombs->last()->id;
            $out['count'] += $tombs->count();
            $out['more'] = $out['more'] || $tombs->count() >= $limit;
        }

        $sc = (string) ($cursors['_settings'] ?? self::START['t']);
        $changed = self::changedAt('updated_at');
        $settings = DB::table('pppoe_settings')->selectRaw("setting_key, setting_value, updated_at, {$changed} as _changed")
            ->whereRaw("{$changed} > ?", [$sc])
            ->when($skipReceived, fn ($q) => $q->whereRaw(self::changedHere('updated_at')))->orderByRaw($changed)->get()
            ->reject(fn ($s) => Str::startsWith($s->setting_key, self::LOCAL_SETTING_PREFIXES))->values();
        if ($settings->isNotEmpty()) {
            $out['settings'] = $settings->map(fn ($s) => collect((array) $s)->except('_changed')->all()
                + (in_array($s->setting_key, SnetSettings::SECRET_KEYS, true) ? ['plain' => self::decrypt($s->setting_value)] : []))->all();
            $out['cursors']['_settings'] = (string) $settings->max('_changed');
            $out['count'] += $settings->count();
        }

        $rc = $cursors['_radacct'] ?? self::START;
        $sessionTime = 'COALESCE(acctstoptime, acctupdatetime, acctstarttime)';
        $changed = self::changedAt($sessionTime);
        $sessions = DB::table('radacct')->selectRaw("*, {$changed} as _changed")
            // Saringan ber-index dulu (radacct bisa sangat besar), baru urutan pasti lewat {$changed}.
            ->where(fn ($q) => $q->where('synced_at', '>=', $rc['t'])->orWhere('acctstarttime', '>=', $rc['t'])
                ->orWhere('acctupdatetime', '>=', $rc['t'])->orWhere('acctstoptime', '>=', $rc['t']))
            ->where(fn ($q) => $q->whereRaw("{$changed} > ?", [$rc['t']])->orWhere(fn ($w) => $w->whereRaw("{$changed} = ?", [$rc['t']])->where('acctuniqueid', '>', $rc['u'])))
            ->when($skipReceived, fn ($q) => $q->whereRaw(self::changedHere($sessionTime)))
            ->orderByRaw($changed)->orderBy('acctuniqueid')->limit($limit)->get();
        if ($sessions->isNotEmpty()) {
            $last = $sessions->last();
            $out['cursors']['_radacct'] = ['t' => (string) $last->_changed, 'u' => $last->acctuniqueid];
            $out['radacct'] = $sessions->map(fn ($s) => collect((array) $s)->except(['radacctid', '_changed', 'synced_at'])->all())->all();
            $out['count'] += $sessions->count();
            $out['more'] = $out['more'] || $sessions->count() >= $limit;
        }

        return $out;
    }

    /**
     * Waktu perubahan untuk cursor: waktu ubah asli, atau waktu diterima dari server lain bila lebih baru.
     * Dengan begitu VPS tetap meneruskan data cabang A ke cabang lain walau datangnya terlambat.
     */
    private static function changedAt(string $column): string
    {
        return "CASE WHEN synced_at > {$column} THEN synced_at ELSE {$column} END";
    }

    /** Baris dibuat / diubah di server ini: belum pernah diterima dari server lain, atau diubah lagi setelah diterima. */
    private static function changedHere(string $column): string
    {
        return "(synced_at IS NULL OR synced_at <= {$column})";
    }

    /** Baris yang dibuat lewat query langsung (tanpa model) diberi UUID acak sebelum dikirim. */
    private function assignMissingUuids(string $table): void
    {
        DB::table($table)->whereNull('sync_uuid')->pluck('id')->each(fn ($id) => DB::table($table)->where('id', $id)->update(['sync_uuid' => (string) Str::uuid()]));
    }

    /** @return list<array<string, mixed>> */
    private function pack(string $table, $rows): array
    {
        $cfg = self::TABLES[$table];
        foreach ($cfg['refs'] ?? [] as $col => $parent) {
            $ids = $rows->pluck($col)->filter()->unique()->diff(array_keys($this->uuidOf[$parent] ?? []));
            if ($ids->isNotEmpty()) {
                $this->assignMissingUuids($parent);
                $this->uuidOf[$parent] = ($this->uuidOf[$parent] ?? []) + DB::table($parent)->whereIn('id', $ids)->pluck('sync_uuid', 'id')->all();
            }
        }
        $passwords = $table === 'pppoe_customers'
            ? DB::table('radcheck')->whereIn('username', $rows->pluck('pppoe_username'))->where('attribute', 'Cleartext-Password')->pluck('value', 'username')
            : collect();

        return $rows->map(function ($row) use ($table, $cfg, $passwords) {
            $data = collect((array) $row)->except(['id', '_changed', 'synced_at', ...($cfg['local'] ?? [])])->all();
            foreach ($cfg['refs'] ?? [] as $col => $parent) {
                $data[$col] = $data[$col] ? ($this->uuidOf[$parent][$data[$col]] ?? null) : null;
            }
            if (isset($cfg['encrypted'])) {
                $data['_plain'] = array_filter(array_map(self::decrypt(...), collect((array) $row)->only($cfg['encrypted'])->all()), fn ($v) => $v !== null);
            }
            if ($table === 'pppoe_customers') {
                $data['_pppoe_password'] = $passwords[$row->pppoe_username] ?? null;
            }

            return $data;
        })->values()->all();
    }

    /**
     * Versi semua baris satu tabel, untuk membandingkan isi dua server.
     *
     * @return array<string, string|null> sync_uuid → updated_at
     */
    public function versions(string $table): array
    {
        return isset(self::TABLES[$table]) ? DB::table($table)->whereNotNull('sync_uuid')->pluck('updated_at', 'sync_uuid')->all() : [];
    }

    // ------------------------------------------------------------------ impor

    /**
     * Terapkan perubahan dari server pasangan.
     *
     * @param  array<string, mixed>  $payload  hasil export() server pasangan
     * @return array{applied: int, skipped: int, deleted: int, errors: list<string>}
     */
    public function import(array $payload): array
    {
        $result = ['applied' => 0, 'skipped' => 0, 'deleted' => 0, 'errors' => []];
        $paidCustomers = [];

        foreach (self::TABLES as $table => $cfg) {
            $selfRef = array_search($table, $cfg['refs'] ?? [], true);
            $waiting = [];
            foreach ($payload['tables'][$table] ?? [] as $row) {
                try {
                    $applied = DB::transaction(fn () => $this->upsert($table, $cfg, $row), 3); // tabel terkunci sesaat: baris yang gagal tidak dikirim ulang
                    $result[$applied ? 'applied' : 'skipped']++;
                    if ($applied && $selfRef && ($row[$selfRef] ?? null)) {
                        $waiting[$row['sync_uuid']] = $row[$selfRef];
                    }
                    if ($applied && $table === 'pppoe_payments' && $row['customer_id']) {
                        $paidCustomers[] = $row['customer_id'];
                    }
                } catch (Throwable $e) {
                    $result['errors'][] = "{$table} {$row['sync_uuid']}: ".Str::limit($e->getMessage(), 200);
                }
            }
            // Induk di tabel yang sama (ODC → ODC) bisa datang setelah anaknya: sambungkan setelah semua baris masuk.
            foreach ($waiting as $uuid => $parentUuid) {
                DB::table($table)->where('sync_uuid', $uuid)->update([$selfRef => DB::table($table)->where('sync_uuid', $parentUuid)->value('id')]);
            }
        }

        foreach ($payload['tombstones'] ?? [] as $t) {
            if (isset(self::TABLES[$t['table']]) && $this->applyTombstone($t['table'], $t['uuid'], $t['at'])) {
                $result['deleted']++;
            }
        }
        foreach ($payload['settings'] ?? [] as $s) {
            $local = DB::table('pppoe_settings')->where('setting_key', $s['setting_key'])->first();
            $plain = $s['plain'] ?? null;
            $unreadable = $plain !== null && $local && filled($local->setting_value) && self::decrypt($local->setting_value) === null
                && ! $this->newer($local->updated_at, $s['updated_at']);
            if ($plain !== null) {
                $s['setting_value'] = Crypt::encryptString($plain);
            }
            if (! Str::startsWith($s['setting_key'], self::LOCAL_SETTING_PREFIXES) && (! $local || $unreadable || $this->newer($s['updated_at'], $local->updated_at))) {
                DB::table('pppoe_settings')->updateOrInsert(['setting_key' => $s['setting_key']], ['setting_value' => $s['setting_value'], 'updated_at' => $s['updated_at'], 'synced_at' => now()]);
                $result['applied']++;
            }
        }
        foreach ($payload['radacct'] ?? [] as $s) {
            $this->upsertSession($s) ? $result['applied']++ : $result['skipped']++;
        }
        if ($payload['radacct'] ?? []) {
            app(SessionMerger::class)->merge();
        }

        $this->flagDoublePayments(array_unique($paidCustomers));
        if ($this->radiusClientsChanged) {
            $this->radiusClientsChanged = false;
            app(FreeRadiusService::class)->restart();
        }

        return $result;
    }

    /** @param  array<string, mixed>  $row */
    private function upsert(string $table, array $cfg, array $row): bool
    {
        $uuid = $row['sync_uuid'];
        $password = $row['_pppoe_password'] ?? null;
        $data = collect($row)->except(['sync_uuid', '_pppoe_password', 'synced_at'])->only($this->columnsOf($table))->except(['id', ...($cfg['local'] ?? [])])->all();
        foreach ($cfg['refs'] ?? [] as $col => $parent) {
            if (array_key_exists($col, $data)) {
                $data[$col] = $data[$col] ? DB::table($parent)->where('sync_uuid', $data[$col])->value('id') : null;
            }
        }

        if ($table === 'sales_log') { // dikirim server yang belum diperbarui: dilengkapi dari profil & vouchernya
            $data['reseller_percent'] ??= DB::table('profiles')->where('id', $data['profile_id'] ?? null)->value('reseller_percent');
            $data['voucher_created_at'] ??= DB::table('vouchers')->where('id', $data['voucher_id'] ?? null)->value('created_at');
        }

        $secrets = array_map(Crypt::encryptString(...), array_intersect_key($row['_plain'] ?? [], array_flip($cfg['encrypted'] ?? [])));
        $data = $secrets + $data;

        $local = DB::table($table)->where('sync_uuid', $uuid)->first() ?? $this->adoptByNaturalKey($table, $cfg, $data, $uuid);
        // Terlanjur diterima dalam enkripsi server lain: pulihkan, walau versinya sama.
        if ($local && $unreadable = array_filter($secrets, fn ($col) => filled($local->$col) && self::decrypt($local->$col) === null, ARRAY_FILTER_USE_KEY)) {
            DB::table($table)->where('id', $local->id)->update($unreadable);
        }
        if ($local && ! $this->newer($data['updated_at'] ?? null, $local->updated_at ?? null)) {
            $this->repairRefs($table, $cfg, $local, $data);

            return false; // versi di server ini sama / lebih baru
        }
        $data['synced_at'] = now();
        if ($local) {
            DB::table($table)->where('id', $local->id)->update(collect($data)->except($cfg['insert_only'] ?? [])->all());
        } else {
            DB::table($table)->insert($data + ['sync_uuid' => $uuid]);
        }

        $this->afterUpsert($table, $uuid, $local, $password);

        return true;
    }

    /** Versi yang sama pernah diterima sebelum induknya ada, atau induknya dibuat ulang dengan ID lain: sambungkan lagi relasinya. */
    private function repairRefs(string $table, array $cfg, object $local, array $data): void
    {
        $refs = array_filter(array_intersect_key($data, $cfg['refs'] ?? []), fn ($id, $col) => $id !== null && (int) $local->$col !== (int) $id, ARRAY_FILTER_USE_BOTH);
        if ($refs !== [] && ! $this->newer($local->updated_at ?? null, $data['updated_at'] ?? null)) {
            DB::table($table)->where('id', $local->id)->update($refs);
        }
    }

    /** Baris yang sudah ada dengan kunci alami sama (mis. username voucher) diadopsi agar tidak dobel. */
    private function adoptByNaturalKey(string $table, array $cfg, array $data, string $uuid): ?object
    {
        if ($table === 'sales_log' && $sale = $this->sameSale($data)) {
            DB::table($table)->where('id', $sale->id)->update(['sync_uuid' => $uuid]);

            return $sale;
        }
        $keys = $cfg['natural'] ?? [];
        if ($keys === [] || collect($keys)->contains(fn ($k) => ! array_key_exists($k, $data) || ($data[$k] === null && $k !== 'router_id'))) {
            return null;
        }
        $query = DB::table($table);
        foreach ($keys as $k) {
            $data[$k] === null ? $query->whereNull($k) : $query->where($k, $data[$k]);
        }
        $local = $query->first();
        if ($local) {
            DB::table($table)->where('id', $local->id)->update(['sync_uuid' => $uuid]);
        }

        return $local;
    }

    /** Penjualan voucher yang sama, tetapi salah satu sisi belum / tidak lagi punya vouchernya sehingga voucher_id tidak bisa dibandingkan. */
    private function sameSale(array $data): ?object
    {
        if (blank($data['voucher_username'] ?? null) || blank($data['sold_at'] ?? null)) {
            return null;
        }
        $at = Carbon::parse($data['sold_at']);

        return DB::table('sales_log')->where('voucher_username', $data['voucher_username'])
            ->whereBetween('sold_at', [$at->copy()->subDay(), $at->copy()->addDay()])
            // Tanpa voucher di kedua sisi (penjualan lama), hanya waktu yang persis sama yang pasti penjualan yang sama.
            ->where(fn ($q) => ($data['voucher_id'] ?? null) ? $q->whereNull('voucher_id') : $q->whereNotNull('voucher_id')->orWhere('sold_at', $at))->first();
    }

    /** Data RADIUS dibuat ulang dari voucher/pelanggan hasil sinkron. */
    private function afterUpsert(string $table, string $uuid, ?object $before, ?string $password): void
    {
        if ($table === 'routers') {
            if (Router::where('sync_uuid', $uuid)->first()?->syncNas()) {
                $this->radiusClientsChanged = true;
            }
        }
        if ($table === 'profiles' && $before) {
            $profile = HotspotProfile::where('sync_uuid', $uuid)->first();
            $limits = ['rate_up', 'rate_down', 'duration_value', 'duration_unit', 'quota_mb'];
            if (collect($limits)->contains(fn (string $col) => (string) $profile->$col !== (string) $before->$col)) {
                app(VoucherService::class)->syncProfileToUnused($profile);
            }
        }
        if ($table === 'vouchers') {
            $v = Voucher::with('profile')->where('sync_uuid', $uuid)->first();
            if ($before && $before->username !== $v->username) {
                $this->forgetRadius($before->username);
            }
            in_array($v->status, ['unused', 'active'], true) && $v->profile
                ? app(VoucherService::class)->writeRadius($v->username, $v->password, $v->profile)
                : $this->forgetRadius($v->username);
        }
        if ($table === 'pppoe_customers') {
            $c = PppoeCustomer::where('sync_uuid', $uuid)->first();
            app(RadiusSync::class)->syncCustomer($c, $password, $before?->pppoe_username);
        }
    }

    private function forgetRadius(string $username): void
    {
        foreach (['radcheck', 'radreply', 'radusergroup'] as $t) {
            DB::table($t)->where('username', $username)->delete();
        }
    }

    /** Hapus baris kecuali sudah diubah di server ini setelah dihapus di server pasangan. */
    private function applyTombstone(string $table, string $uuid, string $deletedAt): bool
    {
        $local = DB::table($table)->where('sync_uuid', $uuid)->first();
        if (! $local || $this->newer($local->updated_at ?? null, $deletedAt)) {
            return false;
        }
        if ($table === 'vouchers') {
            $this->forgetRadius($local->username);
        } elseif ($table === 'pppoe_customers') {
            app(RadiusSync::class)->forget($local->pppoe_username);
        } elseif ($table === 'routers') {
            DB::table('nas')->where('id', $local->nas_id)->delete();
            $this->radiusClientsChanged = true;
        }
        DB::table($table)->where('id', $local->id)->delete();
        // Dicatat ulang agar penghapusan dari satu cabang ikut diteruskan VPS ke cabang lain.
        SyncTombstone::create(['table_name' => $table, 'sync_uuid' => $uuid, 'deleted_at' => $deletedAt]);

        return true;
    }

    /** @param  array<string, mixed>  $s */
    private function upsertSession(array $s): bool
    {
        $s = collect($s)->only($this->columnsOf('radacct'))->except(['radacctid', 'synced_at'])->all();
        $local = DB::table('radacct')->where('acctuniqueid', $s['acctuniqueid'])->first();
        $changed = fn ($r) => $r['acctstoptime'] ?? $r['acctupdatetime'] ?? $r['acctstarttime'] ?? null;
        if ($local && ! $this->newer($changed($s), $changed((array) $local)) && ($local->acctsessiontime ?? 0) >= ($s['acctsessiontime'] ?? 0)) {
            return false;
        }
        // Server ini mencatat sesi yang sama dengan ID lain: perbarui baris itu, jangan menyisipkan salinannya tiap putaran.
        if (! $local && $twin = app(SessionMerger::class)->twinOf($s)) {
            if (! $this->newer($changed($s), $changed((array) $twin))) {
                return false;
            }
            DB::table('radacct')->where('radacctid', $twin->radacctid)
                ->update(['synced_at' => now()] + collect($s)->except(['acctuniqueid', 'nasipaddress', 'acctstarttime'])->all());

            return true;
        }
        DB::table('radacct')->updateOrInsert(['acctuniqueid' => $s['acctuniqueid']], ['synced_at' => now()] + $s);

        return true;
    }

    /** Pembayaran periode yang sama tercatat di dua server saat koneksi putus → masuk daftar "perlu dicek". */
    private function flagDoublePayments(array $customerUuids): void
    {
        foreach ($customerUuids as $cu) {
            $customer = PppoeCustomer::where('sync_uuid', $cu)->first();
            if (! $customer) {
                continue;
            }
            $doubles = $customer->payments()->where(fn ($q) => $q->where('midtrans_status', 'paid')->orWhere('payment_method', 'cash'))
                ->get()->groupBy(fn ($p) => "{$p->period_month}/{$p->period_year}")->filter(fn ($g) => $g->count() > 1);
            foreach ($doubles as $period => $payments) {
                $summary = "Pembayaran ganda {$customer->full_name} periode {$period}";
                if (! RedundantLog::where('status', 'conflict')->where('summary', $summary)->exists()) {
                    RedundantLog::create(['node_code' => 'sync', 'direction' => 'pull', 'status' => 'conflict', 'summary' => $summary,
                        'details' => $payments->map(fn ($p) => "{$p->midtrans_order_id} Rp {$p->amount} ({$p->payment_method}, {$p->paid_at})")->implode("\n"), 'created_at' => now()]);
                }
            }
        }
    }

    /** null = kosong, atau dienkripsi dengan APP_KEY lain. */
    private static function decrypt(?string $value): ?string
    {
        return blank($value) ? null : rescue(fn () => Crypt::decryptString($value), report: false);
    }

    private function newer(mixed $a, mixed $b): bool
    {
        if (! $a) {
            return false;
        }

        return ! $b || Carbon::parse($a)->gt(Carbon::parse($b));
    }

    /** @return list<string> */
    private function columnsOf(string $table): array
    {
        return $this->columns[$table] ??= Schema::getColumnListing($table);
    }
}
