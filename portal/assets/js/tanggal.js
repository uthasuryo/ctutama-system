/* Pemilih tanggal — Portal CTU.
   Mengganti semua <input type="date"> dengan kolom bertanggal Indonesia:
   - tampil "24 Nov 2026", nilai yang dikirim tetap format ISO (2026-11-24);
   - bisa diketik bebas: 24/11/2026, 24-11-26, 24 nov 2026, 2026-11-24, 24/11, "hari ini", "kemarin";
   - kalender Senin-awal, lompat cepat bulan & tahun, tombol Hari ini / Hapus;
   - keyboard: ↑↓←→ pindah hari, PgUp/PgDn bulan, Enter pilih, Esc tutup;
   - di HP tampil sebagai panel bawah dengan tombol besar;
   - data-after="nama_field": tidak boleh sebelum tanggal di field lain (mis. selesai ≥ mulai);
   - data-presets="1,2,5": pintasan "+N tahun" dari field data-after (masa berlaku dokumen). */
(() => {
  'use strict';
  const BLN = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
  const BLS = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
  const HARI = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
  const HS = ['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'];
  const MONTH_WORDS = { jan: 0, feb: 1, peb: 1, mar: 2, apr: 3, mei: 4, may: 4, jun: 5, jul: 6, agu: 7, agt: 7, aug: 7, sep: 8, okt: 9, oct: 9, nov: 10, nop: 10, des: 11, dec: 11 };

  const pad = n => String(n).padStart(2, '0');
  const iso = d => d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
  const today = () => { const d = new Date(); d.setHours(0, 0, 0, 0); return d; };
  const fromIso = s => {
    const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(s || '');
    if (!m) return null;
    const d = new Date(+m[1], +m[2] - 1, +m[3]);
    return d.getMonth() === +m[2] - 1 ? d : null;
  };
  const addDays = (d, n) => new Date(d.getFullYear(), d.getMonth(), d.getDate() + n);
  const addMonths = (d, n) => {
    const t = new Date(d.getFullYear(), d.getMonth() + n, 1);
    t.setDate(Math.min(d.getDate(), new Date(t.getFullYear(), t.getMonth() + 1, 0).getDate()));
    return t;
  };
  const same = (a, b) => a && b && a.getTime() === b.getTime();
  const show = d => d ? d.getDate() + ' ' + BLS[d.getMonth()] + ' ' + d.getFullYear() : '';
  const full = d => HARI[d.getDay()] + ', ' + d.getDate() + ' ' + BLN[d.getMonth()] + ' ' + d.getFullYear();

  /** Ubah ketikan pengguna menjadi tanggal; null bila tidak dikenali. */
  function parse(text) {
    const s = text.trim().toLowerCase().replace(/\s+/g, ' ');
    if (!s) return null;
    const t = today();
    if (s === 'hari ini' || s === 'hr ini' || s === 'today') return t;
    if (s === 'kemarin') return addDays(t, -1);
    if (s === 'besok') return addDays(t, 1);
    const fy = y => y < 100 ? 2000 + y : y;
    const mk = (y, m, d) => { const r = new Date(y, m, d); return r.getMonth() === m && r.getDate() === d && y >= 1900 && y <= 2200 ? r : null; };
    let m;
    if ((m = /^(\d{4})[-/.](\d{1,2})[-/.](\d{1,2})$/.exec(s))) return mk(+m[1], +m[2] - 1, +m[3]);
    if ((m = /^(\d{1,2})[-/. ](\d{1,2})(?:[-/. ](\d{2}|\d{4}))?$/.exec(s))) return mk(m[3] ? fy(+m[3]) : t.getFullYear(), +m[2] - 1, +m[1]);
    if ((m = /^(\d{2})(\d{2})(\d{4})$/.exec(s))) return mk(+m[3], +m[2] - 1, +m[1]);
    if ((m = /^(?:[a-z]+,? )?(\d{1,2}) ?([a-z]{3,})\.?,? ?(\d{2}|\d{4})?$/.exec(s))) {
      const mo = MONTH_WORDS[m[2].slice(0, 3)];
      if (mo !== undefined) return mk(m[3] ? fy(+m[3]) : t.getFullYear(), mo, +m[1]);
    }
    return null;
  }

  // ---------- Satu popover dipakai bersama ----------
  const mobile = () => window.matchMedia('(max-width: 640px)').matches;
  const pop = document.createElement('div');
  pop.className = 'dp-pop'; pop.hidden = true;
  pop.setAttribute('role', 'dialog'); pop.setAttribute('aria-label', 'Pilih tanggal');
  const scrim = document.createElement('div');
  scrim.className = 'dp-scrim'; scrim.hidden = true;
  document.body.append(scrim, pop);

  let cur = null;      // pemilih yang sedang terbuka
  let view = null;     // bulan yang ditampilkan
  let focusDay = null; // hari yang disorot keyboard
  let mode = 'days';   // days | months | years

  const btn = (cls, text, attrs = {}) => {
    const b = document.createElement('button');
    b.type = 'button'; b.className = cls; b.textContent = text;
    Object.entries(attrs).forEach(([k, v]) => b.setAttribute(k, v));
    return b;
  };

  function bounds(p) {
    let min = fromIso(p.hidden.min), max = fromIso(p.hidden.max);
    if (p.after) { const a = fromIso(p.after.value); if (a && (!min || a > min)) min = a; }
    return { min, max };
  }
  const allowed = (p, d) => { const { min, max } = bounds(p); return !(min && d < min) && !(max && d > max); };

  function render() {
    const p = cur; if (!p) return;
    const sel = fromIso(p.hidden.value);
    const t = today();
    const { min, max } = bounds(p);
    pop.replaceChildren();

    if (mobile()) {
      const top = document.createElement('div'); top.className = 'dp-sheethead';
      const lab = document.createElement('div');
      const small = document.createElement('small'); small.textContent = p.label || 'Pilih tanggal';
      const big = document.createElement('b'); big.textContent = sel ? full(sel) : 'Belum dipilih';
      lab.append(small, big);
      const x = btn('dp-x', '×', { 'aria-label': 'Tutup' }); x.dataset.act = 'close';
      top.append(lab, x); pop.append(top);
    }

    const head = document.createElement('div'); head.className = 'dp-head';
    const prev = btn('dp-nav', '‹', { 'aria-label': mode === 'days' ? 'Bulan sebelumnya' : 'Sebelumnya' }); prev.dataset.act = 'prev';
    const next = btn('dp-nav', '›', { 'aria-label': mode === 'days' ? 'Bulan berikutnya' : 'Berikutnya' }); next.dataset.act = 'next';
    const y0 = view.getFullYear() - (view.getFullYear() % 12);
    const title = btn('dp-title', mode === 'days' ? BLN[view.getMonth()] + ' ' + view.getFullYear() : mode === 'months' ? String(view.getFullYear()) : y0 + ' – ' + (y0 + 11));
    title.dataset.act = 'zoom';
    title.setAttribute('aria-label', mode === 'years' ? 'Rentang tahun' : 'Pilih bulan atau tahun');
    if (mode === 'years') title.disabled = true;
    head.append(prev, title, next); pop.append(head);

    const grid = document.createElement('div');
    if (mode === 'days') {
      grid.className = 'dp-grid'; grid.setAttribute('role', 'grid');
      HS.forEach((h, i) => { const s = document.createElement('span'); s.className = 'dp-dow' + (i === 6 ? ' is-sun' : ''); s.textContent = h; grid.append(s); });
      const first = new Date(view.getFullYear(), view.getMonth(), 1);
      const start = addDays(first, -((first.getDay() + 6) % 7));
      const range = p.after ? fromIso(p.after.value) : null;
      for (let i = 0; i < 42; i++) {
        const d = addDays(start, i);
        if (i === 35 && d.getMonth() !== view.getMonth()) break; // baris ke-6 hanya bila perlu
        const b = btn('dp-day', String(d.getDate()), { 'data-date': iso(d), 'aria-label': full(d) });
        if (d.getMonth() !== view.getMonth()) b.classList.add('is-out');
        if (d.getDay() === 0) b.classList.add('is-sun');
        if (same(d, t)) { b.classList.add('is-today'); b.setAttribute('aria-current', 'date'); }
        if (same(d, sel)) { b.classList.add('is-sel'); b.setAttribute('aria-selected', 'true'); }
        if (same(d, focusDay)) b.classList.add('is-focus');
        if (range && sel && d > range && d < sel) b.classList.add('is-range');
        if (range && same(d, range)) b.classList.add('is-anchor');
        if (!allowed(p, d)) b.disabled = true;
        b.dataset.act = 'pick';
        grid.append(b);
      }
    } else if (mode === 'months') {
      grid.className = 'dp-grid dp-grid--3';
      BLS.forEach((m, i) => {
        const b = btn('dp-cell', m, { 'data-month': i });
        const endOfMonth = new Date(view.getFullYear(), i + 1, 0), startOfMonth = new Date(view.getFullYear(), i, 1);
        if ((min && endOfMonth < min) || (max && startOfMonth > max)) b.disabled = true;
        if (sel && sel.getFullYear() === view.getFullYear() && sel.getMonth() === i) b.classList.add('is-sel');
        if (t.getFullYear() === view.getFullYear() && t.getMonth() === i) b.classList.add('is-today');
        b.dataset.act = 'month'; grid.append(b);
      });
    } else {
      grid.className = 'dp-grid dp-grid--3';
      for (let y = y0; y < y0 + 12; y++) {
        const b = btn('dp-cell', String(y), { 'data-year': y });
        if ((min && y < min.getFullYear()) || (max && y > max.getFullYear())) b.disabled = true;
        if (sel && sel.getFullYear() === y) b.classList.add('is-sel');
        if (t.getFullYear() === y) b.classList.add('is-today');
        b.dataset.act = 'year'; grid.append(b);
      }
    }
    pop.append(grid);

    // Pintasan
    const foot = document.createElement('div'); foot.className = 'dp-foot';
    const chips = document.createElement('div'); chips.className = 'dp-chips';
    const base = p.after ? fromIso(p.after.value) : null;
    if (p.presets.length && base) {
      p.presets.forEach(n => {
        const d = new Date(base.getFullYear() + n, base.getMonth(), base.getDate() - 1);
        const c = btn('dp-chip', '+' + n + ' tahun', { 'data-date': iso(d), title: 'Berlaku ' + n + ' tahun sejak ' + show(base) + ' → ' + show(d) });
        c.dataset.act = 'pick'; chips.append(c);
      });
    } else {
      const c = btn('dp-chip', 'Hari ini', { 'data-date': iso(t) }); c.dataset.act = 'pick'; c.disabled = !allowed(p, t); chips.append(c);
      if (!p.hidden.dataset.noYesterday) {
        const y = addDays(t, -1);
        const c2 = btn('dp-chip', 'Kemarin', { 'data-date': iso(y) }); c2.dataset.act = 'pick'; c2.disabled = !allowed(p, y); chips.append(c2);
      }
    }
    foot.append(chips);
    if (!p.required && p.hidden.value) { const c = btn('dp-clear', 'Hapus'); c.dataset.act = 'clear'; foot.append(c); }
    pop.append(foot);
  }

  function place() {
    if (!cur) return;
    pop.classList.toggle('is-sheet', mobile());
    scrim.hidden = !mobile();
    if (mobile()) { pop.style.left = pop.style.top = ''; return; }
    const r = cur.wrap.getBoundingClientRect();
    const w = pop.offsetWidth, h = pop.offsetHeight;
    let left = Math.min(r.left, window.innerWidth - w - 8);
    let top = r.bottom + 6;
    if (top + h > window.innerHeight - 8 && r.top - h - 6 > 8) top = r.top - h - 6;
    pop.style.left = Math.max(8, left) + window.scrollX + 'px';
    pop.style.top = top + window.scrollY + 'px';
  }

  function open(p) {
    if (cur === p && !pop.hidden) return;
    close(false);
    cur = p; mode = 'days';
    const sel = fromIso(p.hidden.value);
    const { min, max } = bounds(p);
    let start = sel || today();
    if (min && start < min) start = min;
    if (max && start > max) start = max;
    view = new Date(start.getFullYear(), start.getMonth(), 1);
    focusDay = start;
    p.wrap.classList.add('is-open');
    p.text.setAttribute('aria-expanded', 'true');
    pop.hidden = false;
    render(); place();
    if (mobile()) document.documentElement.classList.add('dp-lock');
  }

  function close(returnFocus = true) {
    if (!cur) return;
    const p = cur;
    cur = null;
    pop.hidden = true; scrim.hidden = true;
    document.documentElement.classList.remove('dp-lock');
    p.wrap.classList.remove('is-open');
    p.text.setAttribute('aria-expanded', 'false');
    if (returnFocus && !mobile()) p.text.focus({ preventScroll: true });
  }

  function setValue(p, d, silent) {
    const v = d ? iso(d) : '';
    const changed = p.hidden.value !== v;
    p.hidden.value = v;
    p.text.value = show(d);
    p.wrap.classList.toggle('has-value', !!d);
    validate(p);
    if (changed && !silent) {
      p.hidden.dispatchEvent(new Event('input', { bubbles: true }));
      p.hidden.dispatchEvent(new Event('change', { bubbles: true }));
      pickers.filter(o => o.after === p.hidden).forEach(validate);
    }
  }

  function validate(p) {
    const raw = p.text.value.trim();
    let msg = '';
    const d = fromIso(p.hidden.value);
    if (raw && !d) msg = 'Tanggal tidak dikenali. Contoh: 17/08/2026 atau 17 Agu 2026.';
    else if (d) {
      const { min, max } = bounds(p);
      if (min && d < min) msg = p.after && same(min, fromIso(p.after.value)) ? 'Tidak boleh sebelum ' + (p.afterLabel || 'tanggal sebelumnya') + ' (' + show(min) + ').' : 'Paling awal ' + show(min) + '.';
      else if (max && d > max) msg = 'Paling lambat ' + show(max) + '.';
    }
    p.text.setCustomValidity(msg);
    p.wrap.classList.toggle('is-invalid', !!msg);
    if (p.hint) { p.hint.textContent = msg; p.hint.classList.toggle('is-err', !!msg); }
    if (p.day) p.day.textContent = d && !msg ? HARI[d.getDay()] : '';
  }

  function commitTyped(p) {
    const raw = p.text.value.trim();
    if (!raw) { setValue(p, null); return; }
    const d = parse(raw);
    if (d) setValue(p, d);
    else { p.hidden.value = ''; validate(p); }
  }

  // ---------- Pasang pada setiap input tanggal ----------
  const pickers = [];
  const coarse = window.matchMedia('(pointer: coarse)').matches;

  document.querySelectorAll('input[type=date]').forEach(inp => {
    const wrap = document.createElement('span');
    wrap.className = 'dp';
    const text = document.createElement('input');
    text.type = 'text';
    text.className = 'dp-text';
    text.autocomplete = 'off';
    text.spellcheck = false;
    text.placeholder = inp.getAttribute('placeholder') || 'hh/bb/tttt';
    text.setAttribute('aria-haspopup', 'dialog');
    text.setAttribute('aria-expanded', 'false');
    if (inp.id) { text.id = inp.id; inp.removeAttribute('id'); }
    if (coarse) { text.readOnly = true; text.classList.add('is-touch'); }
    const required = inp.required;
    if (required) text.required = true;
    inp.required = false;
    const icon = document.createElement('button');
    icon.type = 'button'; icon.className = 'dp-icon'; icon.tabIndex = -1; icon.setAttribute('aria-label', 'Buka kalender');
    icon.innerHTML = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4.5" width="18" height="17" rx="2.5"/><path d="M3 9.5h18M8 2.5v4M16 2.5v4"/></svg>';
    inp.before(wrap);
    inp.type = 'hidden';
    wrap.append(text, icon, inp);

    const field = wrap.closest('.f');
    const label = field?.querySelector('span')?.textContent.trim() || '';
    let hint = null;
    if (field) { hint = document.createElement('small'); hint.className = 'dp-hint'; field.append(hint); }

    // Nama hari tampil di dalam kolom (bukan baris tambahan di bawah) agar tinggi kolom sejajar
    const day = document.createElement('span');
    day.className = 'dp-day-name'; day.setAttribute('aria-hidden', 'true');
    icon.before(day);
    const p = { hidden: inp, text, wrap, icon, required, label, hint, day, after: null, afterLabel: '', presets: [] };
    pickers.push(p);
    setValue(p, fromIso(inp.value), true);
    // Nilai diubah oleh skrip lain (mis. isi otomatis dari QR faktur) → perbarui teks yang tampil
    inp.addEventListener('change', () => { const d = fromIso(inp.value); if (p.text.value !== show(d)) setValue(p, d, true); });

    text.addEventListener('click', () => open(p));
    icon.addEventListener('click', () => { if (cur === p) close(); else { open(p); if (!coarse) text.focus(); } });
    text.addEventListener('focus', () => { if (!coarse) open(p); });
    text.addEventListener('change', () => commitTyped(p));
    text.addEventListener('input', () => {
      if (cur !== p && !coarse) open(p);
      const d = parse(text.value);
      if (d && cur === p) { view = new Date(d.getFullYear(), d.getMonth(), 1); focusDay = d; render(); }
      text.setCustomValidity('');
    });
    text.addEventListener('blur', () => {
      setTimeout(() => {
        if (pop.contains(document.activeElement)) return;
        commitTyped(p);
        if (cur === p && !mobile()) close(false);
      }, 120);
    });
    text.addEventListener('keydown', e => {
      if (cur !== p) {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp' || (e.key === ' ' && coarse)) { e.preventDefault(); open(p); }
        else if (e.key === 'Enter') commitTyped(p);
        return;
      }
      const moves = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 };
      if (e.key in moves && mode === 'days') {
        e.preventDefault();
        let d = addDays(focusDay || today(), moves[e.key]);
        focusDay = d; view = new Date(d.getFullYear(), d.getMonth(), 1); render();
      } else if (e.key === 'PageUp' || e.key === 'PageDown') {
        e.preventDefault();
        const n = (e.key === 'PageUp' ? -1 : 1) * (e.shiftKey ? 12 : 1);
        focusDay = addMonths(focusDay || today(), n); view = new Date(focusDay.getFullYear(), focusDay.getMonth(), 1); render();
      } else if (e.key === 'Enter') {
        e.preventDefault();
        const typed = parse(text.value);
        if (typed && show(typed) !== show(fromIso(p.hidden.value))) setValue(p, typed);
        else if (focusDay && allowed(p, focusDay)) setValue(p, focusDay);
        close();
      } else if (e.key === 'Escape') {
        e.preventDefault(); e.stopPropagation(); close();
      } else if (e.key === 'Tab') {
        commitTyped(p); close(false);
      }
    });
  });

  // Hubungkan rentang (data-after) setelah semua terpasang
  pickers.forEach(p => {
    const name = p.hidden.dataset.after;
    if (!name) return;
    const form = p.hidden.form;
    const other = pickers.find(o => o.hidden.name === name && o.hidden.form === form);
    if (!other) return;
    p.after = other.hidden;
    p.afterLabel = other.label.toLowerCase();
    p.presets = (p.hidden.dataset.presets || '').split(',').map(Number).filter(n => n > 0);
    validate(p);
  });

  // ---------- Klik di dalam kalender ----------
  pop.addEventListener('mousedown', e => { if (!mobile()) e.preventDefault(); }); // fokus tetap di kolom
  pop.addEventListener('click', e => {
    const b = e.target.closest('button'); if (!b || !cur || b.disabled) return;
    const p = cur;
    switch (b.dataset.act) {
      case 'prev':
      case 'next': {
        const dir = b.dataset.act === 'prev' ? -1 : 1;
        if (mode === 'days') view = addMonths(view, dir);
        else view = new Date(view.getFullYear() + dir * (mode === 'months' ? 1 : 12), view.getMonth(), 1);
        render(); break;
      }
      case 'zoom': mode = mode === 'days' ? 'months' : 'years'; render(); break;
      case 'month': view = new Date(view.getFullYear(), +b.dataset.month, 1); mode = 'days'; render(); break;
      case 'year': view = new Date(+b.dataset.year, view.getMonth(), 1); mode = 'months'; render(); break;
      case 'pick': setValue(p, fromIso(b.dataset.date)); close(); break;
      case 'clear': setValue(p, null); close(); break;
      case 'close': close(); break;
    }
    if (cur) place();
  });

  scrim.addEventListener('click', () => close());
  document.addEventListener('mousedown', e => {
    if (cur && !pop.contains(e.target) && !cur.wrap.contains(e.target)) { commitTyped(cur); close(false); }
  });
  document.addEventListener('keydown', e => { if (e.key === 'Escape' && cur) close(); });
  window.addEventListener('resize', () => { if (cur) { render(); place(); } });
  window.addEventListener('scroll', () => { if (cur && !mobile()) place(); }, { passive: true });

  // Saat mengirim formulir: pastikan ketikan terakhir terbaca
  document.addEventListener('submit', () => pickers.forEach(p => { if (p.text.value.trim() && !p.hidden.value) commitTyped(p); }), true);
  document.addEventListener('invalid', e => { const p = pickers.find(x => x.text === e.target); if (p) p.wrap.classList.add('is-invalid'); }, true);
})();
