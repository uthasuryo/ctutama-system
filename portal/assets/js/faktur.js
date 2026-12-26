/* Baca faktur pajak Coretax dari PDF/foto: QR berisi
   penjual#NPWP#pembeli#NPWP#nomor#dd-mm-yyyy#DPP#PPN#PPnBM#status, QR kedua = tautan dokumen Coretax.
   PDF dibaca di perangkat (pdf.js), tidak dikirim ke layanan lain. */
const form = document.querySelector('[data-faktur-form]');
const fileInput = form && form.querySelector('[data-faktur-file]');
const msg = form && form.querySelector('[data-faktur-msg]');

const say = (text, kind) => {
  if (!msg) return;
  msg.hidden = !text;
  msg.className = 'fkscan' + (kind ? ' fkscan--' + kind : '');
  msg.textContent = text || '';
};
const digits = v => String(v || '').replace(/\D+/g, '');
const idNum = v => { const s = String(v || '').trim(); if (!s) return 0; return Number(s.replace(/\./g, '').replace(',', '.')) || 0; };
const fmt = n => Math.round(n).toLocaleString('id-ID');

let pdfjs = null;
async function loadPdf() {
  if (pdfjs) return pdfjs;
  pdfjs = await import(new URL('./vendor/pdf.min.js', import.meta.url).href);
  pdfjs.GlobalWorkerOptions.workerSrc = new URL('./vendor/pdf.worker.min.js', import.meta.url).href;
  return pdfjs;
}

/* RGBA di atas latar putih (QR Coretax memakai alpha) */
function toRGBA(img) {
  const { width: w, height: h, data, kind } = img;
  if (!data || !w || !h) return null;
  const out = new Uint8ClampedArray(w * h * 4);
  if (kind === 3) { // RGBA
    for (let i = 0; i < w * h; i++) {
      const a = data[i * 4 + 3] / 255;
      for (let c = 0; c < 3; c++) out[i * 4 + c] = data[i * 4 + c] * a + 255 * (1 - a);
      out[i * 4 + 3] = 255;
    }
  } else if (kind === 2) { // RGB
    for (let i = 0; i < w * h; i++) { out[i * 4] = data[i * 3]; out[i * 4 + 1] = data[i * 3 + 1]; out[i * 4 + 2] = data[i * 3 + 2]; out[i * 4 + 3] = 255; }
  } else if (kind === 1) { // 1 bit per piksel
    const rowBytes = (w + 7) >> 3;
    for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) {
      const bit = (data[y * rowBytes + (x >> 3)] >> (7 - (x & 7))) & 1;
      const v = bit ? 255 : 0, i = (y * w + x) * 4;
      out[i] = out[i + 1] = out[i + 2] = v; out[i + 3] = 255;
    }
  } else return null;
  return { data: out, w, h };
}

function scan(rgba) {
  if (!window.jsQR || !rgba) return null;
  // Beri tepi putih agar penanda QR di pinggir gambar tetap terbaca
  const pad = 24, W = rgba.w + pad * 2, H = rgba.h + pad * 2;
  const buf = new Uint8ClampedArray(W * H * 4).fill(255);
  for (let y = 0; y < rgba.h; y++) buf.set(rgba.data.subarray(y * rgba.w * 4, (y + 1) * rgba.w * 4), ((y + pad) * W + pad) * 4);
  const r = window.jsQR(buf, W, H, { inversionAttempts: 'attemptBoth' });
  return r ? r.data : null;
}

