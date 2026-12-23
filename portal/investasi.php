<?php
/** Daftar peluang investasi (investor) / penawaran & minat (admin). */
require __DIR__ . '/_boot.php';
$me = require_login();
$admin = $me['role'] === 'admin';

$offers = offers_for($me);
$openOffers = array_filter($offers, fn($o) => $o['status'] === 'dibuka' || ($admin && $o['status'] === 'draft'));
$pastOffers = array_filter($offers, fn($o) => !($o['status'] === 'dibuka' || ($admin && $o['status'] === 'draft')));

if ($admin) {
    $recentInterests = q_all('SELECT i.*, u.name uname, p.name pname FROM project_interests i JOIN users u ON u.id = i.user_id JOIN projects p ON p.id = i.project_id
                              WHERE i.status <> "batal" ORDER BY COALESCE(i.updated_at, i.created_at) DESC LIMIT 8');
    $noOffer = q_all("SELECT p.id, p.name, p.status FROM projects p LEFT JOIN project_offers o ON o.project_id = p.id
                      WHERE o.project_id IS NULL AND p.is_history = 0 AND p.status NOT IN ('selesai','batal') ORDER BY FIELD(p.status,'peluang','persiapan','berjalan','tertunda'), p.name");
}

$pageTitle = 'Investasi';
$active = 'investasi';
require APP_ROOT . '/views/app_header.php';
?>
<div class="pagehead">
  <div>
    <h2><?= $admin ? 'Penawaran investasi' : 'Peluang investasi' ?></h2>
    <p class="muted"><?= $admin ? 'Atur proyek yang ditawarkan ke investor dan pantau minat yang masuk.' : 'Proyek yang sedang mencari modal, dalam bahasa sederhana. Ketuk untuk melihat simulasi.' ?></p>
  </div>
  <?php if ($admin && $noOffer): ?>
    <form class="pagehead__act" method="get" action="<?= url('penawaran.php') ?>">
      <select name="proyek" class="select" data-search required aria-label="Pilih proyek">
        <option value="">Buat penawaran untuk…</option>
        <?php foreach ($noOffer as $np): ?><option value="<?= (int)$np['id'] ?>"><?= e($np['name']) ?> (<?= e(project_statuses()[$np['status']]) ?>)</option><?php endforeach; ?>
      </select>
      <button class="btn btn--primary"><?= icon('plus', 18) ?> Buat</button>
    </form>
  <?php endif; ?>
</div>

<?php if ($admin && $recentInterests): ?>
  <section class="card">
    <div class="card__head"><h3>Minat terbaru</h3></div>
    <ul class="mini">
      <?php foreach ($recentInterests as $i): ?>
        <li><a href="<?= url('penawaran.php?proyek=' . $i['project_id'] . '#minat') ?>"><div><b><?= e($i['uname']) ?> · <?= rupiah((float)$i['amount'], true) ?></b><small><?= e($i['pname']) ?></small></div></a>
          <span class="pill <?= $i['status'] === 'baru' ? 'pill--amber' : ($i['status'] === 'komitmen' ? 'pill--green' : '') ?>"><?= e(interest_statuses()[$i['status']]) ?></span></li>
      <?php endforeach; ?>
    </ul>
  </section>
<?php endif; ?>

<?php if ($openOffers): ?>
  <h3 class="sechead"><?= $admin ? 'Aktif & draf' : 'Sedang dibuka' ?> <span class="count"><?= count($openOffers) ?></span></h3>
  <ul class="ocards"><?php foreach ($openOffers as $o) echo offer_card($o, $admin); ?></ul>
<?php endif; ?>

<?php if ($pastOffers): ?>
  <h3 class="sechead"><?= $admin ? 'Terpenuhi & ditutup' : 'Sudah ditutup' ?> <span class="count"><?= count($pastOffers) ?></span></h3>
  <ul class="ocards"><?php foreach ($pastOffers as $o) echo offer_card($o, $admin); ?></ul>
<?php endif; ?>

<?php if (!$offers): ?>
  <section class="card"><div class="empty"><?= icon('trend', 30) ?>
    <p><?= $admin ? 'Belum ada penawaran. Pilih proyek di atas (mis. proyek berstatus Peluang) untuk membuat penawaran investasi.' : 'Belum ada peluang investasi yang dibagikan kepada Anda. Kami akan mengabari bila ada proyek baru.' ?></p></div></section>
<?php endif; ?>

<?php require APP_ROOT . '/views/app_footer.php'; ?>
