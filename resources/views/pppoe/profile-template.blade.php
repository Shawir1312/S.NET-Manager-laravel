@extends('layouts.app')
@section('title', 'Template Paket PPPoE')
@section('subtitle', 'Paket yang sama untuk semua router. Hanya menambah yang belum ada; profil yang sudah ada di MikroTik tidak diubah.')
@section('actions')<a href="{{ route('pppoe-profiles.index') }}" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left me-1"></i>Paket PPPoE</a>@endsection
@section('content')
@include('partials.errors')
@foreach (session('template_results', []) as $r)
    <div class="alert {{ $r['error'] ? 'alert-danger' : 'alert-success' }} py-2">
        <strong>{{ $r['router'] }}:</strong>
        {{ $r['created'] ? 'dibuat '.implode(', ', $r['created']).'.' : ($r['error'] ? '' : 'semua sudah ada, tidak ada yang diubah.') }}
        @if ($r['error']) Berhenti: {{ $r['error'] }} @endif
        @foreach ($r['notes'] as $note)<div class="small">{{ $note }}</div>@endforeach
    </div>
@endforeach
<div class="row g-3">
    <div class="col-lg-7">
        <form method="POST" action="{{ route('pppoe-profiles.template.install') }}" class="card" onsubmit="return confirm('Pasang paket yang belum ada ke semua router?')">
            @csrf
            <div class="card-header"><i class="bi bi-box"></i> Isi template</div>
            <div class="card-body">
                <div class="row g-2 small text-body-secondary mb-1"><div class="col-6">Nama paket</div><div class="col-5">Kecepatan (unggah/unduh)</div></div>
                <div id="rows">
                    @foreach (old('packages', $packages) as $i => $p)
                        <div class="row g-2 mb-2 js-row"><div class="col-6"><input class="form-control" name="packages[{{ $i }}][name]" value="{{ $p['name'] ?? '' }}" maxlength="64" aria-label="Nama paket"></div>
                            <div class="col-5"><input class="form-control font-monospace" name="packages[{{ $i }}][rate]" value="{{ $p['rate'] ?? '' }}" maxlength="64" placeholder="5M/10M" aria-label="Kecepatan"></div>
                            <div class="col-1"><button type="button" class="btn btn-outline-danger btn-icon js-del" aria-label="Hapus baris dari template"><i class="bi bi-x-lg"></i></button></div></div>
                    @endforeach
                </div>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="addRow"><i class="bi bi-plus-lg me-1"></i>Tambah paket</button>
                <div class="form-text mt-2">Kecepatan kosong berarti tanpa batas. Menghapus baris di sini tidak menghapus profil di MikroTik.</div>
            </div>
            <div class="card-footer text-end"><button class="btn btn-primary"><i class="bi bi-cloud-upload me-1"></i>Pasang ke semua router</button></div>
        </form>
    </div>
    <div class="col-lg-5">
        @foreach ($routers as $r)
            <div class="card mb-3"><div class="card-header"><i class="bi bi-router"></i> {{ $r['router']->name }}</div><div class="card-body small">
                @if ($r['error'])<div class="text-danger">{{ $r['error'] }}</div>
                @else
                    <div>{!! $r['missing'] ? '<strong>Akan dibuat:</strong> '.e(implode(', ', $r['missing'])) : '<span class="text-success"><i class="bi bi-check-circle me-1"></i>Semua paket sudah ada.</span>' !!}</div>
                    @if ($r['orphans'])<div class="text-danger mt-2"><strong>Dipakai pelanggan, tapi tidak ada di router ini:</strong> {{ implode(', ', $r['orphans']) }}. Tambahkan ke template dengan nama yang sama, atau ganti paket pelanggannya.</div>@endif
                    @if ($r['small_pools'])<div class="text-danger mt-2"><strong>Pool terlalu kecil:</strong> {{ implode(', ', $r['small_pools']) }}. Pelanggan berikutnya tidak akan mendapat IP. Perbesar di MikroTik (IP → Pool).</div>@endif
                    <hr class="my-2">
                    @php($on = $isolirActive[$r['router']->id])
                    <form method="POST" action="{{ route('pppoe-profiles.isolir') }}" class="d-flex justify-content-between align-items-center gap-2" onsubmit="return confirm(this.dataset.ask)"
                        data-ask="{{ $on ? 'Matikan pengalihan isolir di '.$r['router']->name.'?' : 'Pasang isolir di '.$r['router']->name.'? Pelanggan yang berstatus isolir langsung kehilangan internet dan diarahkan ke halaman tagihan.' }}">
                        @csrf<input type="hidden" name="router_id" value="{{ $r['router']->id }}"><input type="hidden" name="active" value="{{ $on ? 0 : 1 }}">
                        <div><strong>Isolir ke halaman tagihan:</strong> {!! $on === null ? '<span class="text-danger">tidak terbaca</span>' : ($on ? '<span class="text-success">aktif</span>' : '<span class="text-danger">belum aktif</span>') !!}</div>
                        <button class="btn btn-sm {{ $on ? 'btn-outline-secondary' : 'btn-danger' }} flex-shrink-0">{{ $on ? 'Matikan' : 'Pasang' }}</button>
                    </form>
                @endif
            </div></div>
        @endforeach
        <div class="small text-body-secondary">Pelanggan terisolir diarahkan ke <a href="{{ $isolirUrl }}" target="_blank" rel="noopener">{{ $isolirUrl }}</a>. Halaman muncul sendiri di HP saat tersambung ke WiFi, atau saat membuka situs HTTP. Situs HTTPS tidak bisa dialihkan, hanya ditolak.</div>
    </div>
</div>
@endsection
@push('scripts')
<script>
(function () {
    const rows = document.getElementById('rows');
    let n = rows.children.length;
    document.getElementById('addRow').addEventListener('click', () => {
        const i = n++;
        rows.insertAdjacentHTML('beforeend', `<div class="row g-2 mb-2 js-row"><div class="col-6"><input class="form-control" name="packages[${i}][name]" maxlength="64" aria-label="Nama paket"></div><div class="col-5"><input class="form-control font-monospace" name="packages[${i}][rate]" maxlength="64" placeholder="5M/10M" aria-label="Kecepatan"></div><div class="col-1"><button type="button" class="btn btn-outline-danger btn-icon js-del" aria-label="Hapus baris dari template"><i class="bi bi-x-lg"></i></button></div></div>`);
        rows.lastElementChild.querySelector('input').focus();
    });
    rows.addEventListener('click', e => e.target.closest('.js-del')?.closest('.js-row').remove());
})();
</script>
@endpush
