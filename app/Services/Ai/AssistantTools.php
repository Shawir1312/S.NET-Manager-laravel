<?php

namespace App\Services\Ai;

use App\Models\AiMemory;
use App\Models\ConfigurationJob;
use App\Models\ConfigurationTemplate;
use App\Models\GenieAcsSetting;
use App\Models\OntBlockedClient;
use App\Models\OntDevice;
use App\Models\PppoeCustomer;
use App\Models\PppoePayment;
use App\Models\Router;
use App\Models\Voucher;
use App\Services\Audit\AuditLogger;
use App\Services\GenieACS\GenieACSService;
use App\Services\Network\NetworkMapData;
use App\Services\ONT\HotspotOntSetup;
use App\Services\ONT\OntClientService;
use App\Services\ONT\OntLookupService;
use App\Services\ONT\OntSpeedTest;
use App\Services\Payment\PaymentGatewayService;
use App\Services\Pppoe\BillingService;
use App\Services\Pppoe\CustomerLiveStatus;
use App\Services\Pppoe\PppProfileTemplate;
use App\Services\Settings\SnetSettings;
use App\Services\WhatsApp\WaServiceClient;
use App\Support\SerialNumber;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Alat yang boleh dipakai asisten AI WhatsApp. Semua baca-saja, kecuali usulan ganti WiFi yang
 * hanya membuat kode konfirmasi (eksekusi baru terjadi setelah dibalas "/ai ya KODE").
 * Password (PPPoE, WiFi, portal) tidak pernah dikirim ke AI.
 */
class AssistantTools
{
    public const PENDING_TTL_MINUTES = 10;

    /** Perangkat per satu perintah blokir; tiap perangkat butuh beberapa kali bicara dengan modem. */
    private const MAX_BLOCKS = 5;

    /** Chat tiruan untuk tombol "Tanya" di halaman pengaturan; tidak ada di WhatsApp. */
    public const WEB_TEST_CHAT = 'admin-test@g.us';

    /** Alat per jenis chat selain grup admin/teknisi: 'check' = grup cek saja, 'reseller' = grup reseller, 'self' = japri pelanggan. Ditegakkan di call(), bukan hanya di prompt. */
    private const SCOPED_TOOLS = [
        'check' => ['cari_pelanggan', 'status_pelanggan', 'perangkat_terhubung', 'pelanggan_putus', 'semua_ont'],
        'reseller' => ['cari_ont_reseller', 'semua_ont_reseller', 'perangkat_ont_reseller', 'cek_voucher'],
        'self' => ['status_pelanggan', 'tagihan_dan_isolir', 'perangkat_terhubung', 'tes_kecepatan', 'daftar_blokir', 'usul_blokir_perangkat', 'lihat_password_wifi', 'usul_ganti_wifi'],
    ];

    private const SPEED_TEST = ['name' => 'tes_kecepatan', 'description' => 'Ukur kecepatan download internet satu pelanggan SEKARANG, dijalankan oleh modemnya sendiri (tanpa pengaruh WiFi). Butuh ±15-60 detik.',
        'parameters' => ['type' => 'OBJECT', 'properties' => ['id' => ['type' => 'INTEGER', 'description' => 'id pelanggan']], 'required' => ['id']]];

    /** @var list<array{code: string, action: string, summary: string}> usulan yang dibuat pada percakapan ini */
    public array $proposals = [];

    /** @var list<array{customer_id: int, name: string, ssid: ?string, password: string}> password WiFi yang ditempel sistem ke balasan (tidak pernah dikirim ke AI) */
    public array $reveals = [];

    /** true saat alur tambah pelanggan sedang berjalan (balasan berikutnya boleh tanpa kata pemicu) */
    public bool $flowActive = false;

    /** true saat alur selesai (usulan dibuat / dibatalkan) */
    public bool $flowDone = false;

    public function __construct(private readonly CustomerLiveStatus $live, private readonly NetworkMapData $map) {}

