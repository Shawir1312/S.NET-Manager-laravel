# S.NET MANAGER

Aplikasi manajemen ISP / RT-RW Net berbasis web untuk jaringan **S.NET**: pelanggan rumahan PPPoE, voucher hotspot, konfigurasi ONT otomatis lewat GenieACS (TR-069), MikroTik + FreeRADIUS, VPN WireGuard, peta jaringan, penagihan reseller, notifikasi WhatsApp, dan asisten AI di grup WhatsApp.

Dibuat oleh **MUSAWIR ODEGOA**.

---

## Fitur

### Pelanggan rumahan (PPPoE)
- **Tambah pelanggan lewat scan SN / barcode ONT**: cek ONT di GenieACS, buat akun PPPoE di MikroTik + RADIUS, lalu konfigurasi ONT otomatis.
- Daftar pelanggan dengan status online/offline realtime, isolir otomatis saat menunggak, dan buka isolir setelah bayar.
- **Paket PPPoE** dibaca langsung dari profil PPP MikroTik tiap router.
- **Riwayat pembayaran**: catat bayar tunai/transfer, kwitansi via WhatsApp, dan pembayaran online (payment gateway).

### ONT & GenieACS
- **Monitor ONT**: status online, inform terakhir, redaman RX/TX, dan SSID dari satu atau beberapa server GenieACS, diperbarui otomatis.
- **Config ONT otomatis & manual** (WAN PPPoE/bridge, VLAN, binding port, SSID) untuk FiberHome, ZTE, dan Huawei, berbasis template.
- **Setting ONT hotspot** dengan template, plus tag nama pemilik di GenieACS.
- Setiap konfigurasi dicatat di riwayat (timeline, backup nilai lama, rollback).
- Tetap jalan bila ACS diakses lewat VPN/WireGuard: ONT yang lambat merespons ditunggu sampai inform berikutnya.
- Mode **simulasi** dan **produksi** (`PROVISIONING_MODE`).

### Voucher hotspot & reseller
- Generate voucher massal langsung ke FreeRADIUS, cetak voucher, paket hotspot (durasi, kuota, kecepatan, harga).
- Penjualan tercatat saat voucher pertama kali dipakai, atas nama petugas pembuatnya.
- **Penagihan reseller**:
  - Saat operator/teknisi generate voucher baru, muncul pop-up penghasilan voucher sebelumnya dan uangnya wajib diisi.
  - Selisih **sesuai / tekor / lebih** dibawa ke penagihan berikutnya.
  - **Klaim voucher rusak** dengan bukti pemakaian dari RADIUS (login, lama, data, perangkat). Klaim yang disetujui dikeluarkan dari tagihan.
  - **Tutup buku** per reseller untuk admin.
- Laporan penjualan hotspot dan pemakaian data.

### Jaringan
- **Peta jaringan**: server/OLT → splitter → ODC → ODP → pelanggan, dengan jalur kabel yang bisa digeser atau mengikuti jalan, dan peta satelit.
- **Router / NAS** MikroTik dengan status online realtime.
- **VPN WireGuard** untuk menghubungkan router dan server, termasuk port forwarding.

### WhatsApp & Asisten AI
- Notifikasi WhatsApp lewat gateway bawaan (`wa-service`, Baileys): tagihan, kwitansi, selamat datang.
- **Asisten AI WhatsApp (Groq)** di grup yang ditandai:
  - Cek pelanggan & ONT dengan pencarian mirip (nama, SSID, tag ONT, tahan typo), ringkasan jaringan, dan analisa gangguan.
  - Baca SN dari foto barcode/QR.
  - Tambah/hapus pelanggan, setting ONT, ganti WiFi, dan catat pembayaran. Semua perubahan lewat kode konfirmasi.
  - Lihat password WiFi (khusus admin), cek tagihan & voucher.
  - Memori/skill yang bisa diajari admin.

### Administrasi
- Kelola admin (Administrator, Operator, Viewer), audit log, backup/restore, status sistem, pengaturan GenieACS, dan pengaturan umum.

---

## Teknologi

