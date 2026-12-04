/* Tombol mata (tampilkan/sembunyikan kata sandi) + peringatan Caps Lock untuk semua kolom kata sandi. */
(() => {
  'use strict';
  const EYE = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>';
  const EYE_OFF = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3l18 18"/><path d="M10.6 5.1A10.6 10.6 0 0 1 12 5c6.5 0 10 7 10 7a17.6 17.6 0 0 1-3.2 4.2M6.6 6.6C3.8 8.4 2 12 2 12s3.5 7 10 7c1.9 0 3.6-.6 5-1.4"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>';

  document.querySelectorAll('input[type=password]').forEach(inp => {
    const wrap = document.createElement('span');
    wrap.className = 'pwx';
    inp.before(wrap);
    wrap.append(inp);

    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'pwx__eye';
    btn.innerHTML = EYE;
    btn.setAttribute('aria-label', 'Tampilkan kata sandi');
    btn.setAttribute('aria-pressed', 'false');
    btn.title = 'Tampilkan kata sandi';
    wrap.append(btn);

    const caps = document.createElement('small');
    caps.className = 'pwx__caps';
    caps.textContent = '⇪ Caps Lock aktif';
    caps.hidden = true;
    (wrap.closest('.f') || wrap).append(caps);

    btn.addEventListener('mousedown', e => e.preventDefault()); // fokus tetap di kolom
    btn.addEventListener('click', () => {
      const show = inp.type === 'password';
      const pos = [inp.selectionStart, inp.selectionEnd];
      inp.type = show ? 'text' : 'password';
      btn.innerHTML = show ? EYE_OFF : EYE;
      const label = show ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi';
      btn.setAttribute('aria-label', label); btn.title = label;
      btn.setAttribute('aria-pressed', String(show));
      if (document.activeElement === inp && pos[0] !== null) inp.setSelectionRange(pos[0], pos[1]);
    });

    const capsCheck = e => { if (e.getModifierState) caps.hidden = !e.getModifierState('CapsLock'); };
    inp.addEventListener('keydown', capsCheck);
    inp.addEventListener('keyup', capsCheck);
    inp.addEventListener('blur', () => { caps.hidden = true; });

    // Sembunyikan lagi saat formulir dikirim, agar browser menyimpan sebagai kata sandi
    inp.form?.addEventListener('submit', () => { inp.type = 'password'; });
  });
})();
