// Peta jaringan S.NET: server/OLT (PON) → splitter → ODC (bisa berantai ODC-1 → ODC-2 → …) → ODP → pelanggan.
// Garis hijau beranimasi = terhubung, merah = putus. Jalur garis bisa dibelokkan mengikuti jalan (titik belok digeser).
// Dipakai halaman admin (editable) dan halaman publik tanpa login (read-only).
window.NetworkMap = (() => {
    const COLORS = { online: '#16a34a', offline: '#dc2626', isolated: '#6b7280', up: '#16a34a', down: '#dc2626', empty: '#9ca3af' };
    const LABEL = { online: 'Terhubung', offline: 'Putus / Offline', isolated: 'Isolir', up: 'Normal', down: 'Semua pelanggan putus', empty: 'Belum ada pelanggan' };
    const KIND = { splitter: 'Splitter', odc: 'ODC', odp: 'ODP', customer: 'Pelanggan' };
    const ODC_KEY = { odc: 'parent_odc_id', odp: 'odc_id' }; // kolom induk ODC
    const PORTS = [2, 4, 8, 16], RATIOS = [2, 4, 8, 16], PON = [1, 2, 4, 8, 16];
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    function icon(kind, status) {
        const color = COLORS[status] || '#2563eb';
        const node = (size, cls, bi) => L.divIcon({ className: '', iconSize: [size, size], iconAnchor: [size / 2, size / 2], html: `<div class="nm-node ${cls}" style="--c:${color}"><i class="bi ${bi}"></i></div>` });
        if (kind === 'server') return node(34, 'nm-server', 'bi-hdd-rack-fill');
        if (kind === 'splitter') return node(26, 'nm-splitter', 'bi-share-fill');
        if (kind === 'odc') return node(30, 'nm-odc', 'bi-box-seam-fill');
        if (kind === 'odp') return node(26, 'nm-odp', 'bi-diagram-3-fill');
        return L.divIcon({ className: '', iconSize: [16, 16], iconAnchor: [8, 8], html: `<div class="nm-dot ${status === 'offline' ? 'nm-blink' : ''}" style="--c:${color}"></div>` });
    }

    /**
     * opts: { el, dataUrl, editable, routerId, listEl, onData(data),
     *         urls: { nodeStore, nodeUpdate, nodeDestroy (pakai __TYPE__ & __ID__), customerUpdate, serverUpdate, pathUpdate } }
     */
    function init(opts) {
        // Zoom sampai 22: di atas level asli tiap sumber, tile terakhir diperbesar (tidak kosong / "Map data not yet available").
        const map = L.map(opts.el, { zoomControl: true, maxZoom: 22, doubleClickZoom: false }).setView([-2.5, 118], 5);
        // Referer wajib dikirim ke server tile (Referrer-Policy aplikasi = same-origin; tanpa ini OSM menjawab 403).
        const ref = { referrerPolicy: 'strict-origin-when-cross-origin', maxZoom: 22 };
        // Sumber gratis tanpa API key. Citra Esri umumnya tersedia s.d. zoom 18 di Indonesia; OpenStreetMap s.d. 19.
        const satellite = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', { ...ref, maxNativeZoom: 18, attribution: 'Citra &copy; Esri, Maxar, Earthstar Geographics' });
        const streets = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { ...ref, maxNativeZoom: 19, attribution: '&copy; OpenStreetMap contributors' });
        // Sumber satelit tambahan dengan API key milik ISP (MapTiler / Mapbox / Google), diatur di menu Peta Jaringan.
        const bases = { satellite: ['Satelit Esri (gratis)', satellite] };
        (opts.layers || []).forEach(l => { bases[l.id] = [l.name, L.tileLayer(l.url, { ...ref, maxNativeZoom: l.maxNativeZoom, attribution: l.attribution })]; });
        bases.streets = ['Peta jalan (OpenStreetMap)', streets];
        const saved = (() => { try { return localStorage.getItem('snet-map-layer'); } catch (e) { return null; } })();
        // Bawaan: sumber ber-key pertama (biasanya citra lebih baru), kalau tidak ada Esri.
        const start = bases[saved] ? saved : (opts.layers?.[0]?.id || 'satellite');
        bases[start][1].addTo(map);
        L.control.layers(Object.fromEntries(Object.values(bases)), null, { position: 'topright' }).addTo(map);
        map.on('baselayerchange', e => {
            const id = Object.keys(bases).find(k => bases[k][1] === e.layer);
            try { localStorage.setItem('snet-map-layer', id); } catch (err) { /* abaikan */ }
            imageryDate();
        });
        L.control.scale({ imperial: false }).addTo(map);

        // Tanggal pemotretan citra Esri di tengah layar, supaya jelas seberapa baru fotonya di lokasi itu.
        const DateBox = L.Control.extend({ onAdd() { const d = L.DomUtil.create('div', 'nm-datebox shadow-sm'); d.style.display = 'none'; return d; } });
        const dateBox = new DateBox({ position: 'bottomleft' }).addTo(map);
        let dateTimer = null;
        function imageryDate() {
            clearTimeout(dateTimer);
            const box = dateBox.getContainer();
            if (!map.hasLayer(satellite)) { box.style.display = 'none'; return; }
            dateTimer = setTimeout(async () => {
                const c = map.getCenter(), b = map.getBounds(), sz = map.getSize();
                const q = new URLSearchParams({ geometry: `${c.lng},${c.lat}`, geometryType: 'esriGeometryPoint', sr: '4326', layers: 'all', tolerance: '1', returnGeometry: 'false', f: 'json',
                    mapExtent: [b.getWest(), b.getSouth(), b.getEast(), b.getNorth()].join(','), imageDisplay: `${sz.x},${sz.y},96` });
                try {
                    const r = await fetch('https://services.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/identify?' + q, { referrerPolicy: 'strict-origin-when-cross-origin' }).then(x => x.json());
                    const meta = (r.results || []).find(x => /Metadata/.test(x.layerName) && x.attributes?.SRC_DATE2 && x.attributes.SRC_DATE2 !== 'Null');
                    if (!meta) { box.style.display = 'none'; return; }
                    const [m, d, y] = meta.attributes.SRC_DATE2.split('/').map(Number);
                    box.innerHTML = `<i class="bi bi-camera me-1"></i>Foto satelit di sini: <strong>${new Date(y, m - 1, d).toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' })}</strong>`;
                    box.style.display = '';
                } catch (e) { box.style.display = 'none'; }
            }, 700);
        }
        map.on('moveend', imageryDate);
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

        const layer = L.layerGroup().addTo(map), editLayer = L.layerGroup().addTo(map);
        let data = null, fitted = false, addMode = null, timer = null, editing = null;
        const markers = { customer: {}, odp: {}, odc: {}, splitter: {} };

        const url = (k, type, id) => opts.urls[k].replace('__TYPE__', type).replace('__ID__', id);
        const byId = list => Object.fromEntries(list.map(o => [o.id, o]));

        /** Induk sebuah titik: [jenis, objek] — pelanggan → ODP → ODC (→ ODC sebelumnya) / splitter → server. */
        function parentOf(type, o) {
            const s = data.server.lat != null ? ['server', data.server] : null;
            const odp = byId(data.odps), odc = byId(data.odcs), spl = byId(data.splitters);
            if (type === 'customer') return odp[o.odp_id] ? ['odp', odp[o.odp_id]] : s;
            if (type === 'odp') return odc[o.odc_id] ? ['odc', odc[o.odc_id]] : spl[o.splitter_id] ? ['splitter', spl[o.splitter_id]] : s;
            if (type === 'odc') return odc[o.parent_odc_id] ? ['odc', odc[o.parent_odc_id]] : spl[o.splitter_id] ? ['splitter', spl[o.splitter_id]] : s;
            return s; // splitter → server (port PON)
        }

        /** ID ODC ini dan semua ODC di bawahnya: tidak boleh jadi induknya sendiri (melingkar). */
        function chainIds(id) {
            const ids = [id];
            for (const i of ids) data.odcs.forEach(c => { if (c.parent_odc_id === i && !ids.includes(c.id)) ids.push(c.id); });
            return ids;
        }

        const ports = o => (o.ports ? `${o.used}/${o.ports} port` : `${o.used} terpakai`);

        function line(type, o, status, tip) {
            const parent = parentOf(type, o);
            if (!parent) return;
            const pts = [[o.lat, o.lng], ...(o.path || []), [parent[1].lat, parent[1].lng]];
            // Garis bawah gelap agar tetap terlihat di atas citra satelit.
            L.polyline(pts, { color: '#0f172a', weight: 7, opacity: 0.55, interactive: false }).addTo(layer);
            const pl = L.polyline(pts, { color: COLORS[status] || '#9ca3af', weight: 4, className: 'nm-line nm-' + status }).addTo(layer);
            pl.bindTooltip(tip + (opts.editable ? '<br><small>Klik garis untuk mengatur jalurnya</small>' : ''), { sticky: true });
            if (opts.editable) pl.on('click', e => { L.DomEvent.stop(e); startEdit(type, o); });
        }

        function render() {
            layer.clearLayers();
            Object.keys(markers).forEach(k => { markers[k] = {}; });
            const s = data.server, hasServer = s.lat != null;

            // Garis dulu (di bawah marker).
            data.customers.forEach(c => line('customer', c, c.status, `${esc(c.name)} — ${LABEL[c.status]}`));
            data.odps.forEach(o => line('odp', o, o.status, `${esc(o.name)}: ${o.online}/${o.total} online · ${ports(o)}`));
            data.odcs.forEach(o => line('odc', o, o.status, `${esc(o.name)}: ${o.online}/${o.total} online · ${ports(o)}`));
            data.splitters.forEach(o => line('splitter', o, o.status, `${esc(o.name)} (PON ${o.pon_port}, 1:${o.ratio}): ${o.online}/${o.total} online`));

            if (hasServer) {
                const m = L.marker([s.lat, s.lng], { icon: icon('server'), draggable: !!opts.editable, zIndexOffset: 1000 }).addTo(layer);
                m.bindPopup(() => serverPopup(s));
                m.on('dragend', () => save(url('serverUpdate', 'server', s.id), 'PUT', m.getLatLng()));
            }
            const z = { splitter: 900, odc: 800, odp: 500 };
            ['splitter', 'odc', 'odp'].forEach(type => data[type + 's'].forEach(o => {
                const m = L.marker([o.lat, o.lng], { icon: icon(type, o.status), draggable: !!opts.editable, zIndexOffset: z[type] }).addTo(layer);
                m.bindPopup(() => nodePopup(type, o), { minWidth: 230 });
                m.on('dragend', () => save(url('nodeUpdate', type, o.id), 'PUT', m.getLatLng()));
                markers[type][o.id] = m;
            }));
            data.customers.forEach(c => {
                const m = L.marker([c.lat, c.lng], { icon: icon('customer', c.status), draggable: !!opts.editable }).addTo(layer);
                m.bindPopup(() => customerPopup(c), { minWidth: 220 });
                m.on('dragend', () => save(url('customerUpdate', 'customer', c.id), 'PUT', m.getLatLng()));
                markers.customer[c.id] = m;
            });

            if (!fitted) {
                const pts = [...data.customers, ...data.odps, ...data.odcs, ...data.splitters, ...(hasServer ? [s] : [])].map(p => [p.lat, p.lng]);
                if (pts.length) map.fitBounds(pts, { padding: [40, 40], maxZoom: 18 });
                fitted = true;
            }
            renderList();
            opts.onData?.(data);
        }

        const select = (attr, options, current) => `<select class="form-select form-select-sm" data-f="${attr}">${options.map(([v, l, dis]) => `<option value="${v}" ${String(v) === String(current ?? '') ? 'selected' : ''} ${dis ? 'disabled' : ''}>${esc(l)}</option>`).join('')}</select>`;
        const field = (label, html) => `<label class="small text-body-secondary mt-2 d-block">${label}</label>${html}`;
        const full = o => o.ports && o.used >= o.ports;

        function serverPopup(s) {
            const div = document.createElement('div');
            div.innerHTML = `<strong>${esc(s.name)}</strong><br><small>Server / OLT · ${s.pon_ports} port PON</small>`
                + (opts.editable ? field('Jumlah port PON OLT', select('pon_ports', PON.map(n => [n, n + ' PON']), s.pon_ports)) : '');
            div.querySelector('[data-f=pon_ports]')?.addEventListener('change', e => save(url('serverUpdate', 'server', s.id), 'PUT', { pon_ports: Number(e.target.value) }));
            return div;
        }

        // Popup splitter / ODC / ODP: status, port terpakai; admin atur induk, port/rasio, nama, jalur, hapus.
        function nodePopup(type, o) {
            const parent = parentOf(type, o);
            const div = document.createElement('div');
            let html = `<strong>${esc(o.name)}</strong> <small class="text-body-secondary">${KIND[type]}${type === 'splitter' ? ' 1:' + o.ratio + ' · PON ' + o.pon_port : ''}</small>`
                + `<br><span style="color:${COLORS[o.status]}">● ${LABEL[o.status]}</span> · <small>${o.online}/${o.total} pelanggan online · ${ports(o)}</small>`
                + `<br><small>Induk: ${parent ? esc(parent[1].name) + (parent[0] === 'server' ? ' (server)' : '') : '—'}</small>`;
            if (opts.editable) {
                if (type === 'splitter') {
                    html += field('Port PON', select('pon_port', Array.from({ length: data.server.pon_ports }, (_, i) => [i + 1, 'PON ' + (i + 1)]), o.pon_port))
                        + field('Rasio splitter', select('ratio', RATIOS.map(n => [n, '1:' + n]), o.ratio));
                } else {
                    const spl = data.splitters.map(s => [`splitter:${s.id}`, `Splitter ${s.name} (PON ${s.pon_port}, ${s.used}/${s.ratio})`, full(s) && s.id !== o.splitter_id]);
                    const odcId = type === 'odc' ? o.parent_odc_id : o.odc_id, own = type === 'odc' ? chainIds(o.id) : [];
                    const odc = data.odcs.filter(c => !own.includes(c.id)).map(c => [`odc:${c.id}`, `${c.name} (${ports(c)})`, full(c) && c.id !== odcId]);
                    const cur = odcId ? `odc:${odcId}` : o.splitter_id ? `splitter:${o.splitter_id}` : '';
                    html += field('Sambung ke', select('parent', [['', '— langsung ke server —'], ...odc, ...spl], cur))
                        + field('Jumlah port', select('capacity', PORTS.map(n => [n, n + ' port']), o.ports));
                }
                if (type === 'odc') {
                    html += `<div class="mt-2 d-flex flex-wrap gap-1"><button class="btn btn-sm btn-primary" data-add="odc" ${full(o) ? 'disabled' : ''}><i class="bi bi-box-seam"></i> Tambah ODC dari sini</button>`
                        + `<button class="btn btn-sm btn-primary" data-add="odp" ${full(o) ? 'disabled' : ''}><i class="bi bi-plus-circle"></i> Tambah ODP dari sini</button></div>`
                        + (full(o) ? '<small class="text-danger">Port penuh. Tambah jumlah port dulu.</small>' : '');
                }
                html += `<div class="mt-2 d-flex flex-wrap gap-1"><button class="btn btn-sm btn-outline-primary" data-act="path"><i class="bi bi-bezier2"></i> Jalur</button>`
                    + `<button class="btn btn-sm btn-outline-secondary" data-act="rename">Ubah nama</button><button class="btn btn-sm btn-outline-danger" data-act="delete">Hapus</button></div>`;
            }
            div.innerHTML = html;
            const upd = body => save(url('nodeUpdate', type, o.id), 'PUT', body);
            div.querySelector('[data-f=pon_port]')?.addEventListener('change', e => upd({ pon_port: Number(e.target.value) }));
            div.querySelector('[data-f=ratio]')?.addEventListener('change', e => upd({ ratio: Number(e.target.value) }));
            div.querySelector('[data-f=capacity]')?.addEventListener('change', e => upd({ capacity: Number(e.target.value) }));
            div.querySelector('[data-f=parent]')?.addEventListener('change', e => {
                const [k, id] = e.target.value.split(':');
                upd({ [ODC_KEY[type]]: k === 'odc' ? Number(id) : null, splitter_id: k === 'splitter' ? Number(id) : null });
            });
            div.querySelectorAll('[data-add]').forEach(b => b.addEventListener('click', () => { map.closePopup(); pick({ type: b.dataset.add, odc: o.id }); }));
            div.querySelector('[data-act=path]')?.addEventListener('click', () => { map.closePopup(); startEdit(type, o); });
            div.querySelector('[data-act=rename]')?.addEventListener('click', () => { const name = prompt('Nama ' + KIND[type], o.name); if (name) upd({ name }); });
            div.querySelector('[data-act=delete]')?.addEventListener('click', () => {
                if (confirm(`Hapus ${o.name}? Sambungan di bawahnya akan langsung terhubung ke server di peta.`)) save(url('nodeDestroy', type, o.id), 'DELETE');
            });
            return div;
        }

        function customerPopup(c) {
            const odp = data.odps.find(o => o.id === c.odp_id);
            let html = `<strong>${esc(c.name)}</strong><br><span style="color:${COLORS[c.status]}">● ${LABEL[c.status]}</span>`
                + (c.username ? `<br><small class="font-monospace">${esc(c.username)}</small>` : '')
                + `<br><small>ODP: ${odp ? esc(odp.name) : '— (langsung ke server)'}</small>`;
            if (opts.editable) {
                html += field('ODP', select('odp', [['', '— tanpa ODP —'], ...data.odps.map(o => [o.id, `${o.name} (${ports(o)}${full(o) ? ', penuh' : ''})`, full(o) && o.id !== c.odp_id])], c.odp_id))
                    + `<div class="mt-2 d-flex flex-wrap gap-1"><button class="btn btn-sm btn-outline-primary" data-act="path"><i class="bi bi-bezier2"></i> Jalur</button>`
                    + `<a class="btn btn-sm btn-link" href="${esc(data.customer_url.replace('__ID__', c.id))}">Data pelanggan</a></div>`;
            }
            const div = document.createElement('div');
            div.innerHTML = html;
            div.querySelector('[data-f=odp]')?.addEventListener('change', e => save(url('customerUpdate', 'customer', c.id), 'PUT', { odp_id: e.target.value ? Number(e.target.value) : null }));
            div.querySelector('[data-act=path]')?.addEventListener('click', () => { map.closePopup(); startEdit('customer', c); });
            return div;
        }

        // ---------- Atur jalur garis: geser titik belok, tarik titik tengah untuk menambah, klik titik untuk menghapus ----------
        const EditBar = L.Control.extend({
            onAdd() {
                const d = L.DomUtil.create('div', 'nm-editbar shadow');
                d.innerHTML = `<div class="small fw-semibold mb-1" data-t></div>
                    <div class="small text-body-secondary mb-2">Geser titik putih untuk membelokkan garis, tarik titik kecil di tengah untuk menambah belokan, klik titik putih untuk menghapusnya.</div>
                    <div class="d-flex flex-wrap gap-1"><button class="btn btn-sm btn-outline-primary" data-b="road"><i class="bi bi-signpost-split"></i> Ikuti jalan</button>
                    <button class="btn btn-sm btn-outline-secondary" data-b="straight">Lurus</button>
                    <button class="btn btn-sm btn-success" data-b="save"><i class="bi bi-check-lg"></i> Simpan</button>
                    <button class="btn btn-sm btn-light border" data-b="cancel">Batal</button></div>`;
                L.DomEvent.disableClickPropagation(d);
                L.DomEvent.disableScrollPropagation(d);
                return d;
            },
        });
        const editBar = new EditBar({ position: 'bottomleft' });

        function startEdit(type, o) {
            const parent = parentOf(type, o);
            if (!parent) { OntApp.toast('Atur dulu letak server / induknya.', 'warning'); return; }
            clearTimeout(timer);
            editing = { type, o, from: L.latLng(o.lat, o.lng), to: L.latLng(parent[1].lat, parent[1].lng), pts: (o.path || []).map(p => L.latLng(p[0], p[1])) };
            if (!editBar._map) editBar.addTo(map);
            const bar = editBar.getContainer();
            bar.querySelector('[data-t]').textContent = `Jalur ${KIND[type]} ${o.name} → ${parent[1].name}`;
            bar.querySelector('[data-b=road]').onclick = followRoad;
            bar.querySelector('[data-b=straight]').onclick = () => { editing.pts = []; drawEdit(); };
            bar.querySelector('[data-b=save]').onclick = savePath;
            bar.querySelector('[data-b=cancel]').onclick = stopEdit;
            drawEdit();
        }

        function drawEdit() {
            editLayer.clearLayers();
            const e = editing, all = [e.from, ...e.pts, e.to];
            const guide = L.polyline(all, { color: '#f59e0b', weight: 5, dashArray: '8 6' }).addTo(editLayer);
            e.pts.forEach((p, i) => {
                const v = L.marker(p, { draggable: true, icon: L.divIcon({ className: '', iconSize: [14, 14], iconAnchor: [7, 7], html: '<div class="nm-vertex"></div>' }), zIndexOffset: 2000 }).addTo(editLayer);
                v.on('drag', ev => { e.pts[i] = ev.target.getLatLng(); guide.setLatLngs([e.from, ...e.pts, e.to]); });
                v.on('dragend', drawEdit);
                v.on('click', () => { e.pts.splice(i, 1); drawEdit(); });
            });
            for (let i = 0; i < all.length - 1; i++) {
                const mid = L.latLng((all[i].lat + all[i + 1].lat) / 2, (all[i].lng + all[i + 1].lng) / 2);
                const m = L.marker(mid, { draggable: true, icon: L.divIcon({ className: '', iconSize: [10, 10], iconAnchor: [5, 5], html: '<div class="nm-vertex nm-mid"></div>' }), zIndexOffset: 1900 }).addTo(editLayer);
                m.on('dragend', ev => { e.pts.splice(i, 0, ev.target.getLatLng()); drawEdit(); });
                m.on('click', () => { e.pts.splice(i, 0, mid); drawEdit(); });
            }
        }

        // Rute otomatis mengikuti jalan (OSRM, data OpenStreetMap). Hasil bisa dirapikan lagi dengan menggeser titik.
        async function followRoad() {
            const e = editing, btn = editBar.getContainer().querySelector('[data-b=road]');
            btn.disabled = true;
            try {
                const coords = [e.from, ...e.pts, e.to].map(p => `${p.lng.toFixed(6)},${p.lat.toFixed(6)}`).join(';');
                const r = await fetch(`https://router.project-osrm.org/route/v1/driving/${coords}?overview=full&geometries=geojson`, { referrerPolicy: 'strict-origin-when-cross-origin' }).then(x => x.json());
                const route = r.routes?.[0]?.geometry?.coordinates;
                if (!route || route.length < 2) throw new Error('Rute jalan tidak ditemukan. Atur titik belok manual.');
                const inner = route.slice(1, -1);
                const step = Math.max(1, Math.ceil(inner.length / 120));
                e.pts = inner.filter((_, i) => i % step === 0).map(([lng, lat]) => L.latLng(lat, lng));
                drawEdit();
                OntApp.toast('Jalur mengikuti jalan. Periksa lalu Simpan.', 'success');
            } catch (err) {
                OntApp.toast(err.message || 'Gagal mengambil rute jalan.', 'warning');
            } finally { btn.disabled = false; }
        }

        async function savePath() {
            const e = editing;
            try {
                await OntApp.api(url('pathUpdate', e.type, e.o.id), { method: 'PUT', body: { path: e.pts.map(p => [p.lat, p.lng]) } });
                OntApp.toast('Jalur disimpan.', 'success');
                stopEdit();
            } catch (err) { OntApp.toast(err.message, 'danger'); }
        }

        function stopEdit() {
            editing = null;
            editLayer.clearLayers();
            editBar.remove();
            load();
        }

        // ---------- Daftar bermasalah ----------
        function renderList() {
            if (!opts.listEl) return;
            const ICON = { splitter: 'bi-share-fill', odc: 'bi-box-seam-fill', odp: 'bi-diagram-3-fill' };
            const item = (type, o, txt) => `<button type="button" class="list-group-item list-group-item-action list-group-item-danger" data-zoom="${type}:${o.id}"><i class="bi ${ICON[type]} me-1"></i><strong>${esc(o.name)}</strong> — ${txt}</button>`;
            const html = data.splitters.filter(o => o.status === 'down').map(o => item('splitter', o, `semua turunan putus (${o.total} pelanggan)`)).join('')
                + data.odcs.filter(o => o.status === 'down').map(o => item('odc', o, `semua pelanggan di bawahnya putus (${o.total} pelanggan)`)).join('')
                + data.odps.filter(o => o.status === 'down').map(o => item('odp', o, `semua pelanggan putus (${o.total})`)).join('')
                + data.customers.filter(c => c.status === 'offline').map(c => `<button type="button" class="list-group-item list-group-item-action" data-zoom="customer:${c.id}"><span class="nm-dot d-inline-block me-2" style="--c:${COLORS.offline}"></span>${esc(c.name)}<small class="text-body-secondary ms-1">${esc(data.odps.find(o => o.id === c.odp_id)?.name || '')}</small></button>`).join('');
            opts.listEl.innerHTML = html || '<div class="list-group-item text-success"><i class="bi bi-check-circle me-1"></i>Semua pelanggan terhubung.</div>';
            opts.listEl.querySelectorAll('[data-zoom]').forEach(b => b.addEventListener('click', () => { const [t, id] = b.dataset.zoom.split(':'); focus(markers[t][id]); }));
        }

        function focus(m) { if (m) { map.setView(m.getLatLng(), Math.max(map.getZoom(), 19)); m.openPopup(); } }

        async function save(u, method, body) {
            try {
                if (body instanceof L.LatLng) body = { lat: body.lat, lng: body.lng }; // dari geser marker
                await OntApp.api(u, { method, body });
            } catch (e) { OntApp.toast(e.message, 'danger'); }
            load();
        }

        // Titik baru langsung masuk peta tanpa menunggu muat ulang (bisa beberapa detik karena membaca MikroTik),
        // supaya titik berikutnya bisa langsung disambung ke situ dan namanya tidak ganda.
        async function addNode(type, body) {
            try {
                const { id } = await OntApp.api(url('nodeStore', type, ''), { method: 'POST', body });
                const o = { ...body, id, path: [], total: 0, online: 0, status: 'empty', used: 0, ports: { splitter: 2, odc: 4, odp: 8 }[type] };
                if (type === 'splitter') Object.assign(o, { pon_port: 1, ratio: 2 });
                data[type + 's'].push(o);
                const parent = parentOf(type, o);
                if (parent && parent[0] !== 'server') parent[1].used++;
                render();
            } catch (e) { OntApp.toast(e.message, 'danger'); }
            load();
        }

        let loadSeq = 0;
        async function load() {
            clearTimeout(timer);
            if (editing) return; // jangan ganggu saat mengatur jalur
            const seq = ++loadSeq;
            try {
                const fresh = await OntApp.api(opts.dataUrl);
                if (seq !== loadSeq) return; // sudah ada pemuatan yang lebih baru
                data = fresh;
                render();
            } catch (e) { OntApp.toast('Gagal memuat peta: ' + e.message, 'danger'); }
            timer = setTimeout(load, 30000);
        }

        // Terdekat yang masih punya port kosong (untuk menyambung titik baru otomatis).
        function nearest(latlng, list) {
            const free = list.filter(o => !full(o));
            return free.length ? free.reduce((a, b) => (latlng.distanceTo([a.lat, a.lng]) <= latlng.distanceTo([b.lat, b.lng]) ? a : b)) : null;
        }

        // Mode klik-di-peta: tambah splitter / ODC / ODP, tempatkan pelanggan, letak server.
        map.on('click', e => {
            if (!addMode) return;
            const mode = addMode;
            addMode = null;
            map.getContainer().style.cursor = '';
            if (['splitter', 'odc', 'odp'].includes(mode.type)) {
                const list = data[mode.type + 's'], prefix = { splitter: 'SPL', odc: 'ODC', odp: 'ODP' }[mode.type];
                const name = prompt(`Nama ${KIND[mode.type]} baru`, prefix + '-' + String(list.length + 1).padStart(2, '0'));
                if (!name) return;
                const body = { router_id: opts.routerId, name, lat: e.latlng.lat, lng: e.latlng.lng };
                // Disambung otomatis ke induk terdekat yang masih punya port (bisa diganti lewat popup).
                if (mode.type !== 'splitter') {
                    // ODC: induk terdekat bisa ODC sebelumnya atau splitter. ODP: ODC terdekat dulu, baru splitter.
                    const odc = mode.odc ? { id: mode.odc } : nearest(e.latlng, data.odcs), spl = nearest(e.latlng, data.splitters);
                    const useSpl = spl && !mode.odc && (!odc || (mode.type === 'odc' && nearest(e.latlng, [odc, spl]) === spl));
                    if (useSpl) body.splitter_id = spl.id; else if (odc) body[ODC_KEY[mode.type]] = odc.id;
                }
                addNode(mode.type, body);
            } else if (mode.type === 'customer') {
                save(url('customerUpdate', 'customer', mode.id), 'PUT', { lat: e.latlng.lat, lng: e.latlng.lng });
            } else if (mode.type === 'server') {
                save(url('serverUpdate', 'server', opts.routerId), 'PUT', { lat: e.latlng.lat, lng: e.latlng.lng });
            }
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