function canvasScan(canvas) {
  const ctx = canvas.getContext('2d', { willReadFrequently: true });
  const found = [];
  // Seluruh halaman lalu potongan kanan-atas / kiri-atas (dua QR berdampingan)
  const regions = [[0, 0, 1, 1], [0.5, 0, 0.5, 0.35], [0, 0, 0.5, 0.35], [0.6, 0, 0.4, 0.25], [0.35, 0, 0.35, 0.25]];
  for (const [x, y, w, h] of regions) {
    const sx = Math.round(canvas.width * x), sy = Math.round(canvas.height * y), sw = Math.round(canvas.width * w), sh = Math.round(canvas.height * h);
    const d = ctx.getImageData(sx, sy, sw, sh);
    const t = scan({ data: d.data, w: sw, h: sh });
    if (t && !found.includes(t)) found.push(t);
  }
  return found;
}

async function scanPage(lib, page, deep) {
  const codes = [];
  // 1) Gambar QR yang tertanam di PDF
  const ops = await page.getOperatorList();
  for (let i = 0; i < ops.fnArray.length; i++) {
    if (ops.fnArray[i] !== lib.OPS.paintImageXObject) continue;
    const name = ops.argsArray[i][0];
    const img = await new Promise(res => { try { page.objs.get(name, res); } catch { res(null); } });
    const t = img && scan(toRGBA(img));
    if (t && !codes.includes(t)) codes.push(t);
  }
  // 2) Cadangan: gambar halaman lalu pindai
  if (deep && !codes.some(c => c.includes('#'))) {
    const vp = page.getViewport({ scale: 2.5 });
    const canvas = document.createElement('canvas');
    canvas.width = vp.width; canvas.height = vp.height;
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, canvas.width, canvas.height);
    await page.render({ canvasContext: ctx, viewport: vp }).promise;
    canvasScan(canvas).forEach(t => { if (!codes.includes(t)) codes.push(t); });
  }
  return codes;
}

async function readPdf(file) {
  const lib = await loadPdf();
  const doc = await lib.getDocument({ data: await file.arrayBuffer(), isEvalSupported: false, disableFontFace: true, isOffscreenCanvasSupported: false, useSystemFonts: false }).promise;
  // QR faktur Coretax ada di halaman terakhir (faktur multi-halaman) — pindai dari belakang
  const n = doc.numPages, order = [];
  for (let i = n; i >= 1 && order.length < 6; i--) order.push(i);
  let codes = [];
  for (const deep of [false, true]) {
    for (const no of order) {
      const found = await scanPage(lib, await doc.getPage(no), deep);
      found.forEach(t => { if (!codes.includes(t)) codes.push(t); });
      if (codes.some(c => c.includes('#'))) break;
    }
    if (codes.some(c => c.includes('#'))) break;
  }
  // Teks halaman 1 (nama lengkap; nama di QR terpotong) + halaman terakhir (Referensi)
  let text = '';
  const pageText = async no => (await (await doc.getPage(no)).getTextContent()).items.map(it => it.str).join(' ');
  try { text = (await pageText(1)) + (n > 1 ? ' ' + (await pageText(n)) : ''); text = text.replace(/\s+/g, ' '); } catch { /* abaikan */ }
  doc.destroy();
  return { codes, text };
}

async function readImage(file) {
  const bmp = await createImageBitmap(file);
  const scale = Math.min(1, 2400 / Math.max(bmp.width, bmp.height));
  const canvas = document.createElement('canvas');
  canvas.width = Math.round(bmp.width * scale); canvas.height = Math.round(bmp.height * scale);
  const ctx = canvas.getContext('2d');
  ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, canvas.width, canvas.height);
  ctx.drawImage(bmp, 0, 0, canvas.width, canvas.height);
  return { codes: canvasScan(canvas), text: '' };
}

function setVal(name, value) {
  const el = form.querySelector('[name="' + name + '"]');
  if (!el || value == null) return;
  el.value = value;
  el.dispatchEvent(new Event('input', { bubbles: true }));
  el.dispatchEvent(new Event('change', { bubbles: true }));
}

