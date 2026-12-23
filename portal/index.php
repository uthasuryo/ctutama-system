<?php
require __DIR__ . '/_boot.php';
$me = require_login();
$admin = $me['role'] === 'admin';

if ($admin) {
    // Peluang (belum kontrak) dipisah dari proyek yang sudah jadi
    $byDiv = q_all("SELECT division, COUNT(*) n, SUM(status='berjalan') aktif, COALESCE(SUM(contract_value),0) nilai
                    FROM projects WHERE status NOT IN ('batal','peluang') AND is_history = 0 GROUP BY division");
    $pipe = q_one("SELECT COUNT(*) n, COALESCE(SUM(contract_value),0) nilai FROM projects WHERE status = 'peluang'");
    $newInterests = q_all("SELECT i.*, u.name uname, p.name pname FROM project_interests i JOIN users u ON u.id = i.user_id JOIN projects p ON p.id = i.project_id
                           WHERE i.status = 'baru' ORDER BY i.created_at DESC LIMIT 5");
    $recent = q_all('SELECT * FROM projects ORDER BY COALESCE(updated_at, created_at) DESC LIMIT 6');
    $expiring = q_all('SELECT * FROM legal_documents WHERE expiry_date IS NOT NULL AND expiry_date <= DATE_ADD(CURDATE(), INTERVAL 60 DAY) ORDER BY expiry_date ASC LIMIT 6');
    $legalCount = (int)q_val('SELECT COUNT(*) FROM legal_documents');
    $docCount = (int)q_val('SELECT COUNT(*) FROM project_documents');
    $msgs = q_all('SELECT * FROM contact_messages WHERE is_read = 0 ORDER BY created_at DESC LIMIT 4');
} else {
    $myOffers = array_values(array_filter(offers_for($me), fn($o) => $o['status'] === 'dibuka'));
    $myInterest = (float)q_val("SELECT COALESCE(SUM(amount),0) FROM project_interests WHERE user_id = ? AND status IN ('baru','dihubungi','komitmen')", [$me['id']]);
    $myCommit = (float)q_val("SELECT COALESCE(SUM(amount),0) FROM project_interests WHERE user_id = ? AND status = 'komitmen'", [$me['id']]);
    $byDiv = q_all("SELECT p.division, COUNT(*) n, SUM(p.status='berjalan') aktif, COALESCE(SUM(p.contract_value),0) nilai
                    FROM projects p JOIN project_investors pi ON pi.project_id = p.id AND pi.user_id = ?
                    WHERE p.status <> 'batal' AND p.is_history = 0 GROUP BY p.division", [$me['id']]);
    $recent = q_all('SELECT p.* FROM projects p JOIN project_investors pi ON pi.project_id = p.id AND pi.user_id = ?
                     ORDER BY COALESCE(p.updated_at, p.created_at) DESC LIMIT 6', [$me['id']]);
    $legalCount = (int)q_val('SELECT COUNT(*) FROM legal_documents WHERE visible_to_investor = 1');
    $docCount = (int)q_val('SELECT COUNT(*) FROM project_documents d JOIN project_investors pi ON pi.project_id = d.project_id AND pi.user_id = ? WHERE d.visible_to_investor = 1', [$me['id']]);
    $expiring = [];
    $msgs = [];
}
$divStats = [];
foreach ($byDiv as $r) $divStats[$r['division']] = $r;
$totalProj = array_sum(array_column($byDiv, 'n'));
$totalVal = array_sum(array_column($byDiv, 'nilai'));

$pageTitle = 'Dasbor';
$active = 'dashboard';
require APP_ROOT . '/views/app_header.php';
?>
<?php if ($admin && !q_val('SELECT totp_enabled_at FROM users WHERE id = ?', [$me['id']])): ?>
<div class="alert alert--warn secnudge"><?= icon('shield', 18) ?> <span><b>Akun admin belum memakai verifikasi 2 langkah.</b> Bila kata sandi bocor, orang lain bisa masuk dengan akses penuh. <a class="link" href="<?= url('akun.php#dualangkah') ?>">Aktifkan sekarang →</a></span></div>
<?php endif; ?>
<section class="hello">
  <div>
    <h2>Halo, <?= e(explode(' ', $me['name'])[0]) ?> 👋</h2>
    <p class="muted"><?= $admin ? 'Ringkasan aktivitas PT Candaka Tiga Utama hari ini.' : 'Ringkasan investasi dan proyek yang dibagikan kepada Anda.' ?></p>
  </div>
  <?php if ($admin): ?>
    <div class="hello__actions">
      <a class="btn btn--primary" href="<?= url('proyek-form.php') ?>"><?= icon('plus', 18) ?> Proyek Baru</a>
      <a class="btn btn--line" href="<?= url('legal.php#unggah') ?>"><?= icon('upload', 18) ?> Unggah Dokumen Legal</a>
    </div>
  <?php endif; ?>
</section>

<?php if ($admin): ?>
<section class="kpis">
  <div class="kpi"><span class="kpi__ic" style="--c:#29AAE3"><?= icon('folder', 20) ?></span><div><small>Proyek (kontrak)</small><b><?= $totalProj ?></b></div></div>
  <div class="kpi"><span class="kpi__ic" style="--c:#908D0A"><?= icon('chart', 20) ?></span><div><small>Nilai kontrak</small><b><?= rupiah($totalVal, true) ?></b></div></div>
  <a class="kpi" href="<?= url('proyek.php?status=peluang') ?>"><span class="kpi__ic" style="--c:#6E4FB0"><?= icon('target', 20) ?></span><div><small>Peluang (belum kontrak)</small><b><?= (int)$pipe['n'] ?><?= $pipe['nilai'] > 0 ? ' · ' . rupiah((float)$pipe['nilai'], true) : '' ?></b></div></a>
  <div class="kpi"><span class="kpi__ic" style="--c:#14222D"><?= icon('shield', 20) ?></span><div><small>Dokumen legal</small><b><?= $legalCount ?></b></div></div>
</section>
<?php else: ?>
<section class="kpis">
  <a class="kpi" href="<?= url('investasi.php') ?>"><span class="kpi__ic" style="--c:#29AAE3"><?= icon('trend', 20) ?></span><div><small>Peluang dibuka</small><b><?= count($myOffers) ?></b></div></a>
  <div class="kpi"><span class="kpi__ic" style="--c:#22844C"><?= icon('hand', 20) ?></span><div><small>Minat & komitmen Anda</small><b><?= rupiah($myInterest, true) ?></b><?php if ($myCommit > 0): ?><em class="kpi__sub"><?= rupiah($myCommit, true) ?> komitmen</em><?php endif; ?></div></div>
  <a class="kpi" href="<?= url('proyek.php') ?>"><span class="kpi__ic" style="--c:#908D0A"><?= icon('folder', 20) ?></span><div><small>Proyek dibagikan</small><b><?= $totalProj ?></b></div></a>
  <a class="kpi" href="<?= url('legal.php') ?>"><span class="kpi__ic" style="--c:#14222D"><?= icon('shield', 20) ?></span><div><small>Dokumen tersedia</small><b><?= $docCount + $legalCount ?></b></div></a>
</section>

<?php if ($myOffers): ?>
  <div class="sechead sechead--row"><h3>Peluang untuk Anda <span class="count"><?= count($myOffers) ?></span></h3><a class="link" href="<?= url('investasi.php') ?>">Semua →</a></div>
  <ul class="ocards"><?php foreach (array_slice($myOffers, 0, 3) as $o) echo offer_card($o, false); ?></ul>
<?php endif; ?>
<?php endif; ?>

<?php if ($admin): ?>
<section class="divstats">
  <?php foreach (divisions() as $slug => $d): $s = $divStats[$slug] ?? ['n' => 0, 'aktif' => 0, 'nilai' => 0];
    $pct = $totalProj ? round($s['n'] / $totalProj * 100) : 0; ?>
    <a class="divstat" style="--dc:<?= e($d['color']) ?>" href="<?= url('proyek.php?divisi=' . $slug) ?>">
      <div class="divstat__top"><span class="divstat__ic"><?= icon($d['icon'], 20) ?></span><b><?= e($d['name']) ?></b></div>
      <div class="divstat__nums"><div><strong><?= (int)$s['n'] ?></strong><small>proyek</small></div><div><strong><?= (int)$s['aktif'] ?></strong><small>berjalan</small></div><div><strong><?= rupiah($s['nilai'], true) ?></strong><small>nilai kontrak</small></div></div>
      <div class="bar"><i style="width:<?= $pct ?>%"></i></div>
    </a>
  <?php endforeach; ?>
</section>
<?php endif; ?>

<div class="cols">
  <section class="card">
    <div class="card__head"><h3><?= $admin ? 'Proyek terbaru' : 'Proyek yang Anda ikuti' ?></h3><a href="<?= url('proyek.php') ?>" class="link">Semua →</a></div>
    <?php if ($recent): ?>
      <ul class="plist">
        <?php foreach ($recent as $p): $d = divisions()[$p['division']]; ?>
          <li>
            <a href="<?= url('proyek-detail.php?id=' . $p['id']) ?>">
              <span class="dot" style="--dc:<?= e($d['color']) ?>"></span>
              <div class="plist__main"><b><?= e($p['name']) ?></b><small><?= e($p['client'] ?: $d['name']) ?></small></div>
              <span class="status status--<?= e($p['status']) ?>"><?= e(project_statuses()[$p['status']]) ?><?= $p['status'] === 'berjalan' ? ' · ' . (int)$p['progress'] . '%' : '' ?></span>
              <span class="plist__val"><?= rupiah($p['contract_value'], true) ?></span>
            </a>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php else: ?>
      <div class="empty"><?= icon('folder', 30) ?><p><?= $admin ? 'Belum ada proyek. Tambahkan proyek pertama Anda.' : 'Belum ada proyek yang dibagikan kepada Anda.' ?></p></div>
    <?php endif; ?>
  </section>

  <div class="stack">
    <?php if ($admin && $newInterests): ?>
      <section class="card card--accent">
        <div class="card__head"><h3>Minat investor baru <span class="count"><?= count($newInterests) ?></span></h3><a href="<?= url('investasi.php') ?>" class="link">Investasi →</a></div>
        <ul class="mini">
          <?php foreach ($newInterests as $i): ?>
            <li><a href="<?= url('penawaran.php?proyek=' . $i['project_id'] . '#minat') ?>"><div><b><?= e($i['uname']) ?> · <?= rupiah((float)$i['amount'], true) ?></b><small><?= e($i['pname']) ?></small></div></a><span class="muted small"><?= tgl($i['created_at']) ?></span></li>
          <?php endforeach; ?>
        </ul>
      </section>
    <?php endif; ?>
    <?php if ($admin): ?>
      <section class="card">
        <div class="card__head"><h3>Masa berlaku dokumen</h3><a href="<?= url('legal.php') ?>" class="link">Legal →</a></div>
        <?php if ($expiring): ?>
          <ul class="mini">
            <?php foreach ($expiring as $l): $days = (int)floor((strtotime($l['expiry_date']) - strtotime('today')) / 86400); ?>
              <li><div><b><?= e($l['title']) ?></b><small><?= e($l['category']) ?></small></div>
                <span class="pill <?= $days < 0 ? 'pill--red' : 'pill--amber' ?>"><?= $days < 0 ? 'Kedaluwarsa' : $days . ' hari lagi' ?></span></li>
            <?php endforeach; ?>
          </ul>
        <?php else: ?>
          <p class="muted small">Tidak ada dokumen yang kedaluwarsa dalam 60 hari ke depan.</p>
        <?php endif; ?>
      </section>
      <section class="card">
        <div class="card__head"><h3>Pesan baru</h3><a href="<?= url('pesan.php') ?>" class="link">Kotak masuk →</a></div>
        <?php if ($msgs): ?>
          <ul class="mini">
            <?php foreach ($msgs as $m): ?>
              <li><div><b><?= e($m['name']) ?></b><small><?= e(mb_strimwidth($m['message'], 0, 70, '…')) ?></small></div><span class="muted small"><?= tgl($m['created_at']) ?></span></li>
            <?php endforeach; ?>
          </ul>
        <?php else: ?>
          <p class="muted small">Tidak ada pesan baru dari website.</p>
        <?php endif; ?>
      </section>
    <?php else: ?>
      <section class="card">
        <div class="card__head"><h3>Akses cepat</h3></div>
        <div class="quick">
          <a href="<?= url('investasi.php') ?>"><?= icon('trend', 22) ?> Peluang Investasi</a>
          <a href="<?= url('kalkulator.php') ?>"><?= icon('calc', 22) ?> Rincian Perhitungan</a>
          <a href="<?= url('legal.php') ?>"><?= icon('shield', 22) ?> Dokumen Legal</a>
          <a href="<?= url('akun.php') ?>"><?= icon('user', 22) ?> Akun Saya</a>
        </div>
      </section>
    <?php endif; ?>
  </div>
</div>

<?php require APP_ROOT . '/views/app_footer.php'; ?>