    /** @return list<array<string, mixed>> */
    public static function declarations(): array
    {
        $str = fn (string $d) => ['type' => 'STRING', 'description' => $d];

        return [
            ['name' => 'cari_semua', 'description' => 'Pencarian pintar di SEMUA data sistem sekaligus: pelanggan (nama, username, HP, alamat, SN, SSID, tag ONT, catatan), ONT GenieACS (SN, tag/nama, SSID, IP, model), dan voucher. Tahan salah ketik & kata mirip; tiap hasil punya skor kemiripan (100 = persis). Pakai untuk kata kunci umum atau bila jenis datanya belum jelas.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['kata_kunci' => $str('kata kunci apa saja')], 'required' => ['kata_kunci']]],
            ['name' => 'cari_pelanggan', 'description' => 'Cari pelanggan rumahan (PPPoE) dengan pencocokan mirip (tahan typo): nama, username PPPoE, nomor HP, alamat, SN ONT, SSID/tag ONT, catatan. Maksimal 5 kandidat beserta id & skor kemiripan.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['kata_kunci' => $str('nama / username / no HP / alamat / SN / SSID / tag ONT')], 'required' => ['kata_kunci']]],
            ['name' => 'cek_tagihan', 'description' => 'Tagihan pelanggan: bulan yang belum dibayar (nominal, jatuh tempo, menunggak) dan 5 pembayaran terakhir.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['id' => ['type' => 'INTEGER', 'description' => 'id pelanggan']], 'required' => ['id']]],
            ['name' => 'usul_bayar_tagihan', 'description' => 'USULAN catat pembayaran tagihan pelanggan (seperti tombol Bayar di web): lunas, buka isolir otomatis, kirim kwitansi WA. Tidak langsung dijalankan; menghasilkan kode konfirmasi. Bulan/tahun kosong = tagihan tertua yang belum dibayar; nominal kosong = harga bulanan.',
                'parameters' => ['type' => 'OBJECT', 'properties' => [
                    'id' => ['type' => 'INTEGER', 'description' => 'id pelanggan'], 'bulan' => ['type' => 'INTEGER', 'description' => '1-12, opsional'],
                    'tahun' => ['type' => 'INTEGER', 'description' => 'opsional'], 'nominal' => $str('nominal rupiah, opsional (mis. 150000 / 150rb)'),
                    'metode' => $str('cash / transfer / qris / other, bawaan cash'),
                ], 'required' => ['id']]],
            ['name' => 'laporan_tagihan', 'description' => 'Laporan tagihan satu bulan: total pemasukan, jumlah lunas, dan daftar pelanggan yang belum bayar.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['bulan' => ['type' => 'INTEGER', 'description' => '1-12, bawaan bulan ini'], 'tahun' => ['type' => 'INTEGER', 'description' => 'bawaan tahun ini']]]],
            ['name' => 'ringkasan_voucher', 'description' => 'Ringkasan voucher hotspot: jumlah per status, voucher yang sedang aktif, dan yang habis masa aktifnya hari ini, per paket.',
                'parameters' => ['type' => 'OBJECT', 'properties' => new \stdClass]],
            ['name' => 'simpan_memori', 'description' => 'Simpan pelajaran permanen (skill) yang harus selalu kamu ingat: koreksi dari admin, kebiasaan/istilah tim, aturan kerja. Tulis singkat & umum (maks 300 karakter), bukan data pelanggan sesaat.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['isi' => $str('pelajaran/aturan yang diingat')], 'required' => ['isi']]],
            ['name' => 'hapus_memori', 'description' => 'Hapus memori yang salah/usang berdasarkan id (lihat daftar MEMORI di instruksi).',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['id' => ['type' => 'INTEGER', 'description' => 'id memori']], 'required' => ['id']]],
            ['name' => 'detail_pelanggan', 'description' => 'Status lengkap satu pelanggan: sesi PPPoE online/offline, ONT online & inform terakhir, redaman optik RX/TX, isolir, tagihan bulan ini, ODP, router, dan 3 riwayat konfigurasi ONT terakhir.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['id' => ['type' => 'INTEGER', 'description' => 'id pelanggan dari cari_pelanggan']], 'required' => ['id']]],
            ['name' => 'ringkasan_jaringan', 'description' => 'Ringkasan sistem: status tiap router/cabang (online/offline), jumlah pelanggan online/putus/isolir, ODP/ODC/splitter yang semua pelanggannya putus, dan tagihan belum bayar bulan ini.',
                'parameters' => ['type' => 'OBJECT', 'properties' => new \stdClass]],
            ['name' => 'ringkasan_ont', 'description' => 'Ringkasan SEMUA ONT/modem di GenieACS (termasuk ONT hotspot yang bukan pelanggan PPPoE), sama seperti menu Monitor ONT: jumlah total/online/offline per server, daftar ONT offline, dan ONT dengan redaman RX buruk.',
                'parameters' => ['type' => 'OBJECT', 'properties' => new \stdClass]],
            ['name' => 'cari_ont', 'description' => 'Cari ONT di GenieACS berdasarkan SN, nama/tag ONT (mis. nama pemilik hotspot), SSID, IP, atau model. Mengembalikan maksimal 10 ONT beserta status online, inform terakhir, IP, redaman RX/TX, SSID, dan pelanggan terkait.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['kata_kunci' => $str('SN / nama tag / SSID / IP / model')], 'required' => ['kata_kunci']]],
            ['name' => 'lihat_password_wifi', 'description' => 'Tampilkan nama & password WiFi ke grup admin/teknisi, untuk pelanggan rumahan (id) ATAU ONT mana pun di GenieACS termasuk ONT hotspot yang bukan pelanggan (sn_ont dari cari_ont/cari_semua; password dibaca langsung dari ONT). Password TIDAK dikirim ke kamu; sistem menempelkannya di akhir balasanmu. Pakai ini setiap kali diminta password/kode WiFi.',
                'parameters' => ['type' => 'OBJECT', 'properties' => [
                    'id' => ['type' => 'INTEGER', 'description' => 'id pelanggan dari cari_pelanggan (kosongkan bila pakai sn_ont)'],
                    'sn_ont' => $str('SN ONT dari cari_ont / cari_semua, untuk ONT tanpa data pelanggan'),
                ]]],
            ['name' => 'cek_kesalahan_sistem', 'description' => 'Diagnosa kesehatan sistem S.NET: router offline, GenieACS tidak terhubung, WhatsApp gateway, queue worker / cron mati, tugas antrean gagal, dan konfigurasi ONT gagal 24 jam terakhir. Pakai untuk "ada error apa", "kenapa sistem bermasalah", "analisa kesalahan".',
                'parameters' => ['type' => 'OBJECT', 'properties' => new \stdClass]],
            ['name' => 'cari_voucher', 'description' => 'Cek voucher hotspot berdasarkan kode (persis atau sebagian): status, paket, harga, router, masa aktif (belum dipakai / aktif sampai kapan & sisa waktu / habis), sesi aktif.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['kode' => $str('kode/username voucher')], 'required' => ['kode']]],
            ['name' => 'daftar_router_dan_paket', 'description' => 'Daftar router/cabang (id & nama), paket PPPoE yang dipakai, dan template hotspot. Pakai sebelum mengusulkan pelanggan baru atau setting hotspot.',
                'parameters' => ['type' => 'OBJECT', 'properties' => new \stdClass]],
            ['name' => 'usul_tambah_pelanggan', 'description' => 'USULAN tambah pelanggan rumahan PPPoE baru (akun MikroTik + RADIUS, konfigurasi ONT otomatis bila ada SN, WA selamat datang bila ada no HP). Tidak langsung dijalankan; menghasilkan kode konfirmasi. Tanyakan data wajib yang belum ada (nama, paket, harga, router bila lebih dari satu).',
                'parameters' => ['type' => 'OBJECT', 'properties' => [
                    'nama' => $str('nama lengkap pelanggan'), 'no_hp' => $str('nomor WhatsApp, opsional'), 'alamat' => $str('alamat, opsional'),
                    'router' => $str('nama atau id router/cabang; kosong bila hanya satu router'), 'paket' => $str('nama profil/paket PPPoE di MikroTik'),
                    'harga' => ['type' => 'INTEGER', 'description' => 'harga bulanan rupiah'], 'gratis' => ['type' => 'BOOLEAN', 'description' => 'true bila tanpa tagihan'],
                    'jatuh_tempo' => ['type' => 'INTEGER', 'description' => 'tanggal jatuh tempo 1-28, bawaan 1'],
                    'sn_ont' => $str('SN ONT, opsional'), 'vlan' => ['type' => 'INTEGER', 'description' => 'VLAN PPPoE, kosong = ikut template'],
                    'nama_wifi' => $str('nama WiFi, opsional (bawaan "S.NET - nama depan")'), 'password_wifi' => $str('password WiFi 8-63, opsional (bawaan = password PPPoE)'),
                ], 'required' => ['nama', 'paket']]],
            ['name' => 'usul_setting_hotspot', 'description' => 'USULAN setting ONT hotspot (seperti menu Setting ONT Hotspot): tag nama pemilik ke ONT di GenieACS lalu terapkan template hotspot. Tidak langsung dijalankan; menghasilkan kode konfirmasi.',
                'parameters' => ['type' => 'OBJECT', 'properties' => [
                    'sn_ont' => $str('SN ONT'), 'nama' => $str('nama pemilik / komentar ONT (maks 32)'), 'template_id' => ['type' => 'INTEGER', 'description' => 'id template hotspot, kosong = default'],
                ], 'required' => ['sn_ont', 'nama']]],
            ['name' => 'usul_push_ont_pelanggan', 'description' => 'USULAN konfigurasi ulang ONT pelanggan rumahan yang sudah ada (PPPoE + hotspot bila ada di template). Tidak langsung dijalankan; menghasilkan kode konfirmasi.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['id' => ['type' => 'INTEGER', 'description' => 'id pelanggan']], 'required' => ['id']]],
            ['name' => 'cek_sn_ont', 'description' => 'LANGKAH 1 tambah pelanggan (seperti web): cek SN ONT di semua GenieACS. Hasil: tidak ditemukan / offline / online + model, server, dan apakah SN sudah dipakai pelanggan atau tag hotspot. SN bisa dari teks atau dibaca dari foto label/barcode.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['sn' => $str('SN ONT (PON SN mis. ZTEGC1234567 / HWTC79FC699D / FHTT…, atau hex 16 digit)')], 'required' => ['sn']]],
            ['name' => 'usul_hapus_pelanggan', 'description' => 'USULAN hapus pelanggan rumahan: hapus akun PPPoE di MikroTik & RADIUS, putus sesinya, dan hapus datanya dari S.NET. Tidak langsung dijalankan; menghasilkan kode konfirmasi.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['id' => ['type' => 'INTEGER', 'description' => 'id pelanggan dari cari_pelanggan']], 'required' => ['id']]],
            ['name' => 'akhiri_alur', 'description' => 'Panggil bila pengguna membatalkan alur tambah pelanggan, atau alur sudah tidak perlu dilanjutkan.',
                'parameters' => ['type' => 'OBJECT', 'properties' => new \stdClass]],
            self::SPEED_TEST,
            ['name' => 'usul_ganti_wifi', 'description' => 'Buat USULAN ganti nama dan/atau password WiFi ONT pelanggan. Tidak langsung dijalankan: menghasilkan kode konfirmasi yang harus dibalas admin. Password minimal 8 karakter.',
                'parameters' => ['type' => 'OBJECT', 'properties' => [
                    'id' => ['type' => 'INTEGER', 'description' => 'id pelanggan'],
                    'password_baru' => $str('password WiFi baru (8-63 karakter), kosongkan bila hanya ganti nama'),
                    'nama_wifi_baru' => $str('nama WiFi (SSID) baru, kosongkan bila tidak diganti'),
                ], 'required' => ['id']]],
        ];
    }

    /** @return list<array<string, mixed>> alat untuk jenis chat ini */
    public static function declarationsFor(string $scope): array
    {
        if ($scope === 'staff') {
            return self::declarations();
        }
        $id = ['id' => ['type' => 'INTEGER', 'description' => 'id pelanggan']];
        $scoped = [
            ['name' => 'cari_pelanggan', 'description' => 'Cari pelanggan rumahan berdasarkan nama atau nama WiFi (tahan salah ketik). Maksimal 5 kandidat beserta id.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['kata_kunci' => ['type' => 'STRING', 'description' => 'nama pelanggan / nama WiFi']], 'required' => ['kata_kunci']]],
            ['name' => 'status_pelanggan', 'description' => 'Kondisi satu pelanggan: internet online/putus dan sejak kapan, modem menyala/mati, redaman sinyal, kondisi cabang, nama WiFi.',
                'parameters' => ['type' => 'OBJECT', 'properties' => $id, 'required' => ['id']]],
            ['name' => 'tagihan_dan_isolir', 'description' => 'Tagihan pelanggan (bulan yang belum dibayar, nominal, jatuh tempo, menunggak atau belum, pembayaran terakhir), status isolir beserta sebabnya, dan cara bayar.',
                'parameters' => ['type' => 'OBJECT', 'properties' => $id, 'required' => ['id']]],
            ['name' => 'perangkat_terhubung', 'description' => 'Jumlah perangkat (HP, laptop, TV) yang sedang tersambung ke modem satu pelanggan, dibaca langsung dari modem.',
                'parameters' => ['type' => 'OBJECT', 'properties' => $id, 'required' => ['id']]],
            ['name' => 'pelanggan_putus', 'description' => 'Daftar semua pelanggan rumahan yang internetnya sedang putus/off, per cabang, beserta jumlah yang online.',
                'parameters' => ['type' => 'OBJECT', 'properties' => new \stdClass]],
            ['name' => 'semua_ont', 'description' => 'Cek SEMUA ONT/modem pelanggan rumahan sekaligus: jumlah menyala/mati/sinyal lemah, lalu kondisi tiap modem (menyala atau mati, terakhir terlihat, kekuatan sinyal, internet online atau putus) per pelanggan.',
                'parameters' => ['type' => 'OBJECT', 'properties' => new \stdClass]],
            ['name' => 'cari_ont_reseller', 'description' => 'Cari ONT/modem hotspot milik reseller berdasarkan nama reseller/tempat, nama WiFi, atau SN (tahan salah ketik). Maksimal 5, beserta id dan kondisinya: menyala/mati, terakhir terlihat, kekuatan sinyal.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['kata_kunci' => ['type' => 'STRING', 'description' => 'nama reseller / tempat / nama WiFi / SN']], 'required' => ['kata_kunci']]],
            ['name' => 'semua_ont_reseller', 'description' => 'Cek SEMUA ONT/modem reseller sekaligus: jumlah menyala/mati/sinyal lemah, lalu kondisi tiap ONT, yang bermasalah lebih dulu.',
                'parameters' => ['type' => 'OBJECT', 'properties' => new \stdClass]],
            ['name' => 'perangkat_ont_reseller', 'description' => 'Jumlah perangkat (HP, laptop, TV) yang sedang tersambung ke satu ONT reseller, dibaca langsung dari modem.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['id' => ['type' => 'INTEGER', 'description' => 'id ONT dari cari_ont_reseller / semua_ont_reseller']], 'required' => ['id']]],
            ['name' => 'cek_voucher', 'description' => 'Status voucher hotspot berdasarkan kode lengkap: belum dipakai, aktif (sisa waktu), atau habis.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['kode' => ['type' => 'STRING', 'description' => 'kode voucher PERSIS seperti ditulis pengguna; beberapa kode dipisah spasi']], 'required' => ['kode']]],
            self::SPEED_TEST,
            ['name' => 'daftar_blokir', 'description' => 'Daftar perangkat yang SEDANG diblokir di modem pelanggan, dan yang blokirnya sudah dibuka. Dibaca ulang dari modem.',
                'parameters' => ['type' => 'OBJECT', 'properties' => $id, 'required' => ['id']]],
            ['name' => 'usul_blokir_perangkat', 'description' => 'Blokir atau buka blokir perangkat di modem pelanggan, boleh beberapa sekaligus. Blokir baru dijalankan setelah pelanggan membalas YA satu kali; buka blokir langsung dijalankan. Kode diambil dari perangkat_terhubung (untuk blokir) atau daftar_blokir (untuk buka blokir).',
                'parameters' => ['type' => 'OBJECT', 'properties' => $id + ['kode' => ['type' => 'STRING', 'description' => 'kode 4 karakter; beberapa perangkat dipisah koma, mis. "1A2B, 33FF"'], 'buka' => ['type' => 'BOOLEAN', 'description' => 'true = buka blokir']], 'required' => ['id', 'kode']]],
            ['name' => 'lihat_password_wifi', 'description' => 'Tampilkan nama & kode/password WiFi milik pelanggan ini. Kodenya TIDAK dikirim ke kamu; sistem menempelkannya di akhir balasanmu.',
                'parameters' => ['type' => 'OBJECT', 'properties' => $id, 'required' => ['id']]],
            ['name' => 'usul_ganti_wifi', 'description' => 'Siapkan ganti kode/password WiFi. Belum dijalankan sampai pelanggan membalas YA.',
                'parameters' => ['type' => 'OBJECT', 'properties' => $id + ['password_baru' => ['type' => 'STRING', 'description' => 'kode/password WiFi baru PERSIS seperti ditulis pelanggan (huruf besar/kecil sama), 8-63 karakter']], 'required' => ['id', 'password_baru']]],
        ];

        return array_values(array_filter($scoped, fn ($t) => in_array($t['name'], self::SCOPED_TOOLS[$scope], true)));
    }

    /**
     * @param  array<string, mixed>  $args
     * @param  array{group: string, sender: string, scope?: string, customer_ids?: list<int>}  $ctx
     * @return array<string, mixed>
     */
    public function call(string $name, array $args, array $ctx): array
    {
        $scope = $ctx['scope'] ?? 'staff';
        if ($scope !== 'staff') {
            if (! in_array($name, self::SCOPED_TOOLS[$scope] ?? [], true)) {
                return ['error' => 'Tidak diizinkan di chat ini.'];
            }
            $id = (int) ($args['id'] ?? 0);
            // Japri: hanya data pelanggan yang nomor HP-nya sama dengan nomor pengirim.
            if ($scope === 'self' && ! in_array($id, $ctx['customer_ids'] ?? [], true)) {
                return ['error' => 'Hanya bisa untuk WiFi yang terdaftar atas nomor WhatsApp ini.'];
            }

            return match ($name) {
                'cari_pelanggan' => $this->searchPublic((string) ($args['kata_kunci'] ?? '')),
                'status_pelanggan' => $this->publicStatus($id),
                'tagihan_dan_isolir' => $this->ownBills($id),
                'perangkat_terhubung' => $this->connectedDevices($id, withNames: $scope === 'self'),
                'pelanggan_putus' => $this->offlineCustomers(),
                'semua_ont' => $this->customerOnts(),
                'cari_ont_reseller' => $this->searchResellerOnt((string) ($args['kata_kunci'] ?? '')),
                'semua_ont_reseller' => $this->allResellerOnts(),
                'perangkat_ont_reseller' => ($d = $this->resellerOnts()->firstWhere('id', $id)) ? $this->devicesOn($d, (string) self::ontName($d), withNames: false) : ['error' => 'ONT reseller tidak ditemukan.'],
                'cek_voucher' => ['hasil' => app(VoucherCheckReply::class)->for('cek voucher '.($args['kode'] ?? ''), 'Kode voucher belum disebut.')],
                'tes_kecepatan' => $this->speedTest($id, $ctx),
                'daftar_blokir' => $this->blockList($id),
                'usul_blokir_perangkat' => $this->proposeBlock($id, (string) ($args['kode'] ?? ''), ! filter_var($args['buka'] ?? false, FILTER_VALIDATE_BOOL), $ctx),
                'lihat_password_wifi' => $this->revealWifi($id, '', $ctx),
                'usul_ganti_wifi' => $this->proposeWifi($id, $args['password_baru'] ?? null, null, $ctx),
            };
        }

        return match ($name) {
            'cari_semua' => $this->searchAll((string) ($args['kata_kunci'] ?? '')),
            'cari_pelanggan' => $this->search((string) ($args['kata_kunci'] ?? '')),
            'cek_tagihan' => $this->bills((int) ($args['id'] ?? 0)),
            'usul_bayar_tagihan' => $this->proposePayment($args, $ctx),
            'laporan_tagihan' => $this->billingReport((int) ($args['bulan'] ?? 0) ?: now()->month, (int) ($args['tahun'] ?? 0) ?: now()->year),
            'ringkasan_voucher' => $this->voucherSummary(),
            'simpan_memori' => $this->remember((string) ($args['isi'] ?? ''), $ctx),
            'hapus_memori' => $this->forget((int) ($args['id'] ?? 0), $ctx),
            'detail_pelanggan' => $this->detail((int) ($args['id'] ?? 0)),
            'ringkasan_jaringan' => $this->summary(),
            'ringkasan_ont' => $this->ontSummary(),
            'cari_ont' => $this->searchOnt((string) ($args['kata_kunci'] ?? '')),
            'cek_sn_ont' => $this->checkSn((string) ($args['sn'] ?? '')),
            'usul_hapus_pelanggan' => $this->proposeDelete((int) ($args['id'] ?? 0), $ctx),
            'akhiri_alur' => (function () {
                $this->flowDone = true;

                return ['ok' => true];
            })(),
            'cek_kesalahan_sistem' => $this->systemCheck(),
            'cari_voucher' => $this->searchVoucher((string) ($args['kode'] ?? '')),
            'daftar_router_dan_paket' => $this->routersAndPackages(),
            'usul_tambah_pelanggan' => $this->proposeCustomer($args, $ctx),
            'usul_setting_hotspot' => $this->proposeHotspot((string) ($args['sn_ont'] ?? ''), (string) ($args['nama'] ?? ''), $args['template_id'] ?? null, $ctx),
            'usul_push_ont_pelanggan' => $this->proposePush((int) ($args['id'] ?? 0), $ctx),
            'lihat_password_wifi' => $this->revealWifi((int) ($args['id'] ?? 0), (string) ($args['sn_ont'] ?? ''), $ctx),
            'tes_kecepatan' => $this->speedTest((int) ($args['id'] ?? 0), $ctx),
            'usul_ganti_wifi' => $this->proposeWifi((int) ($args['id'] ?? 0), $args['password_baru'] ?? null, $args['nama_wifi_baru'] ?? null, $ctx),
            default => ['error' => "Alat {$name} tidak dikenal."],
        };
    }

    /** Teks untuk dicocokkan: huruf kecil, hanya huruf/angka dipisah spasi. */
    private static function norm(?string $s): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower((string) $s)));
    }

    /**
     * Skor kemiripan 0-100 antara kata kunci dan teks: 100 bila memuat persis, 95 bila awalan kata,
     * selain itu rata-rata kemiripan tiap kata (Levenshtein) agar salah ketik kecil tetap ketemu.
     */
    public static function similarity(string $needle, ?string $hay): int
    {
        [$n, $h] = [self::norm($needle), self::norm($hay)];
        if ($n === '' || $h === '') {
            return 0;
        }
        if (str_contains(str_replace(' ', '', $h), str_replace(' ', '', $n))) {
            return 100;
        }
        $words = explode(' ', $h);
        $scores = array_map(function (string $t) use ($words) {
            $best = 0;
            foreach ($words as $w) {
                $best = max($best, str_starts_with($w, $t) ? 95 : (int) round((1 - levenshtein($t, $w) / max(strlen($t), strlen($w))) * 100));
            }

            return $best;
        }, explode(' ', $n));

        return (int) round(array_sum($scores) / count($scores));
    }

    /** Skor minimal agar dianggap mirip. */
    private const MIN_SCORE = 75;

    /** @return Collection<int, array{c: PppoeCustomer, skor: int, cocok_di: string}> */
    private function matchCustomers(string $q, int $limit = 5, bool $public = false)
    {
        $digits = preg_replace('/\D/', '', $q);
        $sn = array_map('strtoupper', SerialNumber::variants($q));
        $snaps = OntDevice::get(['serial_number', 'parameters_snapshot'])->keyBy(fn ($d) => strtoupper((string) $d->serial_number));

        return PppoeCustomer::with('router:id,name')->get()->map(function (PppoeCustomer $c) use ($q, $digits, $sn, $snaps, $public) {
            $snap = (array) ($snaps[strtoupper((string) $c->ont_sn)]->parameters_snapshot ?? []);
            $fields = [
                'nama' => $c->full_name, 'username' => $c->pppoe_username, 'alamat' => $c->address, 'catatan' => $c->notes,
                'ssid' => implode(' ', array_filter([$c->ont_wifi_ssid, $snap['ssid_24'] ?? null, $snap['ssid_5g'] ?? null])),
                'tag_ont' => implode(' ', array_filter([$snap['acs_tag'] ?? null, ...(array) ($snap['tags'] ?? [])])),
            ];
            if ($public) {
                unset($fields['alamat'], $fields['catatan']);
            }
            $scores = array_map(fn ($v) => self::similarity($q, $v), $fields);
            if ($c->ont_sn !== '' && in_array(strtoupper($c->ont_sn), $sn, true)) {
                $scores['sn_ont'] = 100;
            }
            if (! $public && strlen($digits) >= 6 && str_contains(preg_replace('/\D/', '', (string) $c->phone), substr($digits, -9))) {
                $scores['no_hp'] = 100;
            }
            arsort($scores);

            return ['c' => $c, 'skor' => (int) reset($scores), 'cocok_di' => (string) key($scores)];
        })->filter(fn ($m) => $m['skor'] >= self::MIN_SCORE)->sortByDesc('skor')->take($limit)->values();
    }

    /** @return array<string, mixed> */
    private function search(string $q): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) {
            return ['error' => 'Kata kunci terlalu pendek.'];
        }
        $rows = $this->matchCustomers($q);
        // Tidak ada pelanggan rumahan: tawarkan ONT mirip (ONT hotspot/voucher sering tanpa data pelanggan).
        $onts = $rows->isEmpty() ? ($this->searchOnt($q)['ont'] ?? []) : [];

        return ($onts ? ['ont_mirip' => $onts, 'catatan' => 'Tidak ada pelanggan rumahan dengan nama ini, tetapi ada ONT yang mirip. Tanyakan ke pengguna apakah ONT ini yang dimaksud, lalu lanjutkan dengan sn_ont-nya.'] : []) + ['jumlah' => $rows->count(), 'pelanggan' => $rows->map(fn ($m) => [
            'id' => $m['c']->id, 'nama' => $m['c']->full_name, 'username' => $m['c']->pppoe_username, 'router' => $m['c']->router?->name,
            'status' => $m['c']->status, 'sn_ont' => $m['c']->ont_sn ?: null, 'skor' => $m['skor'], 'cocok_di' => $m['cocok_di'],
        ])->all()] + $this->confirmNote($rows->pluck('skor')->all());
    }

    /** Catatan untuk AI bila hasil tidak tunggal & persis: minta konfirmasi dulu. */
    private function confirmNote(array $scores): array
    {
        return count($scores) === 1 && $scores[0] === 100 ? [] : ['catatan' => count($scores) === 0
            ? 'Tidak ada yang mirip. Minta kata kunci lain (nama, no HP, SN, SSID, tag ONT).'
            : 'Hasil berupa kandidat mirip: tampilkan pilihannya & minta konfirmasi pengguna mana yang dimaksud sebelum melanjutkan.'];
    }

    /** @return array<string, mixed> */
    private function searchAll(string $q): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) {
            return ['error' => 'Kata kunci terlalu pendek.'];
        }
        $customers = $this->search($q);
        $onts = $this->searchOnt($q);
        $vouchers = Voucher::with('profile:id,name')->where('username', 'like', '%'.addcslashes($q, '%_').'%')->limit(5)->get()
            ->map(fn (Voucher $v) => ['kode' => $v->username, 'status' => $v->status, 'paket' => $v->profile?->name])->all();
        $scores = [...array_column($customers['pelanggan'] ?? [], 'skor'), ...array_column($onts['ont'] ?? [], 'skor'), ...array_fill(0, count($vouchers), 100)];

        return ['pelanggan' => $customers['pelanggan'] ?? [], 'ont' => $onts['ont'] ?? [], 'voucher' => $vouchers] + $this->confirmNote($scores);
    }

    /** Pencarian untuk grup cek saja: hanya lewat nama/username/SSID/tag, tanpa membuka nomor HP, alamat, atau SN. */
    private function searchPublic(string $q): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) {
            return ['error' => 'Kata kunci terlalu pendek.'];
        }
        $rows = $this->matchCustomers($q, public: true);

        return ['pelanggan' => $rows->map(fn ($m) => ['id' => $m['c']->id, 'nama' => $m['c']->full_name, 'cabang' => $m['c']->router?->name, 'skor' => $m['skor']])->all()]
            + $this->confirmNote($rows->pluck('skor')->all());
    }

    /** Kondisi pelanggan tanpa data pribadi (nomor HP, alamat, tagihan, IP, username). */
    private function publicStatus(int $id): array
    {
        $d = $this->detail($id);
        if (isset($d['error'])) {
            return $d;
        }

        return [
            'nama' => $d['nama'],
            'layanan' => $d['status_akun'] === 'active' ? 'aktif' : 'sedang dibatasi/nonaktif — minta pelanggan menghubungi admin S.NET',
            'cabang' => $d['router'],
            'internet' => array_diff_key($d['pppoe'], ['ip' => 1, 'alasan_putus' => 1]),
            'modem' => $d['ont'] ? array_diff_key($d['ont'], ['sn' => 1, 'tx_dbm' => 1]) : 'belum terdaftar',
        ];
    }

    /** Perangkat yang tersambung sekarang menurut tabel LAN Host modem. Nama perangkat hanya untuk pemiliknya. */
    private function connectedDevices(int $id, bool $withNames): array
    {
        $c = PppoeCustomer::find($id);
        $device = $c && $c->ont_sn !== '' ? OntDevice::whereIn('serial_number', SerialNumber::variants($c->ont_sn))->first() : null;
        if (! $device) {
            return ['error' => $c ? "Modem {$c->full_name} belum terdaftar di sistem." : "Pelanggan id {$id} tidak ditemukan."];
        }

        return $this->devicesOn($device, $c->full_name, $withNames);
    }

    /** @return array<string, mixed> */
    private function devicesOn(OntDevice $device, string $name, bool $withNames): array
    {
        $read = $this->readClients($device);
        if ($read === null) {
            return ['error' => 'Modem tidak menjawab (mati, kabel putus, atau server modem sedang tidak terhubung), jumlah perangkat tidak bisa dibaca.'];
        }
        $row = fn (array $p) => ['nama' => $p['name'] ?? 'tanpa nama', 'kode' => self::clientCode($p['mac']), 'lewat' => $p['via']];
        $on = collect($read['clients'])->filter(fn ($p) => $p['active'] !== false && ! $p['blocked']);
        $wifi = $on->filter(fn ($p) => str_starts_with((string) $p['via'], 'WiFi'))->count();

        return ['nama' => $name, 'jumlah_perangkat' => $on->count(), 'lewat_wifi' => $wifi, 'lewat_kabel_atau_lainnya' => $on->count() - $wifi]
            + ($withNames ? [
                'perangkat' => $on->take(30)->map($row)->values()->all(),
                'diblokir' => collect($read['clients'])->where('blocked', true)->take(30)->map($row)->values()->all(),
                'modem_mendukung_blokir' => $read['can_block'],
            ] : []);
    }

    /**
     * Membaca modem butuh belasan detik; pertanyaan beruntun memakai hasil semenit terakhir.
     *
     * @return array{can_block: bool, clients: list<array<string, mixed>>}|null null = modem tidak menjawab
     */
    private function readClients(OntDevice $device): ?array
    {
        return Cache::remember(self::clientsKey($device), 60, fn () => rescue(fn () => app(OntClientService::class)->read($device), null, report: false));
    }

    private static function clientsKey(OntDevice $device): string
    {
        return "ai.ont-clients.{$device->id}";
    }

    /** Penanda perangkat untuk AI & pelanggan: 4 karakter terakhir MAC (MAC lengkap tidak dikirim ke AI). */
    private static function clientCode(string $mac): string
    {
        return substr(strtoupper((string) preg_replace('/[^0-9A-Fa-f]/', '', $mac)), -4);
    }

    /** @return array<string, mixed> */
    private function speedTest(int $id, array $ctx): array
    {
        $c = PppoeCustomer::find($id);
        $link = ['tautan_tes_dari_hp' => route('speedtest')];
        if (! $device = $c?->ontDevice()) {
            return ['error' => $c ? 'Modem belum terdaftar di sistem.' : "Pelanggan id {$id} tidak ditemukan."] + $link;
        }
        $key = "ai.speedtest.{$device->id}";
        if (($result = Cache::get($key)) === null) {
            // Tes memenuhi jalur internet pelanggan selama beberapa detik.
            if (($ctx['scope'] ?? 'staff') === 'self' && ! RateLimiter::attempt("{$key}.attempts", 4, fn () => true, 3600)) {
                return ['error' => 'Tes kecepatan sudah 4 kali dalam satu jam. Coba lagi nanti.'] + $link;
            }
            $this->tellToWait($c, $ctx);
            try {
                $result = app(OntSpeedTest::class)->download($device);
            } catch (\RuntimeException $e) {
                return ['error' => $e::class === \RuntimeException::class ? $e->getMessage() : 'Server modem sedang tidak bisa dihubungi.'] + $link;
            }
            Cache::put($key, $result, 120);
        }

        return ['nama' => $c->full_name, 'download_mbps' => $result['mbps'], 'server_tes' => $result['server'],
            'catatan' => 'Diukur langsung oleh modem dengan satu koneksi, tanpa WiFi, jadi bisa lebih rendah dari aplikasi Speedtest di HP, apalagi bila perangkat lain sedang memakai internet. Untuk hasil Speedtest lengkap (download, upload, ping) pakai tautan.'] + $link;
    }

    /** Tes butuh sampai dua menit: kabari dulu supaya tidak disangka diam. */
    private function tellToWait(PppoeCustomer $c, array $ctx): void
    {
        if ($ctx['group'] === self::WEB_TEST_CHAT) {
            return;
        }
        $wa = app(WaServiceClient::class);
        $wa->call('POST', '/api/send', [
            'phone' => str_ends_with($ctx['group'], '@g.us') ? $ctx['group'] : $ctx['sender'],
            'message' => "⏳ Mohon tunggu, saya sedang mengukur kecepatan internet *{$c->full_name}* lewat modem. Biasanya 15-60 detik, paling lama 2 menit.\n\nSupaya hasilnya tepat, jangan menonton video atau mengunduh dulu ya.",
        ], 15);
        // Mengirim pesan mematikan tanda "sedang mengetik…"; nyalakan lagi selama tes.
        $wa->call('POST', '/api/typing', ['jid' => $ctx['group'], 'state' => 'composing', 'seconds' => 150], 5);
    }

    /** @return array<string, mixed> */
    private function blockList(int $id): array
    {
        if (! $device = PppoeCustomer::find($id)?->ontDevice()) {
            return ['error' => 'Modem belum terdaftar di sistem.'];
        }
        $read = $this->readClients($device);
        if ($read && ! $read['can_block']) {
            return ['error' => 'Modem ini belum mendukung blokir perangkat.'];
        }
        $rows = OntBlockedClient::where('ont_device_id', $device->id)->get()->keyBy(fn ($r) => strtoupper($r->mac));
        $row = fn (string $mac, ?string $name) => ['nama' => $name ?? 'tanpa nama', 'kode' => self::clientCode($mac)];
        // Modem tidak menjawab: pakai catatan terakhir di database.
        $blocked = $read ? collect($read['clients'])->where('blocked', true) : $rows->whereNull('unblocked_at')->map(fn ($r) => ['mac' => $r->mac, 'name' => $r->name]);

        return [
            'sumber' => $read ? 'dibaca dari modem' : 'catatan terakhir; modem sedang tidak menjawab',
            'sedang_diblokir' => $blocked->take(30)->map(fn ($p) => $row($p['mac'], $p['name']) + ['sejak' => ($rows[strtoupper($p['mac'])] ?? null)?->blocked_at->format('d-m-Y H:i')])->values()->all(),
            'sudah_dibuka' => $rows->whereNotNull('unblocked_at')->sortByDesc('unblocked_at')->take(10)->map(fn ($r) => $row($r->mac, $r->name) + ['dibuka' => $r->unblocked_at->format('d-m-Y H:i')])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function proposeBlock(int $id, string $codes, bool $block, array $ctx): array
    {
        $c = PppoeCustomer::find($id);
        $device = $c?->ontDevice();
        $read = $device ? $this->readClients($device) : null;
        $codes = array_values(array_unique(array_filter(array_map(self::clientCode(...), preg_split('/[\s,;]+/', $codes)))));
        $error = match (true) {
            ! $device => 'Modem belum terdaftar di sistem.',
            $read === null => 'Modem tidak menjawab, blokir belum bisa diubah.',
            ! $read['can_block'] => 'Modem ini belum mendukung blokir perangkat. Sarankan ganti kode WiFi supaya perangkat yang tidak dikenal terputus.',
            $codes === [] => 'Kode perangkat belum disebut.',
            count($codes) > self::MAX_BLOCKS => 'Maksimal '.self::MAX_BLOCKS.' perangkat sekaligus.',
            default => null,
        };
        $targets = [];
        foreach ($error ? [] : $codes as $code) {
            $found = collect($read['clients'])->filter(fn ($p) => self::clientCode($p['mac']) === $code)->values();
            if ($found->count() !== 1) {
                return ['error' => "Perangkat dengan kode {$code} tidak ditemukan atau lebih dari satu. Baca daftarnya lagi; bila tetap, arahkan ke portal pelanggan."];
            }
            if ($found[0]['blocked'] !== $block) {
                $targets[] = ['mac' => $found[0]['mac'], 'label' => ($found[0]['name'] ?? 'tanpa nama')." (kode {$code})"];
            }
        }
        $error ??= $targets === [] ? ($block ? 'Perangkat itu sudah diblokir.' : 'Perangkat itu tidak sedang diblokir.') : null;
        if ($error) {
            return ['error' => $error];
        }
        // Membuka blokir tidak memutus siapa pun, jadi tidak perlu konfirmasi lagi.
        if (! $block) {
            return ['sudah_dijalankan' => true] + $this->applyBlock($c, $targets, false);
        }

        return $this->propose('block_clients', ['customer_id' => $c->id, 'clients' => $targets], 'Blokir '.implode(', ', array_column($targets, 'label'))." di WiFi {$c->full_name}", $ctx);
    }

    /**
     * @param  list<array{mac: string, label: string}>  $targets
     * @return array{berhasil: list<string>, gagal: list<string>}
     */
    public function applyBlock(PppoeCustomer $customer, array $targets, bool $block): array
    {
        $device = $customer->ontDevice();
        $clients = app(OntClientService::class);
        $result = ['berhasil' => [], 'gagal' => []];
        $deadline = now()->addSeconds(100); // job asisten dibatasi 180 detik
        foreach ($targets as $t) {
            try {
                if (! $device || now()->gt($deadline)) {
                    throw new \RuntimeException($device ? 'Belum sempat dijalankan karena modem lambat. Coba lagi.' : 'Modem belum terdaftar.');
                }
                $list = $block ? $clients->block($device, $t['mac']) : $clients->unblock($device, $t['mac']);
                // Hasil terbaru dari modem langsung dipakai pertanyaan berikutnya.
                Cache::put(self::clientsKey($device), $list, 60);
                app(AuditLogger::class)->log($block ? 'ont.client_blocked' : 'ont.client_unblocked', $device, ['mac' => $t['mac'], 'wa_customer_id' => $customer->id]);
                $result['berhasil'][] = $t['label'];
            } catch (\Throwable $e) {
                $device && Cache::forget(self::clientsKey($device));
                // OntClientService melempar RuntimeException polos dengan penjelasan yang aman dibaca pelanggan.
                $known = $e::class === \RuntimeException::class;
                $known || report($e);
                $result['gagal'][] = "{$t['label']}: ".($known ? $e->getMessage() : 'Modem tidak dapat dihubungi. Pastikan modem menyala lalu coba lagi.');
            }
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function offlineCustomers(): array
    {
        $online = $this->onlineUsernames();
        $customers = PppoeCustomer::where('status', 'active')->orderBy('full_name')->get(['id', 'router_id', 'pppoe_username', 'full_name'])->groupBy('router_id');

        return ['cabang' => Router::whereIn('id', $customers->keys())->orderBy('name')->get()->map(function (Router $r) use ($customers, $online) {
            if (($state = $r->connectionState()) !== 'online') {
                return ['nama' => $r->name, 'koneksi' => $state, 'catatan' => 'Cabang tidak terhubung ke server, status tiap pelanggan tidak bisa dipastikan.'];
            }
            [$on, $off] = $customers[$r->id]->partition(fn ($c) => $online->has($c->pppoe_username));

            return ['nama' => $r->name, 'koneksi' => $state, 'online' => $on->count(), 'putus' => $off->count(), 'daftar_putus' => $off->take(40)->map(fn ($c) => ['id' => $c->id, 'nama' => $c->full_name])->values()->all()];
        })->all()];
    }

    /** Tagihan & isolir untuk pemilik akun (japri). */
    private function ownBills(int $id): array
    {
        $bills = $this->bills($id);
        $c = PppoeCustomer::find($id);
        if (! $c) {
            return $bills;
        }

        return array_diff_key($bills, ['status_akun' => 1]) + [
            'terisolir' => $c->status === 'isolated',
            'isolir' => $c->status === 'isolated' ? [
                'sejak' => $c->isolated_at?->toDateTimeString(),
                // Isolir manual mencatat nama petugas, cukup diarahkan ke admin.
                'sebab' => str_starts_with((string) $c->isolated_reason, 'Auto-isolir:') ? trim(substr($c->isolated_reason, 12)) : 'dibatasi oleh admin, tanyakan ke admin',
                'terbuka_lagi' => 'otomatis setelah tagihan yang menunggak lunas tercatat di sistem',
            ] : null,
            'layanan_nonaktif' => ! in_array($c->status, ['active', 'isolated'], true),
            'cara_bayar' => app(PaymentGatewayService::class)->available() !== []
                ? 'Bayar online lewat portal pelanggan: '.route('portal.login').' — atau hubungi admin untuk cara lain.'
                : 'Hubungi admin untuk cara pembayaran. Tagihan juga bisa dilihat di portal: '.route('portal.login'),
        ];
    }

    /**
     * Semua ONT pelanggan rumahan, yang bermasalah lebih dulu. Tanpa SN, IP, atau data pribadi (dipakai di grup cek saja).
     *
     * @return array<string, mixed>
     */
    private function customerOnts(): array
    {
        $this->freshOnts();
        $stale = $this->staleServers();
        $devices = OntDevice::get(['id', 'serial_number', 'last_inform_at', 'parameters_snapshot', 'genie_acs_setting_id'])->keyBy(fn ($d) => strtoupper((string) $d->serial_number));
        $online = $this->onlineUsernames();
        $customers = PppoeCustomer::with('router')->orderBy('full_name')->get();

        $rows = $customers->filter(fn ($c) => (string) $c->ont_sn !== '')->map(function (PppoeCustomer $c) use ($devices, $online, $stale) {
            $d = collect(SerialNumber::variants($c->ont_sn))->map(fn ($sn) => $devices[strtoupper($sn)] ?? null)->first(fn ($d) => $d !== null);

            return [
                'nama' => $c->full_name, 'cabang' => $c->router?->name,
            ] + self::ontCondition($d, $stale) + [
                'internet' => match (true) {
                    $online->has($c->pppoe_username) => 'online',
                    $c->status !== 'active' => 'dibatasi/nonaktif',
                    $c->router?->connectionState() !== 'online' => 'belum bisa dipastikan',
                    default => 'putus',
                },
            ];
        });
        $sorted = $rows->sortBy(fn ($r) => match (true) {
            $r['modem'] !== 'menyala' => 0,
            $r['internet'] !== 'online' || $r['sinyal'] === 'lemah' => 1,
            default => 2,
        });

        return [
            'total_ont' => $rows->count(), 'per_kondisi_modem' => $rows->countBy('modem')->all(), 'sinyal_lemah' => $rows->where('sinyal', 'lemah')->count(),
            'pelanggan_tanpa_ont_terdaftar' => $customers->count() - $rows->count(),
            // shortcut: 60 ONT per jawaban (batas token AI), jadikan per cabang bila pelanggan rumahan jauh lebih banyak.
            'ditampilkan' => min(60, $rows->count()), 'ont' => $sorted->take(60)->map(fn ($r) => array_filter($r, fn ($v) => $v !== null))->values()->all(),
        ];
    }

    /** @return list<int> server modem yang tidak bisa dibaca (freshOnts() gagal, data > 5 menit): data lamanya jangan disebut "mati" */
    private function staleServers(): array
    {
        return GenieAcsSetting::where('is_active', true)->pluck('id')
            ->filter(fn ($id) => (int) Cache::get(OntLookupService::syncKey($id)) < now()->subMinutes(6)->getTimestamp())->values()->all();
    }

    /**
     * @param  list<int>  $stale
     * @return array{modem: string, terakhir_terlihat: ?string, rx_dbm: mixed, sinyal: ?string}
     */
    private static function ontCondition(?OntDevice $d, array $stale): array
    {
        $rx = $d?->parameters_snapshot['rx'] ?? null;

        return [
            'modem' => match (true) {
                $d === null => 'belum pernah terhubung ke sistem',
                in_array($d->genie_acs_setting_id, $stale, true) => 'belum bisa dipastikan',
                default => $d->informedRecently() ? 'menyala' : 'mati',
            },
            'terakhir_terlihat' => $d?->last_inform_at?->diffForHumans(),
            'rx_dbm' => $rx, 'sinyal' => is_numeric($rx) ? ((float) $rx < -27 ? 'lemah' : 'baik') : null,
        ];
    }

    /** Nama pemilik yang ditempel saat setting ONT hotspot. */
    private static function ontName(OntDevice $d): ?string
    {
        $snap = (array) $d->parameters_snapshot;

        return ($snap['acs_tag'] ?? null) ?: (((array) ($snap['tags'] ?? []))[0] ?? null);
    }

    /**
     * ONT yang bukan milik pelanggan rumahan. Pelanggan rumahan tidak boleh terlihat dari grup reseller.
     *
     * @return Collection<int, OntDevice>
     */
    private function resellerOnts(): Collection
    {
        $home = PppoeCustomer::whereNotNull('ont_sn')->where('ont_sn', '!=', '')->pluck('ont_sn')
            ->flatMap(fn ($sn) => array_map('strtoupper', SerialNumber::variants($sn)))->flip();

        return OntDevice::with('genieAcsSetting:id,name')->get()->reject(fn (OntDevice $d) => $home->has(strtoupper((string) $d->serial_number)))->values();
    }

    /** @return array<string, mixed> */
    private function searchResellerOnt(string $q): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) {
            return ['error' => 'Kata kunci terlalu pendek.'];
        }
        $this->freshOnts();
        $stale = $this->staleServers();
        $sn = array_map('strtoupper', SerialNumber::variants($q));
        $found = $this->resellerOnts()->map(function (OntDevice $d) use ($q, $sn) {
            // ONT tanpa nama bisa jadi modem rumah yang belum didaftarkan: hanya ketemu lewat SN lengkap.
            $name = self::ontName($d);

            return ['d' => $d, 'skor' => match (true) {
                in_array(strtoupper((string) $d->serial_number), $sn, true) => 100,
                $name === null => 0,
                default => max(self::similarity($q, $name), self::similarity($q, $d->parameters_snapshot['ssid_24'] ?? null)),
            }];
        })->filter(fn ($m) => $m['skor'] >= self::MIN_SCORE)->sortByDesc('skor')->take(5)->values();

        return ['ont' => $found->map(fn ($m) => $this->resellerRow($m['d'], $stale) + ['skor' => $m['skor']])->all()]
            + ($found->isEmpty() ? ['catatan' => 'Tidak ada ONT reseller dengan nama itu. Minta nama reseller/tempat atau SN yang tertulis di modem; bila tetap tidak ada, hubungi admin.'] : $this->confirmNote($found->pluck('skor')->all()));
    }

    /** @return array<string, mixed> */
    private function allResellerOnts(): array
    {
        $this->freshOnts();
        $stale = $this->staleServers();
        [$named, $unnamed] = $this->resellerOnts()->partition(fn (OntDevice $d) => self::ontName($d) !== null);
        $rows = $named->sortBy(fn (OntDevice $d) => mb_strtolower((string) self::ontName($d)))->map(fn (OntDevice $d) => $this->resellerRow($d, $stale));
        $sorted = $rows->sortBy(fn ($r) => match (true) {
            $r['modem'] !== 'menyala' => 0,
            ($r['sinyal'] ?? null) === 'lemah' => 1,
            default => 2,
        });

        return [
            'total_ont' => $rows->count(), 'per_kondisi_modem' => $rows->countBy('modem')->all(), 'sinyal_lemah' => $rows->where('sinyal', 'lemah')->count(),
            'ont_belum_diberi_nama' => $unnamed->count(),
            // shortcut: 60 ONT per jawaban (batas token AI), jadikan per cabang bila ONT reseller jauh lebih banyak.
            'ditampilkan' => min(60, $rows->count()), 'ont' => $sorted->take(60)->values()->all(),
        ];
    }

    /**
     * @param  list<int>  $stale
     * @return array<string, mixed>
     */
    private function resellerRow(OntDevice $d, array $stale): array
    {
        return array_filter(['id' => $d->id, 'nama' => self::ontName($d) ?? 'belum diberi nama', 'server' => $d->genieAcsSetting?->name, 'nama_wifi' => $d->parameters_snapshot['ssid_24'] ?? null]
            + self::ontCondition($d, $stale), fn ($v) => $v !== null && $v !== '');
    }

    /** @return Collection<string, int> username yang sesi PPPoE-nya aktif (MikroTik + RADIUS) sebagai kunci */
    private function onlineUsernames(): Collection
    {
        return collect($this->live->pppoeSessions())->keys()->merge(DB::table('radacct')->whereNull('acctstoptime')->pluck('username'))->flip();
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
        $online = $this->onlineUsernames();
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
        $variants = array_map('strtoupper', SerialNumber::variants($q));
        $found = OntDevice::all()->map(function (OntDevice $d) use ($q, $variants) {
            $snap = (array) $d->parameters_snapshot;
            $score = in_array(strtoupper((string) $d->serial_number), $variants, true) ? 100 : max(array_map(fn ($v) => self::similarity($q, $v), [
                $d->serial_number, $d->ip_address, trim($d->manufacturer.' '.$d->product_class),
                $snap['ssid_24'] ?? null, $snap['ssid_5g'] ?? null, $snap['acs_tag'] ?? null, implode(' ', (array) ($snap['tags'] ?? [])),
            ]));

            return ['d' => $d, 'skor' => $score];
        })->filter(fn ($m) => $m['skor'] >= self::MIN_SCORE)->sortByDesc('skor')->take(10)->values();

        return ['jumlah' => $found->count(), 'ont' => $found->map(fn ($m) => $this->ontRow($m['d'], $m['d']->last_inform_at && $m['d']->last_inform_at->gte($since)) + ['skor' => $m['skor']])->all()]
            + $this->confirmNote($found->pluck('skor')->all());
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

    /** Segarkan data ONT dari GenieACS bila sinkron terakhir server lebih dari 5 menit lalu. */
    private function freshOnts(): void
    {
        foreach (GenieAcsSetting::where('is_active', true)->get() as $server) {
            if ((int) Cache::get(OntLookupService::syncKey($server->id)) > now()->subMinutes(5)->getTimestamp()) {
                continue;
            }
            GenieACSService::use($server);
            rescue(fn () => app(OntLookupService::class)->syncAll(), report: false);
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

        $summary = "Ganti WiFi {$c->full_name}".($ssid ? " → nama WiFi \"{$ssid}\"" : '').($password ? ' → password baru '.(($ctx['scope'] ?? 'staff') === 'self' ? "*{$password}*" : self::mask($password)) : '');

        return $this->propose('wifi', ['customer_id' => $c->id, 'ssid' => $ssid, 'password' => $password ? encrypt($password) : null], $summary, $ctx);
    }

    /**
     * Simpan usulan perubahan (dijalankan setelah dibalas "/ai ya KODE") dan catat untuk ditampilkan ke grup.
     *
     * @param  array<string, mixed>  $payload  rahasia di dalamnya wajib sudah dienkripsi
     * @param  array{group: string, sender: string}  $ctx
     * @return array<string, mixed>
     */
    private function propose(string $action, array $payload, string $summary, array $ctx): array
    {
        do {
            $code = (string) random_int(1000, 9999);
        } while (Cache::has(self::pendingKey($ctx['group'], $code)));
        Cache::put(self::pendingKey($ctx['group'], $code), ['action' => $action, 'requested_by' => $ctx['sender']] + $payload, now()->addMinutes(self::PENDING_TTL_MINUTES));
        $this->proposals[] = ['code' => $code, 'action' => $action, 'summary' => $summary];

        // Ringkasan japri memuat kode WiFi lengkap, jadi tidak ikut dikirim ke AI.
        return ['usulan_dibuat' => true] + (($ctx['scope'] ?? 'staff') === 'staff' ? ['ringkasan' => $summary] : [])
            + ['catatan' => 'Belum dijalankan. Sistem menampilkan ringkasan & cara konfirmasi di akhir balasanmu; jangan bilang sudah selesai.'];
    }

    /** @return array<string, mixed> */
    private function systemCheck(): array
    {
        $issues = [];
        $routers = Router::orderBy('name')->get()->map(function (Router $r) use (&$issues) {
            $state = $r->connectionState();
            if ($state === 'offline') {
                $issues[] = "Router {$r->name} offline".($r->last_error ? ": {$r->last_error}" : '');
            }

            return ['nama' => $r->name, 'koneksi' => $state, 'cek_terakhir' => $r->last_checked_at?->diffForHumans()];
        })->all();
        if (Router::where('status', 'active')->where(fn ($q) => $q->whereNull('last_checked_at')->orWhere('last_checked_at', '<', now()->subMinutes(5)))->exists()) {
            $issues[] = 'Pengecekan router terjadwal tidak jalan >5 menit: cron "php artisan schedule:run" kemungkinan mati.';
        }
        $acs = GenieAcsSetting::where('is_active', true)->get()->map(function (GenieAcsSetting $g) use (&$issues) {
            $t = rescue(fn () => (new GenieACSService($g))->testConnection(), ['ok' => false, 'message' => 'tidak bisa dihubungi'], report: false);
            if (! ($t['ok'] ?? false)) {
                $issues[] = "GenieACS {$g->name}: ".($t['message'] ?? 'gagal');
            }

            return ['nama' => $g->name, 'ok' => (bool) ($t['ok'] ?? false), 'pesan' => $t['message'] ?? null];
        })->all();
        $wa = app(WaServiceClient::class)->call('GET', '/api/status', [], 5);
        if (($wa['status'] ?? '') !== 'connected') {
            $issues[] = 'WhatsApp gateway: '.($wa['status'] ?? $wa['message'] ?? 'tidak diketahui');
        }
        $failedJobs = DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->orderByDesc('id')->limit(3)->get(['failed_at', 'exception'])
            ->map(fn ($j) => ['waktu' => $j->failed_at, 'error' => mb_substr(strtok((string) $j->exception, "\n"), 0, 200)])->all();
        if ($failedJobs) {
            $issues[] = count($failedJobs).'+ tugas antrean gagal dalam 24 jam.';
        }
        $stuck = DB::table('jobs')->where('created_at', '<', now()->subMinutes(10)->getTimestamp())->count();
        if ($stuck) {
            $issues[] = "{$stuck} tugas antrean menunggu >10 menit: queue worker (snet-queue) kemungkinan mati.";
        }
        $configFails = ConfigurationJob::with('device:id,serial_number')->whereIn('status', ['failed', 'partial'])->where('created_at', '>=', now()->subDay())
            ->latest('id')->limit(5)->get()->map(fn (ConfigurationJob $j) => [
                'waktu' => $j->created_at?->toDateTimeString(), 'sn' => $j->device?->serial_number, 'jenis' => $j->service_type->label(), 'status' => $j->status->label(), 'pesan' => $j->error_message,
            ])->all();

        return [
            'masalah' => $issues ?: ['Tidak ada masalah terdeteksi.'],
            'router' => $routers, 'genieacs' => $acs,
            'whatsapp' => ['status' => $wa['status'] ?? 'offline', 'antrean_kirim' => $wa['queue_size'] ?? null],
            'tugas_antrean_gagal_24jam' => $failedJobs, 'konfigurasi_ont_gagal_24jam' => $configFails,
        ];
    }

    /** @return array<string, mixed> */
    private function searchVoucher(string $q): array
    {
        $q = trim($q);
        $v = Voucher::with(['profile', 'router:id,name'])->where('username', $q)->first();
        if (! $v) {
            $similar = Voucher::where('username', 'like', '%'.addcslashes($q, '%_').'%')->limit(5)->pluck('username')->all();

            return ['error' => "Voucher {$q} tidak ditemukan persis."] + ($similar ? ['mirip' => $similar, 'catatan' => 'Tanyakan voucher mana yang dimaksud.'] : []);
        }
        $session = DB::table('radacct')->where('username', $v->username)->whereNull('acctstoptime')->first(['framedipaddress', 'callingstationid', 'acctstarttime']);
        $p = $v->profile;

        return [
            'kode' => $v->username, 'status' => $v->status, 'paket' => $p?->name, 'harga' => $p ? (int) $p->price : null, 'router' => $v->router?->name,
            'durasi_paket' => $p ? "{$p->validity_value} {$p->validity_unit}" : null,
            'masa_aktif' => match (true) {
                ! $v->used_at && ! $v->expired_at => ['keadaan' => 'belum dipakai (masa aktif mulai saat login pertama)'],
                $v->expired_at && $v->expired_at->isFuture() => ['keadaan' => 'aktif', 'mulai' => $v->used_at?->toDateTimeString(), 'berakhir' => $v->expired_at->toDateTimeString(),
                    'sisa' => now()->diffForHumans($v->expired_at, ['syntax' => Carbon::DIFF_ABSOLUTE, 'parts' => 2])],
                default => ['keadaan' => 'habis', 'mulai' => $v->used_at?->toDateTimeString(), 'berakhir' => $v->expired_at?->toDateTimeString()],
            },
            'sesi_aktif' => $session ? ['ip' => $session->framedipaddress, 'mac' => $session->callingstationid, 'sejak' => $session->acctstarttime] : null,
        ];
    }

    /** @return array<string, mixed> */
    private function voucherSummary(): array
    {
        return [
            'per_status' => Voucher::selectRaw('status, count(*) as jumlah')->groupBy('status')->pluck('jumlah', 'status')->all(),
            'sedang_aktif' => Voucher::where('expired_at', '>', now())->count(),
            'habis_hari_ini' => Voucher::whereBetween('expired_at', [now()->startOfDay(), now()])->count(),
            'per_paket' => Voucher::with('profile:id,name')->selectRaw('profile_id, status, count(*) as jumlah')->groupBy('profile_id', 'status')->get()
                ->groupBy(fn ($r) => $r->profile?->name ?? '-')->map(fn ($rows) => $rows->pluck('jumlah', 'status')->all())->all(),
        ];
    }

    /** Harga gaya chat: "350rb", "350k", "Rp 350.000", 350000 → 350000; null bila bukan angka. */
    private static function rupiah(mixed $v): ?int
    {
        if (is_int($v) || is_float($v)) {
            return (int) $v;
        }

        return preg_match('/^\D*([\d.,]+)\s*(rb|ribu|k)?\b/i', trim((string) $v), $m) ? (int) preg_replace('/\D/', '', $m[1]) * (empty($m[2]) ? 1 : 1000) : null;
    }

    /** @return array<string, mixed> */
    private function bills(int $id): array
    {
        $c = PppoeCustomer::find($id);
        if (! $c) {
            return ['error' => "Pelanggan id {$id} tidak ditemukan."];
        }

        return [
            'nama' => $c->full_name, 'harga_bulanan' => $c->is_free ? 0 : (int) $c->monthly_price, 'gratis' => (bool) $c->is_free, 'status_akun' => $c->status,
            'belum_dibayar' => array_map(fn ($b) => ['bulan' => $b['month'], 'tahun' => $b['year'], 'periode' => $b['label'], 'nominal' => $b['amount'],
                'jatuh_tempo' => $b['due']->toDateString(), 'menunggak' => $b['is_arrear']], app(BillingService::class)->unpaidBills($c)),
            'pembayaran_terakhir' => $c->payments()->orderByDesc('paid_at')->limit(5)->get()->map(fn (PppoePayment $p) => [
                'periode' => "{$p->period_month}/{$p->period_year}", 'nominal' => $p->amount, 'metode' => $p->payment_method, 'status' => $p->midtrans_status, 'tanggal' => $p->paid_at?->toDateString(),
            ])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array{group: string, sender: string}  $ctx
     * @return array<string, mixed>
     */
    private function proposePayment(array $a, array $ctx): array
    {
        $c = PppoeCustomer::find((int) ($a['id'] ?? 0));
        if (! $c) {
            return ['error' => 'Pelanggan tidak ditemukan.'];
        }
        $billing = app(BillingService::class);
        $oldest = $billing->unpaidBills($c)[0] ?? null;
        $month = (int) ($a['bulan'] ?? 0) ?: ($oldest['month'] ?? now()->month);
        $year = (int) ($a['tahun'] ?? 0) ?: ($oldest['year'] ?? now()->year);
        $amount = self::rupiah($a['nominal'] ?? null) ?: (int) $c->monthly_price;
        $method = in_array($a['metode'] ?? 'cash', ['cash', 'transfer', 'qris', 'other'], true) ? ($a['metode'] ?? 'cash') : 'cash';
        $error = match (true) {
            $month < 1 || $month > 12 => 'Bulan harus 1-12.',
            $billing->isPaid($c, $month, $year) => "Tagihan {$c->full_name} periode {$month}/{$year} sudah lunas.",
            $amount <= 0 => 'Nominal pembayaran belum jelas (pelanggan gratis / harga 0). Sebutkan nominalnya.',
            default => null,
        };
        if ($error) {
            return ['error' => $error];
        }

        return $this->propose('payment', ['customer_id' => $c->id, 'month' => $month, 'year' => $year, 'amount' => $amount, 'method' => $method],
            "Catat pembayaran *{$c->full_name}* ({$c->pppoe_username})\n• Periode: ".BillingService::MONTHS[$month]." {$year}\n• Nominal: Rp ".number_format($amount, 0, ',', '.')." · {$method}"
            .($c->status === 'isolated' ? "\n• Akun sedang ISOLIR → dibuka otomatis bila tidak ada tunggakan lain" : '')
            .($c->phone ? "\n• Kwitansi dikirim ke WA {$c->phone}" : ''), $ctx);
    }

    /** @return array<string, mixed> */
    private function billingReport(int $month, int $year): array
    {
        $paidQuery = PppoePayment::where('period_month', $month)->where('period_year', $year)
            ->where(fn ($q) => $q->where('midtrans_status', 'paid')->orWhere('payment_method', 'cash'));
        $paidIds = (clone $paidQuery)->pluck('customer_id')->unique();
        $unpaid = PppoeCustomer::where('is_free', false)->where('monthly_price', '>', 0)->where('status', '!=', 'inactive')
            ->whereNotIn('id', $paidIds)->orderBy('full_name')->get(['id', 'full_name', 'monthly_price', 'status', 'due_day']);

        return [
            'periode' => BillingService::MONTHS[$month]." {$year}", 'total_pemasukan' => (int) (clone $paidQuery)->sum('amount'), 'jumlah_lunas' => $paidIds->count(),
            'jumlah_belum_bayar' => $unpaid->count(), 'total_belum_bayar' => (int) $unpaid->sum('monthly_price'),
            'belum_bayar' => $unpaid->take(30)->map(fn ($c) => ['id' => $c->id, 'nama' => $c->full_name, 'nominal' => (int) $c->monthly_price, 'jatuh_tempo_tgl' => $c->due_day, 'status' => $c->status])->all(),
        ];
    }

    /** Boleh mengubah memori? Sama dengan hak konfirmasi: nomor admin bila daftar admin diisi. */
    private function canTeach(array $ctx): bool
    {
        $admins = array_filter(explode(',', (string) app(SnetSettings::class)->get('pppoe', 'ai_admin_numbers', '')));

        return $admins === [] || in_array(preg_replace('/\D/', '', (string) ($ctx['sender'] ?? '')), $admins, true);
    }

    /** @return array<string, mixed> */
    private function remember(string $text, array $ctx): array
    {
        $text = trim(mb_substr(preg_replace('/\s+/', ' ', $text), 0, 300));
        if (mb_strlen($text) < 5) {
            return ['error' => 'Isi memori terlalu pendek.'];
        }
        if (! $this->canTeach($ctx)) {
            return ['error' => 'Hanya nomor admin yang boleh mengajari/menyimpan memori.'];
        }
        $memory = AiMemory::firstOrCreate(['content' => $text], ['created_by' => $ctx['sender'] ?? null, 'group_jid' => $ctx['group'] ?? null]);
        app(AuditLogger::class)->log('ai.memory_saved', null, ['id' => $memory->id, 'by' => $ctx['sender'] ?? null]);

        return ['ok' => true, 'id' => $memory->id, 'catatan' => 'Tersimpan; akan diingat di semua percakapan berikutnya.'];
    }

    /** @return array<string, mixed> */
    private function forget(int $id, array $ctx): array
    {
        if (! $this->canTeach($ctx)) {
            return ['error' => 'Hanya nomor admin yang boleh menghapus memori.'];
        }

        return AiMemory::whereKey($id)->delete() ? ['ok' => true] : ['error' => "Memori #{$id} tidak ditemukan."];
    }

    /** @return array<string, mixed> */
    private function routersAndPackages(): array
    {
        return [
            'aturan' => 'Tampilkan nama router & paket PERSIS seperti data ini, jangan menambah/mengarang. Paket tidak punya harga di sistem: tanyakan harga bulanan ke pengguna. Bila paket_pppoe kosong/tidak terbaca, sampaikan apa adanya.',
            // Paket PPPoE = profil PPP langsung di MikroTik tiap router aktif (sama dengan menu Paket PPPoE).
            'router' => Router::where('status', 'active')->orderBy('name')->get()->map(fn (Router $r) => [
                'id' => $r->id, 'nama' => $r->name, 'koneksi' => $r->connectionState(),
                'paket_pppoe' => $this->profilesOf($r) ?? 'tidak bisa dibaca (router tidak terhubung)',
            ])->all(),
            'paket_pppoe_dipakai_pelanggan' => PppoeCustomer::where('profile', '!=', '')->distinct()->orderBy('profile')->pluck('profile')->all(),
            'template_hotspot' => ConfigurationTemplate::where('service_type', 'bridge')->orderByDesc('is_default')->orderBy('name')->get(['id', 'name', 'is_default'])
                ->map(fn ($t) => ['id' => $t->id, 'nama' => $t->name, 'default' => $t->is_default])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array{group: string, sender: string}  $ctx
     * @return array<string, mixed>
     */
    private function proposeCustomer(array $a, array $ctx): array
    {
        $name = trim((string) ($a['nama'] ?? ''));
        $routers = Router::where('status', 'active')->orderBy('name')->get(); // model lengkap: host & login dipakai untuk cek paket di MikroTik
        $router = filled($a['router'] ?? null)
            ? $routers->first(fn ($r) => (string) $r->id === (string) $a['router'] || mb_strtolower($r->name) === mb_strtolower((string) $a['router']))
                ?? $routers->first(fn ($r) => str_contains(mb_strtolower($r->name), mb_strtolower((string) $a['router'])))
            : ($routers->count() === 1 ? $routers->first() : null);
        $phone = preg_replace('/[^0-9+]/', '', (string) ($a['no_hp'] ?? ''));
        $wifiPass = filled($a['password_wifi'] ?? null) ? (string) $a['password_wifi'] : null;
        $free = (bool) ($a['gratis'] ?? false);
        if (isset($a['harga'])) {
            $a['harga'] = self::rupiah($a['harga']) ?? $a['harga'];
        }
        $error = match (true) {
            mb_strlen($name) < 2 => 'Nama pelanggan wajib diisi.',
            ! $router => 'Router/cabang belum jelas. Pilihan: '.$routers->pluck('name')->implode(', ').'.',
            blank($a['paket'] ?? null) => 'Paket/profil PPPoE wajib diisi (lihat daftar_router_dan_paket).',
            ! $free && ! is_numeric($a['harga'] ?? null) => 'Harga bulanan wajib diisi (angka), atau tandai gratis.',
            ($profiles = $this->profilesOf($router)) === null => "Paket di MikroTik {$router->name} tidak bisa dibaca (router tidak terhubung). Coba lagi setelah router online.",
            ! $this->matchProfile($profiles, (string) $a['paket']) => "Paket \"{$a['paket']}\" tidak ada di MikroTik {$router->name}. Paket tersedia: ".(implode(', ', $profiles) ?: '(kosong — buat dulu di menu Paket PPPoE)').'.',
            $wifiPass !== null && (strlen($wifiPass) < 8 || strlen($wifiPass) > 63) => 'Password WiFi harus 8-63 karakter.',
            default => null,
        };
        if ($error) {
            return ['error' => $error];
        }

        // Username otomatis seperti form: nama tanpa spasi/simbol + akhiran (mis. budisantoso@snet), dibuat unik.
        $suffix = app(SnetSettings::class)->get('pppoe', 'ont_username_suffix', '@snet');
        $base = mb_substr(preg_replace('/[^a-z0-9]/', '', mb_strtolower($name)), 0, 20) ?: 'pelanggan';
        $username = $base.$suffix;
        for ($i = 2; PppoeCustomer::where('router_id', $router->id)->where('pppoe_username', $username)->exists(); $i++) {
            $username = $base.$i.$suffix;
        }
        $sn = strtoupper(preg_replace('/\s+/', '', (string) ($a['sn_ont'] ?? '')));
        $data = [
            'router_id' => $router->id, 'full_name' => $name, 'phone' => $phone, 'address' => $a['alamat'] ?? null, 'notes' => 'Ditambahkan lewat Asisten AI WhatsApp',
            'pppoe_username' => $username, 'profile' => $this->matchProfile($profiles, (string) $a['paket']), 'monthly_price' => $free ? 0 : (int) $a['harga'], 'is_free' => $free,
            'due_day' => max(1, min(28, (int) ($a['jatuh_tempo'] ?? 1))), 'status' => 'active',
            'ont_sn' => $sn, 'ont_vlan' => filled($a['vlan'] ?? null) ? (int) $a['vlan'] : null,
            'ont_wifi_ssid' => filled($a['nama_wifi'] ?? null) ? mb_substr((string) $a['nama_wifi'], 0, 32) : null,
        ];
        $summary = "Tambah pelanggan *{$name}*\n• Router: {$router->name}\n• Username PPPoE: {$username} (password dibuat otomatis)\n• Paket: {$data['profile']} · "
            .($free ? 'gratis' : 'Rp '.number_format($data['monthly_price'], 0, ',', '.').'/bln')." · jatuh tempo tgl {$data['due_day']}"
            .($phone ? "\n• HP: {$phone} (dikirim WA selamat datang)" : '')
            .($sn ? "\n• ONT: {$sn} → dikonfigurasi otomatis" : "\n• ONT: belum ada SN (tidak dikonfigurasi)")
            .($data['ont_wifi_ssid'] ? "\n• Nama WiFi: {$data['ont_wifi_ssid']}" : '').($wifiPass ? "\n• Password WiFi: ".self::mask($wifiPass) : '');

        $this->flowDone = true;

        return $this->propose('add_customer', ['data' => $data, 'wifi_password' => $wifiPass ? encrypt($wifiPass) : null], $summary, $ctx);
    }

    /**
     * Langkah pertama tambah pelanggan: SN ada di GenieACS mana, online atau tidak, dan sudah dipakai siapa.
     *
     * @return array<string, mixed>
     */
    private function checkSn(string $sn): array
    {
        $sn = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $sn));
        // Label Huawei sering bertuliskan hex 16 digit (4857544379FC699D) → bentuk PON (HWTC79FC699D).
        $variants = SerialNumber::variants($sn);
        if (strlen($sn) < 8) {
            return ['error' => 'SN terlalu pendek. Kirim SN lengkap atau foto label/barcode ONT.'];
        }
        $this->flowActive = true;
        $found = OntLookupService::locate($sn);
        $customer = PppoeCustomer::whereIn('ont_sn', $variants)->first(['id', 'full_name', 'pppoe_username']);
        $device = OntDevice::whereIn('serial_number', $variants)->first();
        $tag = $device ? ((array) $device->parameters_snapshot)['acs_tag'] ?? null : null;
        $used = $customer ? "sudah dipakai pelanggan rumahan {$customer->full_name} ({$customer->pppoe_username})" : ($tag ? "sudah ditag sebagai \"{$tag}\" (ONT hotspot)" : null);

        if ($found === []) {
            return ['sn' => $sn, 'status' => 'tidak_ditemukan', 'sudah_dipakai' => $used,
                'saran' => 'ONT belum terdaftar/terhubung ke GenieACS. Cek: SN benar (PON SN di label, bukan SN perangkat), kabel fiber & lampu PON/LOS, ONT menyala, dan ACS URL di ONT sudah diarahkan ke server GenieACS.'];
        }
        $d = collect($found)->firstWhere('online', true) ?? $found[0];

        return [
            'sn' => $d['serial_number'] ?? $sn, 'status' => $d['online'] ? 'online' : 'offline', 'model' => $d['product'], 'server_genieacs' => $d['server'],
            'inform_terakhir' => $d['last_inform'] ? Carbon::parse($d['last_inform'])->diffForHumans() : null,
            'sudah_dipakai' => $used,
            'saran' => $d['online'] ? 'ONT online. Minta konfirmasi bahwa ini ONT yang benar, lalu tanyakan jenisnya: Voucher/Hotspot atau Rumahan (PPPoE).'
                : 'ONT terdaftar tapi OFFLINE. Minta pastikan ONT menyala & kabel fiber terpasang (lampu PON hijau), lalu kirim SN lagi untuk cek ulang. Setting baru bisa saat ONT online.',
            // Pilihan asli untuk langkah berikutnya, supaya AI tidak mengarang router/paket.
            'pilihan_router_dan_paket' => $d['online'] ? $this->routersAndPackages() : null,
        ];
    }

    /**
     * @param  array{group: string, sender: string}  $ctx
     * @return array<string, mixed>
     */
    private function proposeDelete(int $id, array $ctx): array
    {
        $c = PppoeCustomer::with('router:id,name')->find($id);
        if (! $c) {
            return ['error' => "Pelanggan id {$id} tidak ditemukan."];
        }

        return $this->propose('delete_customer', ['customer_id' => $c->id],
            "⚠️ HAPUS pelanggan *{$c->full_name}* ({$c->pppoe_username}, router {$c->router?->name})\nAkun PPPoE di MikroTik & RADIUS dihapus, sesi diputus, data pelanggan dihapus permanen.", $ctx);
    }

    /** @return list<string>|null profil PPP di MikroTik (tanpa default-encryption & profil isolir); null bila router tidak bisa dihubungi */
    private function profilesOf(Router $router): ?array
    {
        return rescue(fn () => array_column(app(PppProfileTemplate::class)->packages($router), 'name'), null, report: false);
    }

    /** Nama paket persis seperti di MikroTik (cocok tanpa beda huruf besar/kecil & spasi), atau null. */
    private function matchProfile(array $profiles, string $wanted): ?string
    {
        $norm = fn (string $v) => preg_replace('/\s+/', '', mb_strtolower($v));

        return collect($profiles)->first(fn ($p) => $norm($p) === $norm($wanted));
    }

    /**
     * @param  array{group: string, sender: string}  $ctx
     * @return array<string, mixed>
     */
    private function proposeHotspot(string $sn, string $name, mixed $templateId, array $ctx): array
    {
        $sn = strtoupper(preg_replace('/\s+/', '', $sn));
        $name = HotspotOntSetup::cleanName($name);
        if ($sn === '' || $name === '') {
            return ['error' => 'SN ONT dan nama pemilik/komentar ONT wajib diisi.'];
        }
        $found = OntLookupService::locate($sn);
        if ($found === []) {
            return ['error' => "SN {$sn} tidak ditemukan di GenieACS mana pun."];
        }
        $template = rescue(fn () => app(HotspotOntSetup::class)->template(filled($templateId) ? (int) $templateId : null), null, report: false);
        if (! $template) {
            return ['error' => 'Belum ada template Hotspot. Buat dulu di menu Template ONT.'];
        }
        $d = collect($found)->firstWhere('online', true) ?? $found[0];
        $summary = "Setting ONT hotspot *{$sn}* ({$d['product']}, ".($d['online'] ? 'online' : 'OFFLINE').")\n• Nama/tag ONT: {$name}\n• Template: {$template->name}";

        $this->flowDone = true;

        return $this->propose('hotspot', ['sn' => $sn, 'name' => $name, 'template_id' => $template->id, 'server_id' => $d['server_id']], $summary, $ctx);
    }

    /**
     * @param  array{group: string, sender: string}  $ctx
     * @return array<string, mixed>
     */
    private function proposePush(int $id, array $ctx): array
    {
        $c = PppoeCustomer::find($id);
        $error = match (true) {
            ! $c => "Pelanggan id {$id} tidak ditemukan.",
            $c->ont_sn === '' => "{$c->full_name} belum punya SN ONT.",
            default => null,
        };

        return $error ? ['error' => $error]
            : $this->propose('push_ont', ['customer_id' => $c->id], "Push ulang konfigurasi ONT {$c->full_name} ({$c->ont_sn}) — PPPoE (+hotspot bila ada di template)", $ctx);
    }

    /**
     * @param  array{group: string, sender: string, can_reveal?: bool}  $ctx
     * @return array<string, mixed>
     */
    private function revealWifi(int $id, string $sn, array $ctx): array
    {
        if (! ($ctx['can_reveal'] ?? false)) {
            return ['error' => 'Menampilkan password WiFi tidak diizinkan untuk pengirim ini (hanya nomor admin, atau fitur dimatikan di pengaturan).'];
        }
        $c = $id > 0 ? PppoeCustomer::find($id) : null;
        if ($id > 0 && ! $c) {
            return ['error' => "Pelanggan id {$id} tidak ditemukan."];
        }
        if ($c && filled($c->ont_wifi_pass)) {
            $this->reveals[] = ['customer_id' => $c->id, 'name' => $c->full_name, 'ssid' => $c->ont_wifi_ssid ?: null, 'password' => (string) $c->ont_wifi_pass];

            return ['ditampilkan_sistem' => true, 'nama' => $c->full_name, 'ssid' => $c->ont_wifi_ssid ?: null, 'catatan' => 'Password sudah ditempel sistem di akhir balasan. Jangan menulis ulang atau menebak password.'];
        }
        // Tanpa password tersimpan (atau ONT hotspot tanpa data pelanggan): baca langsung dari ONT di GenieACS.
        $sn = $sn !== '' ? $sn : (string) $c?->ont_sn;
        if ($sn === '') {
            return ['error' => $c ? "Password WiFi {$c->full_name} belum tersimpan di S.NET dan pelanggan ini belum punya SN ONT." : 'Sebutkan id pelanggan atau SN ONT.'];
        }
        $device = OntDevice::whereIn('serial_number', SerialNumber::variants($sn))->first();
        if (! $device) {
            return ['error' => "ONT {$sn} tidak ditemukan di data GenieACS. Coba cari_ont dulu."];
        }
        $wifi = rescue(fn () => $this->wifiFromOnt($device), null, report: false);
        if ($wifi === null) {
            return ['error' => "ONT {$device->serial_number} tidak bisa dibaca dari GenieACS sekarang (server/ONT tidak terhubung)."];
        }
        if ($wifi === []) {
            return ['error' => "ONT {$device->serial_number} tidak mengirim password WiFi ke GenieACS (sebagian model menyembunyikannya). Ganti password lewat usul_ganti_wifi bila perlu."];
        }
        // Pelanggan cukup melihat WiFi rumahnya, bukan SSID lain di modem yang sama (mis. milik teknisi).
        if (($ctx['scope'] ?? 'staff') === 'self' && $own = array_values(array_filter($wifi, fn ($w) => $w['ssid'] === $c?->ont_wifi_ssid))) {
            $wifi = $own;
        }
        $snap = (array) $device->parameters_snapshot;
        $name = $c?->full_name ?? ($snap['acs_tag'] ?? (($snap['tags'] ?? [])[0] ?? null)) ?? $device->serial_number;
        foreach ($wifi as $w) {
            $this->reveals[] = ['customer_id' => $c?->id, 'name' => "{$name} ({$device->serial_number})", 'ssid' => $w['ssid'], 'password' => $w['password'], 'sn' => $device->serial_number];
        }

        return ['ditampilkan_sistem' => true, 'nama' => $name, 'sn' => $device->serial_number, 'ssid' => array_column($wifi, 'ssid'), 'sumber' => 'dibaca langsung dari ONT (GenieACS)',
            'catatan' => 'Password sudah ditempel sistem di akhir balasan. Jangan menulis ulang atau menebak password.'];
    }

    /**
     * SSID aktif & password-nya langsung dari dokumen GenieACS; bila kosong, minta ONT membaca ulang WLAN dulu.
     *
     * @return list<array{ssid: ?string, password: string}>
     */
    private function wifiFromOnt(OntDevice $device): array
    {
        $acs = GenieACSService::forDevice($device);
        $base = 'InternetGatewayDevice.LANDevice.1.WLANConfiguration';
        $read = function () use ($acs, $device, $base) {
            $tree = $acs->getDeviceDetails($device->genieacs_id);

            return collect($tree->instances($base))->map(fn ($i) => [
                'ssid' => $tree->stringValue("{$base}.{$i}.SSID"),
                'password' => (string) ($tree->stringValue("{$base}.{$i}.PreSharedKey.1.KeyPassphrase") ?: $tree->stringValue("{$base}.{$i}.KeyPassphrase")),
            ])->filter(fn ($w) => $w['password'] !== '')->unique(fn ($w) => $w['ssid'].'|'.$w['password'])->values()->all();
        };
        $wifi = $read();
        if ($wifi === []) {
            $acs->refreshDeviceParameters($device->genieacs_id, $base, 15);
            $wifi = $read();
        }

        return $wifi;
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
