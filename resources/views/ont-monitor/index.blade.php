@extends('layouts.app')
@section('title', 'Monitor ONT')
@section('page-header')
@endsection
@section('content')
@include('partials.errors')
@if ($servers->isEmpty())
    <div class="alert alert-warning py-3">
        <h5 class="alert-heading"><i class="bi bi-exclamation-triangle me-2"></i>Belum ada server GenieACS</h5>
        <p class="mb-0">Tambahkan server GenieACS tiap cabang di menu <strong>Administrasi &gt; Config GenieACS</strong>.</p>
    </div>
@else
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div class="small text-body-secondary" id="omLive" role="status"><i class="bi bi-broadcast me-1"></i>Menghubungi ACS…</div>
    <div class="d-flex gap-2">
        @can('configure-ont')<button type="button" class="btn btn-sm btn-outline-danger d-none" id="omCloseAll"><i class="bi bi-x-circle me-1"></i>Tutup semua remote (<span></span>)</button>@endcan
        @can('manage-settings')<a href="{{ route('settings.genieacs.edit') }}" class="btn btn-sm btn-outline-secondary"><i class="bi bi-gear me-1"></i>Config ACS</a>@endcan
    </div>
</div>
<div id="omErrors"></div>
<div class="om-stats" id="omStats" role="group" aria-label="Saring menurut status"></div>
<div class="om-tools">
    <input type="search" id="omSearch" class="form-control om-search" value="{{ $search }}" placeholder="Cari nama, serial, SSID, IP, atau akun PPPoE" aria-label="Cari ONT">
    <div class="om-branches" id="omBranches" role="group" aria-label="Saring menurut cabang"></div>
</div>
<div class="om-list" id="omList"></div>
@endif
@endsection