| Bagian | Teknologi |
|---|---|
| Aplikasi | PHP 8.3, Laravel 13, Blade, Bootstrap 5 |
| Database | MySQL / MariaDB (SQLite untuk pengembangan & tes) |
| Autentikasi hotspot/PPPoE | FreeRADIUS |
| Router | MikroTik RouterOS API |
| ONT | GenieACS NBI (TR-069) |
| VPN | WireGuard |
| WhatsApp gateway | Node.js (`wa-service`, Baileys, zxing-wasm) |
| AI | Groq API |
| Peta | Leaflet |

---

## Instalasi di server (Ubuntu 20.04+ / Debian 11+)

1. Salin kode ke server, misalnya `/www/wwwroot/nama-domain`.
2. Jalankan pemasang otomatis **sekali** sebagai root:
   ```bash
   sudo bash scripts/setup-server.sh all
   ```
   Skrip ini memasang web server, PHP 8.3, Composer, MySQL, FreeRADIUS, WireGuard, layanan WhatsApp, queue worker, dan cron, serta perintah singkat `s`.
3. Buka `https://domain-anda/install.php` untuk menyelesaikan instalasi lewat browser (database, akun admin).
4. Atur GenieACS, router MikroTik, dan WhatsApp dari menu **Administrasi** dan **Jaringan**.

Komponen tertentu bisa dipasang/diperbaiki satu per satu:

```bash
sudo bash scripts/setup-server.sh [web|php|composer|mysql|freeradius|wireguard|whatsapp|queue|cron]
```

Panduan lengkap: [docs/INSTALL.md](docs/INSTALL.md) dan [docs/DEPLOY.md](docs/DEPLOY.md). Rancangan sistem: [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

## Update aplikasi

Di server cukup jalankan:

```bash
s up
```

Perintah ini menarik kode terbaru dari GitHub, memasang dependency yang berubah, menjalankan migrasi, membersihkan cache, lalu me-restart layanan (termasuk WhatsApp gateway bila paketnya berubah).

## Menjalankan di komputer lokal

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
php artisan serve
```

Worker antrean (provisioning ONT, pesan asisten AI) dan jadwal:

```bash
php artisan queue:work --queue=provisioning,default
```

```bash
php artisan schedule:work
```

## Pengujian

```bash
php artisan test --compact
```

Semua tes memakai database SQLite in-memory dan tiruan (fake) untuk MikroTik, GenieACS, WhatsApp, dan Groq, jadi aman dijalankan tanpa perangkat asli.

---

## Struktur singkat

```
app/
├─ Http/Controllers/      halaman web & API
├─ Jobs/                  provisioning ONT, pesan asisten AI
├─ Models/                pelanggan, voucher, penagihan, ONT, router, dll.
└─ Services/
   ├─ Ai/                 asisten AI WhatsApp (Groq) & alat-alatnya
   ├─ GenieACS/           satu-satunya pintu ke GenieACS NBI
   ├─ Hotspot/            voucher & penagihan reseller
   ├─ Mikrotik/           koneksi RouterOS API & status router
   ├─ Network/            peta jaringan
   ├─ ONT/                driver FiberHome / ZTE / Huawei
   ├─ Pppoe/              pelanggan, tagihan, konfigurasi ONT pelanggan
   └─ Provisioning/       orkestrasi konfigurasi ONT
routes/modules/           rute per modul
resources/views/          tampilan Blade
scripts/setup-server.sh   pemasang & updater server
wa-service/               gateway WhatsApp (Node.js)
```

## Keamanan

- Password PPPoE, WiFi, API key, dan secret disimpan terenkripsi dan disamarkan di log/audit.
- Hak akses per peran: Administrator, Operator, Viewer.
- Perubahan dari asisten AI WhatsApp hanya berjalan setelah dikonfirmasi dengan kode, dan bisa dibatasi ke nomor admin.
- Jangan simpan file `.env` di repository.

---

## Pembuat

**MUSAWIR ODEGOA**

© 2026 MUSAWIR ODEGOA. Hak cipta dilindungi.
