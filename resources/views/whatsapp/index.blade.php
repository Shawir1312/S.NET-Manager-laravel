@extends('layouts.app')
@section('title', 'WhatsApp Gateway & Notifikasi')
@section('page-header')
<div class="page-header">
    <div>
        <h1 class="page-title"><i class="bi bi-whatsapp text-success me-2"></i>WhatsApp Gateway &amp; Notifikasi</h1>
        <p class="page-subtitle">Kelola koneksi WhatsApp, pesan masuk & keluar, template pengingat, dan forward ke grup teknisi</p>
    </div>
</div>
@endsection
@section('content')
@include('partials.errors')


<div class="card mb-4">
    <div class="card-header border-bottom-0 pb-0">
        <ul class="nav nav-tabs card-header-tabs" role="tablist">
            <li class="nav-item">
                <a class="nav-link {!! $active_tab === 'config' ? 'active' : '' !!}" href="{{ route('whatsapp.index', ['tab' => 'config']) }}">
                    <i class="bi bi-gear-wide me-1 text-primary"></i> Pengaturan Gateway
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link {!! $active_tab === 'inbox' ? 'active' : '' !!}" href="{{ route('whatsapp.index', ['tab' => 'inbox']) }}">
                    <i class="bi bi-whatsapp me-1 text-success"></i> WhatsApp Web Live Chat
                    @if ($unread_inbox > 0)
                    <span class="badge bg-danger rounded-pill ms-1" id="inbox_tab_badge">{!! $unread_inbox !!}</span>
                    @endif
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link {!! $active_tab === 'templates' ? 'active' : '' !!}" href="{{ route('whatsapp.index', ['tab' => 'templates']) }}">
                    <i class="bi bi-file-earmark-text me-1 text-info"></i> Template Pesan
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link {!! $active_tab === 'send' ? 'active' : '' !!}" href="{{ route('whatsapp.index', ['tab' => 'send']) }}">
                    <i class="bi bi-send me-1 text-success"></i> Kirim Pesan Manual
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link {!! $active_tab === 'forward' ? 'active' : '' !!}" href="{{ route('whatsapp.index', ['tab' => 'forward']) }}">
                    <i class="bi bi-arrow-right-circle me-1 text-warning"></i> Forward Grup
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link {!! $active_tab === 'logs' ? 'active' : '' !!}" href="{{ route('whatsapp.index', ['tab' => 'logs']) }}">
                    <i class="bi bi-journal-text me-1 text-secondary"></i> Riwayat Log ({!! $total_logs !!})
                </a>
            </li>
        </ul>
    </div>
    
    <div class="card-body">
        @if ($active_tab === 'config')
        <!-- TAB 1: PENGATURAN GATEWAY -->
        <div class="row g-4">
            <div class="col-12 col-lg-7">
                
                <!-- WA Web Scan QR Box -->
                <div id="waweb_control_card" class="card border-success mb-4 waweb-control-card">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <div>
                                <h6 class="fw-bold mb-1 text-success"><i class="bi bi-qr-code-scan me-2"></i>Koneksi WhatsApp Web Mandiri (Scan Barcode)</h6>
                                <span class="text-muted small">Scan langsung dari WhatsApp HP Anda — 100% Gratis &amp; Tanpa API Berbayar</span>
                            </div>
                            <span id="waweb_badge" class="badge bg-secondary fs-6 py-2 px-3"><i class="bi bi-hourglass-split me-1"></i> Memeriksa...</span>
                        </div>
                        
                        <div class="p-3 bg-white rounded border mb-3" id="waweb_info_box">
                            <div class="d-flex align-items-center gap-3">
                                <div class="rounded-circle p-3 bg-light text-success fs-3"><i class="bi bi-phone"></i></div>
                                <div>
                                    <div class="fw-bold fs-6" id="waweb_user_phone">Memeriksa status...</div>
                                    <div class="text-muted small" id="waweb_user_status">Menghubungi engine WhatsApp lokal (Port 3000)...</div>
                                </div>
                            </div>
                        </div>

                        <div class="d-flex gap-2 flex-wrap">
                            <button type="button" class="btn btn-success" onclick="openScanQrModal('qr')">
                                <i class="bi bi-qr-code me-1"></i> Scan Barcode / QR Code
                            </button>
                            <button type="button" class="btn btn-outline-success" onclick="openScanQrModal('pairing')">
                                <i class="bi bi-phone me-1"></i> Tautkan via Nomor HP (Pairing Code)
                            </button>
                            <button type="button" class="btn btn-outline-secondary" onclick="checkWaWebStatus(true)">
                                <i class="bi bi-arrow-clockwise me-1"></i> Refresh Status
                            </button>
                            <button type="button" class="btn btn-outline-info text-dark" onclick="diagnoseWaPort()">
                                <i class="bi bi-activity me-1"></i> Diagnosa Port
                            </button>
                            <button type="button" class="btn btn-outline-primary" onclick="restartWaEngine()">
                                <i class="bi bi-arrow-repeat me-1"></i> Restart Engine
                            </button>
                            <button type="button" class="btn btn-outline-danger" id="btn_waweb_logout" onclick="disconnectWaWeb()" style="display:none;">
                                <i class="bi bi-power me-1"></i> Putus Tautan / Ganti Nomor
                            </button>
                            <button type="button" class="btn btn-outline-warning text-dark" id="btn_waweb_reset" onclick="resetWaSession()">
                                <i class="bi bi-trash me-1"></i> Reset Sesi Bersih
                            </button>
                        </div>

                        <div class="alert alert-light border border-info-subtle mt-3 mb-0 p-2 d-flex align-items-start gap-2" style="font-size: 0.83rem;">
                            <i class="bi bi-info-circle-fill text-primary mt-1"></i>
                            <div>
                                <strong>Tips Akun WhatsApp:</strong> Sangat disarankan menggunakan <b>WhatsApp Biasa (Personal)</b> untuk gateway/bot pengirim tagihan ini. Akun <b>WhatsApp Bisnis</b> memiliki enkripsi routing khusus (LID) dan proteksi bot dari Meta yang sangat ketat sehingga pesan sering ditolak server Meta atau logout otomatis. Jika wajib menggunakan nomor WA Bisnis utama kantor, disarankan menggunakan provider <b>Fonnte</b> di pilihan provider di bawah.
                            </div>
                        </div>
                    </div>
                </div>

                <form method="POST" action="{{ route('whatsapp.config') }}">
                    @csrf @method('PUT')

                    <div class="mb-3">
                        <label class="form-label fw-bold">Pilihan Provider WhatsApp <span class="text-danger">*</span></label>
                        <select name="provider" id="wa_provider" class="form-select" onchange="updateProviderFields(this.value)">
                            <option value="waweb" {!! ($wa_config['provider'] ?? 'waweb') === 'waweb' ? 'selected' : '' !!}>📱 S.NET WA Web (Scan Barcode Mandiri — Gratis &amp; Langsung)</option>
                            <option value="fonnte" {!! ($wa_config['provider'] ?? '') === 'fonnte' ? 'selected' : '' !!}>Fonnte API (Cloud Gateway)</option>
                            <option value="ultramsg" {!! ($wa_config['provider'] ?? '') === 'ultramsg' ? 'selected' : '' !!}>Ultramsg API</option>
                            <option value="greenapi" {!! ($wa_config['provider'] ?? '') === 'greenapi' ? 'selected' : '' !!}>Green API</option>
                            <option value="generic" {!! ($wa_config['provider'] ?? '') === 'generic' ? 'selected' : '' !!}>Generic REST API (Custom)</option>
                        </select>
                        <div class="form-text">Pilih metode koneksi yang Anda inginkan. Disarankan menggunakan <b>S.NET WA Web (Scan Barcode)</b>.</div>
                    </div>

                    <div id="cloud_api_fields" style="{!! ($wa_config['provider'] ?? 'waweb') === 'waweb' ? 'display:none;' : '' !!}">
                        <div class="mb-3">
                            <label class="form-label fw-bold">API Token / API Key <span class="text-danger">*</span></label>
                            <input type="password" name="api_token" id="inp_api_token" class="form-control font-mono"
                                   value=""
                                   placeholder="{{ filled($wa_config['api_token'] ?? null) ? '•••••• tersimpan (kosong = tetap)' : 'Contoh: v#xxxxxxx... atau token Anda' }}" autocomplete="new-password">
                            <div class="form-text">Token otentikasi dari dashboard provider WhatsApp pihak ketiga.</div>
                        </div>

                        <div class="mb-3" id="field_device_id" style="{!! in_array($wa_config['provider'] ?? '', ['ultramsg','greenapi']) ? '' : 'display:none;' !!}">
                            <label class="form-label fw-bold">Instance ID / Device ID</label>
                            <input type="text" name="device_id" class="form-control font-mono"
                                   value="{{ $wa_config['device_id'] ?? '' }}"
                                   placeholder="Contoh: instance12345 atau 110182...">
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-bold">API Endpoint URL</label>
                            <input type="text" name="api_url" id="wa_api_url" class="form-control font-mono"
                                   value="{{ $wa_config['api_url'] ?? 'https://api.fonnte.com/send' }}">
                        </div>
                    </div>

                    <div class="mb-4">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="is_active" value="1" id="waActive"
                                   {!! ($wa_config['is_active'] ?? 1) ? 'checked' : '' !!}>
                            <label class="form-check-label fw-bold" for="waActive">Aktifkan Notifikasi WhatsApp Otomatis</label>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary px-4">
                        <i class="bi bi-save me-1"></i> Simpan Konfigurasi
                    </button>
                </form>
            </div>

            <div class="col-12 col-lg-5">
                <!-- Test Gateway Box -->
                <div class="card bg-light border">
                    <div class="card-body">
                        <h6 class="card-title fw-bold"><i class="bi bi-send-check text-success me-2"></i>Uji Coba Kirim Pesan (Test)</h6>
                        <p class="text-muted small">Kirim pesan WhatsApp percobaan ke nomor Anda untuk memastikan pesan terkirim dengan baik.</p>

                        <form method="POST" action="{{ route('whatsapp.send') }}">
                            @csrf
                            <input type="hidden" name="is_test" value="1">

                            <div class="mb-3">
                                <label class="form-label small fw-bold">Nomor WhatsApp Tujuan</label>
                                <input type="text" name="phone" class="form-control" placeholder="081234567890" required>
                            </div>

                            <div class="mb-3">
                                <label class="form-label small fw-bold">Isi Pesan Uji Coba</label>
                                <textarea name="message" class="form-control font-mono small" rows="3" required>Halo! Ini adalah pesan uji coba dari sistem S.NET Manager. Koneksi WhatsApp Gateway berhasil terhubung dengan sempurna! 🚀</textarea>
                            </div>

                            <button type="submit" class="btn btn-success w-100">
                                <i class="bi bi-whatsapp me-1"></i> Kirim Pesan Uji Coba
                            </button>
                        </form>
                    </div>
                </div>

                <!-- Info Cronjob -->
                <div class="card bg-light border mt-3">
                    <div class="card-body">
                        <h6 class="card-title fw-bold"><i class="bi bi-alarm text-warning me-2"></i>Cronjob Pengingat Tagihan Otomatis</h6>
                        <p class="text-muted small mb-2">Jadwalkan pengiriman reminder tagihan ramah H-3, H-1, dan Hari H secara otomatis di VPS Anda:</p>
                        <div class="p-2 bg-dark text-light rounded font-mono" style="font-size:.78rem;">
                            * * * * * cd {{ base_path() }} &amp;&amp; php artisan schedule:run &gt;&gt; /dev/null 2&gt;&amp;1
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal Live Scan QR & Pairing Code -->
        <div class="modal fade" id="modalScanQr" tabindex="-1" data-bs-backdrop="static">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-whatsapp text-success me-2"></i>Tautkan Perangkat WhatsApp</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" onclick="stopQrPolling()"></button>
                    </div>
                    <div class="modal-body p-4">
                        <!-- Nav Tabs: QR Code vs Pairing Code -->
                        <ul class="nav nav-pills nav-fill mb-3" id="linkMethodTabs" role="tablist">
                            <li class="nav-item">
                                <button class="nav-link active" id="tab-btn-qr" data-bs-toggle="pill" data-bs-target="#pill-qr" type="button">
                                    <i class="bi bi-qr-code me-1"></i> Scan Barcode (QR)
                                </button>
                            </li>
                            <li class="nav-item">
                                <button class="nav-link" id="tab-btn-pairing" data-bs-toggle="pill" data-bs-target="#pill-pairing" type="button">
                                    <i class="bi bi-phone me-1"></i> Kode Pairing (Nomor HP)
                                </button>
                            </li>
                        </ul>

                        <div class="tab-content text-center">
                            <!-- Tab 1: QR Barcode -->
                            <div class="tab-pane fade show active" id="pill-qr" role="tabpanel">
                                <div id="qr_loading_spinner" class="py-4">
                                    <div class="spinner-border text-success mb-3" style="width: 3rem; height: 3rem;" role="status"></div>
                                    <div class="text-muted fw-bold">Membuat QR Code WhatsApp...</div>
                                    <div class="small text-muted mt-1">Harap tunggu beberapa detik</div>
                                </div>
                                
                                <div id="qr_image_container" style="display:none;">
                                    <div class="qr-code-wrapper mb-3">
                                        <img id="qr_image_img" src="" alt="Scan QR Code" style="width:250px;height:250px;display:block;">
                                    </div>
                                    <div class="alert alert-info py-2 small text-start mb-0">
                                        <strong>Cara Scan Barcode:</strong>
                                        <ol class="ps-3 mb-0 mt-1">
                                            <li>Buka <strong>WhatsApp</strong> di HP Anda</li>
                                            <li>Ketuk ikon titik tiga (kanan atas) &rarr; <strong>Perangkat Tertaut</strong></li>
                                            <li>Pilih <strong>Tautkan Perangkat</strong> lalu arahkan kamera ke barcode di atas</li>
                                        </ol>
                                    </div>
                                </div>
                            </div>

                            <!-- Tab 2: Pairing Code -->
                            <div class="tab-pane fade" id="pill-pairing" role="tabpanel">
                                <div class="text-start mb-3">
                                    <label class="form-label fw-bold small">Nomor WhatsApp Anda <span class="text-danger">*</span></label>
                                    <div class="input-group">
                                        <span class="input-group-text"><i class="bi bi-telephone"></i></span>
                                        <input type="text" id="inp_pairing_phone" class="form-control" placeholder="Contoh: 08123456789 atau 628123456789">
                                        <button class="btn btn-success" type="button" id="btn_get_pairing" onclick="fetchPairingCode()">
                                            <i class="bi bi-key me-1"></i> Dapatkan Kode
                                        </button>
                                    </div>
                                    <div class="form-text">Gunakan nomor WhatsApp aktif yang akan dijadikan gateway pengirim.</div>
                                </div>

                                <div id="pairing_loading" style="display:none;" class="py-3">
                                    <div class="spinner-border spinner-border-sm text-success me-1" role="status"></div>
                                    <span class="small text-muted">Meminta kode pairing dari server WhatsApp...</span>
                                </div>

                                <div id="pairing_result_box" style="display:none;" class="p-3 bg-light rounded border mb-3">
                                    <div class="text-muted small mb-1">Kode Pairing Anda:</div>
                                    <div class="d-flex justify-content-center align-items-center gap-2 my-2">
                                        <div class="display-6 font-mono fw-bold text-success" id="pairing_code_display">----</div>
                                        <button type="button" class="btn btn-sm btn-outline-success" onclick="copyPairingCode()" title="Salin Kode">
                                            <i class="bi bi-clipboard me-1"></i> <span id="btn_copy_text">Salin</span>
                                        </button>
                                    </div>
                                    <div class="badge bg-warning text-dark mb-2">Kode berlaku selama 2 menit</div>

                                    <div class="alert alert-info py-2 small text-start mb-0">
                                        <strong>Langkah Memasukkan Kode di HP:</strong>
                                        <ol class="ps-3 mb-0 mt-1">
                                            <li>Buka WhatsApp di HP &rarr; <strong>Perangkat Tertaut</strong> &rarr; <strong>Tautkan Perangkat</strong></li>
                                            <li>Pilih opsi paling bawah: <strong>"Tautkan dengan nomor telepon saja"</strong></li>
                                            <li>Ketik kode 8 karakter di atas untuk menghubungkan.</li>
                                        </ol>
                                    </div>
                                </div>
                            </div>

                            <!-- Success Container (Common) -->
                            <div id="qr_success_container" style="display:none;" class="py-4">
                                <i class="bi bi-check-circle-fill text-success" style="font-size: 4.5rem;"></i>
                                <h5 class="fw-bold text-success mt-3">WhatsApp Berhasil Terhubung! 🎉</h5>
                                <p class="text-muted mb-0" id="qr_success_user">-</p>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer d-flex justify-content-between">
                        <button type="button" class="btn btn-outline-danger btn-sm" onclick="restartWaEngine()">
                            <i class="bi bi-arrow-repeat me-1"></i> Restart Engine
                        </button>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal" onclick="stopQrPolling()">Tutup</button>
                            <button type="button" class="btn btn-success" onclick="loadQrCode()"><i class="bi bi-arrow-clockwise me-1"></i> Refresh QR</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        @elseif ($active_tab === 'inbox')
        <!-- TAB 2: WHATSAPP WEB LIVE CHAT (FULL INTERFACE) -->
        <div class="card shadow-sm border waweb-app-container mb-4" style="height: 720px; border-radius: 12px; overflow: hidden; display: flex; flex-direction: row;">
            
            <!-- LEFT PANEL: DAFTAR PERCAKAPAN (CHATS) -->
            <div class="waweb-sidebar d-flex flex-column border-end" style="width: 380px; flex-shrink: 0; background: var(--bs-tertiary-bg, #f0f2f5);">
                
                <!-- Sidebar Header -->
                <div class="p-3 border-bottom d-flex align-items-center justify-content-between" style="background: var(--bs-card-bg, #ffffff);">
                    <div class="d-flex align-items-center gap-2">
                        <div class="rounded-circle bg-success text-white d-flex align-items-center justify-content-center shadow-sm" style="width: 40px; height: 40px; font-size: 1.25rem;">
                            <i class="bi bi-whatsapp"></i>
                        </div>
                        <div>
                            <h6 class="mb-0 fw-bold">WhatsApp Web</h6>
                            <small id="waweb_sidebar_status" class="text-success"><i class="bi bi-circle-fill me-1" style="font-size:0.55rem;"></i>Terhubung</small>
                        </div>
                    </div>
                    <div class="d-flex gap-1">
                        <button class="btn btn-sm btn-light border rounded-circle" style="width:34px;height:34px;" title="Muat Ulang Percakapan" onclick="loadChats(true)">
                            <i class="bi bi-arrow-clockwise"></i>
                        </button>
                        <button class="btn btn-sm btn-light border rounded-circle" style="width:34px;height:34px;" title="Reset Sesi Bersih (Anti Menunggu Pesan...)" onclick="resetWaSession()">
                            <i class="bi bi-trash text-danger"></i>
                        </button>
                    </div>
                </div>

                <!-- Search Bar -->
                <div class="p-2 border-bottom" style="background: var(--bs-card-bg, #ffffff);">
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-light border-end-0"><i class="bi bi-search text-muted"></i></span>
                        <input type="text" id="waweb_chat_search" class="form-control bg-light border-start-0" placeholder="Cari nama atau nomor..." onkeyup="filterChats(this.value)">
                    </div>
                </div>

                <!-- Filter Tabs: Semua | Belum Dibaca | Pelanggan -->
                <div class="d-flex border-bottom px-2 pt-2 gap-1" style="background: var(--bs-card-bg, #ffffff); font-size:0.8rem;">
                    <button class="btn btn-sm btn-success active py-1 px-3 rounded-pill" id="filter_tab_all" onclick="setChatFilter('all')">Semua</button>
                    <button class="btn btn-sm btn-outline-secondary py-1 px-3 rounded-pill" id="filter_tab_unread" onclick="setChatFilter('unread')">Belum Dibaca <span class="badge bg-danger rounded-pill ms-1" id="badge_unread_count" style="display:none;">0</span></button>
                    <button class="btn btn-sm btn-outline-secondary py-1 px-3 rounded-pill" id="filter_tab_customer" onclick="setChatFilter('customer')">Pelanggan S.NET</button>
                </div>

                <!-- Conversation List -->
                <div class="flex-grow-1 overflow-y-auto" id="waweb_conversation_list">
                    <div class="text-center py-5 text-muted">
                        <div class="spinner-border text-success spinner-border-sm mb-2" role="status"></div>
                        <div class="small">Memuat percakapan WhatsApp...</div>
                    </div>
                </div>
            </div>

            <!-- RIGHT PANEL: JENDELA PERCAKAPAN AKTIF -->
            <div class="waweb-chat-pane flex-grow-1 d-flex flex-column" style="background: var(--bs-body-bg, #ffffff); position: relative;">
                
                <!-- Chat Header (Aktif saat percakapan dipilih) -->
                <div id="waweb_chat_header" class="p-3 border-bottom d-flex align-items-center justify-content-between" style="display: none !important; background: var(--bs-card-bg, #ffffff);">
                    <div class="d-flex align-items-center gap-3">
                        <div id="waweb_header_avatar" class="rounded-circle text-white d-flex align-items-center justify-content-center fw-bold shadow-sm" style="width: 44px; height: 44px; font-size: 1.1rem; background: #25D366;">
                            U
                        </div>
                        <div>
                            <div class="d-flex align-items-center gap-2 flex-wrap">
                                <h6 class="mb-0 fw-bold" id="waweb_header_name">Nama Pengirim</h6>
                                <span id="waweb_header_customer_badge" class="badge bg-primary bg-opacity-10 text-primary small"></span>
                            </div>
                            <div class="small text-muted font-mono" id="waweb_header_phone">+62 8xxx</div>
                        </div>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <button class="btn btn-sm btn-outline-warning text-dark" title="Perbaiki Sesi Enkripsi Kontak Ini (Solusi 'Menunggu Pesan Ini...')" onclick="repairActiveChatSession()">
                            <i class="bi bi-shield-check me-1"></i> Perbaiki Sesi
                        </button>
                        <a id="waweb_btn_open_external" href="#" target="_blank" class="btn btn-sm btn-outline-success" title="Buka di WhatsApp HP / Web Resmi">
                            <i class="bi bi-box-arrow-up-right me-1"></i> Buka di WA
                        </a>
                        <button class="btn btn-sm btn-outline-secondary" title="Muat Ulang Pesan" onclick="loadActiveChatMessages(true)">
                            <i class="bi bi-arrow-clockwise"></i>
                        </button>
                    </div>
                </div>

                <!-- Banner Informasi Pelanggan PPPoE -->
                <div id="waweb_customer_banner" class="px-3 py-2 border-bottom bg-primary bg-opacity-10 small d-flex align-items-center justify-content-between" style="display: none !important;">
                    <div id="waweb_customer_banner_text" class="text-primary fw-medium"></div>
                    <a id="waweb_customer_banner_link" href="#" target="_blank" class="btn btn-sm btn-primary py-0 px-2" style="font-size:0.75rem;">Detail Akun PPPoE</a>
                </div>

                <!-- Message Bubbles Container -->
                <div id="waweb_messages_stream" class="flex-grow-1 overflow-y-auto p-4" style="background-color: #efeae2; display: none; background-image: radial-gradient(rgba(0, 0, 0, 0.05) 1px, transparent 1px); background-size: 16px 16px;">
                    <!-- Pesan masuk & keluar di-render via JavaScript -->
                </div>

                <!-- Input Pesan & Tombol Kirim -->
                <div id="waweb_input_bar" class="p-3 border-top" style="display: none !important; background: var(--bs-card-bg, #ffffff);">
                    <!-- Quick Templates Dropdown -->
                    <div class="d-flex align-items-center gap-2 mb-2">
                        <div class="dropdown">
                            <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                <i class="bi bi-lightning-charge text-warning me-1"></i> Template Cepat
                            </button>
                            <ul class="dropdown-menu shadow">
                                <li><h6 class="dropdown-header">Template Notifikasi &amp; Tagihan</h6></li>
                                @foreach ($templates as $t)
                                <li><a class="dropdown-item" href="#" onclick="event.preventDefault(); insertTemplateText({{ json_encode($t['message']) }})">{{ $t['name'] }}</a></li>
                                @endforeach
                                <li><hr class="dropdown-divider"></li>
                                <li><h6 class="dropdown-header">Respon Pelayanan CS</h6></li>
                                <li><a class="dropdown-item" href="#" onclick="event.preventDefault(); insertTemplateText('Halo Kak, terima kasih sudah menghubungi CS S.NET Internet. Ada yang bisa kami bantu? 😊')">👋 Salam Sambutan CS</a></li>
                                <li><a class="dropdown-item" href="#" onclick="event.preventDefault(); insertTemplateText('Baik Kak, laporan kendala koneksi sudah kami teruskan ke tim teknisi lapangan untuk dilakukan pengecekan. Mohon ditunggu ya Kak. 🙏')">🔧 Laporan Diteruskan ke Teknisi</a></li>
                                <li><a class="dropdown-item" href="#" onclick="event.preventDefault(); insertTemplateText('Mohon mencoba restart modem/ONT terlebih dahulu dengan mematikan tombol power selama 1 menit lalu nyalakan kembali. Terima kasih.')">🔌 Panduan Restart ONT</a></li>
                            </ul>
                        </div>
                        <small class="text-muted ms-auto fst-italic" style="font-size:0.75rem;">Tekan <b>Enter</b> untuk kirim, <b>Shift+Enter</b> baris baru</small>
                    </div>

                    <!-- Message Textarea & Send Button -->
                    <div class="d-flex align-items-end gap-2">
                        <textarea id="waweb_message_input" class="form-control" rows="2" placeholder="Ketik pesan balasan WhatsApp..." style="resize: none; border-radius: 18px;" onkeydown="handleInputKeydown(event)"></textarea>
                        <button id="waweb_btn_send" class="btn btn-success d-flex align-items-center justify-content-center flex-shrink-0 shadow-sm" style="width: 48px; height: 48px; border-radius: 50%;" onclick="sendActiveChatMessage()">
                            <i class="bi bi-send-fill fs-5"></i>
                        </button>
                    </div>
                </div>

                <!-- Empty State (Saat belum ada percakapan yang dipilih) -->
                <div id="waweb_empty_state" class="flex-grow-1 d-flex flex-column align-items-center justify-content-center text-center p-4">
                    <div class="rounded-circle p-4 mb-3 d-flex align-items-center justify-content-center shadow-sm" style="width: 100px; height: 100px; background: rgba(37, 211, 102, 0.1); color: #25D366; font-size: 3.5rem;">
                        <i class="bi bi-whatsapp"></i>
                    </div>
                    <h4 class="fw-bold mb-2">S.NET WhatsApp Web</h4>
                    <p class="text-muted mb-4" style="max-width: 460px;">
                        Kelola percakapan pelanggan, kirim pesan, dan pantau seluruh notifikasi masuk secara langsung dari satu layar mirip WhatsApp Web.
                    </p>
                    <div class="d-flex gap-2">
                        <button class="btn btn-sm btn-outline-success px-3" onclick="checkWaWebStatus(true)">
                            <i class="bi bi-shield-check me-1"></i> Cek Koneksi Gateway
                        </button>
                        <button class="btn btn-sm btn-outline-primary px-3" onclick="loadChats(true)">
                            <i class="bi bi-arrow-clockwise me-1"></i> Segarkan Chat
                        </button>
                    </div>
                </div>

            </div>
        </div>

        @elseif ($active_tab === 'forward')
        <!-- TAB: FORWARD KE GRUP TEKNISI -->
        <div class="row justify-content-center">
            <div class="col-12 col-lg-8">
                <div class="card border">
                    <div class="card-header">
                        <h5 class="card-title mb-0"><i class="bi bi-arrow-right-circle text-warning me-2"></i>Forward Pesan ke Grup WhatsApp Teknisi</h5>
                    </div>
                    <div class="card-body">
                        <div class="alert alert-info py-2 small">
                            <i class="bi bi-info-circle me-1"></i>
                            Jika diaktifkan, setiap pesan WhatsApp masuk dari pelanggan (chat pribadi) akan otomatis diteruskan ke grup WhatsApp teknisi yang dipilih.
                            Format forwarded: Nama pengirim, nomor HP, waktu, dan isi pesan.
                        </div>

                        <div id="forward_config_loading" class="text-center py-4">
                            <div class="spinner-border text-success" role="status"></div>
                            <div class="text-muted mt-2">Memuat konfigurasi...</div>
                        </div>

                        <div id="forward_config_form" style="display:none;">
                            <div class="mb-4">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" id="forward_enabled" style="width:3em;height:1.5em;">
                                    <label class="form-check-label fw-bold fs-6 ms-2" for="forward_enabled">Aktifkan Forward ke Grup Teknisi</label>
                                </div>
                            </div>

                            <div class="mb-3">
                                <label class="form-label fw-bold">Pilih Grup WhatsApp Tujuan <span class="text-danger">*</span></label>
                                <select id="forward_group_select" class="form-select">
                                    <option value="">-- Memuat daftar grup... --</option>
                                </select>
                                <div class="form-text">Pastikan nomor gateway sudah menjadi anggota grup ini.</div>
                            </div>

                            <button type="button" class="btn btn-success" onclick="refreshGroupList()">
                                <i class="bi bi-arrow-clockwise me-1"></i> Refresh Daftar Grup
                            </button>

                            <hr class="my-4">

                            <div class="mb-3">
                                <label class="form-label fw-bold">Webhook URL (Opsional)</label>
                                <input type="text" id="forward_webhook_url" class="form-control font-mono" placeholder="http://127.0.0.1/ajax/wa_inbox_webhook.php">
                                <div class="form-text">URL untuk menyimpan pesan masuk ke database S.NET. Default sudah auto-configured.</div>
                            </div>

                            <div class="mb-4">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" id="webhook_enabled" checked>
                                    <label class="form-check-label" for="webhook_enabled">Simpan Pesan Masuk ke Database</label>
                                </div>
                            </div>

                            <button type="button" class="btn btn-primary px-4" onclick="saveForwardConfig()">
                                <i class="bi bi-save me-1"></i> Simpan Konfigurasi Forward
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        @elseif ($active_tab === 'templates')
        <!-- TAB: TEMPLATE PESAN -->
        <div class="d-flex justify-content-between align-items-center mb-3">
            <div>
                <h5 class="mb-0 fw-bold">Template Pesan Notifikasi</h5>
                <small class="text-muted">Gunakan placeholder seperti <code>{nama}</code>, <code>{username}</code>, <code>{tagihan}</code>, <code>{jatuh_tempo}</code>, <code>{link_portal}</code></small>
            </div>
        </div>

        <div class="row g-3">
            @foreach ($templates as $tmpl)
            <div class="col-12 col-md-6">
                <div class="card h-100 border">
                    <div class="card-header d-flex justify-content-between align-items-center bg-light">
                        <span class="fw-bold"><i class="bi bi-chat-left-dots text-primary me-2"></i>{{ $tmpl['name'] }}</span>
                        <span class="badge bg-secondary font-mono">{{ $tmpl['code'] }}</span>
                    </div>
                    <div class="card-body">
                        <pre class="bg-light p-3 rounded text-dark small" style="white-space: pre-wrap; font-family:'Exo 2', sans-serif; font-size:.84rem;">{{ $tmpl['message'] }}</pre>
                    </div>
                    <div class="card-footer bg-transparent border-top-0 pt-0 text-end">
                        <button type="button" class="btn btn-sm btn-outline-primary"
                                onclick="editTemplate({{ json_encode($tmpl) }})">
                            <i class="bi bi-pencil me-1"></i> Edit Template
                        </button>
                    </div>
                </div>
            </div>
            @endforeach
        </div>

        @elseif ($active_tab === 'send')
        <!-- TAB: KIRIM PESAN MANUAL -->
        <div class="row justify-content-center">
            <div class="col-12 col-lg-8">
                <div class="card border">
                    <div class="card-header">
                        <h5 class="card-title mb-0"><i class="bi bi-send text-success me-2"></i>Kirim Notifikasi ke Pelanggan</h5>
                    </div>
                    <div class="card-body">
                        <form method="POST" action="{{ route('whatsapp.send') }}">
                            @csrf

                            <div class="mb-3">
                                <label class="form-label fw-bold">Pilih Pelanggan PPPoE</label>
                                <select name="customer_id" id="sel_customer" class="form-select" onchange="fillCustomerInfo(this)">
                                    <option value="">-- Pilih Pelanggan (Atau Ketik Nomor di Bawah) --</option>
                                    @foreach ($customers as $c)
                                    <option value="{!! $c['id'] !!}"
                                            data-phone="{{ $c['phone'] }}"
                                            data-name="{{ $c['full_name'] }}"
                                            data-username="{{ $c['pppoe_username'] }}"
                                            data-price="{!! (float)$c['monthly_price'] !!}"
                                            data-due="{!! (int)$c['due_day'] !!}">
                                        {{ $c['full_name'] }} ({{ $c['pppoe_username'] }}) — {{ $c['phone'] }}
                                    </option>
                                    @endforeach
                                </select>
                            </div>

                            <div class="mb-3">
                                <label class="form-label fw-bold">Nomor WhatsApp Tujuan <span class="text-danger">*</span></label>
                                <input type="text" name="phone" id="inp_phone" class="form-control" placeholder="081234567890" required>
                            </div>

                            <div class="mb-3">
                                <label class="form-label fw-bold">Gunakan Template Pesan</label>
                                <select id="sel_template" class="form-select" onchange="applyTemplateToText(this.value)">
                                    <option value="">-- Tulis Pesan Kustom / Pilih Template --</option>
                                    @foreach ($templates as $t)
                                    <option value="{{ $t['code'] }}">{{ $t['name'] }}</option>
                                    @endforeach
                                </select>
                            </div>

                            <div class="mb-3">
                                <label class="form-label fw-bold">Isi Pesan WhatsApp <span class="text-danger">*</span></label>
                                <textarea name="message" id="inp_message" class="form-control font-mono" rows="8" required placeholder="Tulis pesan WhatsApp..."></textarea>
                            </div>

                            <button type="submit" class="btn btn-success px-4">
                                <i class="bi bi-send-fill me-1"></i> Kirim WhatsApp Sekarang
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        @elseif ($active_tab === 'logs')
        <!-- TAB: RIWAYAT LOG -->
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                    <tr>
                        <th>Waktu</th>
                        <th>Penerima</th>
                        <th>Tipe</th>
                        <th>Status</th>
                        <th>Isi Pesan</th>
                        <th>Detail Response</th>
                    </tr>
                </thead>
                <tbody>
                    @if (empty($logs))
                    <tr><td colspan="6" class="text-center text-muted py-4">Belum ada riwayat pengiriman WhatsApp.</td></tr>
                    @else
                    @foreach ($logs as $l)
                    <tr>
                        <td class="small text-muted" style="white-space:nowrap;">{!! date('d/m/Y H:i', strtotime($l['created_at'])) !!}</td>
                        <td>
                            <div class="fw-bold">{{ $l['recipient_name'] ?: 'Pelanggan' }}</div>
                            <small class="font-mono text-muted">{{ $l['phone'] }}</small>
                        </td>
                        <td><span class="badge bg-light text-dark border">{{ $l['message_type'] }}</span></td>
                        <td>
                            @if ($l['status'] === 'success')
                                <span class="badge bg-success">Terkirim</span>
                            @elseif ($l['status'] === 'failed')
                                <span class="badge bg-danger">Gagal</span>
                            @else
                                <span class="badge bg-warning text-dark">Pending</span>
                            @endif
                        </td>
                        <td style="max-width: 320px;">
                            <div class="small text-truncate" title="{{ $l['message_text'] }}">
                                {{ $l['message_text'] }}
                            </div>
                        </td>
                        <td class="small font-mono text-muted" style="max-width: 200px;">
                            <div class="text-truncate" title="{{ $l['response_payload'] ?? '' }}">
                                {{ $l['response_payload'] ?? '-' }}
                            </div>
                        </td>
                    </tr>
                    @endforeach
                    @endif
                </tbody>
            </table>
        </div>

        <!-- Pagination -->
        @if ($total_pages > 1)
        <nav class="d-flex justify-content-center mt-3">
            <ul class="pagination pagination-sm">
                @for ($i = 1; $i <= $total_pages; $i++)
                <li class="page-item {!! $i == $page_num ? 'active' : '' !!}">
                    <a class="page-link" href="{{ route('whatsapp.index', ['tab' => 'logs', 'p' => $i]) }}">{!! $i !!}</a>
                </li>
                @endfor
            </ul>
        </nav>
        @endif

        @endif
    </div>
