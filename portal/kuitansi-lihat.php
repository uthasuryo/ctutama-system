<?php
/** Lihat & cetak kuitansi (A5 mendatar). */
require __DIR__ . '/_boot.php';
$me = require_login();
if (!can_use_cash()) redirect('index.php');
$admin = $me['role'] === 'admin';

$rc = q_one('SELECT r.*, p.name project_name, i.number inv_no FROM receipts r LEFT JOIN projects p ON p.id = r.project_id LEFT JOIN invoices_out i ON i.id = r.invoice_out_id WHERE r.id = ?', [(int)($_GET['id'] ?? 0)]);
if (!$rc) not_found();
$self = 'kuitansi-lihat.php?id=' . $rc['id'];

if (is_post()) {
    csrf_check();
    $action = (string)input('action', '');
    if ($action === 'cancel' || $action === 'reactivate') {
        q('UPDATE receipts SET status = ? WHERE id = ?', [$action === 'cancel' ? 'batal' : 'terbit', $rc['id']]);
        log_activity($action === 'cancel' ? 'batal_kuitansi' : 'aktifkan_kuitansi', $rc['number']);
        flash('success', $action === 'cancel' ? 'Kuitansi dibatalkan. Nomornya tetap tercatat.' : 'Kuitansi diaktifkan lagi.');
        redirect($self);
    }
    if ($action === 'delete' && $admin) {
        q('DELETE FROM receipts WHERE id = ?', [$rc['id']]);
        log_activity('hapus_kuitansi', $rc['number']);
        flash('success', 'Kuitansi ' . $rc['number'] . ' dihapus.');
        redirect('invoice.php?tab=kuitansi&tahun=' . $rc['rc_year']);
    }
    redirect($self);
}

$cfg = inv_cfg();
$addr = preg_split('/\r?\n/', trim($cfg['address']));
$pageTitle = 'Kuitansi ' . $rc['number'];
$docTitle = 'Kuitansi ' . str_replace('/', '-', $rc['number']) . ' - ' . $rc['received_from'];
$active = 'invoice';
require APP_ROOT . '/views/app_header.php';
?>
<div class="toolbar noprint">
  <a class="btn btn--ghost" href="<?= url($rc['invoice_out_id'] ? 'invoice-lihat.php?id=' . $rc['invoice_out_id'] : 'invoice.php?tab=kuitansi&tahun=' . $rc['rc_year']) ?>"><?= icon('arrow', 16) ?> <?= $rc['invoice_out_id'] ? 'Ke invoice' : 'Semua kuitansi' ?></a>
  <button type="button" class="btn btn--primary" data-print><?= icon('printer', 17) ?> Cetak / simpan PDF</button>
  <?php if ($rc['status'] !== 'batal'): ?><a class="btn btn--line" href="<?= url('kuitansi-form.php?id=' . $rc['id']) ?>"><?= icon('edit', 16) ?> Ubah</a><?php endif; ?>
</div>

<div class="rcview">
  <div class="rcpaper-wrap">
    <article class="rcdoc <?= $rc['status'] === 'batal' ? 'is-void' : '' ?>" aria-label="Kuitansi <?= e($rc['number']) ?>">
      <aside class="rcdoc__side">
        <div>
          <span class="rcdoc__logo"><img src="<?= asset('img/kop-logo.png') ?>" alt="PT Candaka Tiga Utama"></span>
          <h1>KUITANSI</h1>
          <p>No. <?= e($rc['number']) ?></p>
          <p><?= e(tgl_panjang($rc['rc_date'])) ?></p>
        </div>
        <?php $amtTxt = rupiah($rc['amount']); ?>
        <div class="rcdoc__amt<?= mb_strlen($amtTxt) > 15 ? ' rcdoc__amt--long' : '' ?>"><small>Jumlah</small><b><?= str_replace(' ', '&nbsp;', e($amtTxt)) ?></b></div>
      </aside>
      <section class="rcdoc__main">
        <div class="rcdoc__f"><small>Telah terima dari</small><div><?= e($rc['received_from']) ?></div></div>
        <div class="rcdoc__f"><small>Terbilang</small><em><?= e(terbilang((float)$rc['amount'])) ?></em></div>
        <div class="rcdoc__f"><small>Untuk pembayaran</small><div><?= e($rc['purpose']) ?></div></div>
        <?php if ($rc['pay_method']): ?><div class="rcdoc__f"><small>Cara bayar</small><div><?= e($rc['pay_method']) ?></div></div><?php endif; ?>
        <footer class="rcdoc__bot">
          <div class="rcdoc__addr"><b>PT Candaka Tiga Utama</b><?php foreach ($addr as $l): ?><br><?= e($l) ?><?php endforeach; ?><?php if ($cfg['email'] || $cfg['phone']): ?><br><?= e(implode(' · ', array_filter([$cfg['phone'], $cfg['email']]))) ?><?php endif; ?></div>
          <div class="rcdoc__sign">
            <p><?= e(($cfg['city'] ?: 'Bandung') . ', ' . tgl_panjang($rc['rc_date'])) ?></p>
            <div class="rcdoc__space"></div>
            <p><b class="u"><?= e($rc['signer_name'] ?: $cfg['signer_name']) ?></b><br><?= e($rc['signer_title'] ?: $cfg['signer_title']) ?></p>
          </div>
        </footer>
      </section>
      <?php if ($rc['status'] === 'batal'): ?><div class="invdoc__void" aria-hidden="true">DIBATALKAN</div><?php endif; ?>
    </article>
  </div>

  <aside class="card rcinfo noprint">
    <dl class="invtot">
      <div><dt>Status</dt><dd><?= $rc['status'] === 'batal' ? '<span class="tag">Batal</span>' : '<span class="tag tag--good">Terbit</span>' ?></dd></div>
      <?php if ($rc['inv_no']): ?><div><dt>Invoice</dt><dd><a class="link" href="<?= url('invoice-lihat.php?id=' . $rc['invoice_out_id']) ?>"><?= e($rc['inv_no']) ?></a></dd></div><?php endif; ?>
      <?php if ($rc['project_name']): ?><div><dt>Proyek</dt><dd><a class="link" href="<?= url('proyek-detail.php?id=' . $rc['project_id']) ?>"><?= e($rc['project_name']) ?></a></dd></div><?php endif; ?>
    </dl>
    <p class="note">Ukuran cetak A5 mendatar. Di jendela cetak, pilih ukuran kertas <b>A5</b>, atau "Simpan sebagai PDF". Untuk penerimaan di atas Rp 5 juta, tempel meterai Rp 10.000 di area tanda tangan.</p>
    <div class="invdanger">
      <?php if ($rc['status'] === 'batal'): ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="reactivate"><button class="btn btn--line btn--sm btn--block"><?= icon('undo', 16) ?> Aktifkan lagi</button></form>
      <?php else: ?>
        <form method="post" data-confirm="Batalkan kuitansi <?= e($rc['number']) ?>?"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><button class="btn btn--ghost btn--sm btn--block"><?= icon('x', 16) ?> Batalkan kuitansi</button></form>
      <?php endif; ?>
      <?php if ($admin): ?><form method="post" data-confirm="Hapus kuitansi <?= e($rc['number']) ?> permanen?"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><button class="btn btn--ghost btn--sm btn--block danger"><?= icon('trash', 16) ?> Hapus permanen</button></form><?php endif; ?>
    </div>
  </aside>
</div>
<?php require APP_ROOT . '/views/app_footer.php'; ?>
