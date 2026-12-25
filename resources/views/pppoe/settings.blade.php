@extends('layouts.app')
@section('title', 'Pengaturan PPPoE & Billing')
@php
    $v = fn ($k, $d = '') => old($k, $s[$k] ?? $d);
    $secretSet = fn ($k) => filled($s[$k] ?? null);
@endphp
@section('page-header')
<div class="page-header">
    <div>
        <h1 class="page-title"><i class="bi bi-gear-wide-connected text-primary me-2"></i>Pengaturan PPPoE &amp; Billing</h1>
        <p class="page-subtitle">Kelola template provisioning ONT, konfigurasi isolir otomatis, dan payment gateway Midtrans</p>
    </div>
</div>
@endsection
@section('content')
@include('partials.errors')
<form method="POST" action="{{ route('pppoe-settings.update') }}" autocomplete="off">
    @csrf @method('PUT')
    <div class="row g-4">
        {{-- CARD 1: TEMPLATE AUTO-PROVISIONING ONT --}}
        <div class="col-12">
            <div class="card border-0 shadow-sm border-start border-4 border-success">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h5 class="card-title text-success mb-0 fw-bold"><i class="bi bi-lightning-charge-fill me-2"></i>⚡ Template &amp; Preset Auto-Provisioning ONT (GenieACS TR-069)</h5>
                    <span class="badge bg-success">Zero-Touch Automation</span>
                </div>
                <div class="card-body">
                    <p class="text-muted mb-3" style="font-size: .88rem;">Konfigurasi format otomatis username PPPoE, nama Wi-Fi, dan template ONT saat menambah pelanggan baru.</p>
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Suffix / Akhiran Username PPPoE</label>
                            <input type="text" class="form-control font-mono fw-bold text-primary" name="ont_username_suffix" value="{{ $v('ont_username_suffix', '@snet') }}" placeholder="@snet">
                            <div class="form-text">Contoh: <code>@snet</code> &rarr; username: <code>nama@snet</code></div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Format Nama Wi-Fi (SSID 2.4 &amp; 5 GHz)</label>
                            <input type="text" class="form-control" name="ont_wifi1_prefix" value="{{ $v('ont_wifi1_prefix', 'S.NET - ') }}" placeholder="S.NET - ">
                            <div class="form-text">Contoh: <code>S.NET - </code> &rarr; SSID: <code>S.NET - Budi</code></div>
                        </div>
                        <div class="col-md-4 d-flex align-items-end">
                            <a href="{{ route('templates.index') }}" class="btn btn-outline-success w-100"><i class="bi bi-file-earmark-text me-1"></i> Kelola Template ONT</a>
                        </div>
                        <div class="col-12">
                            <div class="alert alert-light border mb-0 small">
                                <i class="bi bi-info-circle me-1"></i> Template default diatur di <strong>Template ONT</strong> (centang "Jadikan template default"); pengecualian per router di <strong>Router / NAS</strong>.
                                Default sekarang — PPPoE: <strong>{{ $templates->where('service_type', \App\Enums\ServiceType::Pppoe)->firstWhere('is_default', true)?->name ?? '-' }}</strong>,
                                Hotspot: <strong>{{ $templates->where('service_type', \App\Enums\ServiceType::Bridge)->firstWhere('is_default', true)?->name ?? '-' }}</strong>.
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- CARD 2: PENGATURAN ISOLIR --}}
        <div class="col-12 col-lg-6">
            <div class="card h-100 shadow-sm border-0">
                <div class="card-header bg-white py-3"><h5 class="card-title text-danger mb-0 fw-bold"><i class="bi bi-shield-slash me-2"></i>Konfigurasi Auto-Isolir</h5></div>
                <div class="card-body">
                    <div class="mb-3">
                        <label class="form-label fw-bold">Nama Profil Isolir di MikroTik <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="isolir_profile" required value="{{ $v('isolir_profile', 'isolir') }}" placeholder="isolir">
                        <div class="form-text">Nama profile PPP di MikroTik yang digunakan untuk mengarahkan pelanggan menunggak ke web isolir.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold">Masa Tenggang / Grace Period (Hari) <span class="text-danger">*</span></label>
                        <div class="input-group"><input type="number" class="form-control" name="isolir_grace_days" required min="0" max="31" value="{{ $v('isolir_grace_days', 3) }}"><span class="input-group-text">Hari</span></div>
                        <div class="form-text">Jumlah hari toleransi setelah tanggal jatuh tempo sebelum isolir otomatis.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold">URL Halaman Isolir Pelanggan</label>
                        <input type="text" class="form-control" name="isolir_redirect_url" value="{{ $v('isolir_redirect_url', route('isolir')) }}" placeholder="{{ route('isolir') }}">
                        <div class="form-text">Halaman tujuan di mana pelanggan terisolir dapat melihat rincian tagihan &amp; bayar online.</div>
                    </div>
                    <div class="p-3 bg-danger-subtle border border-danger-subtle rounded mt-3">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <div class="fw-bold text-danger"><i class="bi bi-terminal-fill me-1"></i> Pengalihan otomatis ke halaman isolir</div>
                                <div class="small text-muted">Profil, web proxy, dan firewall dipasang langsung ke MikroTik tiap router</div>
                            </div>
                            <a href="{{ route('pppoe-profiles.template') }}" class="btn btn-danger btn-sm fw-bold shadow-sm"><i class="bi bi-magic me-1"></i> Pasang di router</a>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- CARD 3: IDENTITAS LAYANAN --}}
        <div class="col-12 col-lg-6">
            <div class="card h-100 shadow-sm border-0">
                <div class="card-header bg-white py-3"><h5 class="card-title text-primary mb-0 fw-bold"><i class="bi bi-building me-2"></i>Kontak &amp; Identitas Layanan</h5></div>
                <div class="card-body">
                    <div class="mb-3"><label class="form-label fw-bold">Nama Layanan / Perusahaan</label><input type="text" class="form-control" name="company_name" value="{{ $v('company_name', config('snet.company')) }}" placeholder="{{ config('snet.company') }}"></div>
                    <div class="mb-3"><label class="form-label fw-bold">Nomor WhatsApp / CS Bantuan</label><input type="text" class="form-control" name="company_phone" value="{{ $v('company_phone') }}" placeholder="081234567890">
                        <div class="form-text">Ditampilkan di kwitansi, invoice WhatsApp, dan portal isolir pelanggan.</div></div>
                    <div class="mb-3"><label class="form-label fw-bold">Alamat Kantor / Keterangan</label><textarea class="form-control" name="company_address" rows="3" placeholder="Alamat kantor layanan...">{{ $v('company_address') }}</textarea></div>
                </div>
            </div>
        </div>

        {{-- CARD 4: MULTI-PAYMENT GATEWAY --}}
        <div class="col-12">
            <div class="card shadow-sm border-0">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h5 class="card-title text-success mb-0 fw-bold"><i class="bi bi-wallet2 me-2"></i>Multi-Payment Gateway Settings</h5>
                    <span class="badge bg-success-subtle text-success border border-success-subtle px-2 py-1">Otomatisasi Pembayaran Online</span>
                </div>
                <div class="card-body">
                    <label class="form-label fw-bold">Pilihan Gateway Aktif untuk Pelanggan <span class="text-danger">*</span></label>
                    <select class="form-select form-select-lg fw-semibold" name="active_payment_gateway">
                        @foreach (['both' => '⚡ Multi-Gateway (Midtrans & Tripay Keduanya Aktif — Pelanggan Dapat Memilih)', 'midtrans' => '💳 Hanya Midtrans Snap (QRIS, GoPay, ShopeePay, VA Bank)', 'tripay' => '🚀 Hanya Tripay Gateway (QRIS Realtime, VA Semua Bank, Alfamart/Indomaret)', 'none' => '⛔ Nonaktif (bayar di kasir saja)'] as $k => $l)
                            <option value="{{ $k }}" @selected($v('active_payment_gateway', 'none') === $k)>{{ $l }}</option>
                        @endforeach
                    </select>
                    <div class="form-text">Pilih apakah pelanggan dapat memilih antara Midtrans &amp; Tripay secara fleksibel, atau hanya menggunakan satu gateway utama.</div>
                </div>
            </div>
        </div>

        {{-- CARD 4B: MIDTRANS --}}
        <div class="col-12">
            <div class="card shadow-sm border-0">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h5 class="card-title text-primary mb-0 fw-bold"><i class="bi bi-credit-card me-2"></i>Gateway 1: Midtrans Snap</h5>
                    <span class="badge bg-primary-subtle text-primary border border-primary-subtle px-2 py-1">Snap Pop-up &amp; Redirect</span>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-md-4"><label class="form-label fw-bold">Midtrans Mode <span class="text-danger">*</span></label>
                            <select class="form-select" name="midtrans_mode"><option value="sandbox" @selected($v('midtrans_mode', 'sandbox') === 'sandbox')>Sandbox (Mode Testing)</option><option value="production" @selected($v('midtrans_mode') === 'production')>Production (Live Transaksi Nyata)</option></select>
                            <div class="form-text">Gunakan <b>Sandbox</b> untuk uji coba dan <b>Production</b> untuk live transaksi.</div></div>
                        <div class="col-md-4"><label class="form-label fw-bold">Midtrans Client Key</label><input type="text" class="form-control font-mono" name="midtrans_client_key" value="{{ $v('midtrans_client_key') }}" placeholder="SB-Mid-client-...">
                            <div class="form-text">Client Key dari dashboard Midtrans (Snap JS).</div></div>
                        <div class="col-md-4"><label class="form-label fw-bold">Midtrans Server Key</label><input type="password" class="form-control font-mono" name="midtrans_server_key" placeholder="{{ $secretSet('midtrans_server_key') ? '•••••• tersimpan (kosong = tetap)' : 'SB-Mid-server-...' }}" autocomplete="new-password">
                            <div class="form-text">Server Key untuk otentikasi request token &amp; signature (disimpan terenkripsi).</div></div>
                    </div>
                    <div class="alert alert-info mt-4 mb-0 d-flex gap-3 align-items-start">
                        <i class="bi bi-info-circle-fill fs-5 mt-1 text-primary"></i>
                        <div style="font-size: .88rem;"><strong>Webhook / Notification URL Midtrans:</strong><br>Salin URL berikut ke menu <em>Settings &gt; Configuration &gt; Payment Notification URL</em> di Dashboard Midtrans Anda:
                            <code class="d-block mt-1 p-2 bg-light border rounded text-dark">{{ route('webhooks.payment') }}</code></div>
                    </div>
                </div>
            </div>
        </div>

        {{-- CARD 4C: TRIPAY --}}
        <div class="col-12">
            <div class="card shadow-sm border-0">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h5 class="card-title text-warning mb-0 fw-bold"><i class="bi bi-lightning-charge-fill me-2"></i>Gateway 2: Tripay Payment Gateway</h5>
                    <span class="badge bg-warning-subtle text-warning border border-warning-subtle px-2 py-1">QRIS &amp; Direct Virtual Account</span>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-md-3"><label class="form-label fw-bold">Tripay Mode <span class="text-danger">*</span></label>
                            <select class="form-select" name="tripay_mode"><option value="sandbox" @selected($v('tripay_mode', 'sandbox') === 'sandbox')>Sandbox (Mode Testing)</option><option value="production" @selected($v('tripay_mode') === 'production')>Production (Live Transaksi Nyata)</option></select>
                            <div class="form-text">Mode Sandbox untuk simulasi, Production untuk transaksi asli.</div></div>
                        <div class="col-md-3"><label class="form-label fw-bold">Kode Merchant (Merchant Code)</label><input type="text" class="form-control font-mono" name="tripay_merchant_code" value="{{ $v('tripay_merchant_code') }}" placeholder="Contoh: T12345">
                            <div class="form-text">Didapatkan dari dashboard Tripay (contoh: TXXXXX).</div></div>
                        <div class="col-md-3"><label class="form-label fw-bold">Tripay API Key</label><input type="password" class="form-control font-mono" name="tripay_api_key" placeholder="{{ $secretSet('tripay_api_key') ? '•••••• tersimpan (kosong = tetap)' : 'DEV-...' }}" autocomplete="new-password">
                            <div class="form-text">API Key dari menu Pengaturan Akun &gt; Integrasi API.</div></div>
                        <div class="col-md-3"><label class="form-label fw-bold">Tripay Private Key</label><input type="password" class="form-control font-mono" name="tripay_private_key" placeholder="{{ $secretSet('tripay_private_key') ? '•••••• tersimpan (kosong = tetap)' : 'Private Key rahasia...' }}" autocomplete="new-password">
                            <div class="form-text">Private Key rahasia untuk tanda tangan HMAC signature.</div></div>
                    </div>
                    <div class="alert alert-warning mt-4 mb-0 d-flex gap-3 align-items-start">
                        <i class="bi bi-shield-lock-fill fs-5 mt-1 text-warning"></i>
                        <div style="font-size: .88rem;"><strong>Webhook / Callback URL Tripay:</strong><br>Salin URL berikut ke menu <em>Merchant &gt; Kelola &gt; Integrasi API &gt; Callback URL</em> di Dashboard Tripay Anda:
                            <code class="d-block mt-1 p-2 bg-light border rounded text-dark">{{ route('webhooks.payment') }}</code>
                            <small class="text-muted mt-1 d-block">Sistem akan secara instan membuka isolir pelanggan dan mengirim kwitansi WhatsApp begitu pembayaran Tripay diterima.</small></div>
                    </div>
                </div>
            </div>
        </div>

        {{-- CARD 5: CRON --}}
        <div class="col-12">
            <div class="card shadow-sm border-0">
                <div class="card-header bg-white py-3"><h5 class="card-title text-warning mb-0 fw-bold"><i class="bi bi-clock-history me-2"></i>Jadwal Cron Auto-Isolir</h5></div>
                <div class="card-body">
                    <p class="text-muted mb-2" style="font-size:.88rem;">Cukup satu baris cron untuk semua tugas otomatis (isolir tiap jam, pengingat WA jam 08:00, voucher, backup, sinkron ONT):</p>
                    <div class="p-3 bg-dark text-light rounded font-mono" style="font-size:.82rem;">* * * * * cd {{ base_path() }} &amp;&amp; php artisan schedule:run &gt;&gt; /dev/null 2&gt;&amp;1</div>
                </div>
            </div>
        </div>
    </div>
    <div class="mt-4 mb-5 d-flex gap-2">
        <button type="submit" class="btn btn-primary btn-lg px-4 shadow"><i class="bi bi-save me-1"></i> Simpan Pengaturan</button>
        <a href="{{ route('customers.index') }}" class="btn btn-outline-secondary btn-lg px-4">Kembali ke Pelanggan</a>
    </div>
</form>

@endsection