/* Cari bon / invoice yang paling cocok bila belum dipilih */
function autoLink(dir, ppn, dpp, party, ref) {
  const pick = (sel, scoreFn) => {
    const s = form.querySelector(sel);
    if (!s || s.value) return null;
    let best = null, bestScore = 0;
    [...s.options].forEach(o => { if (!o.value) return; const sc = scoreFn(o); if (sc > bestScore) { bestScore = sc; best = o; } });
    if (best && bestScore >= 2) { s.value = best.value; s.dispatchEvent(new Event('change', { bubbles: true })); return best.textContent.trim(); }
    return null;
  };
  const near = (a, b, tol) => Math.abs(a - b) <= tol;
  const refN = String(ref || '').replace(/\s+/g, '').toLowerCase();
  const hasRef = txt => refN.length >= 4 && String(txt || '').replace(/\s+/g, '').toLowerCase().includes(refN);
  const total = Math.round(dpp * 12 / 11) + ppn; // harga jual + PPN = nominal yang dibayar
  const word = String(party || '').toLowerCase().split(/\s+/).find(w => w.length > 3) || '#';
  if (dir === 'in') {
    return pick('select[name="expense_id"]', o => {
      const amt = Number(o.dataset.amount || 0), p = Number(o.dataset.ppn || 0);
      let sc = 0;
      if (near(amt, total, 1000)) sc += 2;
      if (p && near(p, ppn, 2)) sc += 2;
      if ((o.textContent + ' ' + (o.dataset.vendor || '')).toLowerCase().includes(word)) sc += 1;
      return o.dataset.linked === '1' ? sc - 3 : sc;
    }) || pick('select[name="invoice_in_id"]', o => (hasRef(o.textContent + ' ' + (o.dataset.sub || '')) ? 3 : 0) + (near(Number(o.dataset.ppn || 0), ppn, 2) ? 2 : 0));
  }
  return pick('select[name="invoice_out_id"]', o => {
    let sc = 0;
    if (hasRef(o.textContent)) sc += 3; // nomor invoice ditulis di kolom Referensi faktur
    if (near(Number(o.dataset.ppn || 0), ppn, 2)) sc += 2;
    if (near(Number(o.dataset.dpp || 0), dpp, 2)) sc += 1;
    if ((o.dataset.client || '').toLowerCase().includes(word)) sc += 1;
    return sc;
  });
}

async function handle(file) {
  if (!file) return;
  const isPdf = /pdf$/i.test(file.type) || /\.pdf$/i.test(file.name);
  if (!isPdf && !/^image\//.test(file.type)) { say(''); return; }
  say('Membaca QR faktur…', 'busy');
  try {
    const { codes, text } = isPdf ? await readPdf(file) : await readImage(file);
    const data = codes.find(c => c.split('#').length >= 9);
    const link = codes.find(c => /^https:\/\/[a-z0-9.-]*pajak\.go\.id\//i.test(c));
    if (!data) { say('QR faktur tidak terbaca. Isi nomor, tanggal, DPP dan PPN secara manual (file tetap ikut tersimpan).', 'warn'); return; }
    const [sName, sNpwp, bName, bNpwp, number, date, dpp, ppn, , status] = data.split('#');
    const dir = form.dataset.dir;
    const own = digits(form.dataset.npwp);
    const isOut = own && digits(sNpwp) === own;
    const isIn = own && digits(bNpwp) === own;
    if ((dir === 'in' && isOut) || (dir === 'out' && isIn)) {
      say('Ini faktur ' + (isOut ? 'KELUARAN' : 'MASUKAN') + ' (CTU sebagai ' + (isOut ? 'penjual' : 'pembeli') + '). Buka tab Faktur ' + (isOut ? 'keluaran' : 'masukan') + ' lalu unggah di sana.', 'warn');
      return;
    }
    // Nama lengkap dari teks PDF
    const full = re => { const m = text.match(re); return m ? m[1].trim() : ''; };
    const seller = full(/Pengusaha Kena Pajak\s*:\s*Nama\s*:\s*(.+?)\s+Alamat\s*:/i) || sName;
    const buyer = full(/Penerima Jasa Kena Pajak\s*:\s*Nama\s*:\s*(.+?)\s+Alamat\s*:/i) || bName;
    const party = dir === 'in' ? seller : buyer;
    const [dd, mm, yy] = String(date).split('-');
    const nDpp = idNum(dpp), nPpn = idNum(ppn);
    setVal('number', digits(number));
    if (yy && mm && dd) { setVal('fdate', `${yy}-${mm}-${dd}`); setVal('masa', `${yy}-${mm}`); }
    setVal('party_name', party);
    setVal('party_npwp', digits(dir === 'in' ? sNpwp : bNpwp));
    setVal('dpp', fmt(nDpp));
    setVal('ppn', fmt(nPpn));
    setVal('fstatus', (status || '').trim());
    if (link) setVal('doc_url', link);
    const refM = text.match(/Referensi\s*:\s*([^)]*)\)/i);
    const ref = refM ? refM[1].trim() : '';
    const linked = autoLink(dir, nPpn, nDpp, party, ref);
    const st = (status || '').trim().toUpperCase();
    if (ref && !form.querySelector('[name="note"]').value) setVal('note', 'Referensi: ' + ref);
    say('✓ Terbaca dari QR: ' + digits(number) + ' · ' + party + ' · PPN Rp' + fmt(nPpn) + (ref ? ' · referensi ' + ref : '') + (st && st !== 'APPROVED' ? ' · ⚠ status ' + st : '') + (linked ? ' · ditautkan ke: ' + linked : '') + '. Periksa sebelum menyimpan.', st && st !== 'APPROVED' ? 'warn' : 'ok');
  } catch (e) {
    console.error(e);
    say('Gagal membaca file. Isi data faktur secara manual.', 'warn');
  }
}

