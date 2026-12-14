# Server Redundan Multi-Cabang (VPS ⇄ Server Tiap Cabang)

VPS menjadi **pusat (Utama)**. Setiap cabang punya server lokal sendiri (**Cabang**) yang sinkron dua arah
ke VPS setiap menit. Cabang tidak butuh IP publik: cabang yang memulai koneksi keluar ke VPS.

```
                 VPS (Utama / pusat)
            ↗           ↑           ↖
   Server Cabang A  Server Cabang B  Server Cabang C
   MikroTik A       MikroTik B       MikroTik C
   (RADIUS 1 = VPS, RADIUS 2 = server cabang itu sendiri)
```

- **VPS hidup:** semua cabang sinkron lewat VPS. Perubahan di cabang A sampai ke cabang B dalam ±1–2 menit.
- **VPS mati:** setiap cabang tetap jalan sendiri. Pelanggan tetap bisa login (RADIUS cabang), dan admin
  cabang tetap bisa generate voucher, mencatat pembayaran, dan penagihan.
- **VPS hidup lagi:** semua cabang otomatis menggabungkan datanya ke VPS, lalu tersebar ke cabang lain.

Antar cabang tidak bisa saling sinkron langsung saat VPS mati, karena cabang tidak punya IP publik.

## Cara kerja

- Setiap cabang punya **kode** dan **kunci sendiri** yang dibuat di VPS. Cabang bisa dinonaktifkan atau
  diganti kuncinya tanpa mengganggu cabang lain.
- Isi sinkron **dienkripsi** (AES-256 + MAC) dengan kunci cabang itu.
- Data dicocokkan lewat UUID global (`sync_uuid`), jadi ID lokal boleh berbeda di tiap server.
- Kalau data yang sama diubah di dua tempat, **perubahan terbaru yang menang**. Data yang dihapus ikut
  terhapus di server lain.
- Data RADIUS dan NAS dibuat ulang di server penerima, termasuk password PPPoE. FreeRADIUS direstart
  otomatis kalau ada router yang berubah.

**Disinkronkan:** akun admin/teknisi, router, paket hotspot, voucher, penjualan, pelanggan PPPoE,
pembayaran, penagihan reseller, klaim voucher rusak, ODP/ODC/splitter, pengaturan PPPoE, dan sesi RADIUS.

**Tidak disinkronkan:** riwayat konfigurasi ONT, audit log, memori & pengaturan asisten AI, WhatsApp
gateway, GenieACS, dan WireGuard.

## Pengingat WA & auto-isolir

- **VPS hidup:** hanya VPS yang mengirim pengingat WA dan menjalankan auto-isolir, untuk semua pelanggan.
- **VPS tak terhubung lebih dari 10 menit:** setiap cabang mengambil alih untuk **semua router / semua pelanggan**.
  Bila ada beberapa cabang, pelanggan bisa menerima WA pengingat lebih dari sekali selama VPS mati.

## Syarat

1. Server cabang bisa menghubungi VPS lewat domain atau IP (cukup internet keluar).
2. **`APP_KEY` sama** di VPS dan semua cabang. Password router, WiFi, dan API key tersimpan terenkripsi
   dengan APP_KEY.
3. **Zona waktu dan jam sama** di semua server, misalnya `Asia/Jayapura` di `timedatectl` dan
   `APP_TIMEZONE` di `.env`. Nyalakan NTP: `timedatectl set-ntp true`. Pesan dengan selisih waktu lebih
   dari 5 menit ditolak.
4. Versi aplikasi sama. Jalankan `s up` di semua server.

## Langkah pemasangan

### 1. Di VPS: aktifkan pusat & daftarkan cabang
1. **Administrasi → Server Redundan** → centang **Aktifkan sinkron**, peran **Utama / pusat (VPS)** → **Simpan**.
2. Di **Daftar cabang → Tambah cabang**: isi nama (misalnya "Cabang Pangeo") → **Tambah & buat kunci**.
   Setiap cabang mendapat salinan seluruh database (semua router).
3. Salin **kode cabang** dan **kunci cabang** yang muncul. Kunci bisa dilihat lagi di "Ubah / kunci".

### 2. Server cabang: pasang aplikasi & salin database VPS
1. Pasang aplikasi (`scripts/setup-server.sh all`, lalu `install.php`).
2. Samakan `APP_KEY` dan `APP_TIMEZONE` di `.env` dengan VPS.
3. Restore backup database VPS ke server cabang, lalu jalankan `php artisan migrate --force`.

### 3. Di server cabang: isi kode & kunci
**Administrasi → Server Redundan**:
- Centang **Aktifkan sinkron**, peran **Cabang (server lokal)**. Wajib diganti, karena hasil restore membawa
  pengaturan VPS.
- **Alamat VPS:** misalnya `smanager.domainanda.com`. Bisa ditambah IP cadangan:
  `smanager.domainanda.com, 10.66.66.1`.
- **Kode cabang** dan **Kunci cabang:** tempel dari VPS → **Simpan**.
- Badge **VPS (pusat)** harus **Online**. Lalu tekan **Sinkron penuh** sekali.

Setelah itu sinkron berjalan otomatis setiap menit (`snet:sync` lewat cron).

### 4. MikroTik cabang: dua server RADIUS
```
/radius add address=IP-VPS              secret=RAHASIA service=hotspot,ppp timeout=3s
/radius add address=IP-LAN-SERVER-CABANG secret=RAHASIA service=hotspot,ppp timeout=3s
```
MikroTik mencoba VPS dulu. Kalau VPS tidak menjawab, otomatis pindah ke server cabang. Secret harus sama
dengan yang tercatat di menu Router / NAS (ikut tersinkron).

## Mengelola cabang (di VPS)

- **Online/Offline** setiap cabang terlihat di Daftar cabang (online = sinkron dalam 3 menit terakhir).
- **Ubah / kunci:** ganti nama, nonaktifkan (sinkron cabang itu ditolak), atau
  **Buat kunci baru** (kunci lama langsung tidak berlaku, lalu tempel kunci baru ke server cabang).
- **Hapus** cabang: server cabang itu tidak bisa sinkron lagi.

## Konflik yang perlu dicek

Kalau tagihan bulan yang sama dicatat di dua server saat koneksi putus, keduanya disimpan dan muncul di
**Server Redundan → Perlu dicek**. Owner yang memutuskan pembayaran mana yang dihapus (menu Riwayat
Pembayaran), lalu klik **Sudah dicek**.

## Pemeriksaan

- Status, waktu sinkron terakhir, error, dan log ada di halaman **Server Redundan**.
- Di terminal server cabang:
  ```bash
  php artisan snet:sync
  ```
