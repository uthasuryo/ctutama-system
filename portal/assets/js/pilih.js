/* Komponen antarmuka portal CTU:
   1. ctuConfirm(): dialog konfirmasi pengganti confirm() bawaan browser.
   2. Dropdown kustom untuk semua <select> (pencarian, grup, keyboard, lembar bawah di HP).
   Select asli tetap ada (tersembunyi) sehingga formulir, validasi, dan skrip lain tetap bekerja. */
(() => {
  'use strict';
  const mobile = () => window.matchMedia('(max-width: 700px)').matches;
  const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; };
  let uid = 0;

  /* ================= 1. Dialog konfirmasi ================= */
  window.ctuConfirm = (message, opt = {}) => new Promise(resolve => {
    const danger = opt.danger ?? /hapus|kosongkan|permanen|batalkan/i.test(message);
    const dlg = el('dialog', 'cdlg' + (danger ? ' cdlg--danger' : ''));
    dlg.setAttribute('aria-labelledby', 'cdlgT' + (++uid));
    const ic = el('span', 'cdlg__ic'); ic.innerHTML = danger
      ? '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6"/></svg>'
      : '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16h.01"/></svg>';
    const title = el('h3', 'cdlg__title', opt.title || (danger ? 'Yakin ingin melanjutkan?' : 'Konfirmasi'));
    title.id = 'cdlgT' + uid;
    const body = el('div', 'cdlg__body');
    // Baris diawali "•" jadi daftar; baris kosong memisahkan paragraf
    let list = null;
    String(message).split('\n').forEach(line => {
      const t = line.trim();
      if (!t) { list = null; return; }
      if (t.startsWith('•')) { if (!list) { list = el('ul'); body.append(list); } list.append(el('li', null, t.replace(/^•\s*/, ''))); return; }
      list = null; body.append(el('p', null, t));
    });
    const foot = el('div', 'cdlg__foot');
    const no = el('button', 'btn btn--ghost', opt.cancel || 'Batal'); no.type = 'button';
    const yes = el('button', 'btn ' + (danger ? 'btn--danger' : 'btn--primary'), opt.ok || (danger ? 'Ya, hapus' : 'Ya, lanjutkan')); yes.type = 'button';
    foot.append(no, yes);
    const head = el('div', 'cdlg__head'); head.append(ic, title);
    dlg.append(head, body, foot);
    document.body.append(dlg);
    let done = false;
    const finish = v => { if (done) return; done = true; dlg.close(); dlg.remove(); resolve(v); };
    no.addEventListener('click', () => finish(false));
    yes.addEventListener('click', () => finish(true));
    dlg.addEventListener('cancel', e => { e.preventDefault(); finish(false); });
    dlg.addEventListener('click', e => { if (e.target === dlg) finish(false); }); // klik di luar kotak
    dlg.showModal();
    (danger ? no : yes).focus(); // aksi berbahaya: fokus awal di "Batal"
  });

  // Formulir dengan data-confirm
  document.addEventListener('submit', e => {
    const f = e.target;
    if (!(f instanceof HTMLFormElement) || !f.dataset.confirm) return;
    if (f.dataset.confirmed === '1') { delete f.dataset.confirmed; return; }
    e.preventDefault();
    e.stopImmediatePropagation();
    const sub = e.submitter;
    const danger = !!(sub && sub.matches('.btn--danger, .dd__item--danger')) || undefined;
    window.ctuConfirm(f.dataset.confirm, { danger, ok: f.dataset.confirmOk, title: f.dataset.confirmTitle }).then(ok => {
      if (!ok) return;
      f.dataset.confirmed = '1';
      if (f.requestSubmit) f.requestSubmit(sub && sub.form === f ? sub : undefined); else f.submit();
    });
  }, true);

  /* ================= 2. Dropdown kustom ================= */
  const proto = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'value');
  const protoIdx = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'selectedIndex');
  let openState = null;

  function labelFor(sel) {
    const lab = sel.closest('label');
    const t = sel.getAttribute('aria-label') || (lab && lab.querySelector('span') && lab.querySelector('span').textContent) || '';
    return t.trim();
  }

  function enhance(sel) {
    if (sel.dataset.csel || sel.multiple || sel.size > 1 || sel.hasAttribute('data-native')) return;
    sel.dataset.csel = '1';
    const btn = el('button', 'csel ' + sel.className);
    btn.type = 'button';
    btn.setAttribute('aria-haspopup', 'listbox');
    btn.setAttribute('aria-expanded', 'false');
    const lab = labelFor(sel);
    if (lab) btn.setAttribute('aria-label', lab);
    const val = el('span', 'csel__val');
    const sub = el('small', 'csel__sub');
    const chev = el('span', 'csel__chev'); chev.setAttribute('aria-hidden', 'true');
    const txt = el('span', 'csel__txt'); txt.append(val, sub);
    btn.append(txt, chev);
    sel.classList.add('csel-native');
    sel.tabIndex = -1;
    sel.setAttribute('aria-hidden', 'true');
    sel.after(btn);

    const refresh = () => {
      const o = sel.options[sel.selectedIndex];
      val.textContent = o ? o.text : '';
      sub.textContent = o && o.dataset.sub ? o.dataset.sub : '';
      sub.hidden = !sub.textContent;
      btn.disabled = sel.disabled;
      btn.hidden = sel.hidden;
      btn.classList.toggle('is-placeholder', !!o && o.value === '' && /^—|^-|^pilih/i.test(o.text.trim()));
    };
    Object.defineProperty(sel, 'value', { configurable: true, get() { return proto.get.call(this); }, set(v) { proto.set.call(this, v); refresh(); } });
    Object.defineProperty(sel, 'selectedIndex', { configurable: true, get() { return protoIdx.get.call(this); }, set(v) { protoIdx.set.call(this, v); refresh(); } });
    sel.addEventListener('change', refresh);
    new MutationObserver(refresh).observe(sel, { attributes: true, attributeFilter: ['disabled', 'hidden'], childList: true, subtree: true });
    sel.addEventListener('invalid', () => { btn.classList.add('is-invalid'); });
    refresh();

    btn.addEventListener('click', () => (openState && openState.sel === sel ? close() : open(sel, btn)));
    btn.addEventListener('keydown', e => {
      if (['ArrowDown', 'ArrowUp', 'Enter', ' '].includes(e.key)) { e.preventDefault(); open(sel, btn); }
      else if (e.key.length === 1 && /\S/.test(e.key) && !e.ctrlKey && !e.metaKey) { open(sel, btn, e.key); e.preventDefault(); }
    });
    sel._csel = { btn, refresh };
  }

  function choose(sel, i) {
    if (sel.selectedIndex !== i) {
      sel.selectedIndex = i;
      sel._csel.btn.classList.remove('is-invalid');
      sel.dispatchEvent(new Event('input', { bubbles: true }));
      sel.dispatchEvent(new Event('change', { bubbles: true }));
    }
  }

  function open(sel, btn, typed) {
    close();
    const n = sel.options.length;
    const withSearch = sel.hasAttribute('data-search') || n > 8;
    const pop = el('div', 'csel-pop' + (mobile() ? ' csel-pop--sheet' : ''));
    const scrim = mobile() ? el('div', 'csel-scrim') : null;
    const lid = 'cselL' + (++uid);
    if (mobile()) {
      const hd = el('div', 'csel-pop__hd');
      hd.append(el('b', null, labelFor(sel) || 'Pilih'));
      const x = el('button', 'csel-pop__x', '×'); x.type = 'button'; x.setAttribute('aria-label', 'Tutup');
      x.addEventListener('click', () => { close(); btn.focus(); });
      hd.append(x); pop.append(hd);
    }
    let search = null;
    if (withSearch) {
      search = el('input', 'csel-pop__search');
      search.type = 'search'; search.placeholder = 'Cari…'; search.autocomplete = 'off';
      search.setAttribute('role', 'combobox'); search.setAttribute('aria-controls', lid); search.setAttribute('aria-expanded', 'true');
      pop.append(search);
    }
    const list = el('div', 'csel-pop__list'); list.id = lid; list.setAttribute('role', 'listbox');
    if (labelFor(sel)) list.setAttribute('aria-label', labelFor(sel));
    const items = [];
    let grp = null, grpEl = null;
    Array.from(sel.options).forEach((o, i) => {
      const g = o.parentElement.tagName === 'OPTGROUP' ? o.parentElement : null;
      if (g !== grp) {
        grp = g;
        grpEl = g ? el('div', 'csel-pop__grp', g.label) : null;
        if (grpEl) { grpEl.setAttribute('role', 'presentation'); list.append(grpEl); }
      }
      if (o.hidden) return;
      const it = el('div', 'csel-pop__opt');
      it.id = lid + '_' + i;
      it.setAttribute('role', 'option');
      it.setAttribute('aria-selected', i === sel.selectedIndex ? 'true' : 'false');
      if (o.disabled) it.setAttribute('aria-disabled', 'true');
      const t = el('span', 'csel-pop__t', o.text); it.append(t);
      if (o.dataset.sub) it.append(el('small', null, o.dataset.sub));
      if (o.dataset.badge) it.append(el('em', 'csel-pop__badge', o.dataset.badge));
      it.addEventListener('mousedown', e => e.preventDefault());
      it.addEventListener('click', () => { if (o.disabled) return; choose(sel, i); close(); btn.focus(); });
      list.append(it);
      items.push({ it, i, o, grpEl, hay: (o.text + ' ' + (o.dataset.sub || '') + ' ' + (g ? g.label.replace(/\s*\(\d+\)\s*$/, '') : '')).toLowerCase() });
    });
    const empty = el('p', 'csel-pop__empty', 'Tidak ada yang cocok.'); empty.hidden = true;
    list.append(empty);
    pop.append(list);
    document.body.append(...(scrim ? [scrim, pop] : [pop]));
    if (scrim) { scrim.addEventListener('click', () => { close(); btn.focus(); }); document.documentElement.classList.add('csel-lock'); }

    // Posisi (desktop): di bawah tombol, pindah ke atas bila ruang bawah sempit
    const place = () => {
      if (mobile()) return;
      const r = btn.getBoundingClientRect();
      const w = Math.min(Math.max(r.width, 240), 440);
      pop.style.width = w + 'px';
      let left = Math.min(r.left, window.innerWidth - w - 8);
      pop.style.left = Math.max(8, left) + window.scrollX + 'px';
      const below = window.innerHeight - r.bottom, above = r.top;
      const h = Math.min(pop.scrollHeight, 360);
      const up = below < h + 12 && above > below;
      pop.style.top = (up ? r.top - h - 6 : r.bottom + 6) + window.scrollY + 'px';
      pop.classList.toggle('is-up', up);
    };
    place();

    let active = -1;
    const visible = () => items.filter(x => !x.it.hidden && x.it.getAttribute('aria-disabled') !== 'true');
    const setActive = idx => {
      const v = visible(); if (!v.length) return;
      active = Math.max(0, Math.min(idx, v.length - 1));
      items.forEach(x => x.it.classList.remove('is-active'));
      const cur = v[active]; cur.it.classList.add('is-active');
      cur.it.scrollIntoView({ block: 'nearest' });
      (search || list).setAttribute('aria-activedescendant', cur.it.id);
    };
    const filter = q => {
      q = q.trim().toLowerCase();
      const words = q.split(/\s+/).filter(Boolean);
      items.forEach(x => { x.it.hidden = words.length > 0 && !words.every(w => x.hay.includes(w)); });
      list.querySelectorAll('.csel-pop__grp').forEach(g => {
        let n = g.nextElementSibling, any = false;
        while (n && !n.classList.contains('csel-pop__grp')) { if (n.classList.contains('csel-pop__opt') && !n.hidden) any = true; n = n.nextElementSibling; }
        g.hidden = !any;
      });
      empty.hidden = visible().length > 0;
      setActive(0);
      place();
    };
    const onKey = e => {
      const v = visible();
      if (e.key === 'ArrowDown') { e.preventDefault(); setActive(active + 1); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); setActive(active - 1); }
      else if (e.key === 'Home' && !search) { e.preventDefault(); setActive(0); }
      else if (e.key === 'End' && !search) { e.preventDefault(); setActive(v.length - 1); }
      else if (e.key === 'Enter') { e.preventDefault(); if (v[active]) { choose(sel, v[active].i); close(); btn.focus(); } }
      else if (e.key === 'Escape') { e.preventDefault(); close(); btn.focus(); }
      else if (e.key === 'Tab') { close(); }
      else if (!search && e.key.length === 1) {
        const k = e.key.toLowerCase();
        const j = v.findIndex((x, idx) => idx > active && x.o.text.toLowerCase().startsWith(k));
        const j2 = j >= 0 ? j : v.findIndex(x => x.o.text.toLowerCase().startsWith(k));
        if (j2 >= 0) setActive(j2);
      }
    };
    (search || list).addEventListener('keydown', onKey);
    if (search) search.addEventListener('input', () => filter(search.value));
    if (!search) list.tabIndex = -1;

    const selIdx = visible().findIndex(x => x.i === sel.selectedIndex);
    setActive(selIdx >= 0 ? selIdx : 0);
    if (search) {
      if (typed) { search.value = typed; filter(typed); }
      if (!mobile()) search.focus(); else pop.focus();
    } else list.focus();
    if (typed && !search) onKey({ key: typed, preventDefault() {} });

    btn.setAttribute('aria-expanded', 'true');
    btn.classList.add('is-open');
    const onDoc = e => { if (!pop.contains(e.target) && e.target !== btn && !btn.contains(e.target)) close(); };
    const onScroll = e => { if (!pop.contains(e.target)) (mobile() ? null : close()); };
    // HP: keyboard yang muncul mengubah tinggi layar. Jangan tutup; naikkan lembar di atas keyboard.
    const vv = window.visualViewport;
    const fitSheet = () => {
      if (!pop.classList.contains('csel-pop--sheet') || !vv) return;
      const kb = Math.max(0, window.innerHeight - vv.height - vv.offsetTop);
      pop.style.bottom = kb + 'px';
      pop.style.maxHeight = Math.round(vv.height * 0.85) + 'px';
    };
    const onResize = () => (pop.classList.contains('csel-pop--sheet') ? fitSheet() : close());
    setTimeout(() => document.addEventListener('mousedown', onDoc), 0);
    window.addEventListener('scroll', onScroll, true);
    window.addEventListener('resize', onResize);
    if (vv) { vv.addEventListener('resize', fitSheet); vv.addEventListener('scroll', fitSheet); }
    fitSheet();
    openState = { sel, btn, pop, scrim, off: () => {
      document.removeEventListener('mousedown', onDoc); window.removeEventListener('scroll', onScroll, true); window.removeEventListener('resize', onResize);
      if (vv) { vv.removeEventListener('resize', fitSheet); vv.removeEventListener('scroll', fitSheet); }
    } };
  }

  function close() {
    if (!openState) return;
    const s = openState; openState = null;
    s.off(); s.pop.remove(); if (s.scrim) s.scrim.remove();
    document.documentElement.classList.remove('csel-lock');
    s.btn.setAttribute('aria-expanded', 'false');
    s.btn.classList.remove('is-open');
  }

  const init = root => (root || document).querySelectorAll('select').forEach(enhance);
  init();
  document.addEventListener('live:updated', () => init());
  window.ctuSelectInit = init;
})();
