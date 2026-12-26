    </div>
  </div>
</div>
<?php
/* ---------- Menu bawah (HP) & aksi cepat ---------- */
$role = $me['role'] ?? '';
$ctxP = (basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === 'proyek-detail.php' && !empty($p['id']) && empty($p['is_history'])) ? $p : null;
$qp = $ctxP ? '&proyek=' . (int)$ctxP['id'] : '';
$bnav = match ($role) {
    'admin' => [['index.php', 'dashboard', 'Dasbor', 'home'], ['proyek.php', 'proyek', 'Proyek', 'folder'], '+', ['keuangan.php', 'keuangan', 'Kas', 'book'], 'menu'],
    'staf' => [['keuangan.php', 'keuangan', 'Buku Kas', 'book'], '+', ['invoice.php', 'invoice', 'Invoice', 'receipt'], ['akun.php', 'akun', 'Akun', 'users']],
    default => [['index.php', 'dashboard', 'Dasbor', 'home'], ['investasi.php', 'investasi', 'Investasi', 'trend'], ['proyek.php', 'proyek', 'Proyek', 'folder'], 'menu'],
};
$qa = [];
if (in_array($role, ['admin', 'staf'], true)) {
    $qa[] = ['receipt', 'Foto bon biaya proyek', $ctxP ? 'Untuk ' . $ctxP['name'] : 'Belanja barang, ongkir, upah',
        $ctxP && $role === 'admin' ? 'proyek-detail.php?id=' . (int)$ctxP['id'] . '&tab=biaya&baru=1#form-biaya' : 'keuangan.php?baru=1&tipe=proyek' . $qp . '#catat'];
    $qa[] = ['download', 'Uang masuk', $ctxP ? 'Pembayaran untuk proyek ini' : 'Termin klien, modal, dana investor', 'keuangan.php?baru=1&tipe=in' . $qp . '#catat'];
    $qa[] = ['wallet', 'Biaya kantor', 'Listrik, transport, ATK, sewa', 'keuangan.php?baru=1&tipe=ops#catat'];
    $qa[] = ['qr', 'Faktur / invoice vendor', 'Unggah PDF, isian terbaca otomatis', 'invoice.php?tab=fmasuk&baru=1#form-faktur'];
    if ($role === 'admin') $qa[] = ['upload', 'Unggah dokumen proyek', $ctxP ? 'Ke ' . $ctxP['name'] : 'Pilih proyeknya dulu', $ctxP ? 'proyek-detail.php?id=' . (int)$ctxP['id'] . '&tab=dokumen' : 'proyek.php'];
}
?>
<nav class="bnav" id="bnav" aria-label="Menu utama" style="--n:<?= count($bnav) ?>">
  <?php foreach ($bnav as $it):
    if ($it === '+'): ?>
      <button type="button" class="bnav__add" data-qa-open aria-haspopup="dialog" aria-controls="qa" aria-label="Catat cepat"><span><?= icon('plus', 22) ?></span></button>
    <?php elseif ($it === 'menu'): ?>
      <button type="button" class="bnav__it" data-side-open aria-controls="side"><?= icon('menu', 21) ?><span>Menu</span></button>
    <?php else: [$h, $k, $l, $ic] = $it; ?>
      <a class="bnav__it <?= ($active ?? '') === $k ? 'is-on' : '' ?>" href="<?= url($h) ?>"<?= ($active ?? '') === $k ? ' aria-current="page"' : '' ?>><?= icon($ic, 21) ?><span><?= e($l) ?></span>
        <?php if ($k === 'investasi' && !empty($invBadge)): ?><em class="bnav__badge"><?= (int)$invBadge ?></em><?php endif; ?></a>
    <?php endif;
  endforeach; ?>
</nav>
<?php if ($qa): ?>
<div class="qa" id="qa" role="dialog" aria-modal="true" aria-labelledby="qaT" hidden>
  <div class="qa__scrim" data-qa-close></div>
  <div class="qa__sheet" tabindex="-1">
    <div class="qa__grab" aria-hidden="true"><i></i></div>
    <div class="qa__hd"><b id="qaT">Catat cepat</b><button type="button" class="qa__x" data-qa-close aria-label="Tutup"><?= icon('x', 18) ?></button></div>
    <ul class="qa__list">
      <?php foreach ($qa as [$ic, $t, $s, $h]): ?>
        <li><a href="<?= e(url($h)) ?>"><span class="qa__ic"><?= icon($ic, 20) ?></span><span><b><?= e($t) ?></b><small><?= e($s) ?></small></span></a></li>
      <?php endforeach; ?>
    </ul>
  </div>
</div>
<?php endif; ?>
<script src="<?= asset('js/tanggal.js') ?>" defer></script>
<script src="<?= asset('js/pilih.js') ?>" defer></script>
<script src="<?= asset('js/dobel.js') ?>" defer></script>
<script src="<?= asset('js/app.js') ?>" defer></script>
<script src="<?= asset('js/unggah.js') ?>" defer></script>
<script src="<?= asset('js/sandi.js') ?>" defer></script>
</body>
</html>
