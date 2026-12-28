@extends('layouts.app')
@section('title', 'Laporan Penagihan')
@section('page-header')
@endsection
@section('content')
@include('partials.errors')
<div class="page-header">
    <div>
        <h1 class="page-title"><i class="bi bi-wallet2 text-primary me-2"></i> Laporan Penagihan</h1>
        <p class="page-subtitle">Isi uang yang diterima, sistem yang menghitung. Setelah ditagih, tagihan mulai lagi dari 0.</p>
    </div>
</div>

<!-- Daftar tagihan -->
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <h5 class="card-title m-0"><i class="bi bi-list-check"></i> Yang Harus Ditagih</h5>
        <div class="d-flex gap-2 flex-wrap">
            <form method="GET" action="{{ route('reports.penagihan') }}">
                <input type="hidden" name="start_date" value="{{ $filter_start }}"><input type="hidden" name="end_date" value="{{ $filter_end }}">
                <select class="form-select form-select-sm" name="router_id" aria-label="Cabang" onchange="this.form.submit()">
                    <option value="">Semua Cabang</option>
                    @foreach ($all_routers as $r)
                    <option value="{{ $r['id'] }}" @selected($router_filter == $r['id'])>{{ $r['name'] }}</option>
                    @endforeach
                </select>
            </form>
            <input type="search" class="form-control form-control-sm w-auto" id="cariReseller" placeholder="Cari reseller" aria-label="Cari reseller">
        </div>
    </div>
    <div class="card-body border-bottom py-2 d-flex gap-4 flex-wrap">
        <div><span class="text-muted small">Harus disetor</span><div class="fw-bold fs-5 text-success">{{ format_price((float) $bills->sum('target')) }}</div></div>
        <div><span class="text-muted small">Tekor belum dibayar</span><div class="fw-bold fs-5 text-danger">{{ format_price((float) $bills->sum('tekor')) }}</div></div>
    </div>
    <div class="list-group list-group-flush" id="daftarTagihan">
        @forelse ($bills as $b)
        <div class="list-group-item d-flex justify-content-between align-items-center flex-wrap gap-2" data-nama="{{ mb_strtolower($b['name'].' '.$b['router_name']) }}">
            <div>
                <div class="fw-bold">{{ $b['name'] }} <span class="badge bg-primary">{{ $b['router_name'] }}</span></div>
                <div class="small {{ $b['overdue'] ? 'text-danger fw-semibold' : 'text-muted' }}">{{ $b['last'] ? "Ditagih terakhir {$b['last']}" : 'Belum pernah ditagih' }}@if ($b['owed'] && $b['days'] !== null) · {{ $b['days'] }} hari belum ditagih @endif</div>
                <div class="small text-muted">{{ $b['vouchers'] }} voucher laku · sisa {{ $b['stock'] }} voucher</div>
                @if ($b['old_sold'] + $b['old_stock'] > 0)<div class="small text-muted">Voucher lama (tidak dihitung): {{ $b['old_sold'] }} laku · sisa {{ $b['old_stock'] }}</div>@endif
            </div>
            <div class="d-flex align-items-center gap-3 ms-auto">
                <div class="text-end">
                    <div class="fw-bold {{ $b['target'] > 0 ? 'text-success' : 'text-muted' }}">{{ format_price($b['target']) }}</div>
                    @if ($b['tekor'] > 0)<div class="small text-danger">+ tekor {{ format_price($b['tekor']) }}</div>@endif
                </div>
                <button type="button" class="btn btn-sm {{ $b['owed'] ? 'btn-primary' : 'btn-outline-secondary' }}" data-tagih="{{ json_encode($b) }}">Tagih</button>
            </div>
        </div>
        @empty
        <div class="list-group-item text-center text-muted py-4">Belum ada reseller. Isi persen bagian reseller di Paket Hotspot.</div>
        @endforelse
    </div>
</div>

