<p align="center">
  <a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="360" alt="Laravel"></a>
</p>

<h1 align="center">S.NET MANAGER</h1>

<p align="center">
  <img src="https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white" alt="Laravel 13">
  <img src="https://img.shields.io/badge/PHP-8.3-777BB4?logo=php&logoColor=white" alt="PHP 8.3">
  <img src="https://img.shields.io/badge/MySQL-MariaDB-4479A1?logo=mysql&logoColor=white" alt="MySQL / MariaDB">
  <img src="https://img.shields.io/badge/Bootstrap-5-7952B3?logo=bootstrap&logoColor=white" alt="Bootstrap 5">
  <img src="https://img.shields.io/badge/Node.js-wa--service-5FA04E?logo=nodedotjs&logoColor=white" alt="Node.js">
</p>
<p align="center">
  <img src="https://img.shields.io/badge/MikroTik-RouterOS%20API-293239?logo=mikrotik&logoColor=white" alt="MikroTik RouterOS">
  <img src="https://img.shields.io/badge/FreeRADIUS-Hotspot%20%26%20PPPoE-1F5C99" alt="FreeRADIUS">
  <img src="https://img.shields.io/badge/GenieACS-TR--069-0A7EA4" alt="GenieACS TR-069">
  <img src="https://img.shields.io/badge/WireGuard-VPN-88171A?logo=wireguard&logoColor=white" alt="WireGuard">
  <img src="https://img.shields.io/badge/Leaflet-Peta%20Jaringan-199900?logo=leaflet&logoColor=white" alt="Leaflet">
</p>
<p align="center">
  <img src="https://img.shields.io/badge/WhatsApp-Gateway%20Baileys-25D366?logo=whatsapp&logoColor=white" alt="WhatsApp Gateway">
  <img src="https://img.shields.io/badge/Groq-Asisten%20AI%20WA-F55036" alt="Groq AI">
  <img src="https://img.shields.io/badge/zxing--wasm-Baca%20QR%20%2F%20Barcode-555555" alt="zxing-wasm">
</p>

<p align="center"><b>Dibuat oleh MUSAWIR ODEGOA</b></p>

---

Aplikasi manajemen ISP / RT-RW Net berbasis web untuk jaringan **S.NET**: pelanggan rumahan PPPoE, voucher hotspot, konfigurasi ONT otomatis lewat GenieACS (TR-069), MikroTik + FreeRADIUS, VPN WireGuard, peta jaringan, penagihan reseller, notifikasi WhatsApp, dan asisten AI di grup WhatsApp.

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
  - Ditagih kapan saja: petugas mengisi uang yang dibawa pulang, tagihan kembali ke 0, dan kekurangannya dicatat sebagai **tekor** terpisah yang bisa dicicil.
  - **Klaim voucher rusak** dengan bukti pemakaian dari RADIUS (login, lama, data, perangkat). Klaim yang disetujui dikeluarkan dari tagihan.
  - **Tutup buku** per reseller untuk admin.
- Laporan penjualan hotspot (kotor, bagian reseller, bersih) dan pemakaian data.

### Jaringan
- **Peta jaringan**: server/OLT → splitter → ODC (bisa berantai ODC-1 → ODC-2 → ODC-3) → ODP → pelanggan, dengan jalur kabel yang bisa digeser atau mengikuti jalan, dan peta satelit.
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
  - Grup **Cek saja** (mis. Pelanggan Rumahan): hanya melihat siapa yang putus, kondisi semua ONT pelanggan rumahan, dan jumlah perangkat terhubung. Grup ini otomatis dikirimi pengumuman setiap ada kemampuan AI baru.
  - Grup **Reseller** (boleh banyak grup): ketik `cek KODE` untuk melihat status, masa berlaku, dan sisa waktu voucher (langsung dari database, tanpa AI), atau kirim foto vouchernya dan AI membaca kodenya, `keluarkan KODE` (atau `putuskan` / `kick`) untuk mengeluarkan perangkat yang sedang memakainya, atau tanya kondisi ONT reseller dengan kata pemicu.
  - Japri pelanggan terdaftar dijawab otomatis: kondisi internet, status isolir, tagihan, tes kecepatan download langsung dari modem (TR-143, server Ookla), blokir / buka blokir perangkat yang tidak dikenal beserta daftarnya, melihat kode WiFi, dan ganti kode WiFi miliknya sendiri (dikonfirmasi dengan membalas YA). AI diam 30 menit bila admin membalas sendiri.

### Server redundan
- **Multi-cabang**: VPS sebagai pusat, setiap cabang punya server lokal yang sinkron dua arah (tanpa IP publik, kunci per cabang). Kalau VPS mati, setiap cabang tetap jalan sendiri dan menggabungkan data saat VPS hidup lagi.
- Data terenkripsi, aturan "perubahan terbaru menang", pembayaran ganda masuk daftar "perlu dicek", dan pengingat WA hanya dijalankan satu server. Auto-isolir hanya dijalankan VPS: selama VPS mati tidak ada pelanggan yang diisolir otomatis.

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

Panduan lengkap: [docs/INSTALL.md](docs/INSTALL.md) dan [docs/DEPLOY.md](docs/DEPLOY.md). Rancangan sistem: [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md). Server redundan: [docs/REDUNDAN.md](docs/REDUNDAN.md).

## Update aplikasi

Di server cukup jalankan:

```bash
s up
```

Perintah ini menarik kode terbaru dari GitHub, memasang dependency yang berubah, menjalankan migrasi, membersihkan cache, lalu me-restart layanan (termasuk WhatsApp gateway bila paketnya berubah).

Pengaman bruteforce SSH, penutupan port database, dan laporan keamanan server:

```bash
s aman
```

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
