@extends('layouts.app')
@section('title', 'Server Redundan')
@section('subtitle', 'Sinkron dua arah antara server utama (VPS) dan server cadangan (lokal) lewat domain atau IP.')
@section('content')
@include('partials.errors')
<div class="row g-4">
    <div class="col-12 col-xl-6">
        <form method="POST" action="{{ route('settings.redundant.update') }}" class="card shadow-sm">
            @csrf @method('PUT')
            <div class="card-header fw-semibold"><i class="bi bi-hdd-network me-1"></i>Pengaturan</div>
            <div class="card-body">
                <div class="form-check form-switch mb-3">
                    <input type="hidden" name="sync_enabled" value="0">
                    <input class="form-check-input" type="checkbox" role="switch" name="sync_enabled" value="1" id="syncEnabled" @checked(old('sync_enabled', $s['sync_enabled'] ?? '0') === '1')>
                    <label class="form-check-label fw-semibold" for="syncEnabled">Aktifkan sinkron dua arah</label>
                </div>

                <div class="form-label fw-semibold">Peran server ini</div>
                @foreach (['utama' => ['Utama (VPS)', 'Menunggu & melayani sinkron. Menjalankan pengingat WA & auto-isolir.'], 'cadangan' => ['Cadangan (server lokal)', 'Memulai sinkron ke server utama tiap menit. Mengambil alih pengingat WA & auto-isolir bila utama tak terhubung '.\App\Services\Sync\Redundancy::PEER_DOWN_MINUTES.' menit.']] as $value => [$label, $hint])
                    <div class="form-check mb-1">
                        <input class="form-check-input" type="radio" name="sync_role" value="{{ $value }}" id="role_{{ $value }}" @checked(old('sync_role', $role) === $value)>
                        <label class="form-check-label" for="role_{{ $value }}"><strong>{{ $label }}</strong> <span class="text-body-secondary small d-block">{{ $hint }}</span></label>
                    </div>
                @endforeach

                <label class="form-label fw-semibold mt-3" for="peerUrl">Alamat server pasangan (domain atau IP)</label>
                <input class="form-control font-monospace" id="peerUrl" name="sync_peer_url" value="{{ old('sync_peer_url', $s['sync_peer_url'] ?? '') }}" placeholder="sync.domainanda.com, 10.66.66.1">
                <div class="form-text">Boleh domain atau IP, dengan/tanpa <code>http://</code>/<code>https://</code> dan port. Tanpa skema: domain memakai https, IP memakai http.
                    Pisahkan dengan koma untuk alamat cadangan. Dicoba berurutan, mis. domain dulu lalu IP WireGuard. Di server utama isi alamat server cadangan, dan sebaliknya.</div>

                <label class="form-label fw-semibold mt-3" for="syncKey">Kunci sinkron @if ($key)<span class="badge text-bg-success">tersimpan</span>@endif</label>
                <div class="input-group">
                    <input class="form-control font-monospace" id="syncKey" name="sync_key" autocomplete="off" minlength="32" maxlength="128" placeholder="{{ $key ? 'kosongkan bila tidak diubah' : 'klik Buat kunci' }}">
                    <button class="btn btn-outline-secondary" type="button" id="genKey"><i class="bi bi-key me-1"></i>Buat kunci</button>
                </div>
                <div class="form-text">Kunci yang <strong>sama persis</strong> diisi di kedua server. Semua data sinkron dienkripsi dengan kunci ini.</div>
                @if ($key)
                    <details class="small mt-2"><summary>Lihat kunci tersimpan (untuk disalin ke server pasangan)</summary><code class="d-block mt-1 user-select-all">{{ $key }}</code></details>
                @endif
            </div>
            <div class="card-footer d-flex justify-content-end"><button class="btn btn-primary"><i class="bi bi-save me-1"></i>Simpan</button></div>
        </form>

        <div class="card border-0 bg-body-tertiary mt-4">
            <div class="card-body small">
                <h6 class="fw-bold"><i class="bi bi-info-circle me-1"></i>Syarat</h6>
                <ul class="ps-3 mb-0">
                    <li>Kedua server memakai <code>APP_KEY</code> dan zona waktu yang sama (password router, WiFi, dan API key tersimpan terenkripsi dengan APP_KEY).</li>
                    <li>Jam kedua server sinkron (NTP). Pesan yang selisih waktunya lebih dari 5 menit ditolak.</li>
                    <li>Pertama kali: di server cadangan tekan <strong>Sinkron penuh</strong> (atau <code>php artisan snet:sync --full</code>).</li>
                    <li>Di MikroTik isi dua server RADIUS (utama &amp; cadangan) agar login pelanggan tetap jalan saat VPS mati. Panduan: <code>docs/REDUNDAN.md</code>.</li>
                </ul>
            </div>
        </div>
    </div>

    <div class="col-12 col-xl-6">
        <div class="card shadow-sm mb-4">
            <div class="card-header fw-semibold"><i class="bi bi-activity me-1"></i>Status</div>
            <div class="card-body">
                <table class="table table-sm mb-3">
                    <tr><th>Server ini</th><td><span class="badge bg-success">Online</span> <span class="badge text-bg-light border">{{ ucfirst($role) }}</span></td></tr>
                    <tr><th>Server pasangan</th><td><span id="peerBadge" class="badge bg-secondary">Memeriksa…</span>
                        <button type="button" class="btn btn-link btn-sm p-0 ms-1" id="peerCheck">Cek sekarang</button>
                        <div class="small text-body-secondary" id="peerInfo"></div></td></tr>
                    <tr><th>Sinkron</th><td>{!! $enabled ? '<span class="badge bg-success">Aktif</span>' : '<span class="badge bg-secondary">Tidak aktif</span>' !!} <span class="badge text-bg-light border">{{ ucfirst($role) }}</span></td></tr>
                    <tr><th>Terakhir berhasil</th><td>{{ ($s['sync_last_ok_at'] ?? null) ? \Illuminate\Support\Carbon::parse($s['sync_last_ok_at'])->diffForHumans() : 'Belum pernah' }}</td></tr>
                    <tr><th>Error terakhir</th><td class="text-danger">{{ ($s['sync_last_error'] ?? '') ?: '—' }}</td></tr>
                    <tr><th>Pengingat WA &amp; auto-isolir</th><td>{!! $runsDuties ? '<span class="badge bg-primary">Dijalankan server ini</span>' : '<span class="badge bg-secondary">Dijalankan server utama</span>' !!}</td></tr>
                </table>
                @if ($enabled && $role === 'cadangan')
                    <div class="d-flex gap-2">
                        <form method="POST" action="{{ route('settings.redundant.run') }}" onsubmit="window.showLoader?.()">@csrf
                            <button class="btn btn-primary btn-sm"><i class="bi bi-arrow-repeat me-1"></i>Sinkron sekarang</button></form>
                        <form method="POST" action="{{ route('settings.redundant.run') }}" onsubmit="if (!confirm('Kirim & ambil SEMUA data dari awal? Bisa lama untuk data besar.')) return false; window.showLoader?.()">@csrf
                            <input type="hidden" name="full" value="1"><button class="btn btn-outline-primary btn-sm"><i class="bi bi-cloud-arrow-down me-1"></i>Sinkron penuh</button></form>
                    </div>
                @endif
            </div>
        </div>

        <div class="card shadow-sm mb-4 {{ $conflicts->isNotEmpty() ? 'border-warning' : '' }}">
            <div class="card-header fw-semibold"><i class="bi bi-exclamation-triangle me-1"></i>Perlu dicek <span class="badge {{ $conflicts->isNotEmpty() ? 'bg-warning text-dark' : 'bg-secondary' }}">{{ $conflicts->count() }}</span></div>
            <div class="card-body small">
                @forelse ($conflicts as $c)
                    <div class="d-flex gap-2 align-items-start border-bottom py-2">
                        <div class="flex-grow-1"><strong>{{ $c->summary }}</strong><pre class="mb-0 small text-body-secondary" style="white-space: pre-wrap;">{{ $c->details }}</pre><span class="text-body-secondary">{{ $c->created_at }}</span></div>
                        <form method="POST" action="{{ route('settings.redundant.conflict', $c) }}">@csrf @method('DELETE')
                            <button class="btn btn-sm btn-outline-success" aria-label="Tandai sudah dicek"><i class="bi bi-check2"></i> Sudah dicek</button></form>
                    </div>
                @empty
                    <div class="text-body-secondary">Tidak ada. Pembayaran ganda (bulan sama dibayar di dua server saat koneksi putus) akan muncul di sini.</div>
                @endforelse
            </div>
        </div>

        <div class="card shadow-sm">
            <div class="card-header fw-semibold"><i class="bi bi-journal-text me-1"></i>Log sinkron</div>
            <div class="card-body small p-0" style="max-height: 360px; overflow:auto;">
                <table class="table table-sm mb-0">
                    @forelse ($logs as $l)
                        <tr><td class="text-nowrap text-body-secondary">{{ $l->created_at }}</td><td>{!! $l->status === 'success' ? '<span class="badge bg-success">OK</span>' : '<span class="badge bg-danger">Gagal</span>' !!}</td>
                            <td>{{ $l->summary }}@if ($l->details)<details><summary>detail</summary><pre class="small mb-0" style="white-space: pre-wrap;">{{ $l->details }}</pre></details>@endif</td></tr>
                    @empty
                        <tr><td class="text-body-secondary p-3">Belum ada aktivitas sinkron.</td></tr>
                    @endforelse
                </table>
            </div>
        </div>
    </div>