</div>

<!-- Modal Edit Template -->
<div class="modal fade" id="modalEditTemplate" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <form method="POST" action="{{ route('whatsapp.templates.save') }}" class="modal-content">
            @csrf
            <input type="hidden" name="code" id="tmpl_code" value="">

            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-pencil-square text-primary me-2"></i>Edit Template Pesan</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-bold">Nama Template</label>
                    <input type="text" name="name" id="tmpl_name" class="form-control" required>
                </div>

                <div class="mb-3">
                    <label class="form-label fw-bold">Isi Pesan WhatsApp</label>
                    <textarea name="message" id="tmpl_message" class="form-control font-mono" rows="10" required></textarea>
                </div>

                <div class="alert alert-info py-2" style="font-size:.82rem;">
                    <strong>Variabel yang Tersedia:</strong><br>
                    <code>{nama}</code> = Nama Pelanggan, <code>{username}</code> = Username PPPoE, <code>{portal_username}</code> = Username Portal, <code>{portal_password}</code> = Password Portal, <code>{tagihan}</code> = Jumlah Rp Tagihan, <code>{jatuh_tempo}</code> = Tgl Jatuh Tempo, <code>{bulan}</code> = Bulan Tagihan, <code>{paket}</code> = Nama Paket, <code>{link_portal}</code> = Link Portal/Bayar, <code>{link_receipt}</code> = Link Kwitansi, <code>{diterima_oleh}</code> = Petugas / Kasir Penerima, <code>{metode}</code> = Metode Bayar, <code>{cs_phone}</code> = No CS, <code>{company_name}</code> = Nama Layanan.
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-primary px-4"><i class="bi bi-save me-1"></i> Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>


