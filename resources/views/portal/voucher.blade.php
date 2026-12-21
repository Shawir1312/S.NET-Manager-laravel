@extends('portal.layout')
@section('title', 'Cek Voucher')
@section('header')
<header class="hdr">
    <img src="{{ asset('snet/logo-small.webp') }}" alt="S.NET" class="h-logo">
    <div style="flex:1;min-width:0"><div class="h-n">Voucher Hotspot</div><div class="h-id">Cek status &amp; masa aktif voucher</div></div>
</header>
@endsection
@section('content')
<div class="card">
    <div class="ch"><div class="ct">🎫 Cek Voucher</div></div>
    <div class="cb">
        <form method="GET" action="{{ route('voucher.check') }}" style="display:flex;gap:8px">
            <input class="fc" name="code" value="{{ request('code') }}" placeholder="Kode voucher" required style="font-family:'JetBrains Mono',monospace">
            <button class="btn btn-p">Cek</button>
        </form>
        @if (request()->filled('code'))
            @if ($voucher)
                <table class="info-table" style="margin-top:12px">
                    <tr><td style="color:var(--g400)">Kode</td><td><span class="code">{{ $voucher->username }}</span></td></tr>
                    <tr><td style="color:var(--g400)">Paket</td><td>{{ $voucher->profile->display_name ?: $voucher->profile->name }}</td></tr>
                    <tr><td style="color:var(--g400)">Status</td><td><span class="bdg {{ $voucher->status === 'active' ? 'bon' : ($voucher->status === 'expired' ? 'boff' : '') }}">{{ ['unused' => 'Belum dipakai', 'active' => 'Aktif', 'expired' => 'Habis'][$voucher->status] ?? $voucher->status }}</span></td></tr>
                    <tr><td style="color:var(--g400)">Berlaku s/d</td><td>{{ $voucher->expired_at?->format('d M Y H:i') ?? '-' }}</td></tr>
                    @if ($remaining !== null)<tr><td style="color:var(--g400)">Sisa waktu</td><td>{{ \Carbon\CarbonInterval::seconds($remaining)->cascade()->forHumans(short: true) }}</td></tr>@endif
                </table>
            @else
                <div class="alert awrn" style="margin-top:12px">⚠️ Voucher tidak ditemukan.</div>
            @endif
        @endif
    </div>
</div>
@endsection
