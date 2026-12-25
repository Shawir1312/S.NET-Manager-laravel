@extends('portal.layout')
@section('title', 'Cek Kecepatan')
@section('header')
<header class="hdr">
    <img src="{{ asset('snet/logo-small.webp') }}" alt="S.NET" class="h-logo">
    <div style="flex:1;min-width:0"><div class="h-n">Cek Kecepatan Internet</div><div class="h-id">Ukur download, upload &amp; ping dari HP Anda</div></div>
</header>
@endsection
@section('content')
<div class="card">
    <div class="ch"><div class="ct">⚡ Cek Kecepatan</div></div>
    <div class="cb">
        <div class="alert ainf">Sambungkan HP ke <strong>WiFi rumah</strong> (matikan data seluler), berdiri dekat modem, dan hentikan video atau unduhan lain. Tes ±20 detik dan bisa memakai lebih dari 100 MB.</div>
        <div class="live-speed-grid">
            <div class="speed-card speed-card-dl"><div class="speed-card-header">⬇️ Download</div><div class="speed-val-box"><span class="speed-num" id="dl">–</span> <span class="speed-unit">Mbps</span></div></div>
            <div class="speed-card speed-card-ul"><div class="speed-card-header">⬆️ Upload</div><div class="speed-val-box"><span class="speed-num" id="ul">–</span> <span class="speed-unit">Mbps</span></div></div>
        </div>
        <p class="fhint" id="state" role="status" style="margin:12px 0;text-align:center">Tekan Mulai untuk mengukur.</p>
        <button type="button" class="btn btn-p btn-full" id="start">▶️ Mulai</button>
        <div class="fhint" style="margin-top:12px">Diukur ke server Cloudflare, jadi angkanya bisa berbeda dari aplikasi speedtest lain. Hasil lewat WiFi bisa lebih rendah dari kecepatan paket karena jarak ke modem dan jumlah perangkat yang memakai.</div>
    </div>
</div>
@endsection
@push('scripts')
<script>
// Diukur langsung dari HP ke Cloudflare supaya server S.NET tidak ikut terbebani.
const HOST = 'https://speed.cloudflare.com', SECONDS = 8, WARMUP = 1.5;
const $ = id => document.getElementById(id);
const mbps = v => v >= 100 ? v.toFixed(0) : v.toFixed(1);

async function ping() {
    const times = [];
    for (let i = 0; i < 6; i++) {
        const t = performance.now();
        await (await fetch(`${HOST}/__down?bytes=0`, { cache: 'no-store' })).text();
        times.push(performance.now() - t);
    }
    return Math.round(Math.min(...times.slice(1))); // yang pertama termasuk membuka koneksi
}

/** Jalankan beberapa koneksi selama SECONDS; detik awal (kecepatan masih naik) tidak dihitung. */
async function measure(el, worker) {
    const stop = new AbortController(), begin = performance.now();
    let bytes = 0, from = null, last = begin;
    const add = n => {
        last = performance.now();
        if (from === null && last - begin >= WARMUP * 1000) { from = { at: last, bytes }; }
        bytes += n;
    };
    const speed = () => {
        const base = from && last - from.at > 500 ? from : { at: begin, bytes: 0 };
        return last > base.at ? (bytes - base.bytes) * 8 / (last - base.at) / 1000 : 0;
    };
    const timer = setTimeout(() => stop.abort(), SECONDS * 1000), tick = setInterval(() => { el.textContent = mbps(speed()); }, 250);
    await Promise.all([1, 2, 3, 4].map(async () => {
        try { while (!stop.signal.aborted) await worker(add, stop.signal); } catch { /* waktu habis atau koneksi putus: pakai yang sudah terukur */ }
    }));
    clearTimeout(timer); clearInterval(tick);
    if (!bytes) throw new Error('Tidak ada data');
    el.textContent = mbps(speed());
}

async function download(add, signal) {
    const res = await fetch(`${HOST}/__down?bytes=25000000`, { cache: 'no-store', signal });
    if (!res.ok) throw new Error(res.status);
    const reader = res.body.getReader();
    for (let r; !(r = await reader.read()).done;) add(r.value.length);
}

const payload = new Blob([new Uint8Array(5000000)]);
function upload(add, signal) {
    return new Promise((done, fail) => {
        const xhr = new XMLHttpRequest();
        let seen = 0;
        xhr.upload.onprogress = e => { add(e.loaded - seen); seen = e.loaded; };
        xhr.onload = () => xhr.status === 200 ? done() : fail(new Error(xhr.status));
        xhr.onerror = xhr.onabort = () => fail(new Error('putus'));
        signal.addEventListener('abort', () => xhr.abort());
        xhr.open('POST', `${HOST}/__up`);
        xhr.send(payload);
    });
}

$('start').addEventListener('click', async () => {
    $('start').disabled = true;
    $('dl').textContent = $('ul').textContent = '–';
    try {
        $('state').textContent = 'Mengukur ping…';
        const ms = await ping();
        $('state').textContent = 'Mengukur download…';
        await measure($('dl'), download);
        $('state').textContent = 'Mengukur upload…';
        await measure($('ul'), upload);
        $('state').textContent = `Selesai. Download ${$('dl').textContent} Mbps, upload ${$('ul').textContent} Mbps, ping ${ms} ms.`;
    } catch {
        $('state').textContent = '⚠️ Tes gagal. Pastikan internet tersambung, lalu coba lagi.';
    }
    $('start').textContent = '🔄 Ulangi';
    $('start').disabled = false;
});
</script>
@endpush