@endsection
@push('scripts')
<script>
const WA_AJAX = @json(route('whatsapp.ajax'));
const PORTAL_URL = @json(route('portal.login'));
const customerUrl = @json(route('customers.show', ['customer' => '__ID__']));
// POST ke endpoint AJAX butuh token CSRF Laravel.
(function () {
    const token = document.querySelector('meta[name=csrf-token]').content;
    const orig = window.fetch;
    window.fetch = (url, opts = {}) => {
        if (String(url).startsWith(WA_AJAX) && (opts.method || 'GET').toUpperCase() === 'POST') {
            opts.headers = Object.assign({ 'X-CSRF-TOKEN': token, 'Accept': 'application/json' }, opts.headers || {});
        }
        return orig(url, opts);
    };
})();
</script>
<script>
const rawTemplates = @json($templates);
let qrPollTimer = null;
let statusPollTimer = null;
let inboxSearchTimer = null;
let currentInboxPage = 1;

function updateProviderFields(val) {
    const devBox = document.getElementById('field_device_id');
    const cloudBox = document.getElementById('cloud_api_fields');
    const urlInput = document.getElementById('wa_api_url');
    const wawebCard = document.getElementById('waweb_control_card');

    if (val === 'waweb') {
        if (cloudBox) cloudBox.style.display = 'none';
        if (wawebCard) wawebCard.style.display = 'block';
        if (urlInput) urlInput.value = 'http://127.0.0.1:3000/api/send';
        checkWaWebStatus();
    } else {
        if (cloudBox) cloudBox.style.display = 'block';
        if (wawebCard) wawebCard.style.display = 'none';
        if (val === 'fonnte') {
            if (devBox) devBox.style.display = 'none';
            if (urlInput) urlInput.value = 'https://api.fonnte.com/send';
        } else if (val === 'ultramsg') {
            if (devBox) devBox.style.display = 'block';
            if (urlInput) urlInput.value = 'https://api.ultramsg.com';
        } else if (val === 'greenapi') {
            if (devBox) devBox.style.display = 'block';
            if (urlInput) urlInput.value = 'https://api.green-api.com';
        } else {
            if (devBox) devBox.style.display = 'block';
        }
    }
}

