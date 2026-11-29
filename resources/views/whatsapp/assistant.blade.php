@extends('layouts.app')
@section('title', 'Asisten AI WhatsApp')
@section('subtitle', 'Tanya kondisi pelanggan & jaringan, analisa gangguan, dan ganti WiFi dari grup WhatsApp yang ditandai (Google Gemini).')
@section('content')
@include('partials.errors')
<div class="row g-4">
    <div class="col-12 col-xl-7">
        <form method="POST" action="{{ route('whatsapp.assistant.update') }}" class="card shadow-sm">
            @csrf @method('PUT')
            <div class="card-body">
                <div class="form-check form-switch mb-3">
                    <input type="hidden" name="ai_enabled" value="0">
                    <input class="form-check-input" type="checkbox" role="switch" name="ai_enabled" value="1" id="aiEnabled" @checked(old('ai_enabled', $s['ai_enabled'] ?? '0') === '1')>
                    <label class="form-check-label fw-semibold" for="aiEnabled">Aktifkan asisten AI di grup WhatsApp</label>
                </div>

                <label class="form-label fw-semibold" for="aiKey">API key Gemini @if ($hasKey)<span class="badge text-bg-success">tersimpan</span>@endif</label>
                <input class="form-control font-monospace" id="aiKey" name="ai_gemini_key" autocomplete="off" placeholder="{{ $hasKey ? 'tersimpan (terenkripsi) — kosongkan bila tidak diubah' : 'AIza...' }}">
                <div class="d-flex justify-content-between">
                    <div class="form-text">Buat di <strong>aistudio.google.com</strong> → <em>Get API key</em>. Langganan Google AI Plus / aplikasi Gemini <strong>tidak</strong> memberi API key.</div>
                    @if ($hasKey)<div class="form-check small mt-1"><input class="form-check-input" type="checkbox" name="remove_key" value="1" id="rmKey"><label class="form-check-label" for="rmKey">hapus</label></div>@endif
                </div>

                <div class="row g-3 mt-1">
                    <div class="col-md-6"><label class="form-label" for="aiModel">Model</label>
                        <input class="form-control font-monospace" id="aiModel" name="ai_model" list="aiModels" value="{{ old('ai_model', $model) }}" required>
                        <datalist id="aiModels">@foreach ($models as $m)<option value="{{ $m }}">@endforeach</datalist>
                        @if ($models !== [] && ! in_array($model, $models, true))
                            <div class="form-text text-warning"><i class="bi bi-exclamation-triangle"></i> <code>{{ $model }}</code> tidak ada di daftar model key ini. Disarankan: <code>{{ \App\Services\Ai\GeminiClient::bestModel($models) }}</code>.</div>
                        @endif
                        <div class="form-text">Pilih dari daftar ({{ count($models) ?: 'isi key dulu untuk melihat' }} model tersedia). Bila model dipensiunkan Google, asisten otomatis pindah ke model <em>flash</em> terbaru.</div></div>
                    <div class="col-md-6"><label class="form-label" for="aiTrigger">Kata pemicu</label>
                        <input class="form-control font-monospace" id="aiTrigger" name="ai_trigger" value="{{ old('ai_trigger', $trigger) }}" required maxlength="20">
                        <div class="form-text">Hanya pesan yang diawali kata ini yang diproses, mis. <code>{{ $trigger }} cek pelanggan budi</code>. Obrolan biasa di grup tidak dikirim ke AI.</div></div>
                </div>

                <div class="form-label fw-semibold mt-3">Grup yang ditandai</div>
                @if ($waError)
                    <div class="alert alert-warning small py-2">{{ $waError }} Pastikan WhatsApp sudah terhubung di menu WhatsApp Notifikasi.</div>
                @endif
                <div class="border rounded p-2" style="max-height: 260px; overflow:auto;">
                    @forelse ($groups as $g)
                        <div class="form-check"><input class="form-check-input" type="checkbox" name="ai_groups[]" value="{{ $g['jid'] }}" id="g{{ $loop->index }}" @checked(in_array($g['jid'], old('ai_groups', $selected), true))>
                            <label class="form-check-label" for="g{{ $loop->index }}">{{ $g['subject'] }} <small class="text-body-secondary font-monospace">{{ $g['jid'] }}</small></label></div>
                    @empty
                        <div class="text-body-secondary small">Belum ada grup. Masukkan nomor WA gateway ke grup teknisi/admin, lalu muat ulang halaman ini.</div>
                    @endforelse
                    @foreach (array_diff($selected, $groups->pluck('jid')->all()) as $jid)
                        <div class="form-check"><input class="form-check-input" type="checkbox" name="ai_groups[]" value="{{ $jid }}" id="gx{{ $loop->index }}" checked>
                            <label class="form-check-label" for="gx{{ $loop->index }}"><small class="font-monospace">{{ $jid }}</small> <span class="badge text-bg-secondary">tidak terbaca sekarang</span></label></div>
                    @endforeach
                </div>
                <div class="form-text">Perintah dari grup lain dan chat pribadi tidak dijalankan.</div>

                <label class="form-label fw-semibold mt-3" for="aiAdmins">Nomor admin yang boleh mengonfirmasi perubahan</label>
                <input class="form-control font-monospace" id="aiAdmins" name="ai_admin_numbers" value="{{ old('ai_admin_numbers', $s['ai_admin_numbers'] ?? '') }}" placeholder="6281234567890, 6285...">
                <div class="form-text">Kosong = semua anggota grup yang ditandai boleh mengonfirmasi ganti WiFi. Pisahkan dengan koma.</div>
            </div>
            <div class="card-footer d-flex justify-content-end"><button class="btn btn-primary"><i class="bi bi-save me-1"></i>Simpan</button></div>
        </form>
    </div>

    <div class="col-12 col-xl-5">
        <div class="card shadow-sm mb-4">
            <div class="card-header fw-semibold"><i class="bi bi-chat-dots me-1"></i>Coba asisten</div>
            <form method="POST" action="{{ route('whatsapp.assistant.test') }}" class="card-body">
                @csrf
                <div class="input-group"><span class="input-group-text font-monospace">{{ $trigger }}</span>
                    <input class="form-control" name="question" value="{{ old('question', 'ringkasan jaringan hari ini') }}" maxlength="500" required aria-label="Pertanyaan"></div>
                <button class="btn btn-outline-primary btn-sm mt-2"><i class="bi bi-send me-1"></i>Tanya</button>
                @if (session('ai_reply'))
                    <div class="mt-3 p-3 rounded bg-body-tertiary small" style="white-space: pre-wrap;">{{ session('ai_reply') }}</div>
                @endif
            </form>
        </div>
        <div class="card border-0 bg-body-tertiary">
            <div class="card-body small">
                <h6 class="fw-bold"><i class="bi bi-shield-check me-1"></i>Keamanan</h6>
                <ul class="ps-3 mb-0">
                    <li>AI hanya membaca data lewat alat yang disediakan: cari & detail pelanggan, ringkasan jaringan. Password PPPoE/WiFi/portal tidak pernah dikirim ke AI.</li>
                    <li>Ganti WiFi tidak langsung dijalankan: bot memberi kode, lalu dibalas <code>{{ $trigger }} ya KODE</code> dalam 10 menit.</li>
                    <li>Data pelanggan yang ditanyakan dikirim ke Google (Gemini API). Di paket gratis AI Studio, Google dapat memakai data itu untuk peningkatan layanan — pakai billing bila tidak mau.</li>
                    <li>Semua perintah & perubahan tercatat di Audit Log.</li>
                </ul>
            </div>
        </div>
    </div>
</div>
@endsection