@if ($servers->isNotEmpty())
@push('scripts')
<script>
(function () {
    const STATUS_URL = @json(route('ont-monitor.status')), CLOSE_ALL_URL = @json(route('ont-monitor.remote.close-all'));
    const CAN_CONFIGURE = @json(Gate::allows('configure-ont'));
    const CSRF = document.querySelector('meta[name="csrf-token"]').content;
    const $ = id => document.getElementById(id), e = escHtml;
    const list = $('omList'), search = $('omSearch');
    let data = @json($initial), skew = 0, filter = 'all', branch = {{ $branch }}, live = false, updatedAt = 0, busy = false;
    const open = new Set(), items = new Map(), working = new Set(), clients = new Map();

    const WEAK = -25, BAD = -27; // dBm, batas yang sama dengan sebelumnya
    const signal = d => d.rx === null ? 'none' : d.rx < BAD ? 'bad' : d.rx < WEAK ? 'weak' : 'good';
    const LABEL = { bad: 'Buruk', weak: 'Lemah', good: 'Bagus', none: 'Tidak ada data' };
    const isWeak = d => d.online && ['bad', 'weak'].includes(signal(d));
    const FILTERS = { all: ['Semua ONT', () => true, ''], on: ['Online', d => d.online, 'om-good'], off: ['Offline', d => !d.online, 'om-bad'], weak: ['Sinyal lemah', isWeak, 'om-weak'] };
    const now = () => Date.now() + skew;
    const dbm = v => v === null ? '-' : v.toFixed(1) + ' dBm';
    const clock = iso => new Date(iso).toLocaleString('id-ID', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });

    function ago(iso) {
        if (!iso) return 'Belum pernah';
        const m = Math.max(0, (now() - Date.parse(iso)) / 60000);
        return m < 1 ? 'Baru saja' : m < 60 ? Math.floor(m) + ' menit lalu' : m < 1440 ? Math.floor(m / 60) + ' jam lalu' : Math.floor(m / 1440) + ' hari lalu';
    }
    function remaining(d) {
        const s = d.remote ? Math.floor((Date.parse(d.remote.expires_at) - now()) / 1000) : 0;
        return s > 0 ? String(Math.floor(s / 60)).padStart(2, '0') + ':' + String(s % 60).padStart(2, '0') : null;
    }
    // Yang bermasalah di atas: baru mati → lama mati → sinyal terburuk → normal menurut nama.
    const rank = d => !d.online ? 0 : signal(d) === 'bad' ? 1 : signal(d) === 'weak' ? 2 : 3;
    const compare = (a, b) => rank(a) - rank(b)
        || (rank(a) === 0 ? (Date.parse(b.last_inform) || 0) - (Date.parse(a.last_inform) || 0) : rank(a) < 3 ? a.rx - b.rx : 0)
        || a.name.localeCompare(b.name, 'id', { numeric: true }) || a.id - b.id;
    const haystack = d => [d.name, d.sn, d.model, d.ip, d.ssid_24, d.ssid_5g, d.server, ...d.tags, d.customer?.name, d.customer?.username, d.customer?.router].filter(Boolean).join(' ').toLowerCase();

    function remoteButton(d) {
        if (!CAN_CONFIGURE) return '';
        if (remaining(d)) return `<a href="${e(d.remote.url)}" target="_blank" rel="noopener" class="btn btn-sm btn-success font-monospace" title="Buka halaman ONT"><span data-rem="${d.id}">${remaining(d)}</span></a>`;
        const why = !d.online ? 'ONT sedang offline' : !d.ip ? 'IP ONT belum diketahui' : '';
        return `<button type="button" class="btn btn-sm btn-outline-secondary" data-act="remote" title="${why || 'Buka halaman ONT selama 15 menit'}" ${why || working.has(d.id) ? 'disabled' : ''}>${working.has(d.id) ? '<span class="spinner-border spinner-border-sm"></span>' : '<i class="bi bi-plug"></i>'}<span class="om-wide ms-1">Remote</span></button>`;
    }
    // Perangkat menurut LAN Host modem; dibaca saat diminta, bukan tiap 20 detik, agar modem tidak dibebani.
    function clientList(d) {
        const c = clients.get(d.id);
        if (!c) return '';
        if (c.busy) return `<p class="om-clients small mb-0" role="status"><span class="spinner-border spinner-border-sm me-2"></span>${e(c.busy)}</p>`;
        const error = c.error ? `<div class="alert alert-warning py-2 small mb-2" role="alert">${e(c.error)}</div>` : '';
        if (!c.rows) return `<div class="om-clients">${error}</div>`;
        const online = c.rows.filter(r => r.active !== false).length;
        return `<div class="om-clients">${error}<p class="om-sub mb-1">${online} perangkat tersambung menurut LAN Host, dibaca pukul ${c.at}${c.canBlock ? '' : '. Modem ini belum mendukung blokir dari aplikasi'}</p>
            ${c.rows.map(r => `<div class="om-client"><div><strong>${e(r.name || 'Tanpa nama')}</strong>${r.blocked ? ' <span class="badge text-bg-danger">Diblokir</span>' : r.active === false ? ' <span class="badge text-bg-secondary">Terputus</span>' : ''}
                <p class="om-sub mb-0"><span class="font-monospace">${e(r.mac)}</span>${r.ip ? ' · ' + e(r.ip) : ''}${r.via ? ' · ' + e(r.via) : ''}</p></div>
                ${CAN_CONFIGURE && c.canBlock ? `<button type="button" class="btn btn-sm ${r.blocked ? 'btn-outline-success' : 'btn-outline-danger'}" data-act="block" data-mac="${e(r.mac)}" data-block="${r.blocked ? 0 : 1}" aria-label="${r.blocked ? 'Buka blokir' : 'Blokir'} ${e(r.name || r.mac)}">${r.blocked ? 'Buka blokir' : 'Blokir'}</button>` : ''}</div>`).join('')
                || '<p class="small mb-0">Tidak ada perangkat di LAN Host. Pada modem mode bridge atau hotspot, IP dibagikan MikroTik sehingga perangkatnya tidak tercatat di modem.</p>'}</div>`;
    }
    async function loadClients(d, busy, url, options) {
        const old = clients.get(d.id);
        if (old?.busy) return;
        clients.set(d.id, { ...old, busy, error: null }); render();
        try {
            const res = await (await fetch(url, { ...options, headers: { 'X-CSRF-TOKEN': CSRF, Accept: 'application/json', 'Content-Type': 'application/json' } })).json();
            if (!res.success) throw new Error(res.message);
            clients.set(d.id, { rows: res.clients, canBlock: res.can_block, at: new Date().toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' }) });
        } catch (err) { clients.set(d.id, { ...old, busy: null, error: err instanceof SyntaxError ? 'Server terlalu lama menjawab. Baca ulang untuk melihat keadaan terakhir.' : err.message }); }
        render();
    }
    function detail(d) {
        const c = d.customer, facts = [
            ['Cabang', e(d.server)], ['Pelanggan', c ? `<a href="${e(c.url)}">${e(c.name)}</a>${c.status !== 'active' ? ' <span class="badge text-bg-warning">' + (c.status === 'isolated' ? 'Isolir' : 'Nonaktif') + '</span>' : ''}` : 'Belum terhubung'],
            ['Akun PPPoE', c && e(c.username)], ['Router', c && c.router && e(c.router)],
            ['Sinyal terima (RX)', `<span class="${d.rx === null ? '' : 'om-' + signal(d)}">${dbm(d.rx)}</span>`], ['Sinyal kirim (TX)', dbm(d.tx)],
            ['Alamat IP', `<span class="font-monospace">${e(d.ip || '-')}</span>`], ['Serial', `<span class="font-monospace">${e(d.sn)}</span>`],
            ['WiFi 2.4 GHz', e(d.ssid_24 || '-')], ['WiFi 5 GHz', e(d.ssid_5g || '-')], ['Model', e(d.model || '-')],
            ['Versi software', e(d.software || '-')], ['Versi hardware', e(d.hardware || '-')], ['Lapor terakhir', d.last_inform ? clock(d.last_inform) : 'Belum pernah'],
            ['Tag ACS', d.tags.length > 0 && e(d.tags.join(', '))],
        ].filter(f => f[1]);
        return `<div class="om-detail" id="om-d${d.id}"><dl>${facts.map(([k, v]) => `<div><dt>${k}</dt><dd>${v}</dd></div>`).join('')}</dl>
            <a href="${e(d.url)}" class="btn btn-sm btn-primary"><i class="bi bi-sliders me-1"></i>Detail dan config</a>
            <button type="button" class="btn btn-sm btn-outline-secondary ms-1" data-act="clients" ${d.online && !clients.get(d.id)?.busy ? '' : 'disabled'}><i class="bi bi-phone me-1"></i>${clients.get(d.id)?.rows ? 'Baca ulang client' : 'Lihat client'}</button>
            ${CAN_CONFIGURE && remaining(d) ? '<button type="button" class="btn btn-sm btn-outline-danger ms-1" data-act="close-remote">Tutup remote</button>' : ''}${clientList(d)}</div>`;
    }
    function html(d) {
        const s = signal(d), shown = open.has(d.id);
        return `<div class="om-row"><span class="om-dot ${d.online ? 'on' : ''}" role="img" aria-label="${d.online ? 'Online' : 'Offline'}"></span>
            <div><button type="button" class="om-name" data-act="toggle" aria-expanded="${shown}" title="${e(d.name)}">${e(d.name)}</button><p class="om-sub">${d.online ? '' : `<span class="om-bad">Offline</span><span class="om-narrow"> ${ago(d.last_inform)}</span> · `}${data.servers.length > 1 ? e(d.server) + ' · ' : ''}${e(d.model || 'ONT')}</p></div>
            <div class="om-wide"><p class="font-monospace small">${e(d.sn)}</p><p class="om-sub">${e(d.ip || 'Belum ada IP')}</p></div>
            <div><p class="${d.online && s !== 'none' ? 'om-' + s : 'om-sub'}">${d.online ? LABEL[s] : 'Terakhir'}</p><p class="om-sub">${dbm(d.rx)}</p></div>
            <p class="om-sub om-wide">${ago(d.last_inform)}</p>
            <div class="text-end">${remoteButton(d)}</div></div>${shown ? detail(d) : ''}`;
    }

    function render() {
        const inBranch = data.devices.filter(d => !branch || d.server_id === branch), q = search.value.toLowerCase().trim();
        $('omStats').innerHTML = Object.entries(FILTERS).map(([k, [label, fn, cls]]) => {
            const n = inBranch.filter(fn).length;
            return `<button type="button" class="om-stat" data-filter="${k}" aria-pressed="${filter === k}"><b class="${n ? cls : ''}">${n}</b><span>${label}</span></button>`;
        }).join('');
        $('omBranches').innerHTML = data.servers.length < 2 ? '' : [{ id: 0, name: 'Semua cabang' }, ...data.servers].map(s => {
            const all = data.devices.filter(d => !s.id || d.server_id === s.id);
            return `<button type="button" class="om-branch" data-branch="${s.id}" aria-pressed="${branch === s.id}">${e(s.name)}<small>${all.filter(d => d.online).length}/${all.length}</small></button>`;
        }).join('');
        $('omErrors').innerHTML = data.servers.filter(s => s.error).map(s => `<div class="alert alert-warning py-2 small mb-3"><strong>${e(s.name)} tidak terjangkau.</strong> Data cabang ini adalah data terakhir yang diterima. ${e(s.error)}</div>`).join('');
        const remotes = data.devices.filter(remaining).length, closeAll = $('omCloseAll');
        if (closeAll) { closeAll.classList.toggle('d-none', !remotes); closeAll.querySelector('span').textContent = remotes; }

        const rows = inBranch.filter(d => FILTERS[filter][1](d) && haystack(d).includes(q)).sort(compare);
        const seen = new Set(rows.map(d => d.id));
        items.forEach((it, id) => { if (!seen.has(id)) { it.el.remove(); items.delete(id); } });
        list.querySelector('.om-empty')?.remove();
        // Hanya baris yang berubah yang ditulis ulang, agar fokus & klik tidak terganggu tiap pembaruan.
        rows.forEach((d, i) => {
            let it = items.get(d.id);
            if (!it) { it = { el: document.createElement('div'), html: '' }; it.el.dataset.id = d.id; items.set(d.id, it); }
            const h = html(d), key = h.replace(/(data-rem="\d+">)[\d:]+/g, '$1');
            if (it.html !== key) {
                const focused = it.el.contains(document.activeElement) ? document.activeElement.dataset.act : null;
                it.el.className = 'om-item' + (open.has(d.id) ? ' open' : ''); it.el.innerHTML = h; it.html = key;
                if (focused) it.el.querySelector(`[data-act="${focused}"]`)?.focus();
            }
            if (list.children[i] !== it.el) list.insertBefore(it.el, list.children[i] || null);
        });
        if (!rows.length) list.insertAdjacentHTML('beforeend', `<p class="om-empty text-center text-body-secondary py-5 mb-0">${data.devices.length ? 'Tidak ada ONT yang cocok dengan saringan ini.' : 'Belum ada ONT. Daftar terisi sendiri setelah ONT melapor ke ACS.'}</p>`);
        heartbeat();
    }
    function heartbeat() {
        if (!updatedAt) return;
        const s = Math.round((Date.now() - updatedAt) / 1000);
        $('omLive').innerHTML = live ? `<i class="bi bi-broadcast text-success me-1"></i>Langsung, diperbarui ${s < 3 ? 'baru saja' : s + ' detik lalu'}`
            : '<i class="bi bi-wifi-off text-danger me-1"></i>Koneksi ke server terputus, mencoba lagi…';
    }

    const request = (url, method = 'GET') => fetch(url, { method, headers: { 'X-CSRF-TOKEN': CSRF, Accept: 'application/json' } });
    async function refresh() {
        if (busy || document.hidden) return;
        busy = true;
        try {
            const res = await request(STATUS_URL);
            if (res.status === 401 || res.status === 419) return location.reload();
            if (!res.ok) throw new Error(res.status);
            data = await res.json();
            skew = Date.parse(data.now) - Date.now(); live = true; updatedAt = Date.now();
        } catch (err) { live = false; updatedAt ||= Date.now(); }
        busy = false;
        render();
    }
    // Langsung tampil; pembaruan 20 detik berikutnya mengambil data yang sama dari server.
    function setRemote(id, remote) { const row = data.devices.find(x => x.id === id); if (row) row.remote = remote; }
    async function startRemote(d) {
        const tab = window.open('', '_blank'); // dibuka saat diklik agar tidak diblokir browser
        working.add(d.id); render();
        try {
            const res = await (await request(d.remote_url, 'POST')).json();
            if (!res.success) throw new Error(res.error || res.message);
            if (tab) tab.location = res.remote_url;
            setRemote(d.id, { url: res.remote_url, close_url: res.close_url, expires_at: new Date(now() + res.remaining_seconds * 1000).toISOString() });
        } catch (err) { tab?.close(); alert('Gagal membuka remote: ' + err.message); }
        working.delete(d.id); render();
    }

    $('omStats').addEventListener('click', ev => { const b = ev.target.closest('[data-filter]'); if (b) { filter = b.dataset.filter; render(); $('omStats').querySelector('[aria-pressed="true"]').focus(); } });
    $('omBranches').addEventListener('click', ev => { const b = ev.target.closest('[data-branch]'); if (b) { branch = +b.dataset.branch; render(); $('omBranches').querySelector('[aria-pressed="true"]').focus(); } });
    search.addEventListener('input', render);
    list.addEventListener('click', async ev => {
        const item = ev.target.closest('.om-item'), act = ev.target.closest('[data-act]')?.dataset.act;
        const d = item && data.devices.find(x => x.id === +item.dataset.id);
        if (!d || ev.target.closest('a')) return;
        if (act === 'remote') return startRemote(d);
        if (act === 'close-remote') { await request(d.remote.close_url, 'DELETE'); setRemote(d.id, null); return render(); }
        if (act === 'clients') return loadClients(d, 'Membaca LAN Host dari modem…', d.clients_url);
        if (act === 'block') {
            const { mac, block } = ev.target.closest('[data-act]').dataset, on = block === '1';
            if (on && !confirm(`Blokir ${mac} di modem ${d.name}? Perangkat ini tidak bisa internet lewat modem ini sampai blokirnya dibuka.`)) return;
            return loadClients(d, on ? 'Memasang blokir di modem…' : 'Membuka blokir di modem…', d.clients_url + '/block', { method: 'POST', body: JSON.stringify({ mac, block: on }) });
        }
        if (act === 'toggle' || (ev.target.closest('.om-row') && !ev.target.closest('button'))) { open.has(d.id) ? open.delete(d.id) : open.add(d.id); render(); }
    });
    $('omCloseAll')?.addEventListener('click', async () => { if (confirm('Tutup semua akses remote ONT yang sedang aktif?')) { await request(CLOSE_ALL_URL, 'DELETE'); data.devices.forEach(d => d.remote = null); render(); } });

    if (!data.servers.some(s => s.id === branch)) branch = 0;
    skew = Date.parse(data.now) - Date.now();
    render(); refresh();
    setInterval(refresh, 20000);
    document.addEventListener('visibilitychange', refresh);
    setInterval(() => {
        heartbeat();
        document.querySelectorAll('[data-rem]').forEach(el => { const d = data.devices.find(x => x.id === +el.dataset.rem), t = d && remaining(d); t ? el.textContent = t : render(); });
    }, 1000);
})();
</script>
@endpush
@endif
