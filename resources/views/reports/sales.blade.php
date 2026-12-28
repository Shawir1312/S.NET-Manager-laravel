@extends('layouts.app')
@section('title', 'Laporan Penjualan')
@section('page-header')
@endsection
@section('content')
@include('partials.errors')
<div class="page-header">
    <div>
        <h1 class="page-title">Laporan Penjualan</h1>
        <p class="page-subtitle">Pendapatan kotor, bagian reseller, dan bersih per periode</p>
        @if ($sales_starts)
        <div class="small text-muted">Mulai dari 0: @foreach ($sales_starts as $name => $at){{ $name }} sejak {{ $at }}{{ $loop->last ? '.' : ', ' }}@endforeach
            Data lama: pilih "Sampai" sebelum tanggal itu.</div>
        @endif
    </div>
    <div class="d-flex gap-2 flex-wrap">
        @can('manage-settings')
        <button type="button" class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#startZeroModal">
            <i class="bi bi-arrow-repeat me-1"></i>Mulai dari 0
        </button>
        @endcan
        <a href="{{ route('reports.sales.export', ['from' => $filter_from, 'to' => $filter_to, 'router_id' => $filter_router ?: null]) }}"
           class="btn btn-outline-primary">
            <i class="bi bi-download me-1"></i>Export CSV
        </a>
    </div>
</div>