// ── WA WEB STATUS & SCAN LOGIC ──

async function checkWaWebStatus(showToast = false) {
    const badge = document.getElementById('waweb_badge');
    const userPhone = document.getElementById('waweb_user_phone');
    const userStatus = document.getElementById('waweb_user_status');
    const btnLogout = document.getElementById('btn_waweb_logout');

    if (!badge) return;

    try {
        const res = await fetch(WA_AJAX + '?action=status');
        const data = await res.json();

        if (data.status === 'connected' && data.user) {
            badge.className = 'badge bg-success fs-6 py-2 px-3';
            badge.innerHTML = '<i class="bi bi-check-circle-fill me-1"></i> Terhubung Online';
            userPhone.textContent = '+' + data.user.id + ' (' + (data.user.name || 'S.NET Admin') + ')';
            userPhone.className = 'fw-bold fs-6 text-success';
            let statusText = 'WhatsApp Web aktif dan siap mengirim pesan otomatis.';
            if (data.total_received !== undefined) {
                statusText += ` | Terkirim: ${data.total_sent || 0} | Diterima: ${data.total_received || 0}`;
            }
            userStatus.textContent = statusText;
            if (btnLogout) btnLogout.style.display = 'inline-block';
        } else if (data.status === 'scan_qr' || data.has_qr) {
            badge.className = 'badge bg-warning text-dark fs-6 py-2 px-3';
            badge.innerHTML = '<i class="bi bi-qr-code me-1"></i> Perlu Scan Barcode';
            userPhone.textContent = 'Belum Terhubung (Barcode Siap)';
            userPhone.className = 'fw-bold fs-6 text-warning';
            userStatus.textContent = 'Silakan klik tombol [Scan Barcode] untuk menghubungkan WhatsApp.';
            if (btnLogout) btnLogout.style.display = 'none';
        } else if (data.status === 'connecting') {
            badge.className = 'badge bg-info fs-6 py-2 px-3';
            badge.innerHTML = '<i class="bi bi-arrow-repeat spin me-1"></i> Sedang Menghubungkan...';
            userPhone.textContent = 'Menghubungkan...';
            userPhone.className = 'fw-bold fs-6 text-info';
            userStatus.textContent = 'Memverifikasi sesi dengan server WhatsApp...';
            if (btnLogout) btnLogout.style.display = 'none';
        } else {
            badge.className = 'badge bg-secondary fs-6 py-2 px-3';
            badge.innerHTML = '<i class="bi bi-exclamation-circle me-1"></i> Belum Terhubung';
            userPhone.textContent = 'Tidak Ada Perangkat Tertaut';
            userPhone.className = 'fw-bold fs-6 text-muted';
            userStatus.textContent = data.message || 'Klik [Scan Barcode] untuk mulai menghubungkan.';
            if (btnLogout) btnLogout.style.display = 'none';
        }

        if (showToast) {
            alert('Status WhatsApp: ' + (data.status === 'connected' ? 'TERHUBUNG (+' + data.user.id + ')' : (data.message || data.status)));
        }
    } catch (e) {
        badge.className = 'badge bg-danger fs-6 py-2 px-3';
        badge.innerHTML = '<i class="bi bi-x-circle me-1"></i> Engine Offline';
        userPhone.textContent = 'Service Port 3000 Tidak Aktif';
        userPhone.className = 'fw-bold fs-6 text-danger';
        userStatus.textContent = 'Pastikan sudah menjalankan: sudo bash setup_wa_service.sh di VPS Anda.';
        if (btnLogout) btnLogout.style.display = 'none';
    }
}

