<?php
/**
 * Perbandingan rencana vs real (dipanggil dari finance_detail.php).
 * $fc = hasil rencana, $rc = hasil real, $act = project_actuals.
 * Arah "baik": pendapatan/laba/uang naik = baik; biaya/pajak naik = buruk.
 */
$cmp = [
    ['Penjualan bersih (DPP)', $fc['net'], $rc['net'], 1, false],
    ['Harga pokok (pembelian barang)', $fc['hpp'], $rc['hpp'], -1, false],
    ['Biaya lainnya', $fc['cost'] - $fc['hpp'], $rc['cost'] - $rc['hpp'], -1, false],
    ['Total biaya (di luar PPN masukan)', $fc['cost'], $rc['cost'], -1, true],
    ['Laba sebelum pajak', $fc['ebt'], $rc['ebt'], 1, true],
    [$fc['kon'] ? 'PPh final konstruksi' : ($fc['scheme'] === 'final' ? 'PPh final' : 'PPh Badan'), $fc['pph'], $rc['pph'], -1, false],
    ['Net profit', $fc['np'], $rc['np'], 1, true],
    ['PPN masukan (dikreditkan)', $fc['ppnIn'], $rc['ppnIn'], 1, false],
    ['PPN disetor sendiri', $fc['setor'], $rc['setor'], -1, false],
    ['Uang keluar untuk belanja', $fc['cashOut'], $rc['cashOut'], -1, false],
    ['Uang bersih akhir', $fc['fin'], $rc['fin'], 1, true],
];
$money = fn($v) => '<span class="hide-sm">' . ($v < 0 ? '−' : '') . rupiah(abs($v)) . '</span><span class="show-sm">' . ($v < 0 ? '−' : '') . rupiah(abs($v), true) . '</span>';
$pctTxt = fn($v, $net) => $net > 0 ? number_format($v / $net * 100, 1, ',', '.') . '%' : '';
?>
<div class="fcmp">
  <div class="fcmp__head"><span></span><span class="fcmp__plan">Rencana</span><span class="fcmp__real">Real</span><span>Selisih</span></div>
  <?php foreach ($cmp as [$label, $pv, $rv, $dir, $strong]): $d = $rv - $pv; $good = $d * $dir > 0.5; $bad = $d * $dir < -0.5; ?>
    <div class="fcmp__row<?= $strong ? ' is-strong' : '' ?>">
      <span class="fcmp__label"><?= e($label) ?><?php if (in_array($label, ['Laba sebelum pajak', 'Net profit'], true)): ?><small><?= $pctTxt($pv, $fc['net']) ?> → <?= $pctTxt($rv, $rc['net']) ?></small><?php endif; ?></span>
      <span class="fcmp__plan"><?= $money($pv) ?></span>
      <span class="fcmp__real"><?= $money($rv) ?></span>
      <span class="fcmp__diff <?= $good ? 'is-good' : ($bad ? 'is-bad' : '') ?>"><?php if (abs($d) < 0.5): ?>–<?php else: ?><?= $good || $bad ? icon($good ? 'check-circle' : 'alert', 13) : '' ?><?= rupiah(abs($d), true) ?><?php if ($good || $bad): ?> <small><?= $good ? 'lebih baik' : 'lebih buruk' ?></small><?php endif; ?><?php endif; ?></span>
    </div>
  <?php endforeach; ?>
</div>
<p class="fnote">Real dihitung dari <?= $act['exp']['count'] ?> bon yang sudah dicatat. Selisih ditandai ✓ lebih baik atau ⚠ lebih buruk dari rencana. Bila belanja belum selesai, biaya real masih akan bertambah.</p>
<?php if ($act['flags']): ?>
  <ul class="fflags">
    <?php foreach ($act['flags'] as [$lvl, $msg]): ?><li class="fflag fflag--<?= $lvl ?>"><?= icon($lvl === 'info' ? 'info' : 'alert', 15) ?><span><?= e($msg) ?></span></li><?php endforeach; ?>
  </ul>
<?php endif; ?>
