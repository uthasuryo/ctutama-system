(() => {
  'use strict';

  // Sidebar mobile
  const side = document.getElementById('side');
  const scrim = document.getElementById('sideScrim');
  const tog = document.getElementById('sideToggle');
  // Sidebar HP: halaman di belakang dikunci agar guliran tidak tembus (penyebab sidebar terasa "melompat")
  const setSide = open => {
    side?.classList.toggle('is-open', open); scrim?.classList.toggle('is-open', open);
    document.documentElement.classList.toggle('side-lock', !!open && window.matchMedia('(max-width: 960px)').matches);
  };
  tog?.addEventListener('click', () => setSide(!side.classList.contains('is-open')));
  document.querySelectorAll('[data-side-open]').forEach(b => b.addEventListener('click', () => setSide(true)));
  document.addEventListener('keydown', e => { if (e.key === 'Escape' && side?.classList.contains('is-open')) setSide(false); });
  window.addEventListener('pageshow', () => setSide(false));
  side?.querySelectorAll('a').forEach(a => a.addEventListener('click', () => setSide(false)));

  /* QR untuk aplikasi authenticator (library lokal, sesuai CSP) */
  if (window.qrcode) document.querySelectorAll('[data-qr]').forEach(el => {
    const q = window.qrcode(0, 'M'); q.addData(el.dataset.qr); q.make();
    el.innerHTML = q.createSvgTag({ cellSize: 5, margin: 3, scalable: true });
  });

  /* Menu bawah HP: sembunyi saat keyboard terbuka */
  const isText = el => el && (el.tagName === 'TEXTAREA' || (el.tagName === 'INPUT' && !['checkbox', 'radio', 'range', 'file', 'button', 'submit', 'reset', 'color'].includes(el.type)) || el.isContentEditable);
  document.addEventListener('focusin', e => { if (isText(e.target)) document.documentElement.classList.add('kb-open'); });
  document.addEventListener('focusout', () => setTimeout(() => { if (!isText(document.activeElement)) document.documentElement.classList.remove('kb-open'); }, 60));

  /* Aksi cepat (+): lembar bawah, bisa ditutup dengan geser ke bawah */
  const qa = document.getElementById('qa');
  if (qa) {
    const sheet = qa.querySelector('.qa__sheet');
    const list = qa.querySelector('.qa__list');
    let lastFocus = null;
    const openQa = () => {
      lastFocus = document.activeElement;
      qa.hidden = false;
      document.documentElement.classList.add('qa-lock');
      requestAnimationFrame(() => requestAnimationFrame(() => qa.classList.add('is-in')));
      sheet.focus({ preventScroll: true });
    };
    const closeQa = () => {
      if (qa.hidden) return;
      qa.classList.remove('is-in');
      sheet.style.transform = '';
      document.documentElement.classList.remove('qa-lock');
      setTimeout(() => { qa.hidden = true; }, 260);
      lastFocus && lastFocus.focus && lastFocus.focus({ preventScroll: true });
    };
    document.querySelectorAll('[data-qa-open]').forEach(b => b.addEventListener('click', openQa));
    qa.querySelectorAll('[data-qa-close]').forEach(b => b.addEventListener('click', closeQa));
    qa.addEventListener('keydown', e => {
      if (e.key === 'Escape') { e.preventDefault(); closeQa(); }
      if (e.key === 'Tab') { // fokus tetap di dalam lembar
        const f = qa.querySelectorAll('a, button'); const first = f[0], last = f[f.length - 1];
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
      }
    });
    window.addEventListener('pageshow', () => { qa.hidden = true; qa.classList.remove('is-in'); document.documentElement.classList.remove('qa-lock'); });
    // Geser ke bawah: ikuti jari, tutup bila cukup jauh atau cukup cepat; selain itu kembali ke posisi
    let y0 = null, t0 = 0, dy = 0, fromHandle = false, dragging = false;
    sheet.addEventListener('touchstart', e => {
      if (e.touches.length !== 1) return;
      y0 = e.touches[0].clientY; t0 = Date.now(); dy = 0; dragging = false;
      fromHandle = !!e.target.closest('.qa__grab, .qa__hd');
      sheet.style.transition = 'none';
    }, { passive: true });
    sheet.addEventListener('touchmove', e => {
      if (y0 === null) return;
      dy = e.touches[0].clientY - y0;
      if (!dragging && dy > 6 && (fromHandle || list.scrollTop <= 0)) dragging = true;
      if (dragging) { e.preventDefault(); sheet.style.transform = 'translateY(' + Math.max(0, dy) + 'px)'; }
    }, { passive: false });
    const endDrag = () => {
      if (y0 === null) return;
      sheet.style.transition = '';
      const v = dy / Math.max(1, Date.now() - t0);
      if (dragging && (dy > Math.min(120, sheet.offsetHeight * 0.3) || v > 0.6)) closeQa();
      else sheet.style.transform = '';
      y0 = null; dragging = false;
    };
    sheet.addEventListener('touchend', endDrag);
    sheet.addEventListener('touchcancel', endDrag);
  }
  scrim?.addEventListener('click', () => setSide(false));

  // Dropdown navigasi (pengganti onchange inline agar CSP tetap ketat)
  document.querySelectorAll('select[data-nav]').forEach(sel => {
    sel.addEventListener('change', () => {
      const v = sel.value;
      if (v.startsWith('?')) location.href = location.pathname + v;
    });
  });

  // ---------- Formulir biaya: faktur pajak & PPN otomatis (11/111 dari nominal) ----------
  document.querySelectorAll('[data-faktur]').forEach(chk => {
    const form = chk.closest('form');
    const wrap = form.querySelector('.fakt__ppn');
    const ppn = form.querySelector('[data-ppn]');
    const amt = form.querySelector('[data-amount]');
    const num = el => Number((el.value || '').replace(/[^\d]/g, '')) || 0;
    const calc = () => { const a = num(amt); return a ? Math.round(a - a / 1.11) : 0; };
    // Otomatis bila PPN kosong/0 atau masih sama dengan hasil hitung 11/111 (belum diubah manual)
    let auto = num(ppn) === 0 || num(ppn) === calc();
    const fill = () => {
      if (!chk.checked || !auto) return;
      const v = calc();
      ppn.value = v ? v.toLocaleString('id-ID') : '';
    };
    chk.addEventListener('change', () => {
      wrap.hidden = !chk.checked;
      if (chk.checked && num(ppn) === 0) auto = true;
      fill();
      // Tersambung dengan invoice/bon lain → mematikan PPN di sini ikut mematikan di sana
      if (!chk.checked && chk.dataset.pair && window.ctuConfirm) {
        window.ctuConfirm('PPN di ' + chk.dataset.pair + ' juga akan dimatikan saat disimpan.\n\nLanjutkan?', { title: 'Matikan PPN di keduanya?', ok: 'Ya, matikan', cancel: 'Batal', danger: false }).then(ok => {
          if (!ok) { chk.checked = true; wrap.hidden = false; }
        });
      }
    });
    amt.addEventListener('input', fill);
    ppn.addEventListener('input', () => { auto = num(ppn) === 0; });
  });

  // ---------- Pembayaran invoice keluar: PPN dipungut klien & ringkasan pelunasan ----------
  document.querySelectorAll('.invpayform').forEach(form => {
    const num = el => el ? Number((el.value || '').replace(/[^\d]/g, '')) || 0 : 0;
    const fmt = n => 'Rp ' + Math.round(n).toLocaleString('id-ID');
    const out = form.querySelector('[data-settle-out]');
    const wapu = form.querySelector('[data-wapu]');
    const wField = form.querySelector('[data-wapu-field]');
    const amt = form.querySelector('[name="amount"]');
    const total = out ? Number(out.dataset.total) || 0 : 0;
    const settle = () => {
      if (!out) return;
      const parts = [...form.querySelectorAll('[data-settle]')].filter(i => !i.closest('[hidden]'));
      const got = parts.reduce((a, i) => a + num(i), 0);
      const diff = total - got;
      out.hidden = got === 0;
      out.className = 'settle' + (Math.abs(diff) < 1 ? ' settle--ok' : diff < 0 ? ' settle--bad' : '');
      out.textContent = 'Dihitung pelunasan ' + fmt(got) + (Math.abs(diff) < 1 ? ' · invoice LUNAS' : diff > 0 ? ' · sisa ' + fmt(diff) : ' · lebih ' + fmt(-diff) + ' dari sisa tagihan');
    };
    if (wapu && wField) wapu.addEventListener('change', () => {
      wField.hidden = !wapu.checked;
      const p = num(wField.querySelector('input'));
      // Uang diterima masih sama dengan sisa tagihan → kurangi PPN yang dipungut
      if (amt && p) {
        if (wapu.checked && num(amt) === Math.round(total)) amt.value = Math.max(0, Math.round(total - p)).toLocaleString('id-ID');
        else if (!wapu.checked && num(amt) === Math.round(total - p)) amt.value = Math.round(total).toLocaleString('id-ID');
      }
      settle();
    });
    form.addEventListener('input', e => { if (e.target.matches('[data-settle]')) settle(); });
    settle();
  });

  // ---------- Halaman proyek ----------
  // Tab aktif selalu terlihat di layar sempit
  const onTab = document.querySelector('.ptabs a.is-on');
  if (onTab) onTab.scrollIntoView({ block: 'nearest', inline: 'center' });

  // Menu ⋯ (details): hanya satu terbuka, tutup saat klik di luar.
  // Menu diposisikan "fixed" agar tidak terpotong kotak pembungkus; di HP tampil sebagai panel bawah.
  const menus = [...document.querySelectorAll('details.dd')];
  const ddMobile = () => window.matchMedia('(max-width: 640px)').matches;
  const ddScrim = document.createElement('div');
  ddScrim.className = 'dd-scrim'; ddScrim.hidden = true;
  document.body.append(ddScrim);
  const placeMenu = d => {
    const m = d.querySelector('.dd__menu'); if (!m) return;
    m.classList.toggle('is-sheet', ddMobile());
    if (ddMobile()) { m.style.left = m.style.top = ''; return; }
    const r = d.querySelector('summary').getBoundingClientRect();
    const w = m.offsetWidth, h = m.offsetHeight;
    let top = r.bottom + 4;
    if (top + h > window.innerHeight - 8 && r.top - h - 4 > 8) top = r.top - h - 4; // buka ke atas bila tidak muat
    m.style.left = Math.max(8, Math.min(r.right - w, window.innerWidth - w - 8)) + 'px';
    m.style.top = Math.max(8, top) + 'px';
  };
  const openMenu = () => menus.find(d => d.open);
  menus.forEach(d => {
    const m = d.querySelector('.dd__menu');
    if (m && d.dataset.title && !m.querySelector('.dd__title')) {
      const t = document.createElement('div'); t.className = 'dd__title'; t.textContent = d.dataset.title; m.prepend(t);
    }
    d.addEventListener('toggle', () => {
      if (d.open) { menus.forEach(o => { if (o !== d) o.open = false; }); placeMenu(d); }
      const any = openMenu();
      ddScrim.hidden = !(any && ddMobile());
      document.documentElement.classList.toggle('dd-lock', !!(any && ddMobile()));
    });
  });
  document.addEventListener('click', e => { menus.forEach(d => { if (d.open && !d.contains(e.target)) d.open = false; }); });
  document.addEventListener('keydown', e => { const d = openMenu(); if (e.key === 'Escape' && d) { d.open = false; d.querySelector('summary').focus(); } });
  window.addEventListener('resize', () => { const d = openMenu(); if (d) placeMenu(d); });
  window.addEventListener('scroll', () => { const d = openMenu(); if (d && !ddMobile()) placeMenu(d); }, { passive: true });

  // Tombol buka/tutup form (unggah, tambah item, album baru, dll.)
  const openPanel = (el, scroll) => {
    el.hidden = false;
    const f = el.querySelector('input:not([type=hidden]):not([type=checkbox]), select');
    if (scroll) el.scrollIntoView({ behavior: 'smooth', block: 'center' });
    if (f && f.type !== 'file') setTimeout(() => f.focus({ preventScroll: true }), 250);
  };
  document.querySelectorAll('[data-toggle]').forEach(btn => {
    btn.addEventListener('click', () => {
      const el = document.getElementById(btn.dataset.toggle);
      if (!el) return;
      const dd = btn.closest('details.dd'); if (dd) dd.open = false;
      if (el.hidden) openPanel(el, !!dd); else el.hidden = true;
    });
  });
  // Datang dari tautan "Unggah" di Ringkasan (#item-xxx): buka form item tersebut
  if (location.hash.startsWith('#item-')) {
    const up = document.getElementById('up-' + location.hash.slice(1));
    if (up) openPanel(up, true);
  }

  // Album: tampilkan semua foto
  document.querySelectorAll('[data-expand]').forEach(b => b.addEventListener('click', () => {
    const grid = b.previousElementSibling; if (grid) grid.classList.remove('is-collapsed');
    b.remove();
  }));

  // Mode pilih foto (hapus / pindahkan beberapa sekaligus)
  const bulk = document.getElementById('bulkForm');
  if (bulk) {
    const boxes = () => [...document.querySelectorAll('input[form="bulkForm"]')];
    const count = bulk.querySelector('[data-sel-count]');
    const update = () => { count.textContent = boxes().filter(b => b.checked).length; };
    document.querySelectorAll('[data-select-toggle]').forEach(b => b.addEventListener('click', () => {
      const on = document.body.classList.toggle('is-selecting');
      bulk.hidden = !on;
      if (!on) boxes().forEach(x => { x.checked = false; });
      update();
    }));
    document.addEventListener('change', e => { if (e.target.matches('input[form="bulkForm"]')) update(); });
    bulk.addEventListener('submit', e => {
      const op = e.submitter ? e.submitter.value : '';
      const n = boxes().filter(b => b.checked).length;
      if (!n) { e.preventDefault(); return; }
      if (op === 'delete' && bulk.dataset.ok !== '1') {
        e.preventDefault();
        window.ctuConfirm('Hapus ' + n + ' foto yang dipilih? Tindakan ini tidak bisa dibatalkan.', { danger: true, ok: 'Ya, hapus ' + n + ' foto' }).then(ok => {
          if (ok) { bulk.dataset.ok = '1'; bulk.requestSubmit(e.submitter); }
        });
        return;
      }
      delete bulk.dataset.ok;
      if (op === 'move' && !bulk.querySelector('select[name=target_album]').value) { e.preventDefault(); bulk.querySelector('select').focus(); }
      if (op) { const h = document.createElement('input'); h.type = 'hidden'; h.name = 'op'; h.value = op; bulk.append(h); }
    });
  }

  // Lightbox galeri foto: buka layar penuh, geser kiri/kanan, tombol panah & Esc
  document.querySelectorAll('[data-gallery]').forEach(gal => {
    const links = [...gal.querySelectorAll('a[data-full]')];
    if (!links.length) return;
    let idx = 0, box, img, cap, count, dl, startX = 0;
    const svg = d => '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' + d + '</svg>';
    const el = (tag, cls, html) => { const n = document.createElement(tag); if (cls) n.className = cls; if (html) n.innerHTML = html; return n; };
    const build = () => {
      box = el('div', 'lb'); box.setAttribute('role', 'dialog'); box.setAttribute('aria-modal', 'true');
      const bar = el('div', 'lb__bar'); count = el('span', 'lb__count');
      dl = el('a', 'lb__btn', svg('<path d="M12 4v12M7 11l5 5 5-5M4 20h16"/>')); dl.title = 'Unduh';
      const close = el('button', 'lb__btn', svg('<path d="M6 6l12 12M18 6L6 18"/>')); close.type = 'button'; close.title = 'Tutup (Esc)';
      bar.append(count, dl, close);
      const stage = el('div', 'lb__stage'); img = el('img'); img.alt = '';
      const prev = el('button', 'lb__btn lb__nav lb__prev', svg('<path d="M15 6l-6 6 6 6"/>')); prev.type = 'button'; prev.title = 'Sebelumnya';
      const next = el('button', 'lb__btn lb__nav lb__next', svg('<path d="M9 6l6 6-6 6"/>')); next.type = 'button'; next.title = 'Berikutnya';
      stage.append(img, prev, next);
      cap = el('div', 'lb__cap');
      box.append(bar, stage, cap);
      close.addEventListener('click', hide);
      prev.addEventListener('click', () => show(idx - 1));
      next.addEventListener('click', () => show(idx + 1));
      stage.addEventListener('click', e => { if (e.target === stage) hide(); });
      img.addEventListener('load', () => img.classList.remove('is-loading'));
      box.addEventListener('touchstart', e => { startX = e.touches[0].clientX; }, { passive: true });
      box.addEventListener('touchend', e => { const dx = e.changedTouches[0].clientX - startX; if (Math.abs(dx) > 50) show(idx + (dx < 0 ? 1 : -1)); });
      if (links.length < 2) { prev.hidden = true; next.hidden = true; }
    };
    const onKey = e => {
      if (e.key === 'Escape') hide();
      else if (e.key === 'ArrowRight') show(idx + 1);
      else if (e.key === 'ArrowLeft') show(idx - 1);
    };
    function show(i) {
      idx = (i + links.length) % links.length;
      const a = links[idx];
      img.classList.add('is-loading');
      img.src = a.dataset.full;
      img.alt = a.dataset.caption || '';
      cap.textContent = a.dataset.caption || '';
      count.textContent = (idx + 1) + ' / ' + links.length;
      dl.href = a.dataset.dl;
      const nxt = links[(idx + 1) % links.length]; if (nxt) { const p = new Image(); p.src = nxt.dataset.full; }
    }
    function hide() { box.remove(); document.body.classList.remove('lb-open'); document.removeEventListener('keydown', onKey); }
    links.forEach((a, i) => a.addEventListener('click', e => {
      if (e.metaKey || e.ctrlKey || e.shiftKey || e.button === 1 || document.body.classList.contains('is-selecting')) return;
      e.preventDefault();
      if (!box) build();
      document.body.append(box); document.body.classList.add('lb-open');
      document.addEventListener('keydown', onKey);
      show(i);
    }));
  });

  // Lanjutkan proses bertahap otomatis (mis. kompres foto)
  document.querySelectorAll('form[data-autosubmit]').forEach(f => setTimeout(() => f.submit(), 900));

  // Tombol cetak (CSP melarang onclick inline)
  document.querySelectorAll('[data-print]').forEach(b => b.addEventListener('click', () => window.print()));

  // Konfirmasi sebelum aksi berbahaya: ditangani pilih.js (ctuConfirm) untuk semua form[data-confirm]

  // Baris tabel yang bisa diklik
  document.querySelectorAll('tr[data-href]').forEach(tr => {
    tr.addEventListener('click', e => {
      if (e.target.closest('a, button, form, input')) return;
      location.href = tr.dataset.href;
    });
  });

  // Area unggah: tampilkan nama file + efek seret
  document.querySelectorAll('[data-drop]').forEach(zone => {
    const input = zone.querySelector('input[type=file]');
    const label = zone.querySelector('[data-drop-label]');
    const original = label?.textContent;
    const update = () => {
      const n = input.files.length;
      zone.classList.toggle('has-file', n > 0);
      if (label) label.textContent = n === 0 ? original : n === 1 ? input.files[0].name : n + ' file dipilih';
    };
    input.addEventListener('change', update);
    ['dragenter', 'dragover'].forEach(ev => zone.addEventListener(ev, () => zone.classList.add('is-over')));
    ['dragleave', 'drop'].forEach(ev => zone.addEventListener(ev, () => zone.classList.remove('is-over')));
  });

  // Pilihan cara mencatat (biaya baru / tautkan yang sudah ada / tidak dicatat)
  document.querySelectorAll('[data-paymode]').forEach(fs => {
    const form = fs.closest('form');
    const sync = () => {
      const v = fs.querySelector('input:checked')?.value;
      form.querySelectorAll('[data-paymode-new]').forEach(el => { el.hidden = v !== 'new'; });
      form.querySelectorAll('[data-paymode-link]').forEach(el => { el.hidden = v !== 'link'; });
    };
    fs.addEventListener('change', sync);
    sync();
  });

  // Input rupiah: format ribuan saat mengetik
  document.querySelectorAll('[data-rupiah]').forEach(inp => {
    const fmt = () => {
      const digits = inp.value.replace(/[^\d]/g, '');
      inp.value = digits ? Number(digits).toLocaleString('id-ID') : '';
    };
    inp.addEventListener('input', fmt);
  });

  /* Sidebar: pastikan menu aktif terlihat bila daftar menu perlu digulir */
  const activeNav = document.querySelector('.side__nav a.is-active');
  if (activeNav) {
    const nav = activeNav.closest('.side__nav');
    const top = activeNav.offsetTop - nav.offsetTop;
    if (top + activeNav.offsetHeight > nav.clientHeight) nav.scrollTop = top - nav.clientHeight / 2;
  }

  /* Buku kas: form transaksi menyesuaikan jenis (masuk / biaya proyek / operasional / keluar lainnya) */
  const cf = document.querySelector('[data-cashform]');
  if (cf) {
    const hints = {
      proyek: 'Belanja untuk proyek: barang, ongkir, upah, sewa alat. Ikut tercatat di tab Biaya proyeknya.',
      ops: 'Biaya kantor: listrik, internet, ATK, transport, sewa, gaji. Ikut tercatat di menu Biaya Kantor.',
      out: 'Uang keluar yang bukan biaya: setor pajak, pengembalian dana investor, bayar pinjaman.'
    };
    const partyLabel = { in: 'Dari siapa', proyek: 'Toko / vendor', ops: 'Toko / vendor', out: 'Kepada siapa' };
    const sync = () => {
      const dir = (cf.querySelector('[name=dir]:checked') || cf.querySelector('[name=dir]')).value;
      const ot = (cf.querySelector('[name=otype]:checked') || cf.querySelector('[name=otype]') || {}).value || 'ops';
      const type = dir === 'in' ? 'in' : ot;
      cf.dataset.type = type;
      cf.querySelectorAll('[data-show]').forEach(el => { el.hidden = el.dataset.show !== dir; });
      cf.querySelectorAll('[data-type]').forEach(el => {
        const on = el.dataset.type.split(' ').includes(type);
        el.hidden = !on;
        el.querySelectorAll('select, input').forEach(i => { i.disabled = !on; });
      });
      const h = cf.querySelector('[data-otype-hint]'); if (h) h.textContent = hints[ot] || '';
      const pl = cf.querySelector('[data-party-label]'); if (pl) pl.textContent = partyLabel[type];
      const po = cf.querySelector('[data-proj-opt]'); if (po) po.hidden = type === 'proyek';
      const ps = cf.querySelector('[name=project_id]'); if (ps) ps.required = type === 'proyek';
    };
    cf.addEventListener('change', e => { if (e.target.name === 'dir' || e.target.name === 'otype') sync(); });
    sync();
  }
  document.querySelectorAll('[data-filter-submit]').forEach(s => s.addEventListener('change', () => s.form.submit()));

  /* Nilai kontrak: bisa diisi termasuk PPN, dikonversi ke nilai sebelum PPN saat disimpan */
  const cvBox = document.querySelector('[data-cv]');
  if (cvBox) {
    const inp = cvBox.querySelector('input[name=contract_value]');
    const hint = cvBox.querySelector('.cvhint');
    const rp = n => 'Rp ' + Math.round(n).toLocaleString('id-ID');
    const sync = () => {
      const v = Number(inp.value.replace(/[^\d]/g, '')) || 0;
      const inc = (cvBox.querySelector('input[name=cv_mode]:checked') || {}).value === 'in';
      const rate = Number((cvBox.querySelector('input[name=cv_ppn]:checked') || {}).value || 11);
      cvBox.classList.toggle('is-in', inc);
      if (!v) { hint.textContent = inc ? 'Isi nilai sesuai kontrak (sudah termasuk PPN). Sistem menyimpan nilai sebelum PPN.' : ''; return; }
      if (inc) {
        const ex = Math.round(v / (1 + rate / 100));
        hint.innerHTML = 'Disimpan sebagai <b>' + rp(ex) + '</b> sebelum PPN · PPN ' + rate + '% ' + rp(v - ex);
      } else {
        hint.textContent = 'PPN ' + rate + '% ' + rp(v * rate / 100) + ' · total tagihan ' + rp(v * (1 + rate / 100));
      }
    };
    cvBox.addEventListener('input', sync);
    cvBox.addEventListener('change', sync);
    sync();
  }

  // Slider progres
  document.querySelectorAll('[data-range]').forEach(r => {
    const out = r.closest('.f')?.querySelector('[data-out]');
    r.addEventListener('input', () => { if (out) out.textContent = r.value; });
  });

  // Pembuat kata sandi acak
  document.querySelectorAll('[data-genpw]').forEach(btn => {
    btn.addEventListener('click', () => {
      const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
      const arr = new Uint32Array(12);
      crypto.getRandomValues(arr);
      let pw = Array.from(arr, n => chars[n % chars.length]).join('');
      if (!/\d/.test(pw)) pw = pw.slice(0, -1) + '7';
      const inp = btn.parentElement.querySelector('[data-pw]');
      inp.value = pw;
      inp.select();
    });
  });

  // Animasi bilah progres saat halaman dimuat
  document.querySelectorAll('.bar i').forEach(b => {
    const w = b.style.width;
    b.style.width = '0';
    requestAnimationFrame(() => requestAnimationFrame(() => { b.style.width = w; }));
  });

  /* Form proyek: jenis entri "Riwayat pengalaman" menyembunyikan isian yang tidak relevan */
  const histRadios = document.querySelectorAll('input[name=is_history]');
  if (histRadios.length) {
    const syncHist = () => {
      const h = (document.querySelector('input[name=is_history]:checked') || {}).value === '1';
      document.querySelectorAll('[data-hist-hide]').forEach(el => { el.hidden = h; });
      document.querySelectorAll('[data-hist-show]').forEach(el => { el.hidden = !h; });
    };
    histRadios.forEach(r => r.addEventListener('change', syncHist));
    syncHist();
  }

  /* Rincian keuangan proyek: buka dari tombol, ingat terbuka/tertutup */
  const FIN_KEY = 'ctu-rincian-open';
  const finInit = () => {
    const d = document.getElementById('finDetails');
    if (!d) return;
    let want = false;
    try { want = localStorage.getItem(FIN_KEY) === '1'; } catch (e) { /* penyimpanan tidak tersedia */ }
    if (location.hash === '#rincian') want = true;
    d.open = want;
    d.addEventListener('toggle', () => { try { localStorage.setItem(FIN_KEY, d.open ? '1' : '0'); } catch (e) { /* abaikan */ } });
  };
  finInit();
  document.addEventListener('live:updated', finInit);

  /* Rincian keuangan: tampilan Perbandingan / Rencana / Real (pilihan terakhir diingat) */
  const VIEW_KEY = 'ctu-fin-view';
  const setFinView = (v, save) => {
    const tabs = document.querySelectorAll('[data-fin-view]');
    if (!tabs.length || !document.querySelector(`[data-fin-panel="${v}"]`)) return;
    tabs.forEach(t => t.setAttribute('aria-selected', t.dataset.finView === v ? 'true' : 'false'));
    document.querySelectorAll('[data-fin-panel]').forEach(p => { p.hidden = p.dataset.finPanel !== v; });
    if (save) { try { localStorage.setItem(VIEW_KEY, v); } catch (e) { /* abaikan */ } }
  };
  const viewInit = () => { try { const v = localStorage.getItem(VIEW_KEY); if (v) setFinView(v, false); } catch (e) { /* abaikan */ } };
  viewInit();
  document.addEventListener('live:updated', viewInit);
  document.addEventListener('click', e => {
    const t = e.target.closest('[data-fin-view]');
    if (t) setFinView(t.dataset.finView, true);
  });
  document.addEventListener('click', e => {
    const o = e.target.closest('[data-fin-open]');
    const d = document.getElementById('finDetails');
    if (!o || !d) return;
    e.preventDefault();
    d.open = true;
    const top = d.closest('#rincian').getBoundingClientRect().top + window.scrollY - 80;
    window.scrollTo({ top, behavior: 'smooth' });
    d.closest('#rincian').classList.add('is-updated');
    setTimeout(() => d.closest('#rincian') && d.closest('#rincian').classList.remove('is-updated'), 1600);
  });
})();
