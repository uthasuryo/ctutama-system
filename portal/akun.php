<?php
require __DIR__ . '/_boot.php';
$me = require_login();

/* ---------- Verifikasi 2 langkah ---------- */
if (is_post() && str_starts_with((string)input('action'), '2fa_')) {
    csrf_check();
    $u = q_one('SELECT * FROM users WHERE id = ?', [$me['id']]);
    $a = (string)input('action');
    if ($a === '2fa_start' && empty($u['totp_enabled_at'])) {
        $_SESSION['_2fa_new'] = totp_new_secret();
    } elseif ($a === '2fa_confirm' && !empty($_SESSION['_2fa_new'])) {
        $step = totp_match($_SESSION['_2fa_new'], (string)input('code', ''));
        if ($step === null) {
            flash('error', 'Kode tidak cocok. Pastikan jam di HP sudah otomatis, lalu coba kode terbaru.');
        } else {
            [$plain, $hashed] = totp_recovery_codes();
            q('UPDATE users SET totp_secret = ?, totp_enabled_at = NOW(), totp_last_step = ?, totp_recovery = ? WHERE id = ?', [$_SESSION['_2fa_new'], $step, json_encode($hashed), $me['id']]);
            unset($_SESSION['_2fa_new']);
            $_SESSION['_2fa_codes'] = $plain;
            usess_end((int)$me['id'], 'sandi', null, usess_current_id()); // perangkat lain harus masuk ulang dengan kode
            log_activity('2fa_aktif');
            flash('success', 'Verifikasi 2 langkah aktif. Simpan kode cadangan di bawah ini sekarang.');
        }
    } elseif ($a === '2fa_cancel') {
        unset($_SESSION['_2fa_new']);
    } elseif (in_array($a, ['2fa_disable', '2fa_recovery'], true) && !empty($u['totp_enabled_at'])) {
        $err = totp_verify_user($u, (string)input('code', ''));
        if ($a === '2fa_disable' && !password_verify((string)($_POST['password'] ?? ''), $u['password_hash'])) $err = 'Kata sandi salah.';
        if ($err) {
            flash('error', $err);
        } elseif ($a === '2fa_disable') {
            q('UPDATE users SET totp_secret = NULL, totp_enabled_at = NULL, totp_last_step = NULL, totp_recovery = NULL WHERE id = ?', [$me['id']]);
            log_activity('2fa_nonaktif');
            flash('success', 'Verifikasi 2 langkah dinonaktifkan.');
        } else {
            [$plain, $hashed] = totp_recovery_codes();
            q('UPDATE users SET totp_recovery = ? WHERE id = ?', [json_encode($hashed), $me['id']]);
            $_SESSION['_2fa_codes'] = $plain;
            log_activity('2fa_kode_baru');
            flash('success', 'Kode cadangan baru dibuat. Kode lama tidak berlaku lagi.');
        }
    }
    redirect('akun.php#dualangkah');
}

if (is_post() && in_array(input('action'), ['end_session', 'end_others'], true)) {
    csrf_check();
    $cur = usess_current_id();
    if (input('action') === 'end_others') {
        $n = usess_end((int)$me['id'], 'pengguna', null, $cur);
        log_activity('keluarkan_perangkat', $n . ' perangkat lain');
        flash('success', $n ? $n . ' perangkat lain dikeluarkan.' : 'Tidak ada perangkat lain yang sedang masuk.');
    } else {
        $sid = (int)input('sid');
        if ($sid && $sid !== $cur && usess_end((int)$me['id'], 'pengguna', $sid)) {
            log_activity('keluarkan_perangkat', '1 perangkat');
            flash('success', 'Perangkat dikeluarkan.');
        }
    }
    redirect('akun.php#perangkat');
}

if (is_post()) {
    csrf_check();
    $row = q_one('SELECT password_hash FROM users WHERE id = ?', [$me['id']]);
    $cur = (string)($_POST['current'] ?? '');
    $new = (string)($_POST['new'] ?? '');
    if (!password_verify($cur, $row['password_hash'])) {
        flash('error', 'Kata sandi saat ini salah.');
    } elseif ($pe = validate_password($new)) {
        flash('error', $pe);
    } elseif ($new !== ($_POST['new2'] ?? '')) {
        flash('error', 'Konfirmasi kata sandi baru tidak sama.');
    } else {
        $newHash = password_hash($new, PASSWORD_DEFAULT);
        q('UPDATE users SET password_hash = ? WHERE id = ?', [$newHash, $me['id']]);
        session_regenerate_id(true);
        bind_session((int)$me['id'], $newHash); // sesi di perangkat lain otomatis keluar
        usess_end((int)$me['id'], 'sandi', null, usess_current_id());
        log_activity('ganti_sandi');
        flash('success', 'Kata sandi berhasil diganti.');
    }
    redirect('akun.php');
}

