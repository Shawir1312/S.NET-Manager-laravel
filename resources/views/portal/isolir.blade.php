@extends('portal.layout')
@section('title', 'Tagihan Internet Belum Dibayar')
@section('header')
<header class="hdr">
    <img src="{{ asset('snet/logo-small.webp') }}" alt="S.NET" class="h-logo">
    <div style="flex:1;min-width:0"><div class="h-n">Tagihan Internet Belum Dibayar</div><div class="h-id">{{ config('snet.company') }}</div></div>
</header>
@endsection
@section('content')
{{-- Halaman ini dibuka lewat http (pengalihan MikroTik); login tetap harus terenkripsi bila servernya https. --}}
@php($login = str_starts_with(config('app.url'), 'https://') ? secure_url(route('portal.login', absolute: false)) : route('portal.login'))
{{-- Pelanggan yang dikenali dan sudah lunas tidak ditagih lagi. --}}
@php($unpaid = ! $customer || $bills)
<div class="card">
    <div class="cb" style="text-align:center">
        <div style="font-size:3rem">⚠️</div>
        <div style="font-weight:800;font-size:1.1rem;color:var(--red);margin:6px 0">{{ $unpaid ? 'Tagihan internet Anda belum dibayar' : 'Layanan internet dinonaktifkan sementara' }}</div>
        @if ($customer)
            <div style="font-size:.85rem">Halo <strong>{{ \Illuminate\Support\Str::before($customer->full_name.' ', ' ') }}</strong>, internet dinonaktifkan sementara. {{ $unpaid ? 'Silakan selesaikan tagihan berikut. Internet aktif kembali otomatis setelah pembayaran diterima.' : 'Tagihan Anda sudah lunas. Hubungi admin S.NET bila internet belum aktif kembali.' }}</div>
        @else
            <div style="font-size:.85rem">Internet dinonaktifkan sementara. Silakan masuk ke <a href="{{ $login }}">Portal Pelanggan</a> untuk melihat dan membayar tagihan.</div>
        @endif
    </div>
</div>
@if ($customer)
    @include('portal._pay', ['payUrl' => route('isolir.pay'), 'statusUrl' => null])
@endif
@if ($unpaid)
<div id="isolirPopup" class="mo" role="alertdialog" aria-modal="true" aria-labelledby="isolirPopupTitle">
    <div class="card" style="max-width:340px;margin:0"><div class="cb" style="text-align:center">
        <div style="font-size:2.6rem">⚠️</div>
        <div id="isolirPopupTitle" style="font-weight:800;font-size:1.05rem;color:var(--red);margin:6px 0">Tagihan internet belum dibayar</div>
        <div style="font-size:.85rem;margin-bottom:14px">Internet Anda dinonaktifkan sementara. Segera bayar tagihan agar internet aktif kembali.</div>
        @unless ($customer)<a href="{{ $login }}" class="btn btn-d btn-full" style="margin-bottom:8px">Bayar Sekarang</a>@endunless
        <button type="button" id="isolirPopupClose" class="btn btn-full {{ $customer ? 'btn-d' : 'btn-o' }}">{{ $customer ? 'Lihat Tagihan' : 'Tutup' }}</button>
    </div></div>
</div>
@push('scripts')
<script>
(function () {
    const popup = document.getElementById('isolirPopup');
    const pay = document.getElementById('payResult');
    // Jangan menutupi kode bayar / QRIS saat pelanggan sedang membayar.
    const paying = () => (pay && pay.innerHTML.trim() !== '') || !!window.snap;
    const show = () => { if (!paying()) popup.style.display = 'flex'; };
    document.getElementById('isolirPopupClose').addEventListener('click', () => { popup.style.display = 'none'; });
    show();
    setInterval(show, 60000);
})();
</script>
@endpush
@endif
@endsection
