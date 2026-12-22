<?php
/**
 * Kartu "Keuangan proyek": rencana (kalkulator) vs real (bon & Buku Kas) dalam satu pandangan.
 * Butuh: $p, $id, $admin, $act (project_actuals).
 */
$pl = $act['plan'];
$k = $act['kas'];
$x = $act['exp'];
$planIn = $pl ? $pl['cashIn'] : null;
$planOut = $pl ? $pl['cashOut'] : null;
$planTax = $pl ? $pl['setor'] + max(0, $pl['pphLeft']) + ($pl['kon'] ? $pl['pph'] - $pl['wh'] : 0) : null;
$planEnd = $pl ? $pl['fin'] : null;
$usage = $planOut ? $x['gross'] / $planOut * 100 : null;
$jt = fn($v) => $v === null ? '–' : ($v < 0 ? '−' : '') . rupiah(abs($v), true);
$lines = [
    ['Uang masuk dari klien', $pl && $pl['pem'] ? 'PPN dipungut klien' : 'termasuk PPN', $planIn, $k['client'], 'in', $planIn ? round($k['client'] / $planIn * 100) . '% diterima' : ''],
];
if ($k['investor'] > 0 || $k['otherIn'] > 0) $lines[] = ['Dana investor & lainnya', 'masuk', null, $k['investor'] + $k['otherIn'], 'in', ''];
$lines[] = ['Belanja proyek', 'bon di tab Biaya', $planOut, $x['gross'], 'out', $usage !== null ? round($usage) . '% dari rencana' : $x['count'] . ' bon'];
$lines[] = ['Setor pajak', 'PPN + PPh', $planTax, $k['tax'], 'out', $k['tax'] ? '' : 'belum dicatat'];
if ($k['refund'] > 0 || $k['otherOut'] > 0) $lines[] = ['Pengembalian dana & lainnya', 'keluar', null, $k['refund'] + $k['otherOut'], 'out', ''];
?>
<section class="card pcash" id="kas-proyek" data-live="pcash">
  <div class="card__head">
    <h3><?= icon('wallet', 18) ?> Keuangan proyek</h3>
    <span class="small muted">per <?= tgl(date('Y-m-d')) ?></span>
  </div>
  <div class="pcash__grid">
    <div class="pcash__hd"><span></span><span class="pcash__plan">Rencana<small>rencana margin</small></span><span class="pcash__real">Real<small>bon &amp; buku kas</small></span></div>
    <?php foreach ($lines as [$label, $sub, $pv, $rv, $dir, $note]): ?>
      <div class="pcash__row">
        <span class="pcash__label"><?= e($label) ?><small><?= e($sub) ?></small></span>
        <span class="pcash__plan"><?= $jt($pv) ?></span>
        <span class="pcash__real"><b class="kamt <?= $rv > 0 ? ($dir === 'in' ? 'pos' : 'negc') : '' ?>"><?= $rv > 0 ? icon($dir === 'in' ? 'download' : 'upload', 12) . ($dir === 'in' ? '+' : '−') . rupiah($rv, true) : '0' ?></b><?php if ($note): ?><small><?= e($note) ?></small><?php endif; ?></span>
      </div>
    <?php endforeach; ?>
    <div class="pcash__row pcash__row--end">
      <span class="pcash__label">Posisi kas proyek</span>
      <span class="pcash__plan"><?= $jt($planEnd) ?><small>saat selesai</small></span>
      <span class="pcash__real"><b class="<?= $k['position'] < 0 ? 'neg' : '' ?>"><?= ($k['position'] < 0 ? '−' : '') . rupiah(abs($k['position']), true) ?></b><small>saat ini</small></span>
    </div>
  </div>
  <?php if ($usage !== null): ?>
    <div class="pcash__bar">
      <div class="pcash__barhd"><span>Belanja real vs rencana</span><b><?= rupiah($x['gross'], true) ?> / <?= rupiah($planOut, true) ?></b></div>
      <div class="fret__bar"><i class="<?= $usage > 100 ? 'is-over' : '' ?>" style="width:<?= min(100, round($usage, 1)) ?>%"></i></div>
    </div>
  <?php endif; ?>
  <p class="pcash__note small muted"><?php
    if ($k['client'] <= 0 && $x['gross'] > 0) echo 'Belum ada pembayaran klien yang dicatat. Catat di Buku Kas sebagai uang masuk "Pembayaran klien" dan pilih proyek ini, supaya posisi kas proyek terbaca benar.';
    elseif ($pl && $k['position'] > $planEnd) echo 'Kas saat ini di atas rencana akhir karena ' . ($usage !== null && $usage < 100 ? 'belanja baru ' . round($usage) . '% dan ' : '') . 'pajak belum seluruhnya disetor. Angka ini akan turun.';
    elseif ($k['position'] < 0) echo 'Kas proyek minus: belanja sudah lebih besar dari uang yang masuk. Selisihnya ditalangi kas perusahaan atau investor.';
    else echo 'Posisi kas = uang masuk proyek − belanja − setor pajak yang sudah dicatat di Buku Kas.';
  ?></p>
  <?php if (can_use_cash()): ?>
  <div class="pcash__act">
    <a class="btn btn--line btn--sm" href="<?= url('keuangan.php?tahun=' . date('Y') . '&proyek=' . $id) ?>"><?= icon('list', 15) ?> Transaksi proyek</a>
    <a class="btn btn--line btn--sm" href="<?= url('keuangan.php?baru=1&proyek=' . $id . '#catat') ?>"><?= icon('plus', 15) ?> Catat uang masuk</a>
  </div>
  <?php endif; ?>
</section>
