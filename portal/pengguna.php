<?php
require __DIR__ . '/_boot.php';
$me = require_admin();

if (is_post()) {
    csrf_check();
    $action = (string)input('action', '');
    $id = (int)input('id', 0);

    if ($action === 'save') {
        $name = (string)input('name', '');
        $email = strtolower((string)input('email', ''));
        $phone = nullable(input('phone'));
        $role = in_array(input('role'), ['admin', 'staf'], true) ? (string)input('role') : 'investor';
        $pass = (string)($_POST['password'] ?? '');
        $errors = [];
        if ($name === '') $errors[] = 'Nama wajib diisi.';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Email tidak valid.';
        elseif (q_val('SELECT id FROM users WHERE email = ? AND id <> ?', [$email, $id])) $errors[] = 'Email sudah dipakai akun lain.';
        if (!$id || $pass !== '') { if ($pe = validate_password($pass)) $errors[] = $pe; }
        if ($id === (int)$me['id'] && $role !== 'admin') $errors[] = 'Anda tidak bisa menurunkan peran akun sendiri.';
        if ($errors) {
            flash('error', implode(' ', $errors));
            keep_old(compact('name', 'email', 'phone', 'role'));
            redirect('pengguna.php' . ($id ? '?edit=' . $id : '?baru=1') . '#form');
        }
        if ($id) {
            q('UPDATE users SET name=?, email=?, phone=?, role=? WHERE id=?', [$name, $email, $phone, $role, $id]);
            if ($pass !== '') {
                $newHash = password_hash($pass, PASSWORD_DEFAULT);
                q('UPDATE users SET password_hash=? WHERE id=?', [$newHash, $id]); // sesi pengguna tsb. otomatis berakhir
                if ($id === (int)$me['id']) bind_session($id, $newHash);
                usess_end($id, 'sandi', null, $id === (int)$me['id'] ? usess_current_id() : null);
            }
            log_activity('ubah_pengguna', $email);
            flash('success', 'Akun ' . $name . ' diperbarui.');
        } else {
            q('INSERT INTO users (name, email, phone, role, password_hash) VALUES (?,?,?,?,?)', [$name, $email, $phone, $role, password_hash($pass, PASSWORD_DEFAULT)]);
            log_activity('tambah_pengguna', $email . ' (' . $role . ')');
            flash('success', 'Akun ' . $name . ' dibuat. Bagikan email dan kata sandinya secara langsung kepada yang bersangkutan.');
        }
        redirect('pengguna.php');
    }

    if ($action === 'toggle' && $id !== (int)$me['id']) {
        q('UPDATE users SET is_active = 1 - is_active WHERE id = ?', [$id]);
        usess_end($id, 'admin');
        log_activity('status_pengguna', (string)$id);
        flash('success', 'Status akun diperbarui.');
        redirect('pengguna.php');
    }

    // Sesi & perangkat
    if (in_array($action, ['end_session', 'end_all'], true) && $id) {
        $u = q_one('SELECT name FROM users WHERE id = ?', [$id]);
        $sid = (int)input('sid');
        $keep = $id === (int)$me['id'] ? usess_current_id() : null; // jangan keluarkan diri sendiri
        $n = $action === 'end_all' ? usess_end($id, 'admin', null, $keep) : ($sid && $sid !== $keep ? usess_end($id, 'admin', $sid) : 0);
        log_activity('keluarkan_perangkat', ($u['name'] ?? '#' . $id) . ' · ' . $n . ' perangkat');
        flash('success', $n ? $n . ' perangkat ' . ($u['name'] ?? '') . ' dikeluarkan.' : 'Tidak ada perangkat yang dikeluarkan.');
        redirect('pengguna.php?sesi=' . $id . '#sesi');
    }
    if ($action === 'reset_2fa' && $id) {
        $u = q_one('SELECT name FROM users WHERE id = ?', [$id]);
        q('UPDATE users SET totp_secret = NULL, totp_enabled_at = NULL, totp_last_step = NULL, totp_recovery = NULL WHERE id = ?', [$id]);
        usess_end($id, 'admin', null, $id === (int)$me['id'] ? usess_current_id() : null);
        log_activity('2fa_direset', $u['name'] ?? (string)$id);
        flash('success', 'Verifikasi 2 langkah ' . ($u['name'] ?? '') . ' direset. Minta yang bersangkutan mengaktifkannya lagi di halaman Akun.');
        redirect('pengguna.php?sesi=' . $id . '#sesi');
    }
    if ($action === 'limits') {
        foreach (['investor', 'staf', 'admin'] as $r) {
            $v = (int)input('limit_' . $r);
            if ($v >= 1 && $v <= 10) setting_set('batas_perangkat_' . $r, $v);
        }
        log_activity('atur_batas_perangkat', 'investor ' . usess_limit('investor') . ', staf ' . usess_limit('staf') . ', admin ' . usess_limit('admin'));
        flash('success', 'Batas perangkat disimpan. Berlaku saat login berikutnya.');
        redirect('pengguna.php#batas');
    }

    if ($action === 'delete' && $id !== (int)$me['id']) {
        $u = q_one('SELECT * FROM users WHERE id = ?', [$id]);
        if ($u) {
            q('DELETE FROM users WHERE id = ?', [$id]);
            log_activity('hapus_pengguna', $u['email']);
            flash('success', 'Akun ' . $u['name'] . ' dihapus.');
        }
        redirect('pengguna.php');
    }
    redirect('pengguna.php');
}