let modalScanQrInstance = null;
let currentModalTab = 'qr';
let qrRetryTimer = null;

function copyPairingCode() {
    const codeEl = document.getElementById('pairing_code_display');
    const textEl = document.getElementById('btn_copy_text');
    if (!codeEl) return;
    const raw = codeEl.textContent.trim().replace('-', '');
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(raw).then(() => {
            if (textEl) textEl.textContent = 'Tersalin!';
            setTimeout(() => { if (textEl) textEl.textContent = 'Salin'; }, 2000);
        }).catch(() => {
            prompt('Salin kode pairing:', raw);
        });
    } else {
        prompt('Salin kode pairing:', raw);
    }
}

function openScanQrModal(targetTab = 'qr') {
    const modalEl = document.getElementById('modalScanQr');
    if (!modalEl) return;

    if (!modalScanQrInstance) {
        modalScanQrInstance = new bootstrap.Modal(modalEl);

        // Bind tab change events once
        const qrTabBtn = document.getElementById('tab-btn-qr');
        const pairingTabBtn = document.getElementById('tab-btn-pairing');

        if (qrTabBtn) {
            qrTabBtn.addEventListener('shown.bs.tab', () => {
                currentModalTab = 'qr';
                const img = document.getElementById('qr_image_img');
                if (!img || !img.src || !img.src.startsWith('data:')) {
                    loadQrCode(false);
                }
            });
        }
        if (pairingTabBtn) {
            pairingTabBtn.addEventListener('shown.bs.tab', () => {
                currentModalTab = 'pairing';
                if (qrRetryTimer) {
                    clearTimeout(qrRetryTimer);
                    qrRetryTimer = null;
                }
            });
        }
    }

    currentModalTab = targetTab;
    document.getElementById('qr_loading_spinner').style.display = 'block';
    document.getElementById('qr_image_container').style.display = 'none';
    document.getElementById('qr_success_container').style.display = 'none';
    document.getElementById('pairing_result_box').style.display = 'none';
    document.getElementById('pairing_loading').style.display = 'none';

    if (targetTab === 'pairing') {
        const pairingTabBtn = document.getElementById('tab-btn-pairing');
        if (pairingTabBtn) {
            new bootstrap.Tab(pairingTabBtn).show();
        }
    } else {
        const qrTabBtn = document.getElementById('tab-btn-qr');
        if (qrTabBtn) {
            new bootstrap.Tab(qrTabBtn).show();
        }
        loadQrCode(false);
    }

    modalScanQrInstance.show();

    // Start polling status every 2 seconds
    stopQrPolling();
    qrPollTimer = setInterval(async () => {
        try {
            const res = await fetch(WA_AJAX + '?action=status');
            const data = await res.json();

            if (data.status === 'connected' && data.user) {
                stopQrPolling();
                if (qrRetryTimer) {
                    clearTimeout(qrRetryTimer);
                    qrRetryTimer = null;
                }
                document.getElementById('qr_loading_spinner').style.display = 'none';
                document.getElementById('qr_image_container').style.display = 'none';
                document.getElementById('pairing_result_box').style.display = 'none';
                document.getElementById('pairing_loading').style.display = 'none';
                document.getElementById('qr_success_container').style.display = 'block';
                document.getElementById('qr_success_user').textContent = 'Tersambung: +' + data.user.id + ' (' + (data.user.name || 'S.NET Admin') + ')';
                
                checkWaWebStatus();

                setTimeout(() => {
                    if (modalScanQrInstance) modalScanQrInstance.hide();
                }, 2500);
            } else if (currentModalTab === 'qr' && (data.status === 'scan_qr' || data.has_qr)) {
                const img = document.getElementById('qr_image_img');
                if (!img || !img.src || !img.src.startsWith('data:')) {
                    loadQrCode(false);
                }
            }
        } catch (e) {}
    }, 2000);
}

async function loadQrCode(force = false) {
    const spinner = document.getElementById('qr_loading_spinner');
    const container = document.getElementById('qr_image_container');
    const img = document.getElementById('qr_image_img');

    if (!spinner || !container || !img) return;

    if (qrRetryTimer) {
        clearTimeout(qrRetryTimer);
        qrRetryTimer = null;
    }

    spinner.style.display = 'block';
    container.style.display = 'none';

    if (force) {
        spinner.innerHTML = `
            <div class="spinner-border text-danger mb-3" style="width: 2.5rem; height: 2.5rem;" role="status"></div>
            <div class="text-danger fw-bold mb-1">Mereset Sesi &amp; Membuat Barcode Baru...</div>
            <div class="small text-muted">Mohon tunggu 2-4 detik...</div>
        `;
    } else {
        spinner.innerHTML = `
            <div class="spinner-border text-success mb-3" style="width: 2.5rem; height: 2.5rem;" role="status"></div>
            <div class="text-muted fw-bold">Membuat QR Code WhatsApp...</div>
            <div class="small text-muted mt-1">Harap tunggu beberapa detik</div>
        `;
    }

    try {
        const url = WA_AJAX + '?action=qr' + (force ? '&force=1' : '');
        const res = await fetch(url);
        const data = await res.json();

        if (data.status === 'connected') {
            stopQrPolling();
            spinner.style.display = 'none';
            document.getElementById('qr_success_container').style.display = 'block';
            document.getElementById('qr_success_user').textContent = 'WhatsApp sudah terhubung!';
            checkWaWebStatus();
        } else if (data.qr) {
            img.src = data.qr;
            spinner.style.display = 'none';
            container.style.display = 'block';
        } else {
            spinner.innerHTML = `
                <div class="text-warning fw-bold mb-2">Sedang membuat QR Code...</div>
                <div class="small text-muted mb-3">${data.message || 'Harap tunggu 3-5 detik'}</div>
                <button type="button" class="btn btn-sm btn-outline-danger" onclick="loadQrCode(true)">
                    <i class="bi bi-arrow-repeat me-1"></i> Reset Sesi &amp; Buat Barcode Baru
                </button>
            `;
            if (currentModalTab === 'qr') {
                qrRetryTimer = setTimeout(() => loadQrCode(false), 2500);
            }
        }
    } catch (e) {
        spinner.innerHTML = `
            <div class="text-danger fw-bold mb-2">Gagal memuat QR Code</div>
            <div class="small text-muted mb-3">Pastikan service snet-wa sudah berjalan di VPS (Port 3000).</div>
            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="loadQrCode(true)">
                <i class="bi bi-arrow-repeat me-1"></i> Coba Lagi (Reset Sesi)
            </button>
        `;
    }
}

async function fetchPairingCode() {
    const phoneInput = document.getElementById('inp_pairing_phone');
    const phone = phoneInput ? phoneInput.value.trim() : '';
    const loadingBox = document.getElementById('pairing_loading');
    const resultBox = document.getElementById('pairing_result_box');
    const codeDisplay = document.getElementById('pairing_code_display');
    const btnGet = document.getElementById('btn_get_pairing');

    if (!phone) {
        alert('Silakan masukkan nomor WhatsApp Anda terlebih dahulu.');
        if (phoneInput) phoneInput.focus();
        return;
    }

    loadingBox.style.display = 'block';
    resultBox.style.display = 'none';
    if (btnGet) btnGet.disabled = true;

    try {
        const formData = new FormData();
        formData.append('phone', phone);

        const res = await fetch(WA_AJAX + '?action=pairing_code', {
            method: 'POST',
            body: formData
        });
        const data = await res.json();

        loadingBox.style.display = 'none';
        if (btnGet) btnGet.disabled = false;

        if (data.success && data.code) {
            codeDisplay.textContent = data.code;
            resultBox.style.display = 'block';
        } else {
            alert('Gagal mendapatkan kode pairing: ' + (data.message || 'Terjadi kesalahan'));
        }
    } catch (e) {
        loadingBox.style.display = 'none';
        if (btnGet) btnGet.disabled = false;
        alert('Terjadi kesalahan jaringan saat meminta kode pairing: ' + e.message);
    }
}

function stopQrPolling() {
    if (qrPollTimer) {
        clearInterval(qrPollTimer);
        qrPollTimer = null;
    }
    if (qrRetryTimer) {
        clearTimeout(qrRetryTimer);
        qrRetryTimer = null;
    }
}

