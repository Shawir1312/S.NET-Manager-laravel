<?php

namespace App\Services\Ai;

use App\Http\Controllers\OntMonitorController;
use App\Models\ConfigurationJob;
use App\Models\GenieAcsSetting;
use App\Models\OntDevice;
use App\Models\PppoeCustomer;
use App\Models\PppoePayment;
use App\Models\Router;
use App\Services\GenieACS\GenieACSService;
use App\Services\Network\NetworkMapData;
use App\Services\ONT\OntLookupService;
use App\Services\Pppoe\CustomerLiveStatus;
use App\Support\SerialNumber;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Alat yang boleh dipakai asisten AI WhatsApp. Semua baca-saja, kecuali usulan ganti WiFi yang
 * hanya membuat kode konfirmasi (eksekusi baru terjadi setelah dibalas "/ai ya KODE").
 * Password (PPPoE, WiFi, portal) tidak pernah dikirim ke AI.
 */
class AssistantTools
{
    public const PENDING_TTL_MINUTES = 10;

    /** @var list<array{code: string, summary: string}> usulan yang dibuat pada percakapan ini */
    public array $proposals = [];

    /** @var list<array{customer_id: int, name: string, ssid: ?string, password: string}> password WiFi yang ditempel sistem ke balasan (tidak pernah dikirim ke AI) */
    public array $reveals = [];

    public function __construct(private readonly CustomerLiveStatus $live, private readonly NetworkMapData $map) {}

