<?php
/** Tahap kedua login: kode dari aplikasi authenticator (atau kode cadangan). */
require __DIR__ . '/_boot.php';

if (current_user()) redirect('index.php');
$pend = $_SESSION['_2fa'] ?? null;
if (!$pend || time() - (int)$pend['at'] > 300) {
    unset($_SESSION['_2fa']);
    if ($pend) flash('error', 'Waktu memasukkan kode habis. Silakan masuk lagi.');
    redirect('login.php');
}
$u = q_one('SELECT * FROM users WHERE id = ? AND is_active = 1', [(int)$pend['uid']]);
if (!$u || empty($u['totp_enabled_at'])) { unset($_SESSION['_2fa']); redirect('login.php'); }

$error = null;
if (is_post()) {
    csrf_check();
    if (input('action') === 'cancel') { unset($_SESSION['_2fa']); redirect('login.php'); }
    $error = totp_verify_user($u, (string)input('code', ''));
    if ($error === null) {
        unset($_SESSION['_2fa']);
        session_regenerate_id(true);
        login_complete($u);
        $to = safe_local_path($_SESSION['_intended'] ?? null);
        unset($_SESSION['_intended']);
        if ($to) { header('Location: ' . $to); exit; }
        redirect('index.php');
    }
    log_activity('kode_2fa_salah', $u['email']);
}
?><!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Verifikasi 2 langkah · Portal CTU</title>
<link rel="icon" type="image/png" href="<?= asset('img/favicon.png') ?>">
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=Space+Grotesk:wght@600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= asset('css/app.css') ?>">
</head>
<body class="auth">
  <div class="auth__art" aria-hidden="true">
    <div class="auth__glow"></div>
    <img src="<?= asset('img/logo-mark.svg') ?>" alt="">
    <p><b>Portal Internal</b><br>Lapisan keamanan kedua untuk akun Anda.</p>
  </div>
  <main class="auth__box">
    <h1>Verifikasi 2 langkah</h1>
    <p class="muted">Buka aplikasi authenticator di HP Anda, lalu masukkan 6 digit kode untuk <b><?= e($u['email']) ?></b>.</p>
    <?php if ($error): ?><div class="alert alert--error"><?= icon('alert', 18) ?> <span><?= e($error) ?></span></div><?php endif; ?>
    <form method="post" class="form">
      <?= csrf_field() ?>
      <label class="f"><span>Kode verifikasi</span><input name="code" class="otp" required autofocus inputmode="numeric" autocomplete="one-time-code" maxlength="11" placeholder="123456"></label>
      <button class="btn btn--primary btn--block">Verifikasi &amp; masuk</button>
    </form>
    <p class="small muted">HP hilang atau aplikasi terhapus? Masukkan salah satu <b>kode cadangan</b> (format XXXXX-XXXXX) di kolom yang sama, atau hubungi admin untuk mereset verifikasi 2 langkah.</p>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><button class="link small">← Batal, kembali ke halaman masuk</button></form>
  </main>
</body>
</html>