async function disconnectWaWeb() {
    if (!confirm('Apakah Anda yakin ingin MEMUTUS TAUTAN WhatsApp ini dan ganti nomor lain?')) return;

    try {
        const res = await fetch(WA_AJAX + '?action=logout', { method: 'POST' });
        const data = await res.json();
        alert(data.message || 'Koneksi WhatsApp diputus.');
        checkWaWebStatus();
    } catch (e) {
        alert('Gagal memutus koneksi: ' + e.message);
    }
}

async function restartWaEngine() {
    if (!confirm('Restart Engine WhatsApp lokal (Port 3000)?')) return;

    try {
        const res = await fetch(WA_AJAX + '?action=restart', { method: 'POST' });
        const data = await res.json();
        alert(data.message || 'Engine WhatsApp direstart.');
        setTimeout(checkWaWebStatus, 2000);
    } catch (e) {
        alert('Gagal merestart engine: ' + e.message);
    }
}

async function resetWaSession() {
    if (!confirm('PERINGATAN PERBAIKAN ENKRIPSI:\nTindakan ini akan mereset bersih sesi WhatsApp dan menghapus semua kunci enkripsi yang korup / desync (solusi tuntas untuk masalah pesan "Menunggu pesan ini...").\n\nSetelah reset, silakan scan ulang QR code baru yang muncul di layar.\n\nLanjutkan reset sesi bersih?')) return;

    try {
        const res = await fetch(WA_AJAX + '?action=reset', { method: 'POST' });
        const data = await res.json();
        alert('✅ ' + (data.message || 'Sesi WhatsApp berhasil direset bersih.'));
        setTimeout(() => {
            checkWaWebStatus(true);
            openScanQrModal('qr');
        }, 1200);
    } catch (e) {
        alert('Gagal mereset sesi: ' + e.message);
    }
}

async function diagnoseWaPort() {
    try {
        const res = await fetch(WA_AJAX + '?action=diagnose');
        const data = await res.json();

        let msg = `=== HASIL DIAGNOSA PORT & SERVICE WHATSAPP ===\n\n`;
        msg += `• Host & Port Target : ${data.host}:${data.port}\n`;
        msg += `• Status Socket Port : ${data.port_open ? '✅ TERBUKA & LISTENING (Normal)' : '❌ TERTUTUP / OFFLINE'}\n`;
        msg += `• Status Service      : ${data.status_response?.status || 'Unknown'}\n`;

        if (data.status_response?.user) {
            msg += `• Nomor HP Tertaut   : +${data.status_response.user.id} (${data.status_response.user.name})\n`;
        } else {
            msg += `• Nomor HP Tertaut   : Belum Ada\n`;
        }

        msg += `• Antrean Pengiriman : ${data.status_response?.queue_size ?? 0} pesan\n`;
        msg += `• Reconnect Attempts : ${data.status_response?.reconnect_attempts ?? 0}\n`;
        msg += `• Total Terkirim     : ${data.status_response?.total_sent ?? 0}\n`;
        msg += `• Total Diterima     : ${data.status_response?.total_received ?? 0}\n\n`;

        if (!data.port_open) {
            msg += `⚠️ PERINGATAN: Port ${data.port} tidak dapat dijangkau. Kemungkinan service snet-wa belum aktif atau terjadi bentrok port dengan aplikasi lain di VPS.`;
        } else if (data.status_response?.status !== 'connected') {
            msg += `ℹ️ CATATAN: Port ${data.port} aktif, namun WhatsApp belum terhubung. Silakan klik tombol [Scan Barcode] atau [Tautkan via Nomor HP].`;
        } else {
            msg += `✅ KONDISI NORMAL: Service aktif di Port ${data.port} dan siap mengirim & menerima pesan!`;
        }

        alert(msg);
    } catch (e) {
        alert('Gagal menjalankan diagnosa: ' + e.message);
    }
}

// ── WHATSAPP WEB LIVE CHAT JAVASCRIPT ENGINE ──

let waChats = [];
let activeChatPhone = null;
let activeChatName = null;
let activeChatCustomer = null;
let chatFilterMode = 'all'; // 'all' | 'unread' | 'customer'
let chatSearchQuery = '';
let waWebPollTimer = null;
let isSendingChat = false;

function initWhatsAppWeb() {
    loadChats();
    // Background live sync polling setiap 3.5 detik
    if (waWebPollTimer) clearInterval(waWebPollTimer);
    let polling = false;
    waWebPollTimer = setInterval(async () => {
        if (polling || document.hidden) return; // jangan tumpuk request bila gateway lambat / tab tidak dilihat
        polling = true;
        await Promise.allSettled([loadChats(true), activeChatPhone ? loadActiveChatMessages(false) : null]);
        polling = false;
    }, 3500);
}

async function loadChats(silent = false) {
    const listEl = document.getElementById('waweb_conversation_list');
    if (!listEl) return;

    try {
        const res = await fetch(WA_AJAX + '?action=chats');
        const data = await res.json();

        if (data.success && Array.isArray(data.chats)) {
            waChats = data.chats;

            // Update badge unread total
            const unreadBadge = document.getElementById('badge_unread_count');
            const tabBadge = document.getElementById('inbox_tab_badge');
            if (unreadBadge) {
                unreadBadge.textContent = data.total_unread || 0;
                unreadBadge.style.display = data.total_unread > 0 ? 'inline-block' : 'none';
            }
            if (tabBadge) {
                tabBadge.textContent = data.total_unread || 0;
                tabBadge.style.display = data.total_unread > 0 ? 'inline-block' : 'none';
            }

            // Update status indicator
            const statusEl = document.getElementById('waweb_sidebar_status');
            if (statusEl) {
                if (data.gateway_status === 'connected') {
                    statusEl.className = 'text-success';
                    statusEl.innerHTML = `<i class="bi bi-circle-fill me-1" style="font-size:0.55rem;"></i>Terhubung (+${data.connected_user?.id || ''})`;
                } else if (data.gateway_status === 'connecting') {
                    statusEl.className = 'text-warning';
                    statusEl.innerHTML = `<i class="bi bi-arrow-repeat me-1 spin" style="font-size:0.65rem;"></i>Menghubungkan...`;
                } else if (data.gateway_status === 'scan_qr') {
                    statusEl.className = 'text-info';
                    statusEl.innerHTML = `<i class="bi bi-qr-code me-1" style="font-size:0.65rem;"></i>Perlu Scan Barcode`;
                } else if (data.gateway_status === 'offline') {
                    statusEl.className = 'text-danger';
                    statusEl.innerHTML = `<i class="bi bi-exclamation-triangle-fill me-1" style="font-size:0.55rem;"></i>Service Offline`;
                } else {
                    statusEl.className = 'text-secondary';
                    statusEl.innerHTML = `<i class="bi bi-circle-fill me-1" style="font-size:0.55rem;"></i>${data.gateway_status}`;
                }
            }

            renderConversationList();
        } else if (!silent) {
            listEl.innerHTML = `<div class="text-center py-5 text-muted"><i class="bi bi-chat-square-dots fs-1 text-muted"></i><div class="mt-2">Belum ada percakapan aktif</div></div>`;
        }
    } catch (e) {
        if (!silent) {
            listEl.innerHTML = `<div class="text-center text-danger py-4"><i class="bi bi-exclamation-triangle me-1"></i>Gagal memuat chat: ${e.message}</div>`;
        }
    }
}

function renderConversationList() {
    const listEl = document.getElementById('waweb_conversation_list');
    if (!listEl) return;

    let filtered = waChats;

    // Filter berdasarkan tab
    if (chatFilterMode === 'unread') {
        filtered = filtered.filter(c => c.unread_count > 0);
    } else if (chatFilterMode === 'customer') {
        filtered = filtered.filter(c => !!c.customer);
    }

    // Filter berdasarkan pencarian
    if (chatSearchQuery) {
        const q = chatSearchQuery.toLowerCase();
        filtered = filtered.filter(c => 
            (c.name && c.name.toLowerCase().includes(q)) || 
            (c.phone && c.phone.includes(q)) ||
            (c.last_message && c.last_message.toLowerCase().includes(q))
        );
    }

    if (filtered.length === 0) {
        listEl.innerHTML = `
            <div class="text-center py-5 text-muted">
                <i class="bi bi-chat-left-dots fs-2 text-muted mb-2"></i>
                <div class="small fw-semibold">Tidak ada percakapan ditemukan</div>
            </div>`;
        return;
    }

    let html = '<div class="list-group list-group-flush">';
    for (const c of filtered) {
        const isActive = activeChatPhone === c.phone;
        const initial = (c.name ? c.name.charAt(0) : 'U').toUpperCase();
        const hasUnread = c.unread_count > 0;
        const timeFormatted = formatChatTime(c.last_time);
        const customerTag = c.customer 
            ? `<span class="badge bg-primary bg-opacity-10 text-primary py-0 px-1 font-monospace" style="font-size:0.68rem;">PPPoE: ${escHtml(c.customer.username || '')}</span>` 
            : '';

        html += `
            <div class="list-group-item list-group-item-action border-0 px-3 py-2 d-flex align-items-center gap-3 waweb-chat-item ${isActive ? 'bg-light active-chat' : ''}" 
                 style="cursor: pointer; border-left: 3px solid ${isActive ? '#25D366' : 'transparent'} !important;"
                 onclick="selectChat('${escAttr(c.phone)}', '${escAttr(c.name)}', ${c.customer ? JSON.stringify(c.customer).replace(/"/g, '&quot;') : 'null'})">
                
                <div class="rounded-circle text-white d-flex align-items-center justify-content-center fw-bold flex-shrink-0 shadow-sm"
                     style="width: 44px; height: 44px; background: ${getAvatarColor(c.phone)}; font-size: 1.1rem;">
                    ${initial}
                </div>

                <div class="flex-grow-1 min-w-0">
                    <div class="d-flex justify-content-between align-items-baseline">
                        <span class="fw-bold text-truncate ${hasUnread ? 'text-dark' : 'text-body'}" style="max-width: 170px;">
                            ${escHtml(c.name || '+' + c.phone)}
                        </span>
                        <small class="text-muted text-nowrap" style="font-size: 0.72rem;">${timeFormatted}</small>
                    </div>
                    <div class="d-flex align-items-center gap-1 my-0">
                        ${customerTag}
                    </div>
                    <div class="d-flex justify-content-between align-items-center mt-1">
                        <div class="small text-truncate ${hasUnread ? 'fw-bold text-dark' : 'text-muted'}" style="max-width: 220px; font-size: 0.82rem;">
                            ${escHtml(c.last_message || '[Pesan]')}
                        </div>
                        ${hasUnread ? `<span class="badge bg-success rounded-pill px-2 py-1" style="font-size:0.7rem;">${c.unread_count}</span>` : ''}
                    </div>
                </div>
            </div>`;
    }
    html += '</div>';
    listEl.innerHTML = html;
}