</div>
<script>
// Status online server pasangan: dicek saat halaman dibuka lalu tiap 30 detik.
(function () {
    const badge = document.getElementById('peerBadge'), info = document.getElementById('peerInfo');
    const check = async () => {
        badge.className = 'badge bg-secondary'; badge.textContent = 'Memeriksa…';
        try {
            const p = await (await fetch(@json(route('settings.redundant.ping')), { headers: { Accept: 'application/json' } })).json();
            badge.className = 'badge ' + (p.online ? (p.message === 'Online.' ? 'bg-success' : 'bg-warning text-dark') : 'bg-danger');
            badge.textContent = p.online ? 'Online' : 'Offline';
            const parts = [p.url, p.ms !== null ? p.ms + ' ms' : null, p.role ? 'peran ' + p.role : null,
                p.clock_diff !== null && Math.abs(p.clock_diff) > 30 ? 'selisih jam ' + p.clock_diff + ' dtk' : null].filter(Boolean);
            info.textContent = (p.message !== 'Online.' ? p.message + ' ' : '') + parts.join(' · ');
        } catch (e) {
            badge.className = 'badge bg-danger'; badge.textContent = 'Gagal cek'; info.textContent = '';
        }
    };
    document.getElementById('peerCheck').addEventListener('click', check);
    check();
    setInterval(check, 30000);
})();

document.getElementById('genKey')?.addEventListener('click', () => {
    const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789', bytes = crypto.getRandomValues(new Uint8Array(48));
    document.getElementById('syncKey').value = Array.from(bytes, b => chars[b % chars.length]).join('');
});
</script>
@endsection
