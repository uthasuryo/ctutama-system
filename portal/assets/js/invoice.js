/* Form invoice keluar: baris rincian, hitung PPN gaya Coretax, isi klien dari proyek. */
(() => {
  'use strict';
  const form = document.querySelector('[data-invform]');
  if (!form) return;
  const $ = s => form.querySelector(s);
  const box = $('[data-inv-items]');
  const tpl = document.getElementById('invRowTpl');
  const num = v => Number(String(v || '').replace(/[^\d]/g, '')) || 0;
  const qty = v => { const n = parseFloat(String(v || '').replace(/\./g, '').replace(',', '.')); return n > 0 ? n : 0; };
  const rp = n => 'Rp' + Math.round(n).toLocaleString('id-ID');
  let dirty = false, saving = false;

  const fmtRupiah = inp => {
    if (inp.dataset.fmt) return;
    inp.dataset.fmt = '1';
    inp.addEventListener('input', () => {
      const d = inp.value.replace(/[^\d]/g, '');
      inp.value = d ? Number(d).toLocaleString('id-ID') : '';
    });
  };

  const inclChk = $('[data-inv-incl]');
  function calc() {
    let sub = 0;
    const ppnMode = $('[data-inv-tax]:checked')?.value !== 'none';
    const incl = !!(inclChk && inclChk.checked && ppnMode);
    box.querySelectorAll('[data-inv-row]').forEach(row => {
      const raw = num(row.querySelector('[data-inv-price]').value);
      const unit = incl ? Math.round(raw / 1.11) : raw; // harga satuan sebelum PPN
      const line = Math.round(qty(row.querySelector('[data-inv-qty]').value) * unit);
      row.querySelector('[data-inv-line]').textContent = rp(line);
      let hint = row.querySelector('[data-inv-excl]');
      if (incl && raw) {
        if (!hint) { hint = document.createElement('small'); hint.className = 'invit__excl'; hint.dataset.invExcl = ''; row.querySelector('.invit__price').appendChild(hint); }
        hint.textContent = 'sebelum PPN ' + rp(unit);
      } else if (hint) hint.remove();
      row.querySelectorAll('[data-inv-price]').forEach(p => { p.placeholder = incl ? 'termasuk PPN' : 'sebelum PPN'; });
      sub += line;
    });
    if (inclChk) {
      $('[data-inv-inclwrap]').hidden = !ppnMode;
      $('[data-inv-note-incl]').hidden = !incl;
      $('[data-inv-note-excl]').hidden = incl;
    }
    const disc = Math.min(num($('[data-inv-disc]').value), sub);
    const base = sub - disc;
    const ppnOn = $('[data-inv-tax]:checked')?.value !== 'none';
    const dpp = ppnOn ? Math.round(base * 11 / 12) : base;
    const ppn = ppnOn ? Math.round(dpp * 0.12) : 0;
    $('[data-inv-sub]').textContent = rp(sub);
    $('[data-inv-discrow]').hidden = !disc;
    $('[data-inv-discv]').textContent = '−' + rp(disc);
    form.querySelectorAll('[data-inv-ppnrow]').forEach(r => { r.hidden = !ppnOn; });
    $('[data-inv-dpp]').textContent = rp(dpp);
    $('[data-inv-ppn]').textContent = rp(ppn);
    $('[data-inv-total]').textContent = rp(base + ppn);
    box.querySelectorAll('[data-inv-del]').forEach(b => { b.disabled = box.children.length < 2; });
    const cnt = $('[data-inv-count]'); if (cnt) cnt.textContent = box.children.length;
  }

  form.querySelectorAll('[data-inv-add]').forEach(btn => btn.addEventListener('click', () => {
    const row = tpl.content.firstElementChild.cloneNode(true);
    box.appendChild(row);
    row.querySelectorAll('[data-rupiah]').forEach(fmtRupiah);
    row.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    row.querySelector('input').focus({ preventScroll: true });
    calc();
  }));
  box.addEventListener('click', e => {
    const del = e.target.closest('[data-inv-del]');
    if (del && box.children.length > 1) { del.closest('[data-inv-row]').remove(); calc(); }
  });
  form.addEventListener('input', calc);
  form.addEventListener('change', calc);

  /* ---------- Tempel dari Excel / Google Sheets ---------- */
  const pasteBox = $('[data-inv-paste]');
  const pasteText = $('[data-inv-paste-text]');
  const pasteMsg = $('[data-inv-paste-msg]');
  const parseNum = (v, isQty) => {
    let s = String(v || '').replace(/rp\.?/i, '').replace(/\s+/g, '');
    if (!s) return 0;
    if (/,\d{1,2}$/.test(s)) s = s.replace(/\./g, '').replace(',', '.');          // 1.250.000,50
    else if (/\.\d{1,2}$/.test(s) && s.includes(',')) s = s.replace(/,/g, '');      // 1,250,000.50
    else if (isQty && /^\d+[.,]\d{1,2}$/.test(s)) s = s.replace(',', '.');           // 2,5 unit
    else s = s.replace(/[.,]/g, '');                                                  // 1.250.000 / 1250000
    const n = parseFloat(s);
    return isFinite(n) ? n : 0;
  };
  const isNumCell = v => /^\s*(rp\.?\s*)?[\d.,]+\s*$/i.test(String(v || ''));
  function parsePaste(raw) {
    const out = [];
    raw.split(/\r?\n/).forEach(line => {
      if (!line.trim()) return;
      let c = line.split(line.includes('\t') ? '\t' : (line.includes(';') ? ';' : /\s{2,}/)).map(x => x.trim());
      while (c.length && c[c.length - 1] === '') c.pop();
      // Kolom No di depan
      if (c.length >= 3 && /^\d{1,4}\.?$/.test(c[0]) && !isNumCell(c[1])) c.shift();
      if (!c.length) return;
      // Baris judul (tidak ada angka harga)
      if (!c.slice(1).some(isNumCell)) { if (c.length > 1 || /uraian|nama|barang|deskripsi/i.test(c[0])) return; }
      let desc = c[0], qty = 1, unit = '', price = 0;
      const rest = c.slice(1);
      if (rest.length >= 3) {          // jumlah, satuan, harga (+ total, diabaikan)
        qty = parseNum(rest[0], true) || 1; unit = isNumCell(rest[1]) ? '' : rest[1]; price = parseNum(isNumCell(rest[1]) ? rest[1] : rest[2]);
      } else if (rest.length === 2) {  // jumlah, harga  atau  satuan, harga
        if (isNumCell(rest[0])) qty = parseNum(rest[0], true) || 1; else unit = rest[0];
        price = parseNum(rest[1]);
      } else if (rest.length === 1) {
        price = parseNum(rest[0]);
      }
      if (desc) out.push({ desc: desc.slice(0, 255), qty, unit: unit.slice(0, 30), price: Math.round(price) });
    });
    return out;
  }
  const fmtQty = q => (Math.round(q * 100) / 100).toLocaleString('id-ID');
  function addRow(d) {
    const row = tpl.content.firstElementChild.cloneNode(true);
    row.querySelector('input[name="it_desc[]"]').value = d.desc;
    row.querySelector('[data-inv-qty]').value = fmtQty(d.qty);
    row.querySelector('input[name="it_unit[]"]').value = d.unit;
    row.querySelector('[data-inv-price]').value = d.price ? d.price.toLocaleString('id-ID') : '';
    box.appendChild(row);
    row.querySelectorAll('[data-rupiah]').forEach(fmtRupiah);
  }
  const isBlankRow = r => !r.querySelector('input[name="it_desc[]"]').value.trim() && !num(r.querySelector('[data-inv-price]').value);
  $('[data-inv-paste-open]').addEventListener('click', () => { pasteBox.hidden = false; pasteText.focus(); });
  $('[data-inv-paste-close]').addEventListener('click', () => { pasteBox.hidden = true; pasteMsg.hidden = true; });
  $('[data-inv-paste-go]').addEventListener('click', () => {
    const rows = parsePaste(pasteText.value);
    if (!rows.length) { pasteMsg.hidden = false; pasteMsg.className = 'fkscan fkscan--warn'; pasteMsg.textContent = 'Tidak ada baris yang terbaca. Pastikan kolomnya Uraian, Jumlah, Satuan, Harga satuan.'; return; }
    box.querySelectorAll('[data-inv-row]').forEach(r => { if (isBlankRow(r) && box.children.length > 0) r.remove(); });
    rows.forEach(addRow);
    pasteText.value = '';
    pasteBox.hidden = true;
    pasteMsg.hidden = true;
    dirty = true;
    calc();
    const noPrice = rows.filter(r => !r.price).length;
    pasteMsg.hidden = false; pasteMsg.className = 'fkscan ' + (noPrice ? 'fkscan--warn' : 'fkscan--ok');
    pasteMsg.textContent = '✓ ' + rows.length + ' baris dimasukkan' + (noPrice ? ', ' + noPrice + ' baris belum ada harganya' : '') + '. Periksa lagi sebelum menyimpan.';
  });

  // Pilih proyek → isi nama klien & baris pertama bila masih kosong
  const proj = $('[data-inv-project]');
  if (proj) proj.addEventListener('change', () => {
    const opt = proj.selectedOptions[0];
    if (!opt || !opt.value) return;
    const client = $('[data-inv-client]');
    if (!client.value.trim() && opt.dataset.client) client.value = opt.dataset.client;
    const rows = box.querySelectorAll('[data-inv-row]');
    if (rows.length === 1) {
      const d = rows[0].querySelector('input[name="it_desc[]"]');
      const p = rows[0].querySelector('[data-inv-price]');
      if (!d.value.trim()) d.value = opt.dataset.name || '';
      if (!num(p.value) && Number(opt.dataset.value) > 0) p.value = Math.round(Number(opt.dataset.value)).toLocaleString('id-ID');
    }
    const subj = form.querySelector('input[name="subject"]');
    if (subj && !subj.value.trim()) subj.value = 'Tagihan ' + (opt.dataset.name || '');
    calc();
  });

  // Peringatan bila meninggalkan halaman dengan isian yang belum disimpan
  form.addEventListener('input', () => { dirty = true; });
  form.addEventListener('submit', () => { saving = true; });
  window.addEventListener('beforeunload', e => { if (dirty && !saving) { e.preventDefault(); e.returnValue = ''; } });

  calc();
})();