function selectChat(phone, name, customer) {
    activeChatPhone = phone;
    activeChatName = name || ('+' + phone);
    activeChatCustomer = customer;

    // Sembunyikan empty state secara absolut (Bootstrap d-flex memiliki !important)
    const emptyStateEl = document.getElementById('waweb_empty_state');
    if (emptyStateEl) {
        emptyStateEl.classList.add('d-none');
        emptyStateEl.style.setProperty('display', 'none', 'important');
    }

    const headerEl = document.getElementById('waweb_chat_header');
    if (headerEl) {
        headerEl.classList.remove('d-none');
        headerEl.style.removeProperty('display');
        headerEl.style.display = 'flex';
    }

    const streamEl = document.getElementById('waweb_messages_stream');
    if (streamEl) {
        streamEl.classList.remove('d-none');
        streamEl.style.removeProperty('display');
        streamEl.style.display = 'block';
    }

    const inputBarEl = document.getElementById('waweb_input_bar');
    if (inputBarEl) {
        inputBarEl.classList.remove('d-none');
        inputBarEl.style.removeProperty('display');
        inputBarEl.style.display = 'block';
    }

    // Update Header
    document.getElementById('waweb_header_avatar').textContent = (activeChatName.charAt(0) || 'U').toUpperCase();
    document.getElementById('waweb_header_avatar').style.background = getAvatarColor(phone);
    document.getElementById('waweb_header_name').textContent = activeChatName;
    document.getElementById('waweb_header_phone').textContent = '+' + phone;

    // External WhatsApp Web Link
    document.getElementById('waweb_btn_open_external').href = `https://wa.me/${phone}`;

    // Update Banner Pelanggan PPPoE
    const bannerEl = document.getElementById('waweb_customer_banner');
    const badgeEl = document.getElementById('waweb_header_customer_badge');
    if (customer && customer.username) {
        badgeEl.textContent = `PPPoE: ${customer.username}`;
        badgeEl.style.display = 'inline-block';

        const priceFmt = 'Rp ' + Number(customer.price || 0).toLocaleString('id-ID');
        document.getElementById('waweb_customer_banner_text').innerHTML = `
            <i class="bi bi-person-badge me-1"></i> Pelanggan PPPoE: <b>${escHtml(customer.name)}</b> (${escHtml(customer.username)}) &bull; Paket: <b>${escHtml(customer.profile || 'Default')}</b> &bull; Tagihan: <b>${priceFmt}</b> (Jatuh tempo tgl ${customer.due_day || 1})
        `;
        document.getElementById('waweb_customer_banner_link').href = customerUrl.replace('__ID__', customer.id);
        bannerEl.style.removeProperty('display');
        bannerEl.style.display = 'flex';
    } else {
        badgeEl.style.display = 'none';
        bannerEl.style.display = 'none';
    }

    // Highlight item di daftar
    renderConversationList();

    // Reset unread count lokal
    const cObj = waChats.find(c => c.phone === phone);
    if (cObj) cObj.unread_count = 0;

    // Muat pesan
    loadActiveChatMessages(true);

    // Fokus ke textarea input
    setTimeout(() => {
        const inp = document.getElementById('waweb_message_input');
        if (inp) inp.focus();
    }, 200);
}

async function loadActiveChatMessages(scrollToBottom = false) {
    if (!activeChatPhone) return;
    const streamEl = document.getElementById('waweb_messages_stream');
    if (!streamEl) return;

    try {
        const res = await fetch(WA_AJAX + `?action=chat_messages&phone=${encodeURIComponent(activeChatPhone)}`);
        if (!res.ok) {
            console.warn('HTTP error load messages:', res.status);
            return;
        }
        const data = await res.json();

        if (data.success && Array.isArray(data.messages)) {
            renderChatMessages(data.messages, scrollToBottom);
        }
    } catch (e) {
        console.warn('Gagal load messages:', e);
    }
}

function renderChatMessages(messages, scrollToBottom = false) {
    const streamEl = document.getElementById('waweb_messages_stream');
    if (!streamEl) return;

    if (messages.length === 0) {
        streamEl.innerHTML = `
            <div class="text-center py-5 text-muted">
                <div class="badge bg-white text-muted shadow-sm px-3 py-2 rounded-pill small">
                    <i class="bi bi-shield-lock text-success me-1"></i> Pesan terenkripsi end-to-end dengan WhatsApp.
                </div>
                <div class="mt-3 text-muted small">Ketik pesan di bawah untuk memulai obrolan.</div>
            </div>`;
        return;
    }

    let html = '';
    let lastDate = '';

    for (const m of messages) {
        let mDate = new Date(m.timestamp);
        if (isNaN(mDate.getTime())) {
            mDate = new Date(String(m.timestamp).replace(' ', 'T'));
            if (isNaN(mDate.getTime())) mDate = new Date();
        }

        const dateStr = formatDateChip(mDate);

        if (dateStr !== lastDate) {
            lastDate = dateStr;
            html += `
                <div class="text-center my-3">
                    <span class="badge bg-white text-muted shadow-sm px-3 py-1 rounded-pill fw-medium" style="font-size:0.75rem; border: 1px solid rgba(0,0,0,0.06);">
                        ${dateStr}
                    </span>
                </div>`;
        }

        const isOut = m.direction === 'out';
        const timeStr = mDate.toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });

        if (isOut) {
            // Outgoing bubble (Kanan - Hijau Muda)
            html += `
                <div class="d-flex justify-content-end mb-2">
                    <div class="card border-0 shadow-sm px-3 py-2" 
                         style="max-width: 75%; background: #d9fdd3; border-radius: 14px 14px 2px 14px;">
                        <div class="text-dark small" style="white-space: pre-wrap; font-size: 0.92rem; word-break: break-word;">${escHtml(m.text)}</div>
                        <div class="d-flex align-items-center justify-content-end gap-1 mt-1" style="font-size: 0.68rem; color: #667781;">
                            <span>${timeStr}</span>
                            <i class="bi bi-check2-all text-primary fw-bold" style="font-size: 0.85rem;" title="Terkirim &amp; Diterima"></i>
                        </div>
                    </div>
                </div>`;
        } else {
            // Incoming bubble (Kiri - Putih)
            html += `
                <div class="d-flex justify-content-start mb-2">
                    <div class="card border-0 shadow-sm px-3 py-2 bg-white" 
                         style="max-width: 75%; border-radius: 14px 14px 14px 2px;">
                        <div class="small fw-bold text-success mb-1" style="font-size:0.75rem;">${escHtml(activeChatName)}</div>
                        <div class="text-dark small" style="white-space: pre-wrap; font-size: 0.92rem; word-break: break-word;">${escHtml(m.text)}</div>
                        <div class="d-flex align-items-center justify-content-end gap-1 mt-1" style="font-size: 0.68rem; color: #667781;">
                            <span>${timeStr}</span>
                        </div>
                    </div>
                </div>`;
        }
    }

    const wasAtBottom = (streamEl.scrollHeight - streamEl.scrollTop <= streamEl.clientHeight + 120);
    streamEl.innerHTML = html;

    if (scrollToBottom || wasAtBottom) {
        streamEl.scrollTop = streamEl.scrollHeight;
    }
}

async function sendActiveChatMessage() {
    if (!activeChatPhone || isSendingChat) return;
    const inputEl = document.getElementById('waweb_message_input');
    const msg = inputEl.value.trim();
    if (!msg) return;

    isSendingChat = true;
    const btnSend = document.getElementById('waweb_btn_send');
    btnSend.disabled = true;

    // Optimistic UI: Tambahkan bubble outgoing langsung ke stream
    const streamEl = document.getElementById('waweb_messages_stream');
    const now = new Date();
    const timeStr = now.toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });
    const optimisticBubble = document.createElement('div');
    optimisticBubble.className = 'd-flex justify-content-end mb-2';
    optimisticBubble.innerHTML = `
        <div class="card border-0 shadow-sm px-3 py-2" style="max-width: 75%; background: #d9fdd3; border-radius: 14px 14px 2px 14px;">
            <div class="text-dark small" style="white-space: pre-wrap; font-size: 0.92rem; word-break: break-word;">${escHtml(msg)}</div>
            <div class="d-flex align-items-center justify-content-end gap-1 mt-1" style="font-size: 0.68rem; color: #667781;">
                <span>${timeStr}</span>
                <i class="bi bi-clock text-muted" style="font-size: 0.75rem;"></i>
            </div>
        </div>`;
    streamEl.appendChild(optimisticBubble);
    streamEl.scrollTop = streamEl.scrollHeight;

    inputEl.value = '';

    try {
        const formData = new FormData();
        formData.append('phone', activeChatPhone);
        formData.append('message', msg);

        const res = await fetch(WA_AJAX + '?action=send_chat', {
            method: 'POST',
            body: formData
        });
        const data = await res.json();

        if (data.success) {
            // Ubah icon jam menjadi centang dua
            const icon = optimisticBubble.querySelector('.bi-clock');
            if (icon) {
                icon.className = 'bi bi-check2-all text-primary fw-bold';
            }
            // Update preview di daftar percakapan
            const conv = waChats.find(c => c.phone === activeChatPhone);
            if (conv) {
                conv.last_message = msg;
                conv.last_time = now.toISOString();
                renderConversationList();
            }
            // Sinkronkan ulang riwayat pesan dengan server secara mulus
            setTimeout(() => {
                loadActiveChatMessages(true);
            }, 400);
        } else {
            alert('Gagal mengirim pesan: ' + (data.message || 'Error'));
        }
    } catch (e) {
        alert('Gagal mengirim pesan: ' + e.message);
    } finally {
        isSendingChat = false;
        btnSend.disabled = false;
        inputEl.focus();
    }
}

function handleInputKeydown(e) {
    if (e.key === 'Enter' && !e.shiftKey) {
        e.preventDefault();
        sendActiveChatMessage();
    }
}

function insertTemplateText(text) {
    const inputEl = document.getElementById('waweb_message_input');
    if (!inputEl) return;

    let parsed = text || '';
    if (activeChatCustomer) {
        const c = activeChatCustomer;
        parsed = parsed
            .replace(/{nama}/g, c.name || '')
            .replace(/{username}/g, c.username || '')
            .replace(/{nama_layanan}/g, companyName)
            .replace(/{tagihan}/g, 'Rp ' + Number(c.price || 0).toLocaleString('id-ID'))
            .replace(/{jatuh_tempo}/g, 'Tanggal ' + (c.due_day || 1))
            .replace(/{bulan}/g, currentMonthYear)
            .replace(/{cs_phone}/g, companyPhone)
            .replace(/{link_portal}/g, PORTAL_URL);
    }

    inputEl.value = parsed;
    inputEl.focus();
}

