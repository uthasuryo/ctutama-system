/* Unggahan tahan sinyal lemah — Portal CTU.
   - Semua file dikirim bertahap ke upload-chunk.php (bukan sekaligus), sehingga putus di tengah
     tidak mengulang dari nol.
   - Ukuran potongan menyesuaikan kecepatan jaringan (256 KB – batas server).
   - Saat sinyal hilang, unggahan menunggu koneksi kembali lalu lanjut sendiri; bila tetap gagal,
     tombol "Lanjutkan" meneruskan dari potongan terakhir yang sudah sampai.
   - Foto dari kamera HP dikecilkan dulu di perangkat (maks. 2560 px) sebelum dikirim.
   - Sebelum formulir disimpan, koneksi & sesi dicek dulu agar isian tidak hilang. */
(() => {
  'use strict';
  const cfg = document.body.dataset;
  if (!cfg.chunkUrl || !window.fetch || !window.FormData || !Blob.prototype.slice) return;

  const MAXCHUNK = Math.max(262144, parseInt(cfg.chunkSize, 10) || 2097152);
  const MINCHUNK = 262144;
  const MAX = parseInt(cfg.maxUpload, 10) || 0;
  const IMG_MAX_PX = 2560, IMG_QUALITY = 0.85, IMG_MIN_BYTES = 1048576;
  const mb = b => b >= 1048576 ? (b / 1048576).toLocaleString('id-ID', { maximumFractionDigits: 1 }) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB';
  const rid = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), x => x.toString(16).padStart(2, '0')).join('');
  const sleep = ms => new Promise(r => setTimeout(r, ms));
  const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; };
  const online = () => navigator.onLine !== false;
  const waitOnline = signal => online() ? Promise.resolve() : new Promise((res, rej) => {
    const on = () => { window.removeEventListener('online', on); res(); };
    window.addEventListener('online', on);
    signal && signal.addEventListener('abort', () => { window.removeEventListener('online', on); rej(new DOMException('aborted', 'AbortError')); }, { once: true });
  });

  let busy = false;
  window.addEventListener('beforeunload', e => { if (busy) { e.preventDefault(); e.returnValue = ''; } });

  // Periksa ukuran begitu file dipilih (foto akan dikecilkan, jadi hanya non-foto yang diperiksa ketat)
  document.addEventListener('change', e => {
    const inp = e.target;
    if (!(inp instanceof HTMLInputElement) || inp.type !== 'file' || !MAX) return;
    const big = Array.from(inp.files).filter(f => f.size > MAX && !isPhoto(f));
    inp.setCustomValidity(big.length ? big.map(f => f.name + ' (' + mb(f.size) + ')').join(', ') + ' melebihi batas ' + mb(MAX) + '.' : '');
    if (big.length) inp.reportValidity();
  });

  /* ---------- Kecilkan foto di perangkat ---------- */
  function isPhoto(f) { return /^image\/(jpeg|png|webp)$/i.test(f.type); }
  async function shrinkPhoto(f) {
    if (!isPhoto(f) || f.size < IMG_MIN_BYTES || !window.createImageBitmap) return f;
    try {
      const bmp = await createImageBitmap(f, { imageOrientation: 'from-image' });
      const scale = Math.min(1, IMG_MAX_PX / Math.max(bmp.width, bmp.height));
      const w = Math.round(bmp.width * scale), h = Math.round(bmp.height * scale);
      const cv = document.createElement('canvas'); cv.width = w; cv.height = h;
      const cx = cv.getContext('2d');
      cx.fillStyle = '#fff'; cx.fillRect(0, 0, w, h); // PNG transparan → latar putih
      cx.drawImage(bmp, 0, 0, w, h);
      bmp.close && bmp.close();
      const blob = await new Promise(r => cv.toBlob(r, 'image/jpeg', IMG_QUALITY));
      if (!blob || blob.size >= f.size * 0.9) return f; // tidak lebih kecil: pakai asli
      return new File([blob], f.name.replace(/\.(png|webp|jpe?g)$/i, '') + '.jpg', { type: 'image/jpeg', lastModified: f.lastModified });
    } catch (err) {
      return f;
    }
  }

  /* ---------- Kirim satu potongan, ulang otomatis ---------- */
  async function sendChunk(fd, signal, ui) {
    let wait = 1500, fails = 0;
    for (;;) {
      if (!online()) { ui.wait('Sinyal hilang. Menunggu koneksi kembali…'); await waitOnline(signal); ui.wait('Koneksi kembali, melanjutkan…'); }
      let res = null, data = null;
      const t = new AbortController();
      const timer = setTimeout(() => t.abort(), 60000); // potongan macet > 60 detik dianggap gagal
      const onAbort = () => t.abort();
      signal.addEventListener('abort', onAbort, { once: true });
      try {
        res = await fetch(cfg.chunkUrl, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': cfg.csrf }, signal: t.signal });
        data = await res.json().catch(() => null);
      } catch (err) {
        if (signal.aborted) throw err;
      } finally {
        clearTimeout(timer); signal.removeEventListener('abort', onAbort);
      }
      if (res && res.ok && data && data.ok) return data;
      if (res && res.status === 409 && data && data.error === 'resume') return data; // server minta lanjut dari posisi lain
      if (res && [400, 403, 405, 409, 413].includes(res.status)) { const e = new Error((data && data.error) || 'Unggahan ditolak server (' + res.status + ').'); e.permanent = true; throw e; }
      fails++;
      if (fails >= 8 && online()) throw new Error('Koneksi terlalu lemah.');
      ui.wait('Koneksi terganggu, mencoba lagi (' + fails + ')…');
      await sleep(wait);
      wait = Math.min(wait * 1.8, 20000);
    }
  }

  /* ---------- Unggah satu file (bisa dilanjutkan) ---------- */
  async function uploadItem(item, signal, ui, progress) {
    let chunk = item.chunk || Math.min(MAXCHUNK, 1048576);
    while (item.received < item.file.size) {
      const end = Math.min(item.file.size, item.received + chunk);
      const fd = new FormData();
      fd.append('id', item.id); fd.append('offset', item.received); fd.append('size', item.file.size); fd.append('name', item.file.name);
      fd.append('chunk', item.file.slice(item.received, end), 'chunk');
      const t0 = performance.now();
      const r = await sendChunk(fd, signal, ui);
      const secs = (performance.now() - t0) / 1000;
      item.received = typeof r.received === 'number' ? r.received : end;
      // Sesuaikan ukuran potongan: cepat → besarkan, lambat → kecilkan
      if (secs < 3 && chunk < MAXCHUNK) chunk = Math.min(MAXCHUNK, chunk * 2);
      else if (secs > 12 && chunk > MINCHUNK) chunk = Math.max(MINCHUNK, Math.round(chunk / 2));
      item.chunk = chunk;
      progress(item.received);
      if (r.done) { item.token = r.token; return; }
    }
  }

  /* ---------- Cek koneksi & sesi sebelum menyimpan formulir ---------- */
  // Hanya menunggu bila jaringan benar-benar putus; jawaban apa pun dari server berarti server terjangkau.
  async function pingUntilOk(signal, ui) {
    let wait = 1500;
    for (let i = 0; ; i++) {
      await waitOnline(signal);
      const t = new AbortController();
      const timer = setTimeout(() => t.abort(), 15000);
      const onAbort = () => t.abort();
      signal.addEventListener('abort', onAbort, { once: true });
      try {
        const fd = new FormData(); fd.append('cek', '1');
        const r = await fetch(cfg.chunkUrl, { method: 'POST', body: fd, credentials: 'same-origin', cache: 'no-store', headers: { 'X-CSRF-Token': cfg.csrf }, signal: t.signal });
        const d = await r.json().catch(() => null);
        if (r.status === 403 && d && /^Sesi berakhir/.test(d.error || '')) throw new Error('Sesi berakhir. Masuk lagi di tab lain, lalu tekan Lanjutkan.');
        return;
      } catch (err) {
        if (signal.aborted) throw err;
        if (err.message && err.message.startsWith('Sesi')) throw err;
      } finally { clearTimeout(timer); signal.removeEventListener('abort', onAbort); }
      if (i >= 5) return; // jangan menahan terlalu lama: biarkan formulir dikirim
      ui.wait('Menunggu koneksi untuk menyimpan…');
      await sleep(wait); wait = Math.min(wait * 1.8, 15000);
    }
  }

  document.querySelectorAll('form[enctype="multipart/form-data"]').forEach(form => {
    form.addEventListener('submit', e => {
      if (e.defaultPrevented || form.dataset.chunked === '1') return;
      const inputs = Array.from(form.querySelectorAll('input[type=file]')).filter(i => !i.disabled && i.files.length);
      if (!inputs.length) return; // tanpa file: kirim biasa
      e.preventDefault();
      const state = form._up && form._up.sig === sigOf(inputs) ? form._up : newState(form, inputs, e.submitter);
      run(form, state);
    });
  });

  function sigOf(inputs) { return inputs.map(i => Array.from(i.files).map(f => f.name + f.size + f.lastModified).join('|')).join('#'); }
  function newState(form, inputs, submitter) {
    const items = inputs.flatMap(inp => Array.from(inp.files).map(f => ({ inp, orig: f, file: null, id: rid(), received: 0, token: null, chunk: 0 })));
    return (form._up = { sig: sigOf(inputs), inputs, items, submitter });
  }

  async function run(form, st) {
    if (form._upq) form._upq.remove();
    busy = true;
    const buttons = Array.from(form.querySelectorAll('button, input[type=submit]'));
    buttons.forEach(b => { if (b.dataset.wasDisabled === undefined) b.dataset.wasDisabled = b.disabled ? '1' : ''; b.disabled = true; });

    // Panel progres
    const box = el('div', 'upq'); box.setAttribute('role', 'status'); box.setAttribute('aria-live', 'polite');
    const head = el('div', 'upq__head');
    const title = el('b', null, 'Menyiapkan ' + st.items.length + ' file…');
    const cancel = el('button', 'link', 'Batalkan'); cancel.type = 'button';
    head.append(title, cancel);
    const bar = el('div', 'upq__bar'); const fill = el('i'); bar.append(fill);
    const meta = el('small', 'muted', 'Jangan tutup halaman ini sampai selesai.');
    const list = el('ul', 'upq__list');
    const actions = el('div', 'upq__act'); actions.hidden = true;
    box.append(head, bar, meta, list, actions);
    (st.submitter && st.submitter.parentElement || form).before(box);
    form._upq = box;
    box.scrollIntoView({ block: 'nearest', behavior: 'smooth' });

    const rows = st.items.map(it => {
      const li = el('li'); const name = el('span', 'upq__name', it.orig.name); const state = el('small', 'muted', 'menunggu · ' + mb(it.orig.size));
      const b = el('div', 'upq__bar upq__bar--sm'); const fi = el('i'); b.append(fi);
      li.append(name, state, b); list.append(li);
      return { li, state, fill: fi };
    });

    const ctrl = new AbortController();
    cancel.onclick = () => ctrl.abort();
    const restore = () => { busy = false; buttons.forEach(b => { b.disabled = b.dataset.wasDisabled === '1'; delete b.dataset.wasDisabled; }); };

    try {
      // 1. Kecilkan foto (sekali saja; dipakai lagi saat melanjutkan)
      for (let k = 0; k < st.items.length; k++) {
        const it = st.items[k];
        if (it.file) continue;
        if (isPhoto(it.orig) && it.orig.size >= IMG_MIN_BYTES) rows[k].state.textContent = 'mengecilkan foto…';
        it.file = await shrinkPhoto(it.orig);
        const big = MAX && it.file.size > MAX;
        rows[k].state.textContent = (it.file !== it.orig ? 'dikecilkan ' + mb(it.orig.size) + ' → ' : '') + mb(it.file.size);
        if (big) { const er = new Error(it.orig.name + ' melebihi batas ' + mb(MAX) + '.'); er.permanent = true; throw er; }
      }
      const sum = st.items.reduce((a, x) => a + x.file.size, 0);
      title.textContent = 'Mengunggah ' + st.items.length + ' file · ' + mb(sum);
      const t0 = Date.now(), base = st.items.reduce((a, x) => a + x.received, 0);
      const render = () => {
        const sent = st.items.reduce((a, x) => a + x.received, 0);
        fill.style.width = (sent / sum * 100).toFixed(1) + '%';
        const secs = (Date.now() - t0) / 1000;
        const speed = (sent - base) / Math.max(secs, 0.5);
        const left = speed > 0 ? Math.round((sum - sent) / speed) : 0;
        meta.textContent = mb(sent) + ' dari ' + mb(sum) + ' · ' + Math.round(sent / sum * 100) + '%' + (sent < sum && secs > 3 && speed > 0 ? ' · sisa ±' + (left >= 60 ? Math.ceil(left / 60) + ' menit' : left + ' detik') : '') + ' — jangan tutup halaman ini.';
      };
      render();

      // 2. Unggah bertahap
      for (let k = 0; k < st.items.length; k++) {
        const it = st.items[k], ui = rows[k];
        if (it.token) { ui.li.classList.add('is-done'); ui.state.textContent = 'terunggah · ' + mb(it.file.size); ui.fill.style.width = '100%'; continue; }
        ui.li.classList.add('is-active'); ui.state.textContent = 'mengunggah…';
        const uiApi = { wait: msg => { ui.state.textContent = msg; meta.textContent = msg; } };
        await uploadItem(it, ctrl.signal, uiApi, n => {
          ui.fill.style.width = (n / it.file.size * 100).toFixed(1) + '%';
          ui.state.textContent = Math.round(n / it.file.size * 100) + '% · ' + mb(it.file.size); render();
        });
        ui.li.classList.remove('is-active'); ui.li.classList.add('is-done'); ui.state.textContent = 'terunggah · ' + mb(it.file.size);
      }

      // 3. Pastikan koneksi & sesi siap, lalu simpan formulir
      title.textContent = 'Menyimpan…'; meta.textContent = 'Semua file terkirim, menyimpan data…'; cancel.hidden = true;
      await pingUntilOk(ctrl.signal, { wait: msg => { meta.textContent = msg; } });
      form.querySelectorAll('input[data-chunk-token]').forEach(h => h.remove());
      st.items.forEach(it => { const h = document.createElement('input'); h.type = 'hidden'; h.dataset.chunkToken = '1'; h.name = it.inp.name.replace(/\[\]$/, '') + '__chunked[]'; h.value = it.token; form.append(h); });
      st.inputs.forEach(i => { i.disabled = true; }); // file asli tidak ikut dikirim lagi
      form.dataset.chunked = '1';
      busy = false;
      buttons.forEach(b => { b.disabled = b.dataset.wasDisabled === '1'; delete b.dataset.wasDisabled; });
      if (form.requestSubmit) form.requestSubmit(st.submitter && st.submitter.form === form ? st.submitter : undefined); else form.submit();
    } catch (err) {
      restore();
      const aborted = ctrl.signal.aborted;
      box.classList.add('is-error');
      cancel.hidden = true;
      rows.forEach((r, k) => { if (!st.items[k].token) r.li.classList.add('is-failed'); });
      const doneN = st.items.filter(x => x.token).length;
      if (aborted || err.permanent) {
        title.textContent = aborted ? 'Unggahan dibatalkan' : 'Unggahan gagal';
        meta.textContent = aborted ? 'Tidak ada yang disimpan. Tekan tombol simpan lagi untuk mengulang.' : (err.message || String(err));
        if (!aborted) form._up = null; // mulai dari awal untuk kesalahan permanen
      } else {
        title.textContent = 'Unggahan terhenti';
        meta.textContent = (err.message || 'Koneksi terputus.') + ' ' + (doneN ? doneN + ' file sudah sampai. ' : '') + 'Bagian yang sudah terkirim tidak perlu diulang.';
      }
      actions.hidden = false; actions.replaceChildren();
      if (!aborted && !err.permanent) {
        const again = el('button', 'btn btn--primary btn--sm', 'Lanjutkan unggahan'); again.type = 'button';
        again.onclick = () => run(form, st);
        actions.append(again);
      }
      const close = el('button', 'btn btn--ghost btn--sm', 'Tutup'); close.type = 'button';
      close.onclick = () => box.remove();
      actions.append(close);
      // Lanjut otomatis begitu sinyal kembali
      if (!aborted && !err.permanent && !online()) {
        meta.textContent = 'Sinyal hilang. Unggahan akan lanjut otomatis saat koneksi kembali.';
        const on = () => { window.removeEventListener('online', on); if (document.body.contains(box)) run(form, st); };
        window.addEventListener('online', on);
      }
    }
  }
})();
