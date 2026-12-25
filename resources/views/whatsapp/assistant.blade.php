@extends('layouts.app')
@section('title', 'Asisten AI WhatsApp')
@section('subtitle', 'Tanya kondisi pelanggan & jaringan, analisa gangguan, dan ganti WiFi dari grup WhatsApp yang ditandai (Groq).')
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

                <div class="form-text mb-2">Bila model sibuk/kena batas, asisten otomatis memakai model Groq lain.</div>

                @php($hints = [
                    'groq' => ['console.groq.com → API Keys → Create API Key. Gratis tanpa kartu kredit (±30 permintaan/menit, ±1.000/hari).', 'gsk_...'],
                ])
                @foreach ($providers as $id => $p)
                    <div class="border rounded p-3 mb-3">
                        <div class="fw-semibold mb-2">{{ $p['label'] }}</div>
                        <label class="form-label small" for="key_{{ $id }}">API key @if ($p['hasKey'])<span class="badge text-bg-success">tersimpan</span>@endif</label>
                        <input class="form-control font-monospace" id="key_{{ $id }}" name="{{ $p['key'] }}" autocomplete="off" placeholder="{{ $p['hasKey'] ? 'tersimpan (terenkripsi) — kosongkan bila tidak diubah' : $hints[$id][1] }}">
                        <div class="d-flex justify-content-between">
                            <div class="form-text">{{ $hints[$id][0] }}</div>
                            @if ($p['hasKey'])<div class="form-check small mt-1"><input class="form-check-input" type="checkbox" name="remove_{{ $id }}_key" value="1" id="rm_{{ $id }}"><label class="form-check-label" for="rm_{{ $id }}">hapus</label></div>@endif
                        </div>
                        <label class="form-label small mt-2" for="model_{{ $id }}">Model</label>
                        <input class="form-control font-monospace" id="model_{{ $id }}" name="{{ $p['model'] }}" list="models_{{ $id }}" value="{{ old($p['model'], $p['current']) }}">
                        <datalist id="models_{{ $id }}">@foreach ($p['models'] as $m)<option value="{{ $m }}">@endforeach</datalist>
                        @if ($p['models'] !== [] && ! in_array($p['current'], $p['models'], true))
                            <div class="form-text text-warning"><i class="bi bi-exclamation-triangle"></i> <code>{{ $p['current'] }}</code> tidak ada di daftar model key ini. Disarankan: <code>{{ \App\Services\Ai\GroqClient::bestModel($p['models']) }}</code>.</div>
                        @endif
                        <div class="form-text">{{ count($p['models']) ? count($p['models']).' model tersedia untuk key ini.' : 'Isi key dulu untuk melihat daftar model.' }} Bawaan: <code>{{ $p['default'] }}</code>.</div>
                    </div>
                @endforeach

                <div class="row g-3 mt-1">
                    <div class="col-md-6"><label class="form-label" for="aiTrigger">Kata pemicu</label>
                        <input class="form-control font-monospace" id="aiTrigger" name="ai_trigger" value="{{ old('ai_trigger', $trigger) }}" required maxlength="20">
                        <div class="form-text">Hanya pesan yang diawali kata ini yang diproses, mis. <code>{{ $trigger }} cek pelanggan budi</code>. Obrolan biasa di grup tidak dikirim ke AI.</div></div>
                </div>

                <div class="form-label fw-semibold mt-3">Grup yang ditandai</div>
                @if ($waError)
                    <div class="alert alert-warning small py-2">{{ $waError }} Pastikan WhatsApp sudah terhubung di menu WhatsApp Notifikasi.</div>
                @endif
                @php($oldGroups = old('ai_groups', session()->hasOldInput() ? [] : $selected))
                @php($oldCheck = old('ai_check_groups', session()->hasOldInput() ? [] : $checkSelected))
                @php($oldReseller = old('ai_reseller_groups', session()->hasOldInput() ? [] : $resellerSelected))
                @php($unread = collect([...$selected, ...$checkSelected, ...$resellerSelected])->unique()->diff($groups->pluck('jid'))->map(fn ($jid) => ['jid' => $jid, 'subject' => null]))
                <div class="border rounded p-2" style="max-height: 260px; overflow:auto;">
                    @forelse ($groups->concat($unread) as $g)
                        <div class="d-flex flex-wrap align-items-center gap-3 py-1 border-bottom">
                            <div class="flex-grow-1">{{ $g['subject'] }} <small class="text-body-secondary font-monospace">{{ $g['jid'] }}</small>@if (! $g['subject']) <span class="badge text-bg-secondary">tidak terbaca sekarang</span>@endif</div>
                            <div class="form-check"><input class="form-check-input" type="checkbox" name="ai_groups[]" value="{{ $g['jid'] }}" id="g{{ $loop->index }}" @checked(in_array($g['jid'], $oldGroups, true))>
                                <label class="form-check-label small" for="g{{ $loop->index }}">Admin/teknisi</label></div>
                            <div class="form-check"><input class="form-check-input" type="checkbox" name="ai_check_groups[]" value="{{ $g['jid'] }}" id="gc{{ $loop->index }}" @checked(in_array($g['jid'], $oldCheck, true))>
                                <label class="form-check-label small" for="gc{{ $loop->index }}">Cek saja</label></div>
                            <div class="form-check"><input class="form-check-input" type="checkbox" name="ai_reseller_groups[]" value="{{ $g['jid'] }}" id="gr{{ $loop->index }}" @checked(in_array($g['jid'], $oldReseller, true))>
                                <label class="form-check-label small" for="gr{{ $loop->index }}">Reseller</label></div>
                        </div>
                    @empty
                        <div class="text-body-secondary small">Belum ada grup. Masukkan nomor WA gateway ke grup, lalu muat ulang halaman ini.</div>
                    @endforelse
                </div>
                <div class="form-text"><strong>Admin/teknisi</strong> = semua kemampuan. <strong>Cek saja</strong> = untuk grup Pelanggan Rumahan: hanya melihat siapa yang putus/off, kondisi modem, dan jumlah perangkat terhubung; tidak bisa mengubah apa pun atau melihat password, tagihan, nomor HP, dan alamat. Grup ini juga otomatis dikirimi pengumuman setiap ada kemampuan AI baru (jam 08.00–20.00). <strong>Reseller</strong> = cek voucher dengan mengetik <code>cek KODE</code> tanpa kata pemicu (maksimal 10 kode) atau cukup mengirim foto voucher (setiap foto di grup ini dikirim ke Groq untuk dibaca), <code>keluarkan KODE</code> (atau <code>putuskan</code> / <code>kick</code>) untuk mengeluarkan perangkat yang sedang memakai voucher itu, dan cek kondisi ONT reseller lewat AI, mis. <code>{{ $trigger }} cek ont warung ani</code>. ONT pelanggan rumahan tidak terlihat. Grup reseller juga dikirimi pengumuman kemampuan AI baru untuk reseller. Boleh dicentang di banyak grup. Bila lebih dari satu dicentang di grup yang sama, yang berlaku hak terkecil: Reseller, lalu Cek saja. Grup lain diabaikan.</div>

                <div class="form-check form-switch mt-3">
                    <input type="hidden" name="ai_self_service" value="0">
                    <input class="form-check-input" type="checkbox" role="switch" name="ai_self_service" value="1" id="aiSelf" @checked(old('ai_self_service', $s['ai_self_service'] ?? '1') === '1')>
                    <label class="form-check-label fw-semibold" for="aiSelf">Balas otomatis japri dari pelanggan terdaftar</label>
                </div>
                <div class="form-text">Pelanggan yang nomor HP-nya terdaftar langsung dijawab AI tanpa kata pemicu: kondisi internet, status isolir, tagihan, perangkat terhubung, blokir perangkat, melihat dan mengganti kode WiFi, hanya untuk akunnya sendiri. Bila Anda membalas pelanggan itu sendiri (dari HP atau halaman ini), AI diam 30 menit di chat itu. Nomor yang tidak terdaftar tetap Anda jawab sendiri.</div>

                <label class="form-label fw-semibold mt-3" for="aiOokla">ID server Ookla untuk tes kecepatan</label>
                <input class="form-control font-monospace" id="aiOokla" name="ai_ookla_server" inputmode="numeric" maxlength="7" value="{{ old('ai_ookla_server', $s['ai_ookla_server'] ?? '') }}" placeholder="{{ \App\Services\ONT\OntSpeedTest::DEFAULT_OOKLA_SERVER }}">
                <div class="form-text">Kosong = Telkomsel Makassar. Pilih server yang cepat dari jaringan Anda, mis. <code>23158</code> (Smartfren Makassar) atau <code>72782</code> (MyRepublic Manado). Modem yang tidak sanggup memakai server Ookla otomatis diukur lewat Cloudflare.</div>

                <label class="form-label fw-semibold mt-3" for="aiAdmins">Nomor admin yang boleh mengonfirmasi perubahan</label>
                <input class="form-control font-monospace" id="aiAdmins" name="ai_admin_numbers" value="{{ old('ai_admin_numbers', $s['ai_admin_numbers'] ?? '') }}" placeholder="6281234567890, 6285...">
                <div class="form-text">Kosong = semua anggota grup yang ditandai boleh mengonfirmasi ganti WiFi dan melihat password WiFi. Pisahkan dengan koma.</div>

                <div class="form-check form-switch mt-3">
                    <input type="hidden" name="ai_show_wifi_pass" value="0">
                    <input class="form-check-input" type="checkbox" role="switch" name="ai_show_wifi_pass" value="1" id="aiShowPass" @checked(old('ai_show_wifi_pass', $s['ai_show_wifi_pass'] ?? '1') === '1')>
                    <label class="form-check-label" for="aiShowPass">Boleh menampilkan password WiFi pelanggan di grup (mis. <code>{{ $trigger }} password wifi budi</code>)</label>
                </div>
                <div class="form-text">Password ditempel langsung oleh aplikasi, <strong>tidak dikirim ke Groq</strong>, dan setiap permintaan tercatat di Audit Log.</div>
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
        <div class="card shadow-sm mb-4">
            <div class="card-header fw-semibold"><i class="bi bi-lightbulb me-1"></i>Memori / skill asisten <span class="badge text-bg-secondary">{{ $memories->count() }}</span></div>
            <div class="card-body small">
                <p class="text-body-secondary mb-2">Pelajaran yang selalu diikuti AI. Bertambah sendiri saat admin mengoreksi atau bilang <code>{{ $trigger }} ingat …</code> di grup, atau tambahkan di sini.</p>
                <form method="POST" action="{{ route('whatsapp.assistant.memory.store') }}" class="input-group input-group-sm mb-3">
                    @csrf
                    <input class="form-control" name="content" maxlength="300" minlength="5" required placeholder="mis. Paket 20M = profil PROFIL-RUMAHAN, harga 250rb" aria-label="Memori baru">
                    <button class="btn btn-outline-primary"><i class="bi bi-plus-lg"></i> Tambah</button>
                </form>
                <div style="max-height: 320px; overflow:auto;">
                    @forelse ($memories as $m)
                        <div class="d-flex align-items-start gap-2 border-bottom py-2">
                            <span class="text-body-secondary font-monospace">#{{ $m->id }}</span>
                            <div class="flex-grow-1">{{ $m->content }}<div class="text-body-secondary">{{ $m->created_by }} · {{ $m->created_at?->diffForHumans() }}</div></div>
                            <form method="POST" action="{{ route('whatsapp.assistant.memory.destroy', $m) }}" onsubmit="return confirm('Hapus memori ini?')">
                                @csrf @method('DELETE')
                                <button class="btn btn-sm btn-outline-danger" aria-label="Hapus memori #{{ $m->id }}"><i class="bi bi-trash"></i></button>
                            </form>
                        </div>
                    @empty
                        <div class="text-body-secondary">Belum ada memori.</div>
                    @endforelse
                </div>
            </div>
        </div>
        <div class="card border-0 bg-body-tertiary">
            <div class="card-body small">
                <h6 class="fw-bold"><i class="bi bi-shield-check me-1"></i>Keamanan</h6>
                <ul class="ps-3 mb-0">
                    <li>AI hanya membaca data lewat alat yang disediakan: cari & detail pelanggan, ringkasan jaringan & ONT. Password PPPoE/WiFi/portal tidak pernah dikirim ke AI — password WiFi yang diminta admin ditempel oleh aplikasi sendiri.</li>
                    <li>Ganti WiFi tidak langsung dijalankan: bot memberi kode, lalu dibalas <code>{{ $trigger }} ya KODE</code> dalam 10 menit.</li>
                    <li>Data pelanggan yang ditanyakan, dan kode WiFi baru yang diketik di chat, dikirim ke Groq untuk diproses AI.</li>
                    <li>Semua perintah & perubahan tercatat di Audit Log.</li>
                </ul>
            </div>
        </div>
    </div>
</div>
@endsection
