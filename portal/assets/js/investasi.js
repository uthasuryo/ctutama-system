/* Investasi — simulasi untuk investor & pratinjau penawaran untuk admin. */
(() => {
  'use strict';
  const $ = id => document.getElementById(id);
  const num = v => parseInt(String(v || '').replace(/\D/g, ''), 10) || 0;
  const json = id => { try { return JSON.parse($(id).textContent); } catch (e) { return null; } };
  const fmtFull = n => 'Rp ' + Math.round(n).toLocaleString('id-ID');
  const trim = v => v.toLocaleString('id-ID', { maximumFractionDigits: 2 });
  const fmt = n => {
    const a = Math.abs(n), s = n < 0 ? '−' : '';
    if (a >= 1e12) return s + 'Rp ' + trim(a / 1e12) + ' T';
    if (a >= 1e9) return s + 'Rp ' + trim(a / 1e9) + ' M';
    if (a >= 1e6) return s + 'Rp ' + trim(a / 1e6) + ' jt';
    return s + fmtFull(a);
  };
  const pct = f => (Math.round(f * 1000) / 10).toLocaleString('id-ID', { maximumFractionDigits: 1 }) + '%';
  const range = (a, b, f) => Math.abs(b - a) < 1e-6 * Math.max(1, Math.abs(a)) ? f(a) : f(a) + ' – ' + f(b).replace(/^Rp /, '');

  /* ---------------- Simulasi investor ---------------- */
  const sim = json('simData');
  const amt = $('simAmount');
  if (sim && amt && sim.lo !== null) {
    const render = () => {
      const a = num(amt.value);
      const gLo = a * sim.lo, gHi = a * (sim.ranged ? sim.hi : sim.lo);
      $('simCap').textContent = a ? fmtFull(a) : '–';
      $('simGain').textContent = a ? (sim.ranged ? '+' + range(gLo, gHi, fmt) : '+' + fmtFull(gLo)) : '–';
      $('simTotal').textContent = a ? (sim.ranged ? range(a + gLo, a + gHi, fmt) : fmtFull(a + gLo)) : '–';
      $('simGain').className = gLo < 0 ? 'neg' : 'pos';
      const yr = m => m * 12 / sim.months;
      let note = a ? 'Setara ±' + (sim.ranged ? range(yr(sim.lo), yr(sim.hi), pct) : pct(yr(sim.lo))) + ' per tahun.' : '';
      if (a && sim.min && a < sim.min) note = 'Minimal investasi untuk proyek ini ' + fmtFull(sim.min) + '.';
      else if (a && sim.cap && a > sim.cap) note = 'Melebihi kebutuhan modal proyek (' + fmtFull(sim.cap) + ').';
      if (a && sim.cap && a <= sim.cap && sim.scheme === 'bagi_hasil') note += ' Porsi Anda ' + pct(a / sim.cap) + ' dari kebutuhan modal.';
      $('simNote').textContent = note;
      document.querySelectorAll('#simChips [data-amount]').forEach(b => b.classList.toggle('is-on', num(b.dataset.amount) === a));
    };
    amt.addEventListener('input', render);
    document.querySelectorAll('#simChips [data-amount]').forEach(b => b.addEventListener('click', () => {
      amt.value = num(b.dataset.amount).toLocaleString('id-ID');
      render();
    }));
    render();
  }

  /* Bilah ajakan di HP disembunyikan saat kotak simulasi sudah terlihat */
  const sticky = document.querySelector('.isticky'), simBox = $('simulasi');
  if (sticky && simBox && 'IntersectionObserver' in window) {
    new IntersectionObserver(es => es.forEach(en => sticky.classList.toggle('is-hidden', en.isIntersecting)), { threshold: .25 }).observe(simBox);
  }

  /* Pilihan status minat langsung tersimpan */
  document.querySelectorAll('select[data-change-submit]').forEach(sel => sel.addEventListener('change', () => sel.form.submit()));

  /* ---------------- Form penawaran (admin) ---------------- */
  const form = $('offerForm');
  if (form) {
    const data = json('offerData') || {};
    const val = name => { const el = form.querySelector('[name="' + name + '"]:checked') || form.querySelector('[name="' + name + '"]'); return el ? el.value : ''; };
    const dec = name => parseFloat(String(val(name)).replace(',', '.')) || 0;
    const preview = $('offerPreview');

    const update = () => {
      const scheme = val('scheme'), conf = val('confidence');
      form.querySelectorAll('[data-scheme]').forEach(el => { el.hidden = el.dataset.scheme !== scheme; });
      form.querySelectorAll('[data-ranged]').forEach(el => { el.hidden = conf === 'pasti' || scheme === 'tetap'; });
      if ($('confHint')) $('confHint').textContent = (data.conf || {})[conf] || '';

      const cap = num(val('capital_needed')), months = Math.max(1, parseInt(val('duration_months'), 10) || 1);
      let lo = null, hi = null, extra = '';
      if (scheme === 'tetap') {
        lo = hi = dec('fixed_return_pct') / 100;
        if (data.np !== null && cap && lo) extra = 'Laba proyek ' + (data.np / (cap * lo)).toLocaleString('id-ID', { maximumFractionDigits: 1 }) + '× dari total imbal hasil (' + fmt(cap * lo) + ').';
      } else if (data.np !== null && cap) {
        const sh = dec('investor_share_pct') / 100;
        const mid = data.np * sh / cap;
        if (conf === 'pasti') { lo = hi = mid; }
        else { lo = data.np * (1 - dec('range_down_pct') / 100) * sh / cap; hi = data.np * (1 + dec('range_up_pct') / 100) * sh / cap; }
        extra = 'Bagian investor ' + fmt(data.np * sh) + ' dari laba bersih ' + fmt(data.np) + '.';
      }
      if (!preview) return;
      if (lo === null || !cap) { preview.innerHTML = ''; preview.hidden = true; return; }
      preview.hidden = false;
      preview.replaceChildren();
      const s = document.createElement('small'); s.textContent = 'Yang dilihat investor';
      const b = document.createElement('b'); b.textContent = 'Imbal hasil ' + range(Math.min(lo, hi), Math.max(lo, hi), pct) + ' dalam ±' + months + ' bulan';
      const p = document.createElement('span'); p.textContent = 'Contoh: modal Rp 100 jt → kembali ' + range(1e8 * (1 + Math.min(lo, hi)), 1e8 * (1 + Math.max(lo, hi)), fmt) + '. ' + extra;
      preview.append(s, b, p);
    };
    form.addEventListener('input', update);
    form.addEventListener('change', update);
    form.querySelectorAll('[data-fill-rupiah]').forEach(btn => btn.addEventListener('click', () => {
      const el = form.querySelector('[name="' + btn.dataset.fillRupiah + '"]');
      el.value = num(btn.dataset.value).toLocaleString('id-ID');
      btn.classList.add('is-used');
      update();
    }));
    update();
  }
})();