<!-- Pop-up tagih -->
<div class="modal fade" id="tagihModal" tabindex="-1" aria-labelledby="tagihTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content" id="formPenagihan" method="POST" action="{{ route('reports.penagihan.store') }}" autocomplete="off">
            @csrf
            <input type="hidden" name="router_id"><input type="hidden" name="profile_id"><input type="hidden" name="tampil_target"><input type="hidden" name="tampil_voucher">
            <div class="modal-header">
                <h5 class="modal-title" id="tagihTitle"></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body">
                <table class="table table-sm mb-3">
                    <tr><th>Voucher laku belum ditagih</th><td class="text-end" id="tVoucher"></td></tr>
                    <tr><th>Pendapatan kotor</th><td class="text-end" id="tKotor"></td></tr>
                    <tr><th>Bagian reseller (<span id="tPersen"></span>%)</th><td class="text-end" id="tBagian"></td></tr>
                    <tr class="table-primary"><th>Harus disetor</th><td class="text-end fw-bold" id="tTarget"></td></tr>
                    <tr><th>Tekor lama</th><td class="text-end text-danger" id="tTekor"></td></tr>
                    <tr><th>Sisa voucher di reseller</th><td class="text-end" id="tStok"></td></tr>
                </table>
                <label class="form-label fw-semibold" for="iUang">Uang diterima (Rp)</label>
                <input type="number" class="form-control form-control-lg fw-bold" id="iUang" name="uang_diterima" min="0" step="1" inputmode="numeric">
                <div class="form-text">Uang yang dibawa pulang, bagian reseller sudah keluar.<span id="tHanyaTekor"> Kosongkan kalau hanya membayar tekor.</span></div>
                <div class="mt-3" id="boxTekor">
                    <label class="form-label fw-semibold" for="iTekor">Bayar tekor (Rp)</label>
                    <input type="number" class="form-control fw-bold" id="iTekor" name="bayar_tekor" min="0" step="1" inputmode="numeric" placeholder="Boleh dicicil">
                </div>
                <div class="small mt-2" id="tHasil" aria-live="polite"></div>
                <label class="form-label mt-3" for="iCatatan">Catatan <span id="tCatatanInfo" class="text-muted">(opsional)</span></label>
                <input type="text" class="form-control" id="iCatatan" name="catatan" maxlength="500">
                @include('hotspot._claims', ['id' => 'tagih'])
            </div>
            <div class="modal-footer">
                @can('manage-settings')<button type="button" class="btn btn-sm btn-outline-dark me-auto" id="btnTutupBuku" title="Tagihan dan tekor dianggap selesai, mulai dari 0. Riwayat tetap tersimpan.">Tutup buku</button>@endcan
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-primary" id="btnSimpan">Simpan</button>
            </div>
        </form>
    </div>
</div>
@can('manage-settings')
<form id="formTutupBuku" method="POST" action="{{ route('reports.penagihan.close') }}" class="d-none">
    @csrf
    <input type="hidden" name="router_id"><input type="hidden" name="profile_id"><input type="hidden" name="alasan">
</form>
@endcan