function setChatFilter(mode) {
    chatFilterMode = mode;
    document.getElementById('filter_tab_all').className = `btn btn-sm ${mode === 'all' ? 'btn-success active' : 'btn-outline-secondary'} py-1 px-3 rounded-pill`;
    document.getElementById('filter_tab_unread').className = `btn btn-sm ${mode === 'unread' ? 'btn-success active' : 'btn-outline-secondary'} py-1 px-3 rounded-pill`;
    document.getElementById('filter_tab_customer').className = `btn btn-sm ${mode === 'customer' ? 'btn-success active' : 'btn-outline-secondary'} py-1 px-3 rounded-pill`;
    renderConversationList();
}

function filterChats(q) {
    chatSearchQuery = q ? q.trim() : '';
    renderConversationList();
}

function formatChatTime(dateStr) {
    if (!dateStr) return '';
    const d = new Date(dateStr);
    const now = new Date();
    const isToday = d.toDateString() === now.toDateString();
    if (isToday) {
        return d.toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });
    }
    const diffDays = Math.round((now - d) / (1000 * 60 * 60 * 24));
    if (diffDays === 1) return 'Kemarin';
    return d.toLocaleDateString('id-ID', { day: '2-digit', month: '2-digit' });
}

function formatDateChip(d) {
    const now = new Date();
    if (d.toDateString() === now.toDateString()) return 'HARI INI';
    const yesterday = new Date();
    yesterday.setDate(now.getDate() - 1);
    if (d.toDateString() === yesterday.toDateString()) return 'KEMARIN';
    return d.toLocaleDateString('id-ID', { day: 'numeric', month: 'long', year: 'numeric' }).toUpperCase();
}

function getAvatarColor(str) {
    const colors = ['#25D366', '#007aff', '#ff9500', '#5856d6', '#af52de', '#ff2d55', '#34c759', '#00c7be'];
    let hash = 0;
    for (let i = 0; i < (str || '').length; i++) {
        hash = str.charCodeAt(i) + ((hash << 5) - hash);
    }
    return colors[Math.abs(hash) % colors.length];
}

function escHtml(str) {
    const div = document.createElement('div');
    div.textContent = str || '';
    return div.innerHTML;
}

function escAttr(str) {
    return (str || '').replace(/'/g, "\\'").replace(/"/g, '&quot;').replace(/\n/g, '\\n');
}

// ── FORWARD CONFIG LOGIC ──

async function loadForwardConfig() {
    const loading = document.getElementById('forward_config_loading');
    const form = document.getElementById('forward_config_form');
    if (!loading || !form) return;

    try {
        const res = await fetch(WA_AJAX + '?action=get_config');
        const data = await res.json();

        if (data.success && data.config) {
            document.getElementById('forward_enabled').checked = data.config.forward_enabled;
            document.getElementById('webhook_enabled').checked = data.config.webhook_enabled !== false;
            document.getElementById('forward_webhook_url').value = data.config.webhook_url || '';

            // Load group list
            await loadGroupList(data.config.forward_group_jid || '');
        }

        loading.style.display = 'none';
        form.style.display = 'block';
    } catch (e) {
        loading.innerHTML = '<div class="text-danger"><i class="bi bi-exclamation-triangle me-2"></i>Gagal memuat konfigurasi. Pastikan engine WhatsApp aktif.</div>';
    }
}

async function loadGroupList(selectedJid = '') {
    const select = document.getElementById('forward_group_select');
    if (!select) return;

    select.innerHTML = '<option value="">-- Memuat daftar grup... --</option>';

    try {
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 9000);

        const res = await fetch(WA_AJAX + '?action=groups', { signal: controller.signal });
        clearTimeout(timeout);
        const data = await res.json();

        select.innerHTML = '<option value="">-- Pilih Grup WhatsApp --</option>';

        if (data.success && data.groups && data.groups.length > 0) {
            for (const g of data.groups) {
                const opt = document.createElement('option');
                opt.value = g.jid;
                opt.textContent = `${g.subject} (${g.participants} anggota)`;
                if (g.jid === selectedJid) opt.selected = true;
                select.appendChild(opt);
            }
        } else {
            select.innerHTML += '<option value="" disabled>Tidak ada grup ditemukan. Pastikan nomor sudah bergabung di grup.</option>';
        }
    } catch (e) {
        select.innerHTML = '<option value="">-- Pilih Grup WhatsApp --</option>';
        select.innerHTML += `<option value="" disabled>Gagal memuat grup (${e.name === 'AbortError' ? 'Koneksi timeout' : 'Engine belum merespons'}). Klik tombol Refresh.</option>`;
    }
}

async function refreshGroupList() {
    const currentJid = document.getElementById('forward_group_select')?.value || '';
    await loadGroupList(currentJid);
}

async function repairActiveChatSession() {
    if (!activeChatPhone) {
        alert('Pilih percakapan terlebih dahulu.');
        return;
    }

    if (!confirm(`Perbaiki sesi enkripsi untuk nomor +${activeChatPhone}?\n\nLangkah ini akan membersihkan kunci enkripsi yang desync di server sehingga pesan baru tidak lagi berstatus "Menunggu pesan ini". Tautan akun WhatsApp tetap aktif.`)) {
        return;
    }

    try {
        const formData = new FormData();
        formData.append('phone', activeChatPhone);

        const res = await fetch(WA_AJAX + '?action=repair_session', {
            method: 'POST',
            body: formData
        });
        const data = await res.json();

        if (data.success) {
            alert('✅ Berhasil!\n' + (data.message || 'Sesi enkripsi diperbarui. Silakan kirim pesan baru untuk menguji.'));
            loadActiveChatMessages(true);
        } else {
            alert('⚠️ Gagal: ' + (data.message || 'Terjadi kesalahan saat memperbaiki sesi'));
        }
    } catch (err) {
        alert('Gagal menghubungi server: ' + err.message);
    }
}

async function saveForwardConfig() {
    const formData = new FormData();
    formData.append('forward_group_jid', document.getElementById('forward_group_select').value);
    formData.append('forward_enabled', document.getElementById('forward_enabled').checked ? '1' : '');
    formData.append('webhook_url', document.getElementById('forward_webhook_url').value);
    formData.append('webhook_enabled', document.getElementById('webhook_enabled').checked ? '1' : '');

    try {
        const res = await fetch(WA_AJAX + '?action=save_config_gateway', { method: 'POST', body: formData });
        const data = await res.json();

        if (data.success) {
            alert('✅ Konfigurasi forward berhasil disimpan!');
        } else {
            alert('Gagal menyimpan: ' + (data.message || 'Error'));
        }
    } catch (e) {
        alert('Gagal menyimpan konfigurasi: ' + e.message);
    }
}

// ── TEMPLATE & SEND LOGIC ──

function editTemplate(tmpl) {
    document.getElementById('tmpl_code').value = tmpl.code;
    document.getElementById('tmpl_name').value = tmpl.name;
    document.getElementById('tmpl_message').value = tmpl.message;
    new bootstrap.Modal(document.getElementById('modalEditTemplate')).show();
}

const companyName = @json($company_name);
const companyPhone = @json($company_phone);
const currentMonthYear = '{!! date('F Y') !!}';
const currentDateTime = '{!! date('d M Y, H:i T') !!}';

let selectedCustomerData = null;

function fillCustomerInfo(sel) {
    const opt = sel.options[sel.selectedIndex];
    if (opt && opt.value) {
        document.getElementById('inp_phone').value = opt.getAttribute('data-phone') || '';
        selectedCustomerData = {
            id: opt.value,
            full_name: opt.getAttribute('data-name') || 'Pelanggan',
            pppoe_username: opt.getAttribute('data-username') || '',
            monthly_price: opt.getAttribute('data-price') || 0,
            due_day: opt.getAttribute('data-due') || 1
        };
        const currentTmplCode = document.getElementById('sel_template').value;
        if (currentTmplCode) {
            applyTemplateToText(currentTmplCode);
        }
    } else {
        selectedCustomerData = null;
        const currentTmplCode = document.getElementById('sel_template').value;
        if (currentTmplCode) {
            applyTemplateToText(currentTmplCode);
        }
    }
}

function applyTemplateToText(code) {
    if (!code) return;
    const t = rawTemplates.find(item => item.code === code);
    if (!t) return;
    
    let msg = t.message;
    const cName = selectedCustomerData ? selectedCustomerData.full_name : 'Pelanggan';
    const cUser = selectedCustomerData ? selectedCustomerData.pppoe_username : '';
    const cPrice = selectedCustomerData ? ('Rp ' + Number(selectedCustomerData.monthly_price).toLocaleString('id-ID')) : 'Rp 0';
    const cDue = selectedCustomerData ? ('Tanggal ' + selectedCustomerData.due_day) : 'Tanggal 1';
    const cId = selectedCustomerData ? selectedCustomerData.id : '1';
    
    msg = msg.replace(/{nama}/g, cName)
             .replace(/{username}/g, cUser)
             .replace(/{nama_layanan}/g, companyName)
             .replace(/{tagihan}/g, cPrice)
             .replace(/{jatuh_tempo}/g, cDue)
             .replace(/{bulan}/g, currentMonthYear)
             .replace(/{waktu_bayar}/g, currentDateTime)
             .replace(/{no_invoice}/g, 'INV-' + '{!! date('Ymd') !!}' + '-' + String(cId).padStart(3, '0'))
             .replace(/{link_receipt}/g, '(link kwitansi dikirim otomatis saat pembayaran)')
             .replace(/{cs_phone}/g, companyPhone)
             .replace(/{link_portal}/g, PORTAL_URL);
    
    document.getElementById('inp_message').value = msg;
}

document.addEventListener('DOMContentLoaded', function() {
    const currentProvider = document.getElementById('wa_provider');
    if (currentProvider && currentProvider.value === 'waweb') {
        checkWaWebStatus();
    }

    // Auto-load WhatsApp Web jika berada di tab inbox
    if (document.getElementById('waweb_conversation_list')) {
        initWhatsAppWeb();
    }

    // Auto-load forward config if on forward tab
    if (document.getElementById('forward_config_loading')) {
        loadForwardConfig();
    }
});
</script>



@endpush