if (fileInput) fileInput.addEventListener('change', () => handle(fileInput.files[0]));

/* Sebelum simpan faktur masukan: PPN faktur jauh (>10%) dari perkiraan 11/111 nominal bon/invoice yang ditautkan → tanya dulu. */
if (form && form.dataset.dir === 'in') {
  document.addEventListener('submit', e => {
    if (e.target !== form || form.dataset.ppnOk === '1' || !window.ctuConfirm) return;
    const ppn = idNum(form.querySelector('[name="ppn"]').value);
    const pick = name => { const s = form.querySelector('select[name="' + name + '"]'); const o = s && s.selectedOptions[0]; return o && o.value ? o : null; };
    const bon = pick('expense_id'), inv = pick('invoice_in_id');
    const o = bon || inv;
    if (!o || !ppn) return;
    const amt = Number(o.dataset.amount) || 0;
    const est = Math.round(amt - amt / 1.11);
    if (!est || Math.abs(ppn - est) / est <= 0.10) return;
    e.preventDefault();
    e.stopImmediatePropagation();
    const what = bon ? 'bon' : 'invoice';
    const label = o.textContent.trim();
    const pct = Math.round(Math.abs(ppn - est) / est * 100);
    window.ctuConfirm(
      'PPN di faktur Rp ' + fmt(ppn) + ' jauh dari perkiraan PPN ' + what + ' yang dipilih (' + label + ' → sekitar Rp ' + fmt(est) + ', selisih ' + pct + '%).\n\n' +
      'Bisa wajar bila ' + what + ' itu juga berisi ongkir atau barang tanpa PPN. Tapi kalau ' + what + 'nya keliru, PPN ' + what + ' itu akan ikut diganti angka faktur ini.',
      { title: 'Yakin ' + what + ' ini?', ok: 'Ya, tautkan', cancel: 'Periksa lagi', danger: false }
    ).then(ok => {
      if (!ok) return;
      form.dataset.ppnOk = '1';
      if (form.requestSubmit) form.requestSubmit(); else form.submit();
      setTimeout(() => { delete form.dataset.ppnOk; }, 1500);
    });
  }, true);
}