<!-- Filter -->
<div class="card mb-3">
    <div class="card-body py-2">
        <form method="GET" class="row g-2 align-items-end">
            <div class="col-sm-auto">
                <label class="form-label">Dari</label>
                <input type="date" class="form-control form-control-sm" name="from" value="{!! $filter_from !!}">
            </div>
            <div class="col-sm-auto">
                <label class="form-label">Sampai</label>
                <input type="date" class="form-control form-control-sm" name="to" value="{!! $filter_to !!}">
            </div>
            <div class="col-sm-auto">
                <label class="form-label">Router</label>
                <select class="form-select form-select-sm" name="router_id">
                    <option value="">Semua Router</option>
                    @foreach ($all_routers as $r)
                    <option value="{!! $r['id'] !!}" {!! $filter_router==$r['id']?'selected':'' !!}>{{ $r['name'] }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-sm-auto">
                <label class="form-label">Profil</label>
                <select class="form-select form-select-sm" name="profile_id">
                    <option value="">Semua Profil</option>
                    @foreach ($profiles as $p)
                    <option value="{!! $p['id'] !!}" {!! $filter_profile==$p['id']?'selected':'' !!}>{{ $p['name'] }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-sm-auto">
                <button type="submit" class="btn btn-primary btn-sm">Filter</button>
                <a href="{{ route('reports.sales') }}" class="btn btn-outline-secondary btn-sm">Reset</a>
            </div>
        </form>
    </div>
</div>

<!-- Summary Cards -->
<div class="row g-3 mb-4">
    @foreach ([
        ['green', 'bi-piggy-bank', format_price((float) $summary['net']), 'Pendapatan Bersih'],
        ['blue', 'bi-cash-stack', format_price((float) $summary['revenue']), 'Pendapatan Kotor'],
        ['orange', 'bi-shop', format_price($summary['revenue'] - $summary['net']), 'Bagian Reseller'],
        ['red', 'bi-ticket-perforated', number_format($summary['cnt']), 'Voucher Terjual'],
    ] as [$color, $icon, $value, $label])
    <div class="col-6 col-md-3">
        <div class="stat-card {{ $color }} h-100">
            <div class="stat-icon"><i class="bi {{ $icon }}"></i></div>
            <div class="stat-value" style="font-size:1.3rem;">{{ $value }}</div>
            <div class="stat-label">{{ $label }}</div>
        </div>
    </div>
    @endforeach
</div>

<!-- Chart -->
<div class="card mb-4">
    <div class="card-header"><h5 class="card-title"><i class="bi bi-bar-chart"></i> Penjualan per Hari</h5></div>
    <div class="card-body"><canvas id="salesChart" height="120"></canvas></div>
</div>

<!-- Profile Breakdown & Detail -->
<div class="row g-4 mb-4">
    <div class="col-12 col-lg-5 d-flex flex-column gap-3">
        <h5 class="fw-bold mb-0 text-dark" style="font-size: 1.1rem;"><i class="bi bi-pie-chart text-primary me-1"></i> Bersih per Reseller / Profil</h5>
        
        @if (empty($by_profile))
        <div class="card"><div class="card-body text-center text-muted py-4">Belum ada data penjualan</div></div>
        @else
        @php // Group by router
        $profiles_by_router = [];
        foreach ($by_profile as $bp) {
            $rname = $bp['router_name'] ?: 'Tanpa Router';
            $profiles_by_router[$rname][] = $bp;
        }

        foreach ($profiles_by_router as $router_name => $router_profiles): 
            $max_rev = 0;
            foreach ($router_profiles as $p) { if ($p['net'] > $max_rev) $max_rev = $p['net']; }; @endphp
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white border-bottom py-2">
                <h6 class="card-title mb-0" style="font-size:0.85rem; font-weight:700; color:var(--blue);">
                    <i class="bi bi-router"></i> {{ $router_name }}
                </h6>
            </div>
            <div class="card-body p-3">
                @php $count = count($router_profiles);
                foreach ($router_profiles as $i => $p): 
                    $pct = $max_rev > 0 ? ($p['net'] / $max_rev) * 100 : 0;
                    $is_last = ($i === $count - 1); @endphp
                <div class="{!! $is_last ? '' : 'mb-3' !!}">
                    <div class="d-flex justify-content-between mb-1" style="font-size:0.82rem;">
                        <a href="{{ route('reports.sales', ['profile_id' => $p['profile_id'], 'router_id' => $filter_router ?: null, 'from' => $filter_from, 'to' => $filter_to]) }}" class="fw-bold text-decoration-none">
                            {{ $p['profile_name'] ?: 'Tanpa Profil' }}
                        </a>
                        <div class="fw-bold" style="color:var(--orange);">
                            {!! format_price((float)$p['net']) !!}
                            <span class="text-muted fw-normal ms-1">({!! number_format($p['cnt']) !!} vcr)</span>
                        </div>
                    </div>
                    <div class="text-muted mb-1" style="font-size:0.75rem;">Kotor {{ format_price((float) $p['revenue']) }} − reseller {{ format_price($p['revenue'] - $p['net']) }}</div>
                    <div class="progress" style="height: 10px; border-radius: 5px; background-color: var(--bs-gray-200);">
                        <div class="progress-bar bg-primary" role="progressbar" style="width: {!! $pct !!}%; border-radius: 5px;"></div>
                    </div>
                </div>
                @endforeach
            </div>
        </div>
        @endforeach
        @endif
    </div>
    
    <div class="col-12 col-lg-7">
        <div class="card table-card h-100">
    <div class="table-toolbar">
        <span class="fw-600">Detail Transaksi</span>
        <small class="text-muted">(maks. 500 baris)</small>
    </div>
    <div class="table-responsive">
        <table class="table" id="data-table">
            <thead><tr>
                <th>Waktu</th><th>Username Voucher</th><th>Profil</th><th>Router</th><th>Kotor</th><th>Reseller</th><th>Bersih</th><th>Oleh</th><th class="text-end">Aksi</th>
            </tr></thead>
            <tbody>
            @if (empty($details))
            <tr><td colspan="9" class="text-center text-muted py-4">Tidak ada data</td></tr>
            @else
            @foreach ($details as $d)
            <tr>
                <td style="font-size:.78rem;">{!! date('d/m/Y H:i', strtotime($d['sold_at'])) !!}</td>
                <td class="font-mono fw-600">{{ $d['voucher_username'] }}</td>
                <td>{{ $d['profile_name'] ?? '-' }}</td>
                <td>{{ $d['router_name'] ?? 'Semua' }}</td>
                @php($share = $d['price'] * $d['reseller_percent'] / 100)
                <td>{{ format_price((float) $d['price']) }}</td>
                <td class="text-muted">{{ format_price($share) }}</td>
                <td class="fw-600 text-success">{{ format_price($d['price'] - $share) }}</td>
                <td class="text-muted">{{ $d['sold_by_name'] ?? '-' }}</td>
                <td class="text-end">
                    @can('manage-settings')<form method="POST" action="{{ route('reports.sales.destroy', $d['id']) }}" class="d-inline">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger" data-confirm="Hapus data penjualan ini secara permanen?" title="Hapus"><i class="bi bi-trash"></i></button></form>@endcan
                </td>
            </tr>
            @endforeach
            @endif
            </tbody>
        </table>
    </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
<script>
(function() {
const bd = {!! json_encode($by_day) !!};
const labels = bd.map(d => {
    const dt = new Date(d.day);
    return dt.toLocaleDateString('id-ID', { day:'numeric', month:'short' });
});
const cnts = bd.map(d => parseInt(d.cnt));
const revs = bd.map(d => parseFloat(d.net));

const canvas = document.getElementById('salesChart');
if (!canvas) return;
const ctxg = canvas.getContext('2d');

// Gradients
const revGrad = ctxg.createLinearGradient(0, 0, 0, 400);
revGrad.addColorStop(0, 'rgba(198,40,40,0.3)');
revGrad.addColorStop(1, 'rgba(198,40,40,0)');

const barGrad = ctxg.createLinearGradient(0, 0, 0, 400);
barGrad.addColorStop(0, 'rgba(21,101,192,0.95)');
barGrad.addColorStop(1, 'rgba(21,101,192,0.3)');

const isDark = document.documentElement.getAttribute('data-bs-theme') === 'dark';
const gridColor  = isDark ? 'rgba(255,255,255,0.06)' : 'rgba(0,0,0,0.05)';
const tickColor  = isDark ? '#adb5bd' : '#6c757d';
const labelColor = isDark ? '#dee2e6' : '#343a40';

new Chart(ctxg, {
    type: 'bar',
    data: {
        labels,
        datasets: [
            {
                label: 'Voucher Terjual',
                data: cnts,
                backgroundColor: barGrad,
                borderColor: 'rgba(0,0,0,0)',
                borderRadius: { topLeft: 8, topRight: 8 },
                borderSkipped: false,
                yAxisID: 'y',
                order: 2,
            },
            {
                label: 'Pendapatan bersih (Rp)',
                data: revs,
                type: 'line',
                borderColor: '#C62828',
                backgroundColor: revGrad,
                borderWidth: 2.5,
                pointBackgroundColor: '#fff',
                pointBorderColor: '#C62828',
                pointBorderWidth: 2,
                pointRadius: 5,
                pointHoverRadius: 8,
                tension: 0.45,
                fill: true,
                yAxisID: 'y2',
                order: 1,
            }
        ],
    },
    options: {
        responsive: true,
        interaction: { mode: 'index', intersect: false },
        animation: { duration: 900, easing: 'easeInOutQuart' },
        plugins: {
            legend: {
                position: 'top',
                labels: {
                    font: { family: 'Inter, sans-serif', size: 12, weight: '600' },
                    color: labelColor,
                    usePointStyle: true,
                    pointStyleWidth: 10,
                    padding: 20,
                }
            },
            tooltip: {
                backgroundColor: isDark ? '#1e2330' : '#fff',
                titleColor:  isDark ? '#dee2e6' : '#212529',
                bodyColor:   isDark ? '#adb5bd' : '#495057',
                borderColor: isDark ? 'rgba(255,255,255,.1)' : 'rgba(0,0,0,.1)',
                borderWidth: 1,
                padding: 12,
                cornerRadius: 10,
                boxPadding: 4,
                titleFont: { size: 12, weight: '700' },
                bodyFont:  { size: 12 },
                callbacks: {
                    label: function(ctx) {
                        if (ctx.dataset.label.includes('Pendapatan')) {
                            return ' Pendapatan: Rp ' + parseInt(ctx.parsed.y).toLocaleString('id-ID');
                        }
                        return ' Terjual: ' + ctx.parsed.y + ' voucher';
                    }
                }
            }
        },
        scales: {
            x: {
                grid: { display: false },
                ticks: { color: tickColor, font: { size: 11 } },
                border: { display: false },
            },
            y: {
                beginAtZero: true,
                ticks: { precision: 0, color: tickColor, font: { size: 11 } },
                grid: { color: gridColor },
                border: { display: false },
            },
            y2: {
                beginAtZero: true,
                position: 'right',
                grid: { display: false },
                border: { display: false },
                ticks: {
                    color: '#C62828',
                    font: { size: 11 },
                    callback: v => 'Rp ' + (v >= 1000000 ? (v/1000000).toFixed(1)+'jt' : (v >= 1000 ? (v/1000).toFixed(0)+'rb' : v))
                },
            },
        },
    },
});
})();
</script>

@can('manage-settings')
<!-- Modal mulai dari 0 -->
<div class="modal fade" id="startZeroModal" tabindex="-1" aria-labelledby="startZeroLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="POST" action="{{ route('reports.sales.start-zero') }}">
            @csrf
            <div class="modal-header">
                <h5 class="modal-title" id="startZeroLabel">Hitung pendapatan mulai dari 0</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body">
                <ul class="ps-3">
                    <li>Pendapatan, tagihan, dan tekor reseller di cabang yang dipilih dihitung dari 0. Cabang lain tidak berubah.</li>
                    <li>Hanya voucher yang <strong>dibuat setelahnya</strong> yang dihitung. Voucher lama tetap bisa dipakai pembeli, tetapi tidak masuk pendapatan dan tagihan.</li>
                    <li>Voucher, data penjualan, dan riwayat penagihan <strong>tidak dihapus</strong>.</li>
                    <li>Salah tanggal? Buka lagi tombol ini dan pilih tanggal yang benar.</li>
                </ul>
                <label class="form-label fw-semibold" for="startZeroRouter">Cabang</label>
                <select class="form-select mb-3" id="startZeroRouter" name="router_id" required>
                    <option value="">— Pilih Cabang —</option>
                    @foreach ($all_routers as $r)
                    <option value="{{ $r['id'] }}">{{ $r['name'] }}</option>
                    @endforeach
                </select>
                <label class="form-label fw-semibold" for="startZeroDate">Mulai tanggal</label>
                <input type="date" class="form-control" id="startZeroDate" name="mulai" value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}" required>
                <div class="form-text">Hari ini = mulai saat tombol ditekan. Tanggal lain = mulai jam 00:00.</div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-danger">Mulai dari 0</button>
            </div>
        </form>
    </div>
</div>
@endcan
@endsection