    /** @return list<array<string, mixed>> */
    public static function declarations(): array
    {
        $str = fn (string $d) => ['type' => 'STRING', 'description' => $d];

        return [
            ['name' => 'cari_pelanggan', 'description' => 'Cari pelanggan rumahan (PPPoE) berdasarkan nama, username PPPoE, nomor HP, atau SN ONT. Mengembalikan maksimal 5 kandidat beserta id.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['kata_kunci' => $str('nama / username / no HP / SN ONT')], 'required' => ['kata_kunci']]],
            ['name' => 'detail_pelanggan', 'description' => 'Status lengkap satu pelanggan: sesi PPPoE online/offline, ONT online & inform terakhir, redaman optik RX/TX, isolir, tagihan bulan ini, ODP, router, dan 3 riwayat konfigurasi ONT terakhir.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['id' => ['type' => 'INTEGER', 'description' => 'id pelanggan dari cari_pelanggan']], 'required' => ['id']]],
            ['name' => 'ringkasan_jaringan', 'description' => 'Ringkasan sistem: status tiap router/cabang (online/offline), jumlah pelanggan online/putus/isolir, ODP/ODC/splitter yang semua pelanggannya putus, dan tagihan belum bayar bulan ini.',
                'parameters' => ['type' => 'OBJECT', 'properties' => new \stdClass]],
            ['name' => 'ringkasan_ont', 'description' => 'Ringkasan SEMUA ONT/modem di GenieACS (termasuk ONT hotspot yang bukan pelanggan PPPoE), sama seperti menu Monitor ONT: jumlah total/online/offline per server, daftar ONT offline, dan ONT dengan redaman RX buruk.',
                'parameters' => ['type' => 'OBJECT', 'properties' => new \stdClass]],
            ['name' => 'cari_ont', 'description' => 'Cari ONT di GenieACS berdasarkan SN, nama/tag ONT (mis. nama pemilik hotspot), SSID, IP, atau model. Mengembalikan maksimal 10 ONT beserta status online, inform terakhir, IP, redaman RX/TX, SSID, dan pelanggan terkait.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['kata_kunci' => $str('SN / nama tag / SSID / IP / model')], 'required' => ['kata_kunci']]],
            ['name' => 'lihat_password_wifi', 'description' => 'Tampilkan nama & password WiFi pelanggan ke grup admin/teknisi. Password TIDAK dikirim ke kamu; sistem menempelkannya langsung di akhir balasanmu. Pakai ini setiap kali diminta password WiFi.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['id' => ['type' => 'INTEGER', 'description' => 'id pelanggan dari cari_pelanggan']], 'required' => ['id']]],
            ['name' => 'usul_ganti_wifi', 'description' => 'Buat USULAN ganti nama dan/atau password WiFi ONT pelanggan. Tidak langsung dijalankan: menghasilkan kode konfirmasi yang harus dibalas admin. Password minimal 8 karakter.',
                'parameters' => ['type' => 'OBJECT', 'properties' => [
                    'id' => ['type' => 'INTEGER', 'description' => 'id pelanggan'],
                    'password_baru' => $str('password WiFi baru (8-63 karakter), kosongkan bila hanya ganti nama'),
                    'nama_wifi_baru' => $str('nama WiFi (SSID) baru, kosongkan bila tidak diganti'),
                ], 'required' => ['id']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @param  array{group: string, sender: string}  $ctx
     * @return array<string, mixed>
     */
    public function call(string $name, array $args, array $ctx): array
    {
        return match ($name) {
            'cari_pelanggan' => $this->search((string) ($args['kata_kunci'] ?? '')),
            'detail_pelanggan' => $this->detail((int) ($args['id'] ?? 0)),
            'ringkasan_jaringan' => $this->summary(),
            'ringkasan_ont' => $this->ontSummary(),
            'cari_ont' => $this->searchOnt((string) ($args['kata_kunci'] ?? '')),
            'lihat_password_wifi' => $this->revealWifi((int) ($args['id'] ?? 0), $ctx),
            'usul_ganti_wifi' => $this->proposeWifi((int) ($args['id'] ?? 0), $args['password_baru'] ?? null, $args['nama_wifi_baru'] ?? null, $ctx),
            default => ['error' => "Alat {$name} tidak dikenal."],
        };
    }

    /** @return array<string, mixed> */
    private function search(string $q): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) {
            return ['error' => 'Kata kunci terlalu pendek.'];
        }
        $like = '%'.addcslashes($q, '%_').'%';
        $sn = SerialNumber::variants($q);
        $rows = PppoeCustomer::with('router:id,name')
            ->where(fn ($w) => $w->where('full_name', 'like', $like)->orWhere('pppoe_username', 'like', $like)
                ->orWhere('phone', 'like', '%'.substr(preg_replace('/\D/', '', $q) ?: '#', -9).'%')->orWhereIn('ont_sn', $sn))
            ->orderBy('full_name')->limit(5)->get();

        return ['jumlah' => $rows->count(), 'pelanggan' => $rows->map(fn (PppoeCustomer $c) => [
            'id' => $c->id, 'nama' => $c->full_name, 'username' => $c->pppoe_username, 'router' => $c->router?->name, 'status' => $c->status, 'sn_ont' => $c->ont_sn ?: null,
        ])->all()];
    }

    /** @return array<string, mixed> */
    private function detail(int $id): array
    {
        $c = PppoeCustomer::with(['router', 'odp'])->find($id);
        if (! $c) {
            return ['error' => "Pelanggan id {$id} tidak ditemukan."];
        }
        $sessions = $this->live->pppoeSessions();
        $radius = DB::table('radacct')->where('username', $c->pppoe_username)->whereNull('acctstoptime')->orderByDesc('radacctid')->first(['framedipaddress', 'acctstarttime']);
        $session = $sessions[$c->pppoe_username] ?? $radius;
        $lastSession = DB::table('radacct')->where('username', $c->pppoe_username)->orderByDesc('radacctid')->first(['acctstoptime', 'acctterminatecause']);
        $inform = $c->ont_sn !== '' ? ($this->live->ontLastInform([$c->ont_sn])[$c->ont_sn] ?? null) : null;
        $device = $c->ontDevice();
        $snap = (array) ($device?->parameters_snapshot ?? []);
        $online = $inform && $inform->gte(now()->subSeconds((int) config('ontconfig.online_threshold_seconds')));
        $paid = PppoePayment::where('customer_id', $c->id)->where('period_month', now()->month)->where('period_year', now()->year)
            ->where(fn ($q) => $q->where('midtrans_status', 'paid')->orWhere(fn ($w) => $w->whereNull('midtrans_status')->where('payment_method', 'cash')))->sum('amount');

        return [
            'nama' => $c->full_name, 'username_pppoe' => $c->pppoe_username, 'paket' => $c->profile, 'status_akun' => $c->status,
            'alasan_isolir' => $c->status === 'isolated' ? ($c->isolated_reason ?: null) : null,
            'router' => $c->router ? ['nama' => $c->router->name, 'koneksi' => $c->router->connectionState()] : null,
            'pppoe' => $session ? ['online' => true, 'ip' => $session->framedipaddress ?? null, 'sejak' => $session->acctstarttime ?? null]
                : ['online' => false, 'putus_terakhir' => $lastSession->acctstoptime ?? null, 'alasan_putus' => $lastSession->acctterminatecause ?? null],
            'ont' => $c->ont_sn === '' ? null : [
                'sn' => $c->ont_sn, 'online' => (bool) $online, 'inform_terakhir' => $inform?->toDateTimeString(),
                'model' => $device ? trim($device->manufacturer.' '.$device->product_class) : null,
                'rx_dbm' => $snap['rx'] ?? null, 'tx_dbm' => $snap['tx'] ?? null, 'ssid' => $snap['ssid_24'] ?? ($c->ont_wifi_ssid ?: null),
            ],
            'odp' => $c->odp?->name,
            'tagihan_bulan_ini' => ['harga' => $c->is_free ? 0 : $c->monthly_price, 'sudah_bayar' => (int) $paid, 'jatuh_tempo_tgl' => $c->due_day, 'gratis' => $c->is_free],
            'riwayat_config_ont' => ConfigurationJob::whereHas('device', fn ($q) => $q->whereIn('serial_number', SerialNumber::variants($c->ont_sn ?: '-')))
                ->latest('id')->limit(3)->get()->map(fn (ConfigurationJob $j) => [
                    'waktu' => $j->created_at?->toDateTimeString(), 'jenis' => $j->service_type->label(), 'status' => $j->status->label(), 'pesan' => $j->error_message,
                ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function summary(): array
    {
        $routers = Router::orderBy('name')->get();
        $online = collect($this->live->pppoeSessions())->keys()->merge(DB::table('radacct')->whereNull('acctstoptime')->pluck('username'))->flip();
        $active = PppoeCustomer::where('status', 'active')->pluck('pppoe_username');
        $paidIds = PppoePayment::where('period_month', now()->month)->where('period_year', now()->year)->pluck('customer_id')->unique();

        return [
            'waktu' => now()->toDateTimeString(),
            'router' => $routers->map(function (Router $r) {
                $m = $this->map->build($r, public: true);

                return [
                    'nama' => $r->name, 'koneksi' => $r->connectionState(),
                    'titik_putus' => collect(['splitters' => 'splitter', 'odcs' => 'ODC', 'odps' => 'ODP'])
                        ->flatMap(fn ($label, $k) => collect($m[$k])->where('status', 'down')->map(fn ($o) => "{$label} {$o['name']} ({$o['total']} pelanggan)"))->values()->all(),
                ];
            })->all(),
            'pelanggan_aktif' => $active->count(),
            'pelanggan_online' => $active->filter(fn ($u) => $online->has($u))->count(),
            'pelanggan_isolir' => PppoeCustomer::where('status', 'isolated')->count(),
            'belum_bayar_bulan_ini' => PppoeCustomer::where('status', 'active')->where('is_free', false)->whereNotIn('id', $paidIds)->count(),
            'ont' => array_intersect_key($this->ontSummary(), array_flip(['total', 'online', 'offline', 'rx_buruk_jumlah'])),
        ];
    }

    /**
     * Ringkasan ONT dari data Monitor ONT (disegarkan dari GenieACS bila sinkron terakhir > 5 menit).
     *
     * @return array<string, mixed>
     */
    private function ontSummary(): array
    {
        $this->freshOnts();
        $since = now()->subSeconds((int) config('ontconfig.online_threshold_seconds'));
        $devices = OntDevice::with('genieAcsSetting:id,name')->get();
        $online = fn (OntDevice $d) => $d->last_inform_at && $d->last_inform_at->gte($since);
        $offline = $devices->reject($online)->sortByDesc('last_inform_at');
        $badRx = $devices->filter(fn (OntDevice $d) => is_numeric($rx = $d->parameters_snapshot['rx'] ?? null) && (float) $rx < -27)->sortBy(fn ($d) => (float) $d->parameters_snapshot['rx']);

        return [
            'total' => $devices->count(),
            'online' => $devices->filter($online)->count(),
            'offline' => $offline->count(),
            'per_server' => $devices->groupBy(fn ($d) => $d->genieAcsSetting?->name ?? '-')
                ->map(fn ($g) => ['total' => $g->count(), 'online' => $g->filter($online)->count()])->all(),
            'ont_offline' => $offline->take(20)->map(fn (OntDevice $d) => $this->ontRow($d, false))->values()->all(),
            'rx_buruk_jumlah' => $badRx->count(),
            'rx_buruk' => $badRx->take(10)->map(fn (OntDevice $d) => $this->ontRow($d, $online($d)))->values()->all(),
            'catatan' => 'Online = inform ke GenieACS dalam '.(int) config('ontconfig.online_threshold_seconds').' detik terakhir. RX lebih buruk dari -27 dBm = redaman tinggi.',
        ];
    }

    /** @return array<string, mixed> */
    private function searchOnt(string $q): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) {
            return ['error' => 'Kata kunci terlalu pendek.'];
        }
        $this->freshOnts();
        $since = now()->subSeconds((int) config('ontconfig.online_threshold_seconds'));
        $needle = mb_strtolower($q);
        $variants = array_map('strtoupper', SerialNumber::variants($q));
        $found = OntDevice::all()->filter(function (OntDevice $d) use ($needle, $variants) {
            $snap = (array) $d->parameters_snapshot;
            $hay = mb_strtolower(implode(' ', array_filter([$d->serial_number, $d->ip_address, $d->product_class, $d->manufacturer,
                $snap['ssid_24'] ?? null, $snap['ssid_5g'] ?? null, $snap['acs_tag'] ?? null, implode(' ', (array) ($snap['tags'] ?? []))])));

            return in_array(strtoupper((string) $d->serial_number), $variants, true) || str_contains($hay, $needle);
        })->take(10);

        return ['jumlah' => $found->count(), 'ont' => $found->map(fn (OntDevice $d) => $this->ontRow($d, $d->last_inform_at && $d->last_inform_at->gte($since)))->values()->all()];
    }

    /** @return array<string, mixed> */
    private function ontRow(OntDevice $d, bool $online): array
    {
        $snap = (array) $d->parameters_snapshot;
        $customer = PppoeCustomer::whereIn('ont_sn', SerialNumber::variants((string) $d->serial_number))->first(['full_name', 'pppoe_username']);

        return array_filter([
            'sn' => $d->serial_number, 'nama_tag' => $snap['acs_tag'] ?? (($snap['tags'] ?? [])[0] ?? null),
            'model' => trim($d->manufacturer.' '.$d->product_class) ?: null, 'online' => $online,
            'inform_terakhir' => $d->last_inform_at?->diffForHumans(), 'ip' => $d->ip_address,
            'rx_dbm' => $snap['rx'] ?? null, 'tx_dbm' => $snap['tx'] ?? null, 'ssid' => $snap['ssid_24'] ?? null,
            'pelanggan_pppoe' => $customer ? "{$customer->full_name} ({$customer->pppoe_username})" : null,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /** Segarkan data ONT dari GenieACS bila sinkron terakhir server lebih dari 5 menit lalu (seperti tombol Sinkron di Monitor ONT). */
    private function freshOnts(): void
    {
        foreach (GenieAcsSetting::where('is_active', true)->get() as $server) {
            if ((int) Cache::get(OntMonitorController::syncKey($server->id)) > now()->subMinutes(5)->getTimestamp()) {
                continue;
            }
            GenieACSService::use($server);
            rescue(function () use ($server) {
                app(OntLookupService::class)->syncAll();
                Cache::put(OntMonitorController::syncKey($server->id), now()->getTimestamp(), now()->addDay());
            }, report: false);
        }
    }

    /**
     * @param  array{group: string, sender: string}  $ctx
     * @return array<string, mixed>
     */
    private function proposeWifi(int $id, mixed $password, mixed $ssid, array $ctx): array
    {
        $c = PppoeCustomer::find($id);
        $password = filled($password) ? (string) $password : null;
        $ssid = filled($ssid) ? trim((string) $ssid) : null;
        $error = match (true) {
            ! $c => "Pelanggan id {$id} tidak ditemukan.",
            $c->ont_sn === '' => "{$c->full_name} belum punya SN ONT, WiFi tidak bisa diubah dari sini.",
            $password === null && $ssid === null => 'Sebutkan password baru atau nama WiFi baru.',
            $password !== null && (strlen($password) < 8 || strlen($password) > 63) => 'Password WiFi harus 8-63 karakter.',
            $ssid !== null && (mb_strlen($ssid) < 2 || mb_strlen($ssid) > 32) => 'Nama WiFi harus 2-32 karakter.',
            default => null,
        };
        if ($error) {
            return ['error' => $error];
        }

        do {
            $code = (string) random_int(1000, 9999);
        } while (Cache::has(self::pendingKey($ctx['group'], $code)));
        Cache::put(self::pendingKey($ctx['group'], $code), [
            'customer_id' => $c->id, 'ssid' => $ssid, 'password' => $password ? encrypt($password) : null, 'requested_by' => $ctx['sender'],
        ], now()->addMinutes(self::PENDING_TTL_MINUTES));

        $summary = "{$c->full_name}".($ssid ? " → nama WiFi \"{$ssid}\"" : '').($password ? ' → password baru '.self::mask($password) : '');
        $this->proposals[] = ['code' => $code, 'summary' => $summary];

        return ['usulan_dibuat' => true, 'ringkasan' => $summary, 'catatan' => 'Belum dijalankan. Sistem akan menampilkan kode konfirmasi ke grup.'];
    }

    /**
     * @param  array{group: string, sender: string, can_reveal?: bool}  $ctx
     * @return array<string, mixed>
     */
    private function revealWifi(int $id, array $ctx): array
    {
        if (! ($ctx['can_reveal'] ?? false)) {
            return ['error' => 'Menampilkan password WiFi tidak diizinkan untuk pengirim ini (hanya nomor admin, atau fitur dimatikan di pengaturan).'];
        }
        $c = PppoeCustomer::find($id);
        if (! $c) {
            return ['error' => "Pelanggan id {$id} tidak ditemukan."];
        }
        if (blank($c->ont_wifi_pass)) {
            return ['error' => "Password WiFi {$c->full_name} belum tersimpan di S.NET (belum pernah diatur lewat aplikasi)."];
        }
        $this->reveals[] = ['customer_id' => $c->id, 'name' => $c->full_name, 'ssid' => $c->ont_wifi_ssid ?: null, 'password' => (string) $c->ont_wifi_pass];

        return ['ditampilkan_sistem' => true, 'nama' => $c->full_name, 'ssid' => $c->ont_wifi_ssid ?: null, 'catatan' => 'Password sudah ditempel sistem di akhir balasan. Jangan menulis ulang atau menebak password.'];
    }

    public static function pendingKey(string $group, string $code): string
    {
        return 'ai.wifi.'.sha1($group).'.'.$code;
    }

    public static function mask(string $secret): string
    {
        return strlen($secret) <= 4 ? '****' : substr($secret, 0, 2).str_repeat('*', strlen($secret) - 4).substr($secret, -2);
    }
}