$users = q_all('SELECT u.*, (SELECT COUNT(*) FROM project_investors pi WHERE pi.user_id = u.id) projects FROM users u ORDER BY u.role, u.name');
$edit = isset($_GET['edit']) ? q_one('SELECT * FROM users WHERE id = ?', [(int)$_GET['edit']]) : null;
$showForm = $edit || isset($_GET['baru']);
// Perangkat aktif & tanda akun dipakai bersama
$activeCount = array_column(q_all('SELECT user_id, COUNT(*) n FROM user_sessions WHERE ended_at IS NULL AND last_seen_at > (NOW() - INTERVAL ' . SESSION_IDLE_SECONDS . ' SECOND) GROUP BY user_id'), 'n', 'user_id');
$signals = [];
foreach ($users as $u) $signals[$u['id']] = user_share_signals((int)$u['id']);
$sesUser = isset($_GET['sesi']) ? q_one('SELECT * FROM users WHERE id = ?', [(int)$_GET['sesi']]) : null;
if ($sesUser) $showForm = false;
$f = fn($k, $d = '') => old($k, $edit[$k] ?? $d);

$pageTitle = 'Pengguna';
$active = 'pengguna';
require APP_ROOT . '/views/app_header.php';
?>
<div class="toolbar">
  <p class="muted grow">Admin memiliki akses penuh. Investor hanya melihat proyek yang dibagikan, dokumen yang ditandai untuk investor, dan rincian perhitungan proyeknya.</p>
  <a class="btn btn--primary" href="?baru=1#form"><?= icon('plus', 18) ?> Tambah Pengguna</a>
</div>

