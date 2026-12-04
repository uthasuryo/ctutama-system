/* Upload bertahap untuk file besar — Portal CTU.
   File dipotong (maks. 4 MB) dan dikirim satu per satu ke upload-chunk.php sehingga
   tidak terkena batas post_max_size / upload_max_filesize server. Setiap potongan
   diulang otomatis bila koneksi terputus. Setelah semua selesai, formulir dikirim
   dengan token pengganti file (<nama>__chunked[]). */
(() => {
  'use strict';
  const cfg = document.body.dataset;
  if (!cfg.chunkUrl || !window.fetch || !window.FormData || !Blob.prototype.slice) return;

  const CHUNK = Math.max(262144, parseInt(cfg.chunkSize, 10) || 2097152);
  const MAX = parseInt(cfg.maxUpload, 10) || 0;
  const mb = b => b >= 1048576 ? (b / 1048576).toLocaleString('id-ID', { maximumFractionDigits: 1 }) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB';
  const rid = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), x => x.toString(16).padStart(2, '0')).join('');
  const sleep = ms => new Promise(r => setTimeout(r, ms));
  const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; };

  let busy = false;
  window.addEventListener('beforeunload', e => { if (busy) { e.preventDefault(); e.returnValue = ''; } });

  // Periksa ukuran begitu file dipilih, sebelum dikirim
  document.addEventListener('change', e => {
    const inp = e.target;
    if (!(inp instanceof HTMLInputElement) || inp.type !== 'file' || !MAX) return;
    const big = Array.from(inp.files).filter(f => f.size > MAX);
    inp.setCustomValidity(big.length ? big.map(f => f.name + ' (' + mb(f.size) + ')').join(', ') + ' melebihi batas ' + mb(MAX) + '.' : '');
    if (big.length) inp.reportValidity();
  });

  async function sendChunk(url, fd, signal, onRetry) {
    let wait = 1000;
    for (let attempt = 1; ; attempt++) {
      let res, data = null;
      try {
        res = await fetch(url, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': cfg.csrf }, signal });
        data = await res.json().catch(() => null);
      } catch (err) {
        if (signal.aborted) throw err;
      }
      if (res && res.ok && data && data.ok) return data;
      // Kesalahan permanen (sesi, ukuran, validasi) tidak perlu diulang
      if (res && [400, 403, 405, 409, 413].includes(res.status)) throw new Error((data && data.error) || 'Unggahan ditolak server (' + res.status + ').');
      if (attempt >= 6) throw new Error((data && data.error) || 'Koneksi terputus. Periksa internet lalu coba lagi.');
      onRetry(attempt);
      await sleep(wait);
      wait = Math.min(wait * 2, 15000);
    }
  }

  async function uploadFile(file, ui, signal, progress) {
    const id = rid();
    const total = Math.max(1, Math.ceil(file.size / CHUNK));
    for (let i = 0; i < total; i++) {
      const fd = new FormData();
      fd.append('id', id); fd.append('index', i); fd.append('total', total);
      fd.append('name', file.name); fd.append('size', file.size);
      fd.append('chunk', file.slice(i * CHUNK, Math.min(file.size, (i + 1) * CHUNK)), 'chunk');
      const r = await sendChunk(cfg.chunkUrl, fd, signal, n => { ui.state.textContent = 'Koneksi terganggu, mencoba lagi (' + n + ')…'; });
      progress(Math.min(file.size, (i + 1) * CHUNK));
      if (r.done) return r.token;
    }
    throw new Error('Unggahan tidak selesai.');
  }

  document.querySelectorAll('form[enctype="multipart/form-data"]').forEach(form => {
    form.addEventListener('submit', async e => {
      if (e.defaultPrevented || form.dataset.chunked === '1') return;
      const inputs = Array.from(form.querySelectorAll('input[type=file]')).filter(i => !i.disabled && i.files.length);
      const files = inputs.flatMap(inp => Array.from(inp.files).map(f => ({ inp, f })));
      const sum = files.reduce((a, x) => a + x.f.size, 0);
      if (!files.length || sum <= CHUNK * 0.9) return; // kecil: kirim biasa

      e.preventDefault();
      if (form._upq) form._upq.remove();
      const submitter = e.submitter;
      busy = true;
      const buttons = Array.from(form.querySelectorAll('button, input[type=submit]'));
      buttons.forEach(b => { b.dataset.wasDisabled = b.disabled ? '1' : ''; b.disabled = true; });

      // Panel progres
      const box = el('div', 'upq');
      const head = el('div', 'upq__head');
      const title = el('b', null, 'Mengunggah ' + files.length + ' file · ' + mb(sum));
      const cancel = el('button', 'link', 'Batalkan'); cancel.type = 'button';
      head.append(title, cancel);
      const bar = el('div', 'upq__bar'); const fill = el('i'); bar.append(fill);
      const meta = el('small', 'muted', 'Jangan tutup halaman ini sampai selesai.');
      const list = el('ul', 'upq__list');
      box.append(head, bar, meta, list);
      (submitter && submitter.parentElement || form).before(box);
      form._upq = box;
      box.scrollIntoView({ block: 'nearest', behavior: 'smooth' });

      const rows = files.map(x => {
        const li = el('li'); const name = el('span', 'upq__name', x.f.name); const state = el('small', 'muted', 'menunggu · ' + mb(x.f.size));
        const b = el('div', 'upq__bar upq__bar--sm'); const fi = el('i'); b.append(fi);
        li.append(name, state, b); list.append(li);
        return { li, state, fill: fi };
      });

      const ctrl = new AbortController();
      cancel.addEventListener('click', () => ctrl.abort());
      const done = new Array(files.length).fill(0);
      const t0 = Date.now();
      const render = () => {
        const sent = done.reduce((a, b) => a + b, 0);
        fill.style.width = (sent / sum * 100).toFixed(1) + '%';
        const secs = (Date.now() - t0) / 1000;
        const speed = sent / Math.max(secs, 0.5);
        const left = speed > 0 ? Math.round((sum - sent) / speed) : 0;
        meta.textContent = mb(sent) + ' dari ' + mb(sum) + ' · ' + Math.round(sent / sum * 100) + '%' + (sent < sum && secs > 2 ? ' · sisa ±' + (left >= 60 ? Math.ceil(left / 60) + ' menit' : left + ' detik') : '') + ' — jangan tutup halaman ini.';
      };

      const restore = () => {
        busy = false;
        buttons.forEach(b => { b.disabled = b.dataset.wasDisabled === '1'; });
      };

      try {
        const tokens = [];
        for (let k = 0; k < files.length; k++) {
          const { inp, f } = files[k]; const ui = rows[k];
          ui.state.textContent = 'mengunggah…'; ui.li.classList.add('is-active');
          const token = await uploadFile(f, ui, ctrl.signal, n => {
            done[k] = n; ui.fill.style.width = (n / f.size * 100).toFixed(1) + '%';
            ui.state.textContent = Math.round(n / Math.max(f.size, 1) * 100) + '% · ' + mb(f.size); render();
          });
          ui.li.classList.remove('is-active'); ui.li.classList.add('is-done'); ui.state.textContent = 'terunggah · ' + mb(f.size);
          tokens.push({ name: inp.name.replace(/\[\]$/, '') + '__chunked[]', token });
        }
        title.textContent = 'Menyimpan…'; meta.textContent = 'Semua file terkirim, sedang diproses server.'; cancel.hidden = true;
        tokens.forEach(t => { const h = document.createElement('input'); h.type = 'hidden'; h.name = t.name; h.value = t.token; form.append(h); });
        inputs.forEach(i => { i.disabled = true; }); // file asli tidak ikut dikirim lagi
        form.dataset.chunked = '1';
        busy = false;
        buttons.forEach(b => { b.disabled = false; });
        if (form.requestSubmit) form.requestSubmit(submitter && submitter.form === form ? submitter : undefined); else form.submit();
      } catch (err) {
        restore();
        const aborted = ctrl.signal.aborted;
        box.classList.add('is-error');
        title.textContent = aborted ? 'Unggahan dibatalkan' : 'Unggahan gagal';
        meta.textContent = aborted ? 'Tidak ada file yang disimpan. Anda bisa mengirim ulang.' : (err.message || String(err)) + ' Anda bisa menekan tombol kirim lagi.';
        cancel.textContent = 'Tutup'; cancel.hidden = false;
        cancel.onclick = () => box.remove();
        rows.forEach(r => { if (!r.li.classList.contains('is-done')) r.li.classList.add('is-failed'); });
      }
    });
  });
})();
