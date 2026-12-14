@extends('layouts.app')
@section('title', 'Server Redundan')
@section('subtitle', 'VPS sebagai pusat, server tiap cabang sinkron dua arah ke VPS (cukup internet keluar, tanpa IP publik).')
@section('content')
@include('partials.errors')
@php($routerNames = $routers->pluck('name', 'id'))
@if (session('node_key'))
    <div class="alert alert-warning">
        <div class="fw-bold mb-1"><i class="bi bi-key me-1"></i>Salin ke server cabang sekarang (Administrasi → Server Redundan):</div>
        <div>Kode cabang: <code class="user-select-all">{{ session('node_key')['code'] }}</code></div>
        <div>Kunci cabang: <code class="user-select-all">{{ session('node_key')['key'] }}</code></div>
        <div class="small mt-1">Kunci juga bisa dilihat lagi di Daftar cabang. Jangan bagikan ke cabang lain.</div>
    </div>
@endif
<div class="row g-4">
    <div class="col-12 col-xl-6">
        <form method="POST" action="{{ route('settings.redundant.update') }}" class="card shadow-sm">
            @csrf @method('PUT')
            <div class="card-header fw-semibold"><i class="bi bi-hdd-network me-1"></i>Pengaturan server ini</div>
            <div class="card-body">
                <div class="form-check form-switch mb-3">
                    <input type="hidden" name="sync_enabled" value="0">
                    <input class="form-check-input" type="checkbox" role="switch" name="sync_enabled" value="1" id="syncEnabled" @checked(old('sync_enabled', $s['sync_enabled'] ?? '0') === '1')>
                    <label class="form-check-label fw-semibold" for="syncEnabled">Aktifkan sinkron</label>
                </div>

                <div class="form-label fw-semibold">Peran server ini</div>
                @foreach (['utama' => ['Utama / pusat (VPS)', 'Melayani sinkron semua cabang. Menjalankan pengingat WA & auto-isolir untuk semua pelanggan.'],
                    'cadangan' => ['Cabang (server lokal)', 'Sinkron ke VPS tiap menit. Bila VPS tak terhubung '.\App\Services\Sync\Redundancy::PEER_DOWN_MINUTES.' menit, menjalankan pengingat WA & auto-isolir hanya untuk router milik cabang ini.']] as $value => [$label, $hint])
                    <div class="form-check mb-1">
                        <input class="form-check-input js-role" type="radio" name="sync_role" value="{{ $value }}" id="role_{{ $value }}" @checked(old('sync_role', $role) === $value)>
                        <label class="form-check-label" for="role_{{ $value }}"><strong>{{ $label }}</strong> <span class="text-body-secondary small d-block">{{ $hint }}</span></label>
                    </div>
                @endforeach

                <div data-show-for="cadangan">
                    <label class="form-label fw-semibold mt-3" for="peerUrl">Alamat VPS (domain atau IP)</label>
                    <input class="form-control font-monospace" id="peerUrl" name="sync_peer_url" value="{{ old('sync_peer_url', $s['sync_peer_url'] ?? '') }}" placeholder="smanager.domainanda.com, 10.66.66.1">
                    <div class="form-text">Boleh domain atau IP, dengan/tanpa <code>http://</code>/<code>https://</code> dan port (tanpa skema: domain → https, IP → http).
                        Pisahkan dengan koma untuk alamat cadangan, dicoba berurutan.</div>

                    <div class="row g-2 mt-2">
                        <div class="col-md-5">
                            <label class="form-label fw-semibold" for="nodeCode">Kode cabang</label>
                            <input class="form-control font-monospace text-uppercase" id="nodeCode" name="sync_node_code" value="{{ old('sync_node_code', $nodeCode) }}" placeholder="dari VPS">
                        </div>
                        <div class="col-md-7">
                            <label class="form-label fw-semibold" for="syncKey">Kunci cabang @if ($key)<span class="badge text-bg-success">tersimpan</span>@endif</label>
                            <input class="form-control font-monospace" id="syncKey" name="sync_key" autocomplete="off" minlength="32" maxlength="128" placeholder="{{ $key ? 'kosongkan bila tidak diubah' : 'tempel dari VPS' }}">
                        </div>
                    </div>
                    <div class="form-text">Kode & kunci dibuat di VPS: Server Redundan → Daftar cabang → Tambah cabang.</div>
                    @if (($s['sync_node_name'] ?? '') !== '')
                        <div class="small mt-2">Terdaftar di VPS sebagai <strong>{{ $s['sync_node_name'] }}</strong>; router milik cabang ini:
                            {{ $routers->whereIn('sync_uuid', json_decode($s['sync_routers'] ?? '[]', true) ?: [])->pluck('name')->implode(', ') ?: 'belum ada (atur di VPS)' }}.</div>
                    @endif
                </div>
            </div>
            <div class="card-footer d-flex justify-content-end"><button class="btn btn-primary"><i class="bi bi-save me-1"></i>Simpan</button></div>
        </form>

        @if ($role === 'utama')
            <div class="card shadow-sm mt-4">
                <div class="card-header fw-semibold d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-diagram-3 me-1"></i>Daftar cabang</span>
                    <span class="badge text-bg-light border">{{ $nodes->filter->isOnline()->count() }}/{{ $nodes->count() }} online</span>
                </div>
                <div class="card-body small">
                    @forelse ($nodes as $n)
                        <div class="border rounded p-2 mb-2">
                            <div class="d-flex justify-content-between align-items-start gap-2">
                                <div>
                                    <strong>{{ $n->node_name }}</strong> <code>{{ $n->node_code }}</code>
                                    {!! $n->status !== 'active' ? '<span class="badge bg-secondary">Nonaktif</span>' : ($n->isOnline() ? '<span class="badge bg-success">Online</span>' : '<span class="badge bg-danger">Offline</span>') !!}
                                    <div class="text-body-secondary">Terakhir sinkron: {{ $n->last_sync_at?->diffForHumans() ?? 'belum pernah' }}@if ($n->node_ip) · IP {{ $n->node_ip }}@endif</div>
                                    <div>Router: {{ collect($n->router_ids)->map(fn ($id) => $routerNames[$id] ?? null)->filter()->implode(', ') ?: '—' }}</div>
                                </div>
                                <form method="POST" action="{{ route('settings.redundant.nodes.destroy', $n) }}" onsubmit="return confirm('Hapus cabang {{ $n->node_name }}? Server cabang itu tidak bisa sinkron lagi.')">@csrf @method('DELETE')
                                    <button class="btn btn-sm btn-outline-danger" aria-label="Hapus cabang {{ $n->node_name }}"><i class="bi bi-trash"></i></button></form>
                            </div>
                            <details class="mt-2"><summary>Ubah / kunci</summary>
                                <form method="POST" action="{{ route('settings.redundant.nodes.update', $n) }}" class="mt-2">@csrf @method('PUT')
                                    <input class="form-control form-control-sm mb-2" name="node_name" value="{{ $n->node_name }}" required maxlength="100" aria-label="Nama cabang">
                                    <div class="mb-2">@foreach ($routers as $r)
                                        <label class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="router_ids[]" value="{{ $r->id }}" @checked(in_array($r->id, (array) $n->router_ids))> <span class="form-check-label">{{ $r->name }}</span></label>
                                    @endforeach</div>
                                    <select class="form-select form-select-sm mb-2" name="status" aria-label="Status cabang">
                                        <option value="active" @selected($n->status === 'active')>Aktif</option>
                                        <option value="inactive" @selected($n->status !== 'active')>Nonaktif (tolak sinkron)</option>
                                    </select>
                                    <button class="btn btn-sm btn-primary">Simpan</button>
                                </form>
                                <div class="mt-2">Kunci: <code class="user-select-all">{{ $n->secret }}</code></div>
                                <form method="POST" action="{{ route('settings.redundant.nodes.key', $n) }}" class="mt-1" onsubmit="return confirm('Buat kunci baru? Kunci lama langsung tidak berlaku sampai cabang diisi kunci baru.')">@csrf
                                    <button class="btn btn-sm btn-outline-warning"><i class="bi bi-arrow-repeat me-1"></i>Buat kunci baru</button></form>
                            </details>
                        </div>
                    @empty
                        <div class="text-body-secondary mb-2">Belum ada cabang.</div>
                    @endforelse

                    <form method="POST" action="{{ route('settings.redundant.nodes.store') }}" class="border-top pt-3 mt-2">@csrf
                        <div class="fw-semibold mb-1">Tambah cabang</div>
                        <input class="form-control form-control-sm mb-2" name="node_name" required maxlength="100" placeholder="mis. Cabang Pangeo" aria-label="Nama cabang baru">
                        <div class="mb-2 text-body-secondary">Router milik cabang ini (diurus cabang saat VPS mati):</div>
                        <div class="mb-2">@foreach ($routers as $r)
                            <label class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="router_ids[]" value="{{ $r->id }}"> <span class="form-check-label">{{ $r->name }}</span></label>
                        @endforeach</div>
                        <button class="btn btn-sm btn-success"><i class="bi bi-plus-lg me-1"></i>Tambah &amp; buat kunci</button>
                    </form>
                </div>
            </div>
        @endif

        <div class="card border-0 bg-body-tertiary mt-4">
            <div class="card-body small">
                <h6 class="fw-bold"><i class="bi bi-info-circle me-1"></i>Syarat</h6>
                <ul class="ps-3 mb-0">
                    <li>Semua server memakai <code>APP_KEY</code> dan zona waktu yang sama, dan jamnya sinkron (NTP). Pesan dengan selisih waktu lebih dari 5 menit ditolak.</li>
                    <li>Server cabang diisi salinan database VPS dulu (backup → restore), lalu peran diubah ke <strong>Cabang</strong>.</li>
                    <li>Di MikroTik tiap cabang isi dua server RADIUS: VPS dulu, lalu server cabang itu. Panduan: <code>docs/REDUNDAN.md</code>.</li>
                </ul>
            </div>
        </div>
    </div>

    <div class="col-12 col-xl-6">
        <div class="card shadow-sm mb-4">
            <div class="card-header fw-semibold"><i class="bi bi-activity me-1"></i>Status</div>
            <div class="card-body">
                <table class="table table-sm mb-3">
                    <tr><th>Server ini</th><td><span class="badge bg-success">Online</span> <span class="badge text-bg-light border">{{ $role === 'utama' ? 'Utama (VPS)' : 'Cabang' }}</span></td></tr>
                    @if ($role === 'cadangan')
                        <tr><th>VPS (pusat)</th><td><span id="peerBadge" class="badge bg-secondary">Memeriksa…</span>
                            <button type="button" class="btn btn-link btn-sm p-0 ms-1" id="peerCheck">Cek sekarang</button>
                            <div class="small text-body-secondary" id="peerInfo"></div></td></tr>
                    @else
                        <tr><th>Cabang online</th><td>{{ $nodes->filter->isOnline()->count() }} dari {{ $nodes->count() }}</td></tr>
                    @endif
                    <tr><th>Sinkron</th><td>{!! $enabled ? '<span class="badge bg-success">Aktif</span>' : '<span class="badge bg-secondary">Tidak aktif</span>' !!}</td></tr>
                    <tr><th>Terakhir berhasil</th><td>{{ ($s['sync_last_ok_at'] ?? null) ? \Illuminate\Support\Carbon::parse($s['sync_last_ok_at'])->diffForHumans() : 'Belum pernah' }}</td></tr>
                    <tr><th>Error terakhir</th><td class="text-danger">{{ ($s['sync_last_error'] ?? '') ?: '—' }}</td></tr>
                    <tr><th>Pengingat WA &amp; auto-isolir</th><td>{!! $runsDuties
                        ? ($role === 'utama' || ! $enabled ? '<span class="badge bg-primary">Semua pelanggan (server ini)</span>' : '<span class="badge bg-warning text-dark">VPS tak terhubung: router milik cabang ini</span>')
                        : '<span class="badge bg-secondary">Dijalankan VPS</span>' !!}</td></tr>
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
// Kolom khusus cabang tampil hanya saat peran "Cabang" dipilih.
(function () {
    const sync = () => {
        const role = document.querySelector('.js-role:checked')?.value;
        document.querySelectorAll('[data-show-for]').forEach(el => el.classList.toggle('d-none', el.dataset.showFor !== role));
    };
    document.querySelectorAll('.js-role').forEach(r => r.addEventListener('change', sync));
    sync();
})();

// Cabang: status online VPS, dicek saat halaman dibuka lalu tiap 30 detik.
(function () {
    const badge = document.getElementById('peerBadge'), info = document.getElementById('peerInfo');
    if (!badge) return;
    const check = async () => {
        badge.className = 'badge bg-secondary'; badge.textContent = 'Memeriksa…';
        try {
            const p = await (await fetch(@json(route('settings.redundant.ping')), { headers: { Accept: 'application/json' } })).json();
            badge.className = 'badge ' + (p.online ? (p.message === 'Online.' ? 'bg-success' : 'bg-warning text-dark') : 'bg-danger');
            badge.textContent = p.online ? 'Online' : 'Offline';
            const parts = [p.url, p.ms !== null ? p.ms + ' ms' : null,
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
</script>
@endsection
