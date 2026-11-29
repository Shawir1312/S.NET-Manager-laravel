// Peta jaringan S.NET: server → ODC → ODP → pelanggan. Garis hijau beranimasi = terhubung, merah = putus.
// Dipakai halaman admin (editable) dan halaman publik tanpa login (read-only).
window.NetworkMap = (() => {
    const COLORS = { online: '#16a34a', offline: '#dc2626', isolated: '#6b7280', up: '#16a34a', down: '#dc2626', empty: '#9ca3af' };
    const LABEL = { online: 'Terhubung', offline: 'Putus / Offline', isolated: 'Isolir', up: 'Normal', down: 'Semua pelanggan putus', empty: 'Belum ada pelanggan' };
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    function icon(kind, status) {
        const color = COLORS[status] || '#2563eb';
        if (kind === 'server') return L.divIcon({ className: '', iconSize: [34, 34], iconAnchor: [17, 17], html: `<div class="nm-node nm-server"><i class="bi bi-hdd-rack-fill"></i></div>` });
        if (kind === 'odc') return L.divIcon({ className: '', iconSize: [30, 30], iconAnchor: [15, 15], html: `<div class="nm-node nm-odc" style="--c:${color}"><i class="bi bi-box-seam-fill"></i></div>` });
        if (kind === 'odp') return L.divIcon({ className: '', iconSize: [26, 26], iconAnchor: [13, 13], html: `<div class="nm-node nm-odp" style="--c:${color}"><i class="bi bi-diagram-3-fill"></i></div>` });
        return L.divIcon({ className: '', iconSize: [16, 16], iconAnchor: [8, 8], html: `<div class="nm-dot ${status === 'offline' ? 'nm-blink' : ''}" style="--c:${color}"></div>` });
    }

    /**
     * opts: { el, dataUrl, editable, urls: {odcStore, odcUpdate, odcDestroy, odpStore, odpUpdate, odpDestroy, customerUpdate, serverUpdate} (pakai __ID__), routerId,
     *         onData(data), listEl }
     */
    function init(opts) {
        // Zoom sampai 22: di atas level asli tiap sumber, tile terakhir diperbesar (tidak kosong / "Map data not yet available").
        const map = L.map(opts.el, { zoomControl: true, maxZoom: 22 }).setView([-2.5, 118], 5);
        // Referer wajib dikirim ke server tile (Referrer-Policy aplikasi = same-origin; tanpa ini OSM menjawab 403).
        const ref = { referrerPolicy: 'strict-origin-when-cross-origin', maxZoom: 22 };
        // Sumber gratis tanpa API key. Citra Esri umumnya tersedia s.d. zoom 18 di Indonesia; OpenStreetMap s.d. 19.
        const satellite = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', { ...ref, maxNativeZoom: 18, attribution: 'Citra &copy; Esri, Maxar, Earthstar Geographics' });
        const streets = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { ...ref, maxNativeZoom: 19, attribution: '&copy; OpenStreetMap contributors' });
        const saved = (() => { try { return localStorage.getItem('snet-map-layer'); } catch (e) { return null; } })();
        (saved === 'streets' ? streets : satellite).addTo(map);
        L.control.layers({ 'Satelit': satellite, 'Peta jalan (OpenStreetMap)': streets }, null, { position: 'topright' }).addTo(map);
        map.on('baselayerchange', e => { try { localStorage.setItem('snet-map-layer', e.layer === streets ? 'streets' : 'satellite'); } catch (err) { /* abaikan */ } });
        L.control.scale({ imperial: false }).addTo(map);
        // Jalan belum ada di peta jalan? Buka editor OpenStreetMap tepat di lokasi yang sedang dilihat.
        const FixMap = L.Control.extend({
            onAdd() {
                const a = L.DomUtil.create('a', 'btn btn-light btn-sm shadow-sm border');
                a.innerHTML = '<i class="bi bi-pencil-square me-1"></i>Perbaiki peta';
                a.title = 'Tambah / perbaiki jalan di OpenStreetMap (gratis, perlu akun OSM)';
                a.target = '_blank';
                a.rel = 'noopener';
                const sync = () => { const c = map.getCenter(); a.href = `https://www.openstreetmap.org/edit#map=${Math.min(Math.max(Math.round(map.getZoom()), 16), 21)}/${c.lat.toFixed(6)}/${c.lng.toFixed(6)}`; };
                map.on('moveend', sync);
                sync();
                L.DomEvent.disableClickPropagation(a);
                return a;
            },
        });
        new FixMap({ position: 'bottomright' }).addTo(map);
        const layer = L.layerGroup().addTo(map);
        let data = null, fitted = false, addMode = null, timer = null;
        const markers = { customer: {}, odp: {}, odc: {} };

        const send = (url, method, body) => OntApp.api(url, { method, body });
        const url = (k, id) => opts.urls[k].replace('__ID__', id);

        function line(from, to, status, tip) {
            if (!from || !to || from.lat == null || to.lat == null) return;
            const pts = [[from.lat, from.lng], [to.lat, to.lng]];
            // Garis bawah gelap agar tetap terlihat di atas citra satelit.
            L.polyline(pts, { color: '#0f172a', weight: 7, opacity: 0.55, interactive: false }).addTo(layer);
            L.polyline(pts, { color: COLORS[status] || '#9ca3af', weight: 4, className: 'nm-line nm-' + status, interactive: !!tip })
                .bindTooltip(tip || '', { sticky: true }).addTo(layer);
        }

        function render() {
            layer.clearLayers();
            markers.customer = {}; markers.odp = {}; markers.odc = {};
            const s = data.server, hasServer = s.lat != null;
            const odpById = Object.fromEntries(data.odps.map(o => [o.id, o]));
            const odcById = Object.fromEntries(data.odcs.map(o => [o.id, o]));
            const upstream = hasServer ? s : null;

            // Garis dulu (di bawah marker): pelanggan → ODP → ODC → server (lompat ke atas bila induknya belum diatur).
            data.customers.forEach(c => line(c, odpById[c.odp_id] || upstream, c.status, `${esc(c.name)} — ${LABEL[c.status]}`));
            data.odps.forEach(o => line(o, odcById[o.odc_id] || upstream, o.status, `${esc(o.name)}: ${o.online}/${o.total} online`));
            data.odcs.forEach(o => line(o, upstream, o.status, `${esc(o.name)}: ${o.online}/${o.total} online · ${o.odp_total} ODP`));

            if (hasServer) {
                const m = L.marker([s.lat, s.lng], { icon: icon('server'), draggable: !!opts.editable, zIndexOffset: 1000 })
                    .bindPopup(`<strong>${esc(s.name)}</strong><br><small>Server / cabang</small>`).addTo(layer);
                m.on('dragend', () => save(url('serverUpdate', s.id), 'PUT', m.getLatLng()));
            }
            data.odcs.forEach(o => {
                const m = L.marker([o.lat, o.lng], { icon: icon('odc', o.status), draggable: !!opts.editable, zIndexOffset: 800 }).addTo(layer);
                m.bindPopup(() => pointPopup('odc', o));
                m.on('dragend', () => save(url('odcUpdate', o.id), 'PUT', m.getLatLng()));
                markers.odc[o.id] = m;
            });
            data.odps.forEach(o => {
                const m = L.marker([o.lat, o.lng], { icon: icon('odp', o.status), draggable: !!opts.editable, zIndexOffset: 500 }).addTo(layer);
                m.bindPopup(() => pointPopup('odp', o));
                m.on('dragend', () => save(url('odpUpdate', o.id), 'PUT', m.getLatLng()));
                markers.odp[o.id] = m;
            });
            data.customers.forEach(c => {
                const m = L.marker([c.lat, c.lng], { icon: icon('customer', c.status), draggable: !!opts.editable }).addTo(layer);
                m.bindPopup(() => customerPopup(c));
                m.on('dragend', () => save(url('customerUpdate', c.id), 'PUT', m.getLatLng()));
                markers.customer[c.id] = m;
            });

            if (!fitted) {
                const pts = [...data.customers, ...data.odps, ...data.odcs, ...(hasServer ? [s] : [])].map(p => [p.lat, p.lng]);
                if (pts.length) map.fitBounds(pts, { padding: [40, 40], maxZoom: 18 });
                fitted = true;
            }
            renderList();
            opts.onData?.(data);
        }

        function customerPopup(c) {
            const odp = data.odps.find(o => o.id === c.odp_id);
            let html = `<strong>${esc(c.name)}</strong><br><span style="color:${COLORS[c.status]}">● ${LABEL[c.status]}</span>`
                + (c.username ? `<br><small class="font-monospace">${esc(c.username)}</small>` : '')
                + `<br><small>ODP: ${odp ? esc(odp.name) : '— (langsung ke server)'}</small>`;
            if (opts.editable) {
                html += `<div class="mt-2"><select class="form-select form-select-sm" data-odp-for="${c.id}"><option value="">— tanpa ODP —</option>`
                    + data.odps.map(o => `<option value="${o.id}" ${o.id === c.odp_id ? 'selected' : ''}>${esc(o.name)}</option>`).join('') + `</select>`
                    + `<a class="btn btn-sm btn-link px-0" href="${esc(data.customer_url.replace('__ID__', c.id))}">Buka data pelanggan</a></div>`;
            }
            const div = document.createElement('div');
            div.innerHTML = html;
            div.querySelector('[data-odp-for]')?.addEventListener('change', e => save(url('customerUpdate', c.id), 'PUT', { odp_id: e.target.value || null }));
            return div;
        }

        // Popup ODC / ODP: status, kapasitas; admin bisa pilih ODC induk (untuk ODP), ubah nama, hapus.
        function pointPopup(kind, o) {
            const KIND = kind.toUpperCase(), odc = kind === 'odp' ? data.odcs.find(c => c.id === o.odc_id) : null;
            const div = document.createElement('div');
            div.innerHTML = `<strong>${esc(o.name)}</strong> <small class="text-body-secondary">${KIND}</small><br><span style="color:${COLORS[o.status]}">● ${LABEL[o.status]}</span>`
                + `<br><small>${o.online}/${o.total} pelanggan online${kind === 'odc' ? ' · ' + o.odp_total + ' ODP' : ''}${o.capacity ? ' · kapasitas ' + o.capacity : ''}</small>`
                + (kind === 'odp' ? `<br><small>ODC: ${odc ? esc(odc.name) : '— (langsung ke server)'}</small>` : '')
                + (opts.editable && kind === 'odp' ? `<div class="mt-2"><select class="form-select form-select-sm" data-odc><option value="">— tanpa ODC —</option>`
                    + data.odcs.map(c => `<option value="${c.id}" ${c.id === o.odc_id ? 'selected' : ''}>${esc(c.name)}</option>`).join('') + `</select></div>` : '')
                + (opts.editable ? `<div class="mt-2 d-flex gap-1"><button class="btn btn-sm btn-outline-secondary" data-act="rename">Ubah nama</button><button class="btn btn-sm btn-outline-danger" data-act="delete">Hapus</button></div>` : '');
            div.querySelector('[data-odc]')?.addEventListener('change', e => save(url('odpUpdate', o.id), 'PUT', { odc_id: e.target.value || null }));
            div.querySelector('[data-act=rename]')?.addEventListener('click', () => {
                const name = prompt('Nama ' + KIND, o.name);
                if (name) save(url(kind + 'Update', o.id), 'PUT', { name });
            });
            div.querySelector('[data-act=delete]')?.addEventListener('click', () => {
                const after = kind === 'odc' ? 'ODP di ODC ini akan langsung terhubung ke server di peta.' : 'Pelanggan di ODP ini akan langsung terhubung ke ODC/server di peta.';
                if (confirm(`Hapus ${o.name}? ${after}`)) save(url(kind + 'Destroy', o.id), 'DELETE');
            });
            return div;
        }

        // Daftar pelanggan bermasalah (offline) + ODP putus, klik untuk zoom.
        function renderList() {
            if (!opts.listEl) return;
            const bad = data.customers.filter(c => c.status === 'offline');
            const downOdps = data.odps.filter(o => o.status === 'down');
            const downOdcs = data.odcs.filter(o => o.status === 'down');
            opts.listEl.innerHTML = (downOdcs.map(o => `<button type="button" class="list-group-item list-group-item-action list-group-item-danger" data-zoom-odc="${o.id}"><i class="bi bi-box-seam-fill me-1"></i><strong>${esc(o.name)}</strong> — semua ODP putus (${o.total} pelanggan)</button>`).join('')
                + downOdps.map(o => `<button type="button" class="list-group-item list-group-item-action list-group-item-danger" data-zoom-odp="${o.id}"><i class="bi bi-diagram-3-fill me-1"></i><strong>${esc(o.name)}</strong> — semua pelanggan putus (${o.total})</button>`).join('')
                + bad.map(c => `<button type="button" class="list-group-item list-group-item-action" data-zoom-c="${c.id}"><span class="nm-dot d-inline-block me-2" style="--c:${COLORS.offline}"></span>${esc(c.name)}<small class="text-body-secondary ms-1">${esc(data.odps.find(o => o.id === c.odp_id)?.name || '')}</small></button>`).join(''))
                || '<div class="list-group-item text-success"><i class="bi bi-check-circle me-1"></i>Semua pelanggan terhubung.</div>';
            opts.listEl.querySelectorAll('[data-zoom-c]').forEach(b => b.addEventListener('click', () => focus(markers.customer[b.dataset.zoomC])));
            opts.listEl.querySelectorAll('[data-zoom-odp]').forEach(b => b.addEventListener('click', () => focus(markers.odp[b.dataset.zoomOdp])));
            opts.listEl.querySelectorAll('[data-zoom-odc]').forEach(b => b.addEventListener('click', () => focus(markers.odc[b.dataset.zoomOdc])));
        }

        function focus(m) { if (m) { map.setView(m.getLatLng(), Math.max(map.getZoom(), 19)); m.openPopup(); } }

        async function save(u, method, body) {
            try {
                if (body instanceof L.LatLng) body = { lat: body.lat, lng: body.lng }; // dari geser marker
                await send(u, method, body);
                load();
            } catch (e) { OntApp.toast(e.message, 'danger'); load(); }
        }

        async function load() {
            clearTimeout(timer);
            try {
                data = await OntApp.api(opts.dataUrl);
                render();
            } catch (e) { OntApp.toast('Gagal memuat peta: ' + e.message, 'danger'); }
            timer = setTimeout(load, 30000);
        }

        // Mode klik-di-peta: tambah ODC / ODP / tempatkan pelanggan / letak server.
        map.on('click', async e => {
            if (!addMode) return;
            const mode = addMode;
            addMode = null;
            map.getContainer().style.cursor = '';
            if (mode.type === 'odc' || mode.type === 'odp') {
                const KIND = mode.type.toUpperCase(), list = mode.type === 'odc' ? data?.odcs : data?.odps;
                const name = prompt(`Nama ${KIND} baru`, KIND + '-' + String((list?.length || 0) + 1).padStart(2, '0'));
                const body = { router_id: opts.routerId, name, lat: e.latlng.lat, lng: e.latlng.lng };
                // ODP baru otomatis ke ODC terdekat (bisa diganti lewat popup ODP).
                if (mode.type === 'odp' && data?.odcs.length) body.odc_id = data.odcs.reduce((a, b) => (e.latlng.distanceTo([a.lat, a.lng]) <= e.latlng.distanceTo([b.lat, b.lng]) ? a : b)).id;
                if (name) save(opts.urls[mode.type + 'Store'], 'POST', body);
            } else if (mode.type === 'customer') {
                save(url('customerUpdate', mode.id), 'PUT', { lat: e.latlng.lat, lng: e.latlng.lng });
            } else if (mode.type === 'server') {
                save(url('serverUpdate', opts.routerId), 'PUT', { lat: e.latlng.lat, lng: e.latlng.lng });
            }
            mode.done?.();
        });

        function pick(mode) {
            addMode = mode;
            map.getContainer().style.cursor = 'crosshair';
            OntApp.toast('Klik lokasi di peta.', 'info');
        }

        load();
        return { reload: load, pick, map };
    }

    return { init, COLORS, LABEL };
})();