<!-- Header Statistik -->
<div class="card mb-4">
    <div class="card-body p-3">
        <form method="GET" action="{{ route('reports.penagihan') }}" class="d-flex align-items-end gap-3 flex-wrap">
            <div>
                <label class="form-label" style="font-size:.8rem;font-weight:600">Uang diterima dari</label>
                <input type="date" class="form-control form-control-sm" name="start_date" value="{{ $filter_start }}">
            </div>
            <div>
                <label class="form-label" style="font-size:.8rem;font-weight:600">s/d</label>
                <input type="date" class="form-control form-control-sm" name="end_date" value="{{ $filter_end }}">
            </div>
            <div>
                <label class="form-label" style="font-size:.8rem;font-weight:600">Cabang</label>
                <select class="form-select form-select-sm" name="router_id">
                    <option value="">Semua Cabang</option>
                    @foreach ($all_routers as $r)
                    <option value="{!! $r['id'] !!}" {!! $router_filter == $r['id'] ? 'selected' : '' !!}>{{ $r['name'] }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-search me-1"></i> Tampilkan</button>
            </div>
        </form>
        
        <div class="row g-3 mt-2">
            <div class="col-md-6 col-lg-4">
                <div class="p-3 rounded stat-card-bersih border h-100">
                    <div class="text-uppercase fw-bold text-muted mb-1" style="font-size:0.75rem;"><i class="bi bi-piggy-bank me-1"></i> UANG DITERIMA</div>
                    <div class="fs-4 fw-bold text-success">{{ format_price((float) $total_uang) }}</div>
                    <div class="text-muted" style="font-size:0.85rem;">{{ $total_transaksi }} penagihan, termasuk bayar tekor</div>
                </div>
            </div>

            @if (empty($router_filter))
            <div class="col-12 mt-4 mb-2">
                <h6 class="fw-bold text-dark text-uppercase" style="font-size:0.85rem;"><i class="bi bi-building me-1"></i> Rincian Per Cabang</h6>
            </div>
            
            @foreach ($totals_per_router as $rname => $rtot)
            <div class="col-md-6 col-lg-3">
                <div class="card h-100 shadow-sm border-0">
                    <div class="card-header bg-light py-2 border-bottom-0">
                        <div class="fw-bold text-dark" style="font-size:0.8rem;"><i class="bi bi-router"></i> {{ $rname }}</div>
                    </div>
                    <div class="card-body p-3">
                        <div class="text-muted small">Uang diterima</div>
                        <div class="fw-bold text-success mb-2" style="font-size:1.1rem;">{{ format_price((float) $rtot['uang']) }}</div>
                        <div class="small text-muted">Belum ditagih: <b>{{ format_price((float) $rtot['tagihan']) }}</b></div>
                        <div class="small text-muted">Tekor: <b class="text-danger">{{ format_price((float) $rtot['tekor']) }}</b></div>
                    </div>
                    <div class="card-footer bg-white border-0 pt-0 pb-3 text-muted" style="font-size:0.75rem;">
                        {{ $rtot['transaksi'] }} penagihan
                    </div>
                </div>
            </div>
            @endforeach
            @endif
        </div>
    </div>
</div>

<!-- Riwayat Penagihan -->
<div class="card table-card">
    <div class="card-header bg-white pt-3 pb-2 border-bottom-0 d-flex justify-content-between align-items-center">
        <h5 class="card-title m-0"><i class="bi bi-clock-history me-2 text-secondary"></i> Semua Riwayat Penagihan</h5>
        <a href="{{ route('reports.penagihan.export', ['start_date' => $filter_start, 'end_date' => $filter_end, 'router_id' => $router_filter ?: null]) }}" class="btn btn-sm btn-outline-success">
            <i class="bi bi-file-earmark-excel me-1"></i> Export Excel
        </a>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle">
            <thead class="table-light">
                <tr style="font-size:.75rem; text-transform:uppercase;">
                    <th>Waktu</th>
                    <th>Cabang</th>
                    <th>Reseller</th>
                    <th>Voucher Laku</th>
                    <th>Harus Disetor</th>
                    <th>Uang Diterima</th>
                    <th>Bayar Tekor</th>
                    <th>Status</th>
                    <th>Ditagih Oleh</th>
                    <th>Aksi</th>
                </tr>
            </thead>
            <tbody>
                @if (empty($history))
                <tr><td colspan="10" class="text-center text-muted py-4">Belum ada data penagihan di periode ini.</td></tr>
                @else
                    @foreach ($history as $h)
                    <tr>
                        <td>
                            <div class="fw-bold">{!! date('d/m/Y', strtotime($h['tanggal'])) !!}</div>
                            <small class="text-muted">{!! date('H:i', strtotime($h['created_at'])) !!}</small>
                        </td>
                        <td><span class="badge bg-primary text-white">{{ $h['router_name'] }}</span></td>
                        <td>
                            <div class="fw-bold">{{ $h['profile_name'] }}</div>
                        </td>
                        <td>{{ $h['voucher_aktual'] }}
                            @if (($h['voucher_rusak'] ?? 0) > 0)<div class="small text-warning-emphasis"><i class="bi bi-exclamation-octagon"></i> {{ $h['voucher_rusak'] }} rusak dikeluarkan</div>@endif
                        </td>
                        <td>{{ $h['target_bersih'] === null ? '-' : format_price((float) $h['target_bersih']) }}</td>
                        <td>
                            <div class="text-success fw-bold">{{ format_price((float) $h['pendapatan_bersih']) }}</div>
                            <div class="small text-muted">kotor {{ format_price((float) $h['total_pendapatan']) }}, reseller {{ format_price((float) $h['bagian_reseller']) }}</div>
                        </td>
                        <td>{{ $h['bayar_tekor'] > 0 ? format_price((float) $h['bayar_tekor']) : '-' }}</td>
                        <td>
                            @if ($h['status_kecocokan'] === 'sesuai')
                                <span class="badge bg-success"><i class="bi bi-check-circle"></i> Sesuai</span>
                            @elseif ($h['target_bersih'] === null)
                                <span class="badge {{ $h['status_kecocokan'] === 'tekor' ? 'bg-danger' : 'bg-info' }}">{{ ucfirst($h['status_kecocokan']) }} {{ abs($h['voucher_aktual'] - $h['estimasi_voucher']) }} voucher</span>
                            @else
                                <span class="badge {{ $h['status_kecocokan'] === 'tekor' ? 'bg-danger' : 'bg-info' }}">{{ $h['status_kecocokan'] === 'tekor' ? 'Kurang' : 'Lebih' }} {{ format_price(abs($h['target_bersih'] - $h['pendapatan_bersih'])) }}</span>
                            @endif

                            @if (!empty($h['catatan']))
                                <div class="mt-1" style="font-size:0.75rem; color:#6c757d; max-width:150px; overflow:hidden; text-overflow:ellipsis;">
                                    <strong>Catatan:</strong> {{ $h['catatan'] }}
                                </div>
                            @endif
                        </td>
                        <td>
                            <div class="fw-600">{{ $h['admin_name'] }}</div>
                            @if ($h['ditagih_oleh'] == $admin['id'])
                                <span class="badge bg-success" style="font-size:0.6rem;">SAYA</span>
                            @endif
                        </td>
                        <td>
                            @if (auth()->user()->can('manage-settings') || (date('Y-m-d', strtotime($h['created_at'])) === date('Y-m-d') && $h['ditagih_oleh'] == $admin['id']))
<form method="POST" action="{{ route('reports.penagihan.destroy', $h['id']) }}" class="d-inline">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger" data-confirm="Hapus data penagihan ini? Anda bisa menginputnya kembali setelah dihapus."><i class="bi bi-trash"></i></button></form>
                            @endif
                        </td>
                    </tr>
                    @endforeach
                @endif
            </tbody>
        </table>
    </div>
</div>

<script>
(function () {
const $ = id => document.getElementById(id);
const rupiah = n => 'Rp ' + Math.round(Number(n) || 0).toLocaleString('id-ID');
const form = $('formPenagihan'), claims = form.querySelector('[data-claims]');
let b = null, rusak = 0;

const target = () => Math.max(0, Math.round(b.target - (b.vouchers ? rusak * b.gross / b.vouchers * (1 - b.percent / 100) : 0)));
function hitung() {
    $('tTarget').textContent = rupiah(target());
    const isi = $('iUang').value !== '', uang = Number($('iUang').value) || 0, bayar = Number($('iTekor').value) || 0;
    const kurang = isi ? target() - uang : 0;
    const sisa = Math.max(0, b.tekor + kurang - bayar);
    $('tHasil').innerHTML = !isi && !bayar ? '' : (isi ? (kurang > 0 ? `<span class="badge bg-danger">Kurang ${rupiah(kurang)}</span> ` : kurang < 0 ? `<span class="badge bg-info">Lebih ${rupiah(-kurang)}</span> ` : '<span class="badge bg-success">Lunas</span> ') : '')
        + `Sisa tekor setelah disimpan: <b>${rupiah(sisa)}</b>`;
    $('iCatatan').required = kurang > 0;
    $('tCatatanInfo').textContent = kurang > 0 ? '(wajib karena kurang)' : '(opsional)';
    $('btnSimpan').disabled = !isi && !bayar;
}

document.querySelectorAll('[data-tagih]').forEach(btn => btn.addEventListener('click', () => {
    b = JSON.parse(btn.dataset.tagih); rusak = 0;
    form.reset();
    form.querySelectorAll('[data-claim-input]').forEach(i => i.remove());
    claims.querySelector('[data-claims-result]').innerHTML = '';
    window.VoucherClaims.attach(claims, form, () => ({ profile_id: b.profile_id, router_id: b.router_id }), n => { rusak = n; hitung(); });
    form.router_id.value = b.router_id; form.profile_id.value = b.profile_id;
    form.tampil_target.value = b.target; form.tampil_voucher.value = b.vouchers;
    $('tagihTitle').textContent = `${b.name} · ${b.router_name}`;
    $('tVoucher').textContent = b.vouchers; $('tKotor').textContent = rupiah(b.gross); $('tPersen').textContent = b.percent;
    $('tBagian').textContent = rupiah(b.gross - b.target); $('tTekor').textContent = rupiah(b.tekor); $('tStok').textContent = `${b.stock} voucher`;
    $('boxTekor').classList.toggle('d-none', b.tekor <= 0); $('tHanyaTekor').classList.toggle('d-none', b.tekor <= 0); $('iTekor').max = b.tekor;
    hitung();
    bootstrap.Modal.getOrCreateInstance($('tagihModal')).show();
}));
['iUang', 'iTekor'].forEach(id => $(id).addEventListener('input', hitung));
form.addEventListener('submit', () => { $('btnSimpan').disabled = true; });

$('cariReseller').addEventListener('input', e => {
    const q = e.target.value.trim().toLowerCase();
    document.querySelectorAll('#daftarTagihan [data-nama]').forEach(r => r.classList.toggle('d-none', !r.dataset.nama.includes(q)));
});

$('btnTutupBuku')?.addEventListener('click', () => {
    const alasan = prompt(`Tutup buku ${b.name}? Tagihan dan tekor dianggap selesai dan dimulai dari 0.\n\nTulis alasannya:`);
    if (!alasan || alasan.trim().length < 5) return;
    const f = $('formTutupBuku');
    f.router_id.value = b.router_id; f.profile_id.value = b.profile_id; f.alasan.value = alasan.trim();
    f.submit();
});
})();
</script>
@endsection