<div class="cols <?= $showForm || $sesUser ? 'cols--legal' : '' ?>">
  <section class="card card--flush">
    <div class="tablewrap">
      <table class="table">
        <thead><tr><th>Nama</th><th>Peran</th><th>Proyek</th><th>Perangkat</th><th>Login terakhir</th><th>Status</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($users as $u): ?>
          <tr class="<?= $u['is_active'] ? '' : 'is-dim' ?>">
            <td><div class="doc"><span class="avatar avatar--sm"><?= e(mb_strtoupper(mb_substr($u['name'], 0, 1))) ?></span><div><b><?= e($u['name']) ?><?php if ($u['totp_enabled_at']): ?> <span class="tag tag--in" title="Verifikasi 2 langkah aktif">2 langkah</span><?php elseif ($u['role'] === 'admin'): ?> <span class="tag tag--out" title="Admin tanpa verifikasi 2 langkah">tanpa 2 langkah</span><?php endif; ?></b><small><?= e($u['email']) ?><?= $u['phone'] ? ' · ' . e($u['phone']) : '' ?></small></div></div></td>
            <td><span class="tag <?= ['admin' => 'tag--dark', 'staf' => 'tag--blue'][$u['role']] ?? 'tag--olive' ?>"><?= ['admin' => 'Admin', 'staf' => 'Staf keuangan'][$u['role']] ?? 'Investor' ?></span></td>
            <td class="small"><?= $u['role'] === 'admin' ? 'Semua' : ($u['role'] === 'staf' ? '<span class="muted">Buku kas</span>' : (int)$u['projects']) ?></td>
            <td class="small nowrap"><?php $sg = $signals[$u['id']]; ?>
              <a class="link" href="?sesi=<?= (int)$u['id'] ?>#sesi"><?= (int)($activeCount[$u['id']] ?? 0) ?> aktif</a>
              <?php if ($sg['suspect']): ?><br><span class="tag tag--out" title="14 hari terakhir: <?= $sg['devices'] ?> perangkat, <?= $sg['networks'] ?> jaringan, <?= $sg['overlaps'] ?>× dipakai bersamaan"><?= icon('alert', 12) ?> Dipakai banyak perangkat</span><?php endif; ?></td>
            <td class="small nowrap"><?= $u['last_login_at'] ? tgl($u['last_login_at'], true) : '<span class="muted">Belum pernah</span>' ?></td>
            <td><span class="pill <?= $u['is_active'] ? 'pill--green' : 'pill--grey' ?>"><?= $u['is_active'] ? 'Aktif' : 'Nonaktif' ?></span></td>
            <td class="actions">
              <a class="iconbtn" href="?edit=<?= $u['id'] ?>#form" title="Ubah"><?= icon('edit', 17) ?></a>
              <?php if ((int)$u['id'] !== (int)$me['id']): ?>
                <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= $u['id'] ?>"><button class="iconbtn" title="<?= $u['is_active'] ? 'Nonaktifkan' : 'Aktifkan' ?>"><?= icon($u['is_active'] ? 'lock' : 'check', 17) ?></button></form>
                <form method="post" data-confirm="Hapus akun <?= e($u['name']) ?>?"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $u['id'] ?>"><button class="iconbtn iconbtn--danger" title="Hapus"><?= icon('trash', 17) ?></button></form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>

  <?php if ($sesUser):
    $act = user_sessions_active((int)$sesUser['id']); $hist = user_sessions_history((int)$sesUser['id']); $sg = user_share_signals((int)$sesUser['id']);
    $reasonTxt = ['batas' => 'dikeluarkan: batas perangkat', 'admin' => 'dikeluarkan admin', 'pengguna' => 'dikeluarkan pemilik akun', 'sandi' => 'sandi diganti', 'keluar' => 'keluar sendiri']; ?>
  <section class="card" id="sesi">
    <div class="card__head"><h3>Sesi &amp; perangkat · <?= e($sesUser['name']) ?></h3><a class="link" href="<?= url('pengguna.php') ?>">Tutup</a></div>
    <div class="sesig <?= $sg['suspect'] ? 'is-warn' : '' ?>">
      <div><b><?= $sg['devices'] ?></b><small>perangkat</small></div><div><b><?= $sg['networks'] ?></b><small>jaringan</small></div><div><b><?= $sg['overlaps'] ?>×</b><small>bersamaan</small></div>
      <p><?= $sg['suspect'] ? icon('alert', 15) . ' Akun ini dipakai dari banyak perangkat/jaringan atau aktif bersamaan di tempat berbeda dalam 14 hari terakhir. Bisa jadi akun dibagikan ke orang lain.' : '14 hari terakhir. Tidak ada tanda akun dipakai bersama.' ?></p>
    </div>
    <h4 class="fsub">Sedang masuk (<?= count($act) ?> dari maks. <?= usess_limit($sesUser['role']) ?>)</h4>
    <?php if ($act): ?><ul class="devlist">
      <?php foreach ($act as $s): ?>
        <li><span class="devlist__ic"><?= icon(preg_match('/Android|iPhone/', (string)$s['device']) ? 'smartphone' : 'monitor', 18) ?></span>
          <div><b><?= e($s['device']) ?></b><small>IP <?= e($s['last_ip'] ?: $s['ip']) ?> · masuk <?= e(tgl($s['created_at'], true)) ?> · aktif <?= e(tgl($s['last_seen_at'], true)) ?></small></div>
          <form method="post" data-confirm="Keluarkan <?= e($s['device']) ?> milik <?= e($sesUser['name']) ?>?" data-confirm-ok="Keluarkan"><?= csrf_field() ?><input type="hidden" name="action" value="end_session"><input type="hidden" name="id" value="<?= (int)$sesUser['id'] ?>"><input type="hidden" name="sid" value="<?= (int)$s['id'] ?>"><button class="btn btn--line btn--sm">Keluarkan</button></form></li>
      <?php endforeach; ?></ul>
      <form method="post" data-confirm="Keluarkan <?= e($sesUser['name']) ?> dari semua perangkat? Untuk mencegah dipakai lagi oleh orang lain, ganti juga kata sandinya." data-confirm-ok="Keluarkan semua"><?= csrf_field() ?><input type="hidden" name="action" value="end_all"><input type="hidden" name="id" value="<?= (int)$sesUser['id'] ?>"><button class="btn btn--danger btn--sm"><?= icon('lock', 15) ?> Keluarkan dari semua perangkat</button></form>
    <?php else: ?><p class="muted small">Tidak ada perangkat yang sedang masuk.</p><?php endif; ?>
    <h4 class="fsub">Riwayat masuk 30 hari</h4>
    <?php if ($hist): ?><div class="tablewrap"><table class="table table--sm">
      <thead><tr><th>Waktu</th><th>Perangkat</th><th>IP</th><th>Berakhir</th></tr></thead><tbody>
      <?php foreach ($hist as $h): ?><tr><td class="nowrap"><?= e(tgl($h['created_at'], true)) ?></td><td><?= e($h['device']) ?></td><td class="nowrap"><?= e($h['ip']) ?><?= $h['last_ip'] && $h['last_ip'] !== $h['ip'] ? '<br><small class="muted">→ ' . e($h['last_ip']) . '</small>' : '' ?></td>
        <td class="small"><?= $h['ended_at'] ? e(($reasonTxt[$h['end_reason']] ?? $h['end_reason']) . ' · ' . tgl($h['ended_at'], true)) : '<span class="tag tag--in">aktif</span>' ?></td></tr><?php endforeach; ?>
      </tbody></table></div>
    <?php else: ?><p class="muted small">Belum ada riwayat.</p><?php endif; ?>
    <?php if ($sesUser['totp_enabled_at']): ?>
      <form method="post" data-confirm="Reset verifikasi 2 langkah <?= e($sesUser['name']) ?>? Lakukan hanya bila HP-nya hilang dan kode cadangan tidak ada. Semua perangkatnya ikut dikeluarkan." data-confirm-ok="Reset"><?= csrf_field() ?><input type="hidden" name="action" value="reset_2fa"><input type="hidden" name="id" value="<?= (int)$sesUser['id'] ?>"><button class="btn btn--line btn--sm"><?= icon('shield', 15) ?> Reset verifikasi 2 langkah</button></form>
    <?php endif; ?>
    <p class="note"><?= icon('info', 14) ?> Untuk akun yang diduga dibagikan: keluarkan dari semua perangkat, lalu ganti kata sandinya lewat tombol ubah (ikon pensil).</p>
  </section>
  <?php endif; ?>

  <?php if ($showForm): ?>
  <section class="card" id="form">
    <div class="card__head"><h3><?= $edit ? 'Ubah akun' : 'Akun baru' ?></h3><a class="link" href="<?= url('pengguna.php') ?>">Tutup</a></div>
    <form method="post" class="form" autocomplete="off">
      <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
      <label class="f"><span>Nama *</span><input name="name" required value="<?= e($f('name')) ?>"></label>
      <label class="f"><span>Email *</span><input type="email" name="email" required value="<?= e($f('email')) ?>"></label>
      <label class="f"><span>Telepon</span><input name="phone" value="<?= e($f('phone')) ?>"></label>
      <div class="f"><span>Peran</span>
        <div class="seg seg--app">
          <label><input type="radio" name="role" value="investor" <?= $f('role', 'investor') === 'investor' ? 'checked' : '' ?>><span>Investor</span></label>
          <label><input type="radio" name="role" value="staf" <?= $f('role') === 'staf' ? 'checked' : '' ?>><span>Staf keuangan</span></label>
          <label><input type="radio" name="role" value="admin" <?= $f('role') === 'admin' ? 'checked' : '' ?>><span>Admin</span></label>
        </div>
        <small class="muted">Staf keuangan hanya bisa membuka Buku Kas: mencatat transaksi dan mengubah/menghapus catatannya sendiri.</small>
      </div>
      <label class="f"><span><?= $edit ? 'Kata sandi baru (kosongkan bila tidak diganti)' : 'Kata sandi awal *' ?></span>
        <div class="pw"><input type="text" name="password" <?= $edit ? '' : 'required' ?> minlength="8" autocomplete="new-password" data-pw><button type="button" class="link" data-genpw>Buat acak</button></div>
      </label>
      <button class="btn btn--primary btn--block"><?= icon('check', 18) ?> Simpan</button>
    </form>
  </section>
  <?php endif; ?>
</div>

<section class="card" id="batas">
  <h3 class="card__title">Batas perangkat bersamaan</h3>
  <p class="muted small">Berapa perangkat yang boleh masuk bersamaan dengan satu akun. Login di perangkat baru otomatis mengeluarkan perangkat terlama, sehingga akun yang dibagikan ke orang lain akan saling mengeluarkan.</p>
  <form method="post" class="form kset__limits"><?= csrf_field() ?><input type="hidden" name="action" value="limits">
    <div class="fgrid fgrid--3">
      <?php foreach (['investor' => 'Investor', 'staf' => 'Staf keuangan', 'admin' => 'Admin'] as $r => $lbl): ?>
        <label class="f"><span><?= $lbl ?></span><select name="limit_<?= $r ?>"><?php for ($n = 1; $n <= 5; $n++): ?><option value="<?= $n ?>" <?= usess_limit($r) === $n ? 'selected' : '' ?>><?= $n ?> perangkat</option><?php endfor; ?></select></label>
      <?php endforeach; ?>
    </div>
    <button class="btn btn--line btn--sm"><?= icon('check', 15) ?> Simpan batas</button>
  </form>
</section>
<?php require APP_ROOT . '/views/app_footer.php'; ?>
