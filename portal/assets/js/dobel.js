/* Sebelum bon baru disimpan: cek apakah biaya yang sama sudah tercatat (lewat invoice masuk atau bon kembar).
   Bila ada, tanya dulu "Tetap simpan?". Formulir ubah (edit) tidak dicek. */
(() => {
  'use strict';
  const url = document.body.dataset.dupUrl;
  if (!url || !window.fetch) return;

  const fieldVal = (f, n) => (f.querySelector('[name="' + n + '"]') || {}).value || '';
  const needsCheck = f => {
    const kind = f.dataset.dupcheck;
    if (!kind || f.dataset.dupOk === '1') return false;
    if (fieldVal(f, 'id') || fieldVal(f, 'ref') || fieldVal(f, 'expense_id')) return false; // sedang mengubah, bukan bon baru
    if (kind === 'cash') {
      const dir = (f.querySelector('[name="dir"]:checked') || f.querySelector('[name="dir"]') || {}).value;
      const type = (f.querySelector('[name="otype"]:checked') || f.querySelector('[name="otype"]') || {}).value;
      return dir === 'out' && (type === 'proyek' || type === 'ops');
    }
    return true;
  };

  document.addEventListener('submit', e => {
    const f = e.target;
    if (!(f instanceof HTMLFormElement) || !needsCheck(f)) return;
    const amount = fieldVal(f, 'amount');
    const date = fieldVal(f, 'expense_date') || fieldVal(f, 'tx_date');
    if (!amount || !date || !f.checkValidity()) return;
    e.preventDefault();
    e.stopImmediatePropagation();
    const sub = e.submitter;
    const go = () => {
      f.dataset.dupOk = '1';
      if (f.requestSubmit) f.requestSubmit(sub && sub.form === f ? sub : undefined); else f.submit();
      setTimeout(() => { delete f.dataset.dupOk; }, 1500);
    };
    const ctl = new AbortController();
    const t = setTimeout(() => ctl.abort(), 6000); // sinyal lemah: jangan menahan penyimpanan
    fetch(url + '?amount=' + encodeURIComponent(amount) + '&date=' + encodeURIComponent(date), { credentials: 'same-origin', signal: ctl.signal })
      .then(r => r.ok ? r.json() : { items: [] })
      .catch(() => ({ items: [] }))
      .then(d => {
        clearTimeout(t);
        const items = (d && d.items) || [];
        if (!items.length || !window.ctuConfirm) return go();
        const viaInv = items.some(i => i.kind === 'invoice');
        const msg = (viaInv ? 'Sepertinya biaya ini sudah tercatat lewat invoice masuk:' : 'Sudah ada bon dengan nominal dan tanggal yang sama:') + '\n' +
          items.map(i => '• ' + i.text + ' (' + i.where + ')').join('\n') +
          '\n\nKalau ini pembelian yang berbeda, tekan Tetap simpan.';
        window.ctuConfirm(msg, { title: 'Mungkin tercatat dua kali', ok: 'Tetap simpan', danger: false }).then(ok => { if (ok) go(); });
      });
  }, true);
})();
