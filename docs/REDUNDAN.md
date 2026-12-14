# Server Redundan: Sinkron Dua Arah (VPS ⇄ Server Lokal)

Dua server S.NET MANAGER saling menyalin data setiap menit. Kalau VPS bermasalah, server lokal tetap bisa
dipakai (login hotspot/PPPoE, generate voucher, catat pembayaran, penagihan). Setelah VPS hidup lagi,
perubahan dari kedua sisi digabung otomatis.

## Cara kerja singkat

- **Server utama (VPS)**: menunggu dan melayani sinkron.
- **Server cadangan (lokal)**: setiap menit mengirim perubahannya ke VPS, lalu mengambil perubahan dari VPS.
- Setiap data punya UUID global (`sync_uuid`), jadi ID lokal boleh berbeda tanpa membuat data dobel.
- Kalau data yang sama diubah di dua server, **perubahan terbaru yang menang**.
- Data yang dihapus di satu server ikut terhapus di server lain.
- Data RADIUS tidak disalin mentah. Server penerima membuat ulang data RADIUS dari voucher/pelanggan.
- Isi sinkron **dienkripsi** (AES-256 + MAC) dengan kunci sinkron yang sama di kedua server.

**Yang disinkronkan:** akun admin/teknisi, router, paket hotspot, voucher, penjualan, pelanggan PPPoE
(termasuk password PPPoE), pembayaran, penagihan reseller, klaim voucher rusak, ODP/ODC/splitter,
pengaturan PPPoE, dan sesi RADIUS (`radacct`).

**Tidak disinkronkan:** riwayat konfigurasi ONT, audit log, memori & pengaturan asisten AI, WhatsApp
gateway, GenieACS, dan WireGuard. Semua itu tetap per server.

## Syarat

1. Kedua server bisa saling dihubungi lewat **domain** atau **IP** (IP publik maupun IP WireGuard).
   Isi sinkron tetap terenkripsi walaupun lewat internet. Untuk domain publik, sebaiknya pakai HTTPS.
2. Kedua server memakai **`APP_KEY` yang sama** di `.env`. Password router, WiFi, dan API key tersimpan
   terenkripsi dengan APP_KEY.
3. **Zona waktu dan jam** kedua server sama. Pasang NTP: `timedatectl set-ntp true`. Pesan sinkron yang
   selisih waktunya lebih dari 5 menit ditolak.
4. Versi aplikasi sama di kedua server (jalankan `s up` di keduanya).

## Langkah pemasangan

### 1. Server lokal
1. Pasang aplikasi seperti biasa (`scripts/setup-server.sh all`).
2. Salin `APP_KEY` dari `.env` VPS ke `.env` server lokal. Lakukan **sebelum** ada data di server lokal.
3. Isi data awal dengan **salah satu** cara:
   - **Disarankan:** restore backup database VPS ke server lokal (menu Backup / Restore), lalu `php artisan migrate`.
   - Atau biarkan kosong, lalu jalankan **Sinkron penuh** pada langkah 3.

### 2. Pengaturan di kedua server
Buka **Administrasi → Server Redundan**.

| | VPS | Server lokal |
|---|---|---|
| Aktifkan sinkron | ✔ | ✔ |
| Peran | **Utama** | **Cadangan** |
| Alamat server pasangan | domain/IP server lokal | domain/IP VPS, mis. `smanager.domainanda.com, 10.66.66.1` |
| Kunci sinkron | klik **Buat kunci**, simpan | tempel kunci **yang sama** |

**Format alamat:** boleh domain atau IP, dengan atau tanpa `http://`/`https://` dan port.
- Tanpa skema: domain memakai `https://`, IP memakai `http://`.
- Bisa diisi beberapa alamat dipisah koma. Alamat dicoba berurutan: kalau domain tidak bisa dihubungi
  (DNS/internet bermasalah), otomatis pindah ke alamat berikutnya, misalnya IP WireGuard.

### 3. Sinkron pertama
Di server lokal tekan **Sinkron penuh**, atau jalankan:

```bash
php artisan snet:sync --full
```

Setelah itu sinkron berjalan otomatis setiap menit lewat scheduler (`snet:sync`).

### 4. MikroTik: dua server RADIUS
Supaya login pelanggan tetap jalan saat VPS mati, tambahkan server lokal sebagai RADIUS kedua:

```
/radius add address=IP-WireGuard-VPS   secret=RAHASIA service=hotspot,ppp timeout=3s
/radius add address=IP-WireGuard-LOKAL secret=RAHASIA service=hotspot,ppp timeout=3s
```

MikroTik mencoba server pertama. Kalau tidak menjawab, otomatis pindah ke server kedua. Daftarkan juga
MikroTik sebagai NAS di FreeRADIUS server lokal dengan secret yang sama (menu Router / NAS ikut tersinkron).

## Tugas otomatis

Pengingat tagihan WhatsApp dan auto-isolir hanya dijalankan **satu server**: server utama. Kalau server
cadangan tidak bisa terhubung ke utama lebih dari 10 menit, cadangan mengambil alih, jadi pelanggan
tidak menerima WA ganda.

## Konflik yang perlu dicek

Kalau tagihan bulan yang sama dicatat di dua server saat koneksi putus, keduanya disimpan dan muncul di
**Server Redundan → Perlu dicek**. Owner yang memutuskan pembayaran mana yang dihapus (menu Riwayat
Pembayaran), lalu klik **Sudah dicek**.

## Pemeriksaan

- Status, waktu sinkron terakhir, error, dan log ada di halaman **Server Redundan**.
- Di terminal server lokal:
  ```bash
  php artisan snet:sync
  ```
