/* Form kuitansi: terbilang langsung, pilihan jumlah (termasuk PPh / uang diterima). */
(() => {
  'use strict';
  const form = document.querySelector('[data-rcform]');
  if (!form) return;
  const amt = form.querySelector('[data-rc-amount]');
  const out = form.querySelector('[data-rc-terbilang]');
  const w = ['', 'satu', 'dua', 'tiga', 'empat', 'lima', 'enam', 'tujuh', 'delapan', 'sembilan', 'sepuluh', 'sebelas'];
  const t = x => {
    if (x < 12) return w[x];
    if (x < 20) return t(x - 10) + ' belas';
    if (x < 100) return t(Math.floor(x / 10)) + ' puluh' + (x % 10 ? ' ' + t(x % 10) : '');
    if (x < 200) return 'seratus' + (x - 100 ? ' ' + t(x - 100) : '');
    if (x < 1000) return t(Math.floor(x / 100)) + ' ratus' + (x % 100 ? ' ' + t(x % 100) : '');
    if (x < 2000) return 'seribu' + (x - 1000 ? ' ' + t(x - 1000) : '');
    if (x < 1e6) return t(Math.floor(x / 1000)) + ' ribu' + (x % 1000 ? ' ' + t(x % 1000) : '');
    if (x < 1e9) return t(Math.floor(x / 1e6)) + ' juta' + (x % 1e6 ? ' ' + t(x % 1e6) : '');
    if (x < 1e12) return t(Math.floor(x / 1e9)) + ' miliar' + (x % 1e9 ? ' ' + t(x % 1e9) : '');
    return t(Math.floor(x / 1e12)) + ' triliun' + (x % 1e12 ? ' ' + t(x % 1e12) : '');
  };
  const terbilang = n => { if (!n) return '–'; const s = t(n).replace(/\s+/g, ' ').trim(); return s.charAt(0).toUpperCase() + s.slice(1) + ' rupiah'; };
  const num = () => Number(String(amt.value || '').replace(/[^\d]/g, '')) || 0;
  const upd = () => { out.textContent = terbilang(num()); };
  amt.addEventListener('input', upd);
  form.querySelectorAll('[data-rcamt] input').forEach(r => r.addEventListener('change', () => {
    amt.value = Math.round(Number(r.dataset.v)).toLocaleString('id-ID');
    upd();
  }));
  upd();
})();