$mySessions = user_sessions_active((int)$me['id']);
$tf = q_one('SELECT totp_enabled_at, totp_recovery FROM users WHERE id = ?', [$me['id']]);
$tfNew = $_SESSION['_2fa_new'] ?? null;
$tfCodes = $_SESSION['_2fa_codes'] ?? null;
unset($_SESSION['_2fa_codes']); // kode cadangan hanya ditampilkan sekali
$curSid = usess_current_id();
$pageTitle = 'Akun Saya';
$active = '';
require APP_ROOT . '/views/app_header.php';
?>
<div class="cols cols--legal">
  <section class="card">
    <div class="profile">
      <span class="avatar avatar--lg"><?= e(mb_strtoupper(mb_substr($me['name'], 0, 1))) ?></span>
      <div><h3><?= e($me['name']) ?></h3><p class="muted"><?= e($me['email']) ?><?= $me['phone'] ? ' · ' . e($me['phone']) : '' ?></p>
        <span class="tag <?= ['admin' => 'tag--dark', 'staf' => 'tag--blue'][$me['role']] ?? 'tag--olive' ?>"><?= ['admin' => 'Administrator', 'staf' => 'Staf keuangan'][$me['role']] ?? 'Investor' ?></span></div>
    </div>
    <p class="muted small">Untuk mengubah nama atau email, hubungi admin.</p>
  </section>
  <section class="card" id="dualangkah">
    <div class="card__head"><h3><?= icon('shield', 18) ?> Verifikasi 2 langkah</h3><?php if ($tf['totp_enabled_at']): ?><span class="tag tag--in">Aktif</span><?php else: ?><span class="tag tag--out">Belum aktif</span><?php endif; ?></div>
    <?php if ($tfCodes): ?>
      <div class="tfcodes">
        <p><b>Kode cadangan (hanya ditampilkan sekali)</b><br><span class="small">Simpan di tempat aman (catatan terkunci atau dicetak). Tiap kode hanya bisa dipakai sekali bila HP hilang.</span></p>
        <ol><?php foreach ($tfCodes as $c): ?><li><code><?= e($c) ?></code></li><?php endforeach; ?></ol>
        <button type="button" class="btn btn--line btn--sm" data-print><?= icon('download', 15) ?> Cetak / simpan PDF</button>
      </div>
    <?php endif; ?>
    <?php if ($tf['totp_enabled_at']): ?>
      <p class="muted small">Aktif sejak <?= e(tgl($tf['totp_enabled_at'], true)) ?>. Setiap masuk, selain kata sandi Anda juga memasukkan kode dari aplikasi authenticator. Sisa kode cadangan: <b><?= count(json_decode((string)$tf['totp_recovery'], true) ?: []) ?></b>.</p>
      <details class="tfmore"><summary>Buat kode cadangan baru</summary>
        <form method="post" class="form"><?= csrf_field() ?><input type="hidden" name="action" value="2fa_recovery">
          <label class="f"><span>Kode dari aplikasi</span><input name="code" class="otp" required inputmode="numeric" autocomplete="one-time-code" maxlength="11"></label>
          <button class="btn btn--line btn--sm">Buat kode cadangan baru</button></form></details>
      <details class="tfmore"><summary>Nonaktifkan</summary>
        <form method="post" class="form" data-confirm="Nonaktifkan verifikasi 2 langkah? Akun akan kembali hanya dilindungi kata sandi."><?= csrf_field() ?><input type="hidden" name="action" value="2fa_disable">
          <label class="f"><span>Kata sandi</span><input type="password" name="password" required autocomplete="current-password"></label>
          <label class="f"><span>Kode dari aplikasi</span><input name="code" class="otp" required inputmode="numeric" autocomplete="one-time-code" maxlength="11"></label>
          <button class="btn btn--danger btn--sm">Nonaktifkan</button></form></details>
    <?php elseif ($tfNew): ?>
      <ol class="tfsteps">
        <li>Pasang aplikasi <b>Google Authenticator</b> atau <b>Microsoft Authenticator</b> di HP.</li>
        <li>Di aplikasi, pilih tambah akun lalu <b>pindai QR</b> ini:
          <div class="qr" data-qr="<?= e(totp_uri($tfNew, $me['email'])) ?>" role="img" aria-label="Kode QR untuk aplikasi authenticator"></div>
          <span class="small muted">Tidak bisa memindai? Masukkan kunci ini secara manual: <code class="tfkey"><?= e(trim(chunk_split($tfNew, 4, ' '))) ?></code></span></li>
        <li>Masukkan 6 digit kode yang muncul di aplikasi:</li>
      </ol>
      <form method="post" class="form tfconfirm"><?= csrf_field() ?><input type="hidden" name="action" value="2fa_confirm">
        <label class="f"><span>Kode</span><input name="code" class="otp" required inputmode="numeric" autocomplete="one-time-code" maxlength="6" placeholder="123456"></label>
        <button class="btn btn--primary">Aktifkan</button></form>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="2fa_cancel"><button class="link small">Batal</button></form>
    <?php else: ?>
      <p class="muted small">Lindungi akun dengan kode dari aplikasi di HP. Walaupun kata sandi bocor, orang lain tetap tidak bisa masuk tanpa HP Anda.<?= $me['role'] === 'admin' ? ' <b>Sangat disarankan untuk akun admin.</b>' : '' ?></p>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="2fa_start"><button class="btn btn--primary btn--sm"><?= icon('shield', 15) ?> Aktifkan verifikasi 2 langkah</button></form>
    <?php endif; ?>
  </section>

  <section class="card" id="perangkat">
    <div class="card__head"><h3>Perangkat yang sedang masuk <span class="count"><?= count($mySessions) ?></span></h3></div>
    <p class="muted small">Akun ini hanya untuk Anda pribadi. Maksimal <b><?= usess_limit($me['role']) ?> perangkat</b> bisa masuk bersamaan; login di perangkat baru otomatis mengeluarkan perangkat terlama. Jika ada perangkat yang tidak Anda kenal, keluarkan lalu ganti kata sandi.</p>
    <ul class="devlist">
      <?php foreach ($mySessions as $s): $isMe = (int)$s['id'] === (int)$curSid; ?>
        <li>
          <span class="devlist__ic"><?= icon(preg_match('/Android|iPhone/', (string)$s['device']) ? 'smartphone' : 'monitor', 18) ?></span>
          <div><b><?= e($s['device']) ?><?= $isMe ? ' <em class="tag tag--in">Perangkat ini</em>' : '' ?></b>
            <small>IP <?= e($s['last_ip'] ?: $s['ip']) ?> · masuk <?= e(tgl($s['created_at'], true)) ?> · aktif <?= e(tgl($s['last_seen_at'], true)) ?></small></div>
          <?php if (!$isMe): ?>
            <form method="post" data-confirm="Keluarkan <?= e($s['device']) ?> dari akun ini?" data-confirm-ok="Keluarkan"><?= csrf_field() ?><input type="hidden" name="action" value="end_session"><input type="hidden" name="sid" value="<?= (int)$s['id'] ?>"><button class="btn btn--line btn--sm">Keluarkan</button></form>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
    <?php if (count($mySessions) > 1): ?>
      <form method="post" data-confirm="Keluarkan semua perangkat lain dari akun ini?" data-confirm-ok="Keluarkan semua"><?= csrf_field() ?><input type="hidden" name="action" value="end_others"><button class="btn btn--line btn--sm"><?= icon('lock', 15) ?> Keluarkan semua perangkat lain</button></form>
    <?php endif; ?>
  </section>
  <section class="card">
    <h3 class="card__title">Ganti kata sandi</h3>
    <form method="post" class="form">
      <?= csrf_field() ?>
      <label class="f"><span>Kata sandi saat ini</span><input type="password" name="current" required autocomplete="current-password"></label>
      <label class="f"><span>Kata sandi baru (min. 8, huruf + angka)</span><input type="password" name="new" required minlength="8" autocomplete="new-password"></label>
      <label class="f"><span>Ulangi kata sandi baru</span><input type="password" name="new2" required minlength="8" autocomplete="new-password"></label>
      <button class="btn btn--primary btn--block">Simpan</button>
    </form>
  </section>
</div>
<?php if ($tfNew): ?><script src="<?= asset('js/vendor/qrcode.js') ?>" defer></script><?php endif; ?>
<?php require APP_ROOT . '/views/app_footer.php'; ?>
