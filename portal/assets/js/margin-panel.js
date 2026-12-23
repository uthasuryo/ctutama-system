/* Panel "Ubah perhitungan" di halaman proyek — dibuka di atas halaman, tanpa pindah halaman.
   Rumus memakai window.ctuCalc (margin-calc.js), sama persis dengan kalkulator lengkap. */
(() => {
  'use strict';
  const $ = id => document.getElementById(id);
  const panel = $('marginPanel'), dataEl = $('mpData');
  if (!panel || !dataEl || !window.ctuCalc) return;
  const D = JSON.parse(dataEl.textContent);
  const sheet = panel.querySelector('.mp__sheet'), body = $('mpBody');
  const mobile = () => window.matchMedia('(max-width: 720px)').matches;

  /* ---------- format ---------- */
  const rp = n => (n < 0 ? '−' : '') + 'Rp ' + Math.round(Math.abs(n)).toLocaleString('id-ID');
  const pc = n => (n === null || !isFinite(n)) ? '–' : n.toLocaleString('id-ID', { maximumFractionDigits: 1 }) + '%';
  const digits = v => { const d = String(v || '').replace(/\D/g, ''); return d ? Number(d) : 0; };
  const fmtMoney = n => (Math.round(n) || 0) ? Math.round(n).toLocaleString('id-ID') : '';
  const num = v => { const n = parseFloat(String(v).replace(',', '.')); return isNaN(n) ? 0 : n; };
  const esc = s => String(s).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');
  const clone = o => JSON.parse(JSON.stringify(o));

  let I = null, initial = '', isOpen = false, busy = false, poppedByUs = false, lastFocus = null;

  /* ---------- tombol segmen ---------- */
  const segs = {};
  panel.querySelectorAll('.mseg').forEach(g => {
    segs[g.dataset.field] = g;
    g.addEventListener('click', e => {
      const b = e.target.closest('button'); if (!b) return;
      setSeg(g.dataset.field, b.dataset.v);
      onField(g.dataset.field);
    });
    g.addEventListener('keydown', e => {   // panah kiri/kanan seperti radio
      if (!['ArrowLeft', 'ArrowRight'].includes(e.key)) return;
      const bs = [...g.querySelectorAll('button')], i = bs.findIndex(b => b.getAttribute('aria-checked') === 'true');
      const n = bs[(i + (e.key === 'ArrowRight' ? 1 : bs.length - 1)) % bs.length];
      e.preventDefault(); n.click(); n.focus();
    });
  });
  function setSeg(field, v) {
    v = String(v);
    segs[field].querySelectorAll('button').forEach(b => {
      const on = b.dataset.v === v;
      b.setAttribute('aria-checked', String(on)); b.tabIndex = on ? 0 : -1;
    });
  }
  const segVal = field => (segs[field].querySelector('[aria-checked="true"]') || {}).dataset?.v;

  /* ---------- isi & baca formulir ---------- */
  function fill() {
    $('mpJual').value = fmtMoney(I.jual);
    setSeg('jualMode', I.jualMode); setSeg('jenis', I.jenis);
    setSeg('ppn', I.ppn); setSeg('pem', I.pem ? 1 : 0); setSeg('scheme', I.scheme);
    $('mpWh').value = I.wh; $('mpRate').value = I.rate; $('mpKRate').value = I.kRate;
    $('mpTarget').value = I.target; $('mpYear').value = I.year;
    renderRows(); ui();
  }
  function read() {
    return {
      name: I.name, jenis: segVal('jenis'), jual: digits($('mpJual').value), jualMode: segVal('jualMode'),
      ppn: +segVal('ppn'), wh: num($('mpWh').value), kRate: $('mpKRate').value, pem: +segVal('pem'),
      costMode: 'in', scheme: segVal('scheme'), rate: num($('mpRate').value),
      target: num($('mpTarget').value), year: parseInt($('mpYear').value, 10) || new Date().getFullYear(),
      rows: I.rows.map(r => ({ n: r.n, a: Number(r.a) || 0, f: !!r.f })),
    };
  }

  /* ---------- baris biaya ---------- */
  function renderRows() {
    const box = $('mpRows');
    box.innerHTML = I.rows.map((r, i) => `
      <div class="mrow" data-i="${i}">
        <div class="mrow__top">
          <input class="mrow__n" data-k="n" value="${esc(r.n)}" placeholder="Nama biaya" aria-label="Nama biaya ${i + 1}">
          <button type="button" class="mrow__del" data-del="${i}" aria-label="Hapus ${esc(r.n || 'biaya')}">×</button>
        </div>
        <div class="mrow__bot">
          <span class="mrow__rp">Rp</span>
          <input class="mrow__a" data-k="a" inputmode="numeric" value="${fmtMoney(r.a)}" placeholder="0" aria-label="Nominal ${esc(r.n || 'biaya')}">
          <label class="mtoggle" title="Berfaktur pajak: PPN masukan dikreditkan"><input type="checkbox" data-k="f"${r.f ? ' checked' : ''}><i></i><span>Faktur PPN</span></label>
        </div>
        <small class="mrow__ppn" data-ppn="${i}"${r.f ? '' : ' hidden'}></small>
        ${i === 0 ? '<span class="mrow__tag">harga pokok</span>' : ''}
      </div>`).join('') || '<p class="mp__empty">Belum ada biaya. Tambahkan minimal satu biaya.</p>';
  }
  $('mpRows').addEventListener('input', e => {
    const row = e.target.closest('.mrow'); if (!row) return;
    const k = e.target.dataset.k, i = +row.dataset.i;
    if (k === 'a') { const v = digits(e.target.value); e.target.value = fmtMoney(v); I.rows[i].a = v; }
    else if (k === 'f') I.rows[i].f = e.target.checked;
    else I.rows[i].n = e.target.value;
    calc();
  });
  $('mpRows').addEventListener('click', e => {
    const d = e.target.closest('[data-del]'); if (!d) return;
    const i = +d.dataset.del, removed = I.rows.splice(i, 1)[0];
    renderRows(); calc();
    toast('“' + (removed.n || 'Biaya') + '” dihapus', 'Urungkan', () => { I.rows.splice(i, 0, removed); renderRows(); calc(); });
  });
  $('mpAdd').addEventListener('click', () => {
    I.rows.push({ n: '', a: 0, f: false }); renderRows(); calc();
    const ins = $('mpRows').querySelectorAll('.mrow__n'), last = ins[ins.length - 1];
    last.focus(); last.closest('.mrow').scrollIntoView({ block: 'nearest', behavior: 'smooth' });
  });

  /* ---------- kolom lain ---------- */
  $('mpJual').addEventListener('input', e => { const v = digits(e.target.value); e.target.value = fmtMoney(v); calc(); });
  ['mpWh', 'mpRate', 'mpKRate', 'mpTarget', 'mpYear'].forEach(id => { $(id).addEventListener('input', calc); $(id).addEventListener('change', calc); });

  function onField(field) {
    if (field === 'scheme') $('mpRate').value = segVal('scheme') === 'badan' ? 22 : 0.5;
    if (field === 'jenis') {
      const j = segVal('jenis');
      if (j === 'j' && num($('mpWh').value) === 0) $('mpWh').value = 2;
      if (j === 'b' && num($('mpWh').value) === 2) $('mpWh').value = 0;
      offerTemplate(j);
    }
    ui(); calc();
  }
  // Tawarkan contoh daftar biaya saat jenis proyek diganti (tidak memaksa)
  function offerTemplate(j) {
    const h = $('mpJenisHint');
    const label = { b: 'pengadaan barang', j: 'jasa / IT', k: 'konstruksi' }[j];
    h.innerHTML = `Ingin memakai contoh daftar biaya untuk ${label}? <button type="button" class="link" id="mpTpl">Pakai contoh</button>`;
    $('mpTpl').addEventListener('click', () => {
      const base = digits($('mpJual').value) || 1e8, old = clone(I.rows);
      I.rows = D.defaults[j].map(r => ({ n: r.n, a: Math.round(r.a * base / 1e8), f: r.f }));
      renderRows(); calc(); h.textContent = '';
      toast('Daftar biaya diganti contoh', 'Urungkan', () => { I.rows = old; renderRows(); calc(); });
    });
  }

  function ui() {
    const j = segVal('jenis'), k = j === 'k';
    panel.querySelectorAll('[data-show="nonk"]').forEach(el => { el.hidden = k; });
    panel.querySelectorAll('[data-show="k"]').forEach(el => { el.hidden = !k; });
    $('mpWhLabel').textContent = j === 'j' ? 'PPh 23 dipotong klien (%)' : 'PPh 22 dipungut klien (%)';
    $('mpRateLabel').textContent = segVal('scheme') === 'badan' ? 'Tarif PPh Badan (%)' : 'Tarif PPh Final (%)';
    $('mpTaxHint').textContent = k
      ? 'PPh final konstruksi dihitung dari nilai kontrak tanpa PPN dan dipotong klien. Laba proyek ini tidak kena PPh Badan lagi.'
      : j === 'j'
        ? 'Jasa teknik/IT ke klien berbadan hukum umumnya dipotong PPh 23 sebesar 2%. Potongan ini kredit pajak, bukan beban.'
        : 'PPh 22 sekitar 1,5% bila klien instansi pemerintah/BUMN; 0 untuk klien swasta. Ini kredit pajak, bukan beban.';
  }

  /* ---------- hitung ---------- */
  function ppnHints(i) {
    const r = (+i.ppn || 11) / 100;
    $('mpRows').querySelectorAll('.mrow__ppn').forEach(el => {
      const x = i.rows[+el.dataset.ppn];
      el.hidden = !(x && x.f);
      if (!el.hidden) { const n = x.a / (1 + r); el.textContent = 'Biaya ' + rp(n) + ' + PPN masukan ' + rp(x.a - n); }
    });
  }
  function calc() {
    const i = read(), c = window.ctuCalc(i), dirty = JSON.stringify(i) !== initial;
    ppnHints(i);
    const np = $('mpNp');
    np.textContent = rp(c.np); np.classList.toggle('neg', c.np < 0);
    let meta = pc(c.npm) + ' margin';
    if (D.saved) {
      const d = Math.round(c.np - D.saved.np);
      meta += Math.abs(d) >= 1 ? ` · <em class="${d > 0 ? 'up' : 'down'}">${d > 0 ? '▲' : '▼'} ${rp(Math.abs(d)).replace('−', '')}</em> dari tersimpan` : ' · sama dengan tersimpan';
    } else meta += ' · belum disimpan';
    $('mpMeta').innerHTML = meta;
    const ppnFaktur = i.rows.filter(r => r.f).length;
    $('mpCostSum').textContent = rp(c.cost) + (ppnFaktur ? ' · PPN masukan ' + rp(c.ppnIn) : '');
    $('mpRNet').textContent = rp(c.net); $('mpRCost').textContent = rp(c.cost);
    $('mpREbt').textContent = rp(c.ebt); $('mpREbt').classList.toggle('neg', c.ebt < 0);
    $('mpRPphL').textContent = c.kon ? 'PPh final konstruksi' : (c.scheme === 'final' ? 'PPh final 0,5%' : 'PPh Badan');
    $('mpRPph').textContent = rp(c.pph);
    $('mpRPpn').textContent = c.pem ? 'Disetor klien · ' + rp(c.ppnByClient) : (c.pn > 0 ? 'Kurang bayar ' + rp(c.pn) : c.pn < 0 ? 'Lebih bayar ' + rp(-c.pn) : 'Nihil');
    $('mpRCash').textContent = rp(c.cashOut);
    const save = $('mpSave');
    save.disabled = busy || (!dirty && !!D.saved) || !i.jual;
    save.querySelector('span').textContent = busy ? 'Menyimpan…' : (D.saved ? (dirty ? 'Simpan' : 'Tersimpan') : 'Simpan');
    panel.classList.toggle('is-dirty', dirty);
    return dirty;
  }
  const isDirty = () => isOpen && JSON.stringify(read()) !== initial;

  /* ---------- buka / tutup ---------- */
  function open() {
    if (isOpen) return;
    lastFocus = document.activeElement;
    I = clone(D.inputs);
    fill();
    initial = JSON.stringify(read());
    $('mpJenisHint').textContent = '';
    hideConfirm();
    calc();
    panel.hidden = false;
    document.documentElement.classList.add('mp-lock');
    requestAnimationFrame(() => panel.classList.add('is-open'));
    isOpen = true;
    body.scrollTop = 0;
    history.pushState({ mp: 1 }, '');
    setTimeout(() => (mobile() ? sheet : $('mpJual')).focus({ preventScroll: true }), 60);
  }
  function close(fromPop) {
    if (!isOpen) return;
    isOpen = false;
    panel.classList.remove('is-open');
    document.documentElement.classList.remove('mp-lock');
    setTimeout(() => { if (!isOpen) panel.hidden = true; sheet.style.transform = ''; }, 260);
    if (!fromPop && history.state && history.state.mp) { poppedByUs = true; history.back(); }
    if (lastFocus && lastFocus.focus) lastFocus.focus({ preventScroll: true });
  }
  function requestClose() {
    if (busy) return;
    if (isDirty()) { showConfirm(); return false; }
    close(false); return true;
  }
  function showConfirm() { $('mpConfirm').hidden = false; $('mpKeep').focus(); }
  function hideConfirm() { $('mpConfirm').hidden = true; }
  $('mpKeep').addEventListener('click', () => { hideConfirm(); sheet.style.transform = ''; });
  $('mpDiscard').addEventListener('click', () => { hideConfirm(); close(false); });

  // Tombol Kembali (Android/browser) menutup panel, bukan meninggalkan halaman
  window.addEventListener('popstate', () => {
    if (poppedByUs) { poppedByUs = false; return; }
    if (!isOpen) return;
    if (isDirty()) { history.pushState({ mp: 1 }, ''); showConfirm(); }
    else close(true);
  });

  document.addEventListener('click', e => {
    const o = e.target.closest('[data-mp-open]');
    if (o) { e.preventDefault(); open(); return; }
    if (isOpen && e.target.closest('[data-mp-close]')) requestClose();
  });
  $('mpFull').addEventListener('click', e => {
    if (!isDirty()) { isOpen = false; return; }
    e.preventDefault();
    const href = e.currentTarget.href;
    window.ctuConfirm('Perubahan di panel belum disimpan. Tetap buka halaman Rencana Margin?', { title: 'Perubahan belum disimpan', ok: 'Buka tanpa menyimpan', danger: false })
      .then(ok => { if (ok) { isOpen = false; location.href = href; } });
  });

  document.addEventListener('keydown', e => {
    if (!isOpen) return;
    if (e.key === 'Escape') { e.preventDefault(); if (!$('mpConfirm').hidden) hideConfirm(); else requestClose(); }
    if (e.key === 'Tab') {   // fokus tetap di dalam panel
      const f = [...sheet.querySelectorAll('button:not([disabled]), input, select, summary, a[href], [tabindex="0"]')].filter(x => x.offsetParent !== null);
      if (!f.length) return;
      if (e.shiftKey && document.activeElement === f[0]) { e.preventDefault(); f[f.length - 1].focus(); }
      else if (!e.shiftKey && document.activeElement === f[f.length - 1]) { e.preventDefault(); f[0].focus(); }
    }
    if (e.key === 'Enter' && e.target.matches('.mp__sheet input') && (e.ctrlKey || e.metaKey)) $('mpSave').click();
  });

  // Geser ke bawah dari kepala panel untuk menutup (HP)
  let dragY = null, dy = 0;
  $('mpHead').addEventListener('pointerdown', e => {
    if (!mobile() || e.target.closest('button')) return;
    dragY = e.clientY; dy = 0; sheet.style.transition = 'none'; $('mpHead').setPointerCapture(e.pointerId);
  });
  $('mpHead').addEventListener('pointermove', e => {
    if (dragY === null) return;
    dy = Math.max(0, e.clientY - dragY); sheet.style.transform = `translateY(${dy}px)`;
  });
  const endDrag = () => {
    if (dragY === null) return;
    dragY = null; sheet.style.transition = '';
    if (dy > 110) { if (requestClose() === false) sheet.style.transform = ''; }
    else sheet.style.transform = '';
  };
  $('mpHead').addEventListener('pointerup', endDrag);
  $('mpHead').addEventListener('pointercancel', endDrag);

  /* ---------- simpan ---------- */
  $('mpSave').addEventListener('click', async () => {
    if (busy) return;
    const inputs = read();
    if (!inputs.jual) { $('mpJual').focus(); toast('Isi nilai kontrak terlebih dahulu.'); return; }
    busy = true; calc();
    const fd = new FormData();
    fd.append('_csrf', D.csrf); fd.append('action', 'save_calc'); fd.append('project_id', D.project);
    fd.append('inputs', JSON.stringify(inputs));
    let res = null;
    try {
      const r = await fetch(D.url, { method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json' } });
      res = await r.json().catch(() => null);
      if (!res) throw new Error(r.status === 403 ? 'Sesi formulir kedaluwarsa. Muat ulang halaman lalu coba lagi.' : 'Sesi berakhir atau server tidak merespons. Muat ulang halaman.');
      if (!res.ok) throw new Error(res.error || 'Gagal menyimpan.');
    } catch (err) {
      busy = false; calc();
      toast(err.message || 'Koneksi terputus. Coba lagi.');
      return;
    }
    D.inputs = res.inputs; D.saved = { np: res.np, npm: res.npm };
    initial = JSON.stringify(read());
    await refreshLive();
    busy = false;
    close(false);
    toast(res.message);
  });

  // Perbarui bagian halaman yang terpengaruh tanpa memuat ulang
  async function refreshLive() {
    try {
      const html = await (await fetch(location.href, { credentials: 'same-origin', headers: { Accept: 'text/html' } })).text();
      const doc = new DOMParser().parseFromString(html, 'text/html');
      doc.querySelectorAll('[data-live]').forEach(n => {
        const cur = document.querySelector(`[data-live="${n.dataset.live}"]`);
        const imp = document.importNode(n, true);
        if (cur) cur.replaceWith(imp);
        else if (n.dataset.live === 'rincian' && document.querySelector('.cols--detail')) document.querySelector('.cols--detail').before(imp);
        else return;
        imp.classList.add('is-updated');
        setTimeout(() => imp.classList.remove('is-updated'), 1600);
      });
      document.dispatchEvent(new Event('live:updated'));
      const nd = doc.getElementById('mpData');
      if (nd) { const fresh = JSON.parse(nd.textContent); D.csrf = fresh.csrf; }
      const t = panel.querySelector('.mp__title small'); if (t) t.textContent = 'Ubah perhitungan margin';
    } catch (e) { /* halaman tetap benar setelah dimuat ulang manual */ }
  }

  /* ---------- notifikasi kecil ---------- */
  let toastTimer = null;
  function toast(msg, actionLabel, action) {
    const t = $('toast');
    t.replaceChildren();
    const s = document.createElement('span'); s.textContent = msg; t.append(s);
    if (actionLabel) {
      const b = document.createElement('button'); b.type = 'button'; b.textContent = actionLabel;
      b.addEventListener('click', () => { action(); t.hidden = true; });
      t.append(b);
    }
    t.hidden = false; t.classList.remove('is-in'); void t.offsetWidth; t.classList.add('is-in');
    clearTimeout(toastTimer); toastTimer = setTimeout(() => { t.hidden = true; }, actionLabel ? 6000 : 4000);
  }

  // Buka langsung bila diminta lewat #hitung (mis. dari tautan lain)
  if (location.hash === '#hitung') { history.replaceState(null, '', location.pathname + location.search); open(); }
})();
