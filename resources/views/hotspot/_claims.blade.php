{{-- Klaim voucher rusak dari reseller + bukti pemakaian RADIUS. Dipakai di pop-up Generate Voucher & form Penagihan. --}}
<div class="border rounded p-2 mt-2" data-claims>
    <label class="form-label small fw-semibold mb-1" for="{{ $id }}_codes"><i class="bi bi-exclamation-octagon me-1"></i>Voucher yang diklaim rusak oleh reseller <span class="text-muted fw-normal">(opsional)</span></label>
    <div class="input-group input-group-sm">
        <textarea id="{{ $id }}_codes" class="form-control" rows="2" data-claims-codes placeholder="Ketik/tempel kode voucher, pisahkan spasi, koma, atau baris baru"></textarea>
        <button type="button" class="btn btn-outline-secondary" data-claims-check><i class="bi bi-search me-1"></i>Cek bukti</button>
    </div>
    <div class="small mt-2" data-claims-result></div>
</div>

@once
<script>
// Cek bukti pemakaian voucher yang diklaim rusak, lalu tulis keputusan (setuju/tolak) sebagai input tersembunyi di form.
window.VoucherClaims = {
    attach(box, form, params, onChange) {
        box._claims = { params, onChange }; // dipasang ulang (mis. pop-up dibuka lagi): cukup perbarui callback
        if (box.dataset.attached) { return; }
        box.dataset.attached = '1';
        const result = box.querySelector('[data-claims-result]');
        const esc = t => String(t ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        const dur = s => s >= 3600 ? `${Math.floor(s / 3600)} jam ${Math.floor(s % 3600 / 60)} mnt` : s >= 60 ? `${Math.floor(s / 60)} mnt` : `${s} dtk`;
        const mb = b => b >= 1073741824 ? (b / 1073741824).toFixed(2) + ' GB' : (b / 1048576).toFixed(1) + ' MB';
        const verdict = { terbukti_dipakai: ['bg-danger', 'Terbukti dipakai'], kemungkinan_rusak: ['bg-warning text-dark', 'Kemungkinan rusak'], tidak_pernah_login: ['bg-secondary', 'Tidak pernah login'] };
        const sync = () => {
            form.querySelectorAll('[data-claim-input]').forEach(i => i.remove());
            let approved = 0;
            result.querySelectorAll('[data-claim-row]').forEach(row => {
                const ok = row.querySelector('input[type=checkbox]').checked;
                approved += ok ? 1 : 0;
                const hidden = Object.assign(document.createElement('input'), { type: 'hidden', name: ok ? 'rusak_setuju[]' : 'rusak_tolak[]', value: row.dataset.claimRow });
                hidden.setAttribute('data-claim-input', '');
                form.appendChild(hidden);
            });
            box._claims.onChange?.(approved);
        };
        box.querySelector('[data-claims-check]').addEventListener('click', async () => {
            const codes = box.querySelector('[data-claims-codes]').value.trim();
            if (!codes) { result.innerHTML = ''; sync(); return; }
            result.innerHTML = '<span class="text-muted">Memeriksa…</span>';
            try {
                const res = await fetch(@json(route('vouchers.claim-check')) + '?' + new URLSearchParams({ ...box._claims.params(), codes }), { headers: { Accept: 'application/json' } });
                if (!res.ok) { throw new Error((await res.json().catch(() => ({}))).message || 'Gagal memeriksa voucher.'); }
                const rows = await res.json();
                result.innerHTML = '<div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Kode</th><th>Bukti pemakaian</th><th class="text-center">Setujui rusak</th></tr></thead><tbody>'
                    + rows.map(r => r.error
                        ? `<tr><td class="font-monospace">${esc(r.kode)}</td><td colspan="2" class="text-danger">${esc(r.error)}</td></tr>`
                        : `<tr data-claim-row="${esc(r.kode)}"><td class="font-monospace">${esc(r.kode)}</td><td>`
                            + `<span class="badge ${verdict[r.bukti.kesimpulan][0]}">${verdict[r.bukti.kesimpulan][1]}</span> `
                            + (r.bukti.sesi ? `${r.bukti.sesi}x login, pertama ${esc(r.bukti.login_pertama)} · ${dur(r.bukti.detik)} · ${mb(r.bukti.bytes)} · ${r.bukti.perangkat.length} perangkat <span class="text-muted">${esc(r.bukti.perangkat.join(', '))}</span>` : '')
                            + `</td><td class="text-center"><input class="form-check-input" type="checkbox" aria-label="Setujui ${esc(r.kode)} rusak" ${r.bukti.kesimpulan !== 'terbukti_dipakai' ? 'checked' : ''}></td></tr>`
                    ).join('') + '</tbody></table></div><div class="text-muted mt-1">Dicentang = dikeluarkan dari tagihan & voucher dinonaktifkan. Tidak dicentang = klaim ditolak, tetap ditagih. Semua tercatat.</div>';
                result.querySelectorAll('input[type=checkbox]').forEach(c => c.addEventListener('change', sync));
            } catch (e) {
                result.innerHTML = `<span class="text-danger">${esc(e.message)}</span>`;
            }
            sync();
        });
    },
};
</script>
@endonce
