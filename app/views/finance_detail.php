<?php
/**
 * Rincian keuangan proyek di tab Ringkasan: Rencana (kalkulator), Real (bon & Buku Kas), dan Perbandingan.
 * Rumus keduanya sama (margin_calc); real memakai bon nyata dengan PPN faktur aktual.
 * Butuh: $p, $id, $admin, $calc (baris project_calculations), $act (project_actuals) atau null, $showReal.
 */
$pf = fn($v, int $d = 1) => $v === null ? '–' : number_format((float)$v, $d, ',', '.') . '%';
$neg = fn($v) => $v < 0 ? ' neg' : '';

// Rencana
$fi = margin_normalize(json_decode((string)$calc['inputs'], true) ?: []);
$fc = margin_calc($fi);
$r = $fi['ppn'] / 100;
$inc = $fi['costMode'] === 'in';
$planRows = [];
foreach ($fi['rows'] as $k => $row) {
    $a = (float)$row['a'];
    $n = $a; $pp = 0.0;
    if ($row['f']) {
        if ($inc) { $n = $a / (1 + $r); $pp = $a - $n; } else { $pp = $a * $r; }
    }
    $planRows[] = ['name' => $row['n'] ?: 'Biaya ' . ($k + 1), 'dpp' => $n, 'ppn' => $pp, 'f' => $row['f'], 'first' => $k === 0, 'note' => ''];
}
// Real
$showReal = !empty($showReal) && !empty($act);
if ($showReal) {
    $ri = $act['realInputs'];
    $rc = $act['real'];
    $realRows = [];
    foreach ($act['rows'] as $k => $row) {
        $realRows[] = ['name' => $row['n'], 'dpp' => $row['a'] - $row['p'], 'ppn' => $row['p'], 'f' => $row['f'], 'first' => $k === 0,
            'note' => $row['count'] . ' bon' . ($row['noF'] ? ' · ' . $row['noF'] . ' tanpa faktur' : '')];
    }
}
$finView = $showReal ? ($act['hasData'] ? 'cmp' : 'plan') : 'plan';
?>
<section class="fin" id="rincian" data-live="rincian">
  <details class="fin__wrap" id="finDetails">
    <summary class="fin__bar">
      <span class="fin__ic"><?= icon('chart', 20) ?></span>
      <span class="fin__title"><b>Rincian keuangan</b><small><?= $showReal ? 'Rencana margin vs real dari bon &amp; Buku Kas' : 'Rencana margin · diperbarui ' . tgl($calc['updated_at'], true) ?></small></span>
      <span class="fin__kpis">
        <span><small>Net profit rencana</small><b class="<?= $fc['np'] < 0 ? 'neg' : '' ?>"><?= rupiah($fc['np'], true) ?></b></span>
        <?php if ($showReal): ?>
        <span><small>Net profit real</small><b class="<?= $rc['np'] < 0 ? 'neg' : 'pos' ?>"><?= rupiah($rc['np'], true) ?></b></span>
        <span><small>Margin real</small><b class="<?= $rc['np'] < 0 ? 'neg' : 'pos' ?>"><?= $pf($rc['npm']) ?></b></span>
        <?php else: ?>
        <span><small>Margin</small><b class="<?= $fc['np'] < 0 ? 'neg' : 'pos' ?>"><?= $pf($fc['npm']) ?></b></span>
        <span><small>Modal keluar</small><b><?= rupiah($fc['cashOut'], true) ?></b></span>
        <?php endif; ?>
      </span>
      <span class="fin__chev" aria-hidden="true"></span>
    </summary>

    <div class="fin__body">
<?php $finPanel = function (array $fi, array $fc, array $rowsD, string $kind) use ($pf, $neg, $admin) {
    $net = $fc['net'];
    $pctOf = fn(float $v) => $net > 0 ? $v / $net * 100 : null;
    $hppName = $rowsD[0]['name'] ?? 'Harga pokok';
    $other = $fc['cost'] - $fc['hpp'];
    $pphLabel = $fc['kon'] ? 'PPh final konstruksi' : ($fc['scheme'] === 'final' ? 'PPh final 0,5%' : 'PPh Badan ' . $pf($fc['t'] * 100, 0));
    $whLabel = $fc['kon'] ? 'PPh final dipotong klien' : ($fi['jenis'] === 'j' ? 'PPh 23 dipotong klien' : 'PPh 22 dipungut klien');
    $seg = fn($v) => $net > 0 ? max(0, $v) / $net * 100 : 0;
    $target = (float)$fi['target'];
    $gap = $fc['need'] !== null ? $net - $fc['need'] : null; ?>
      <div class="fin__grid">
        <div class="fin__col">
          <!-- Laba rugi -->
          <details class="fsec" open>
            <summary>Laba rugi</summary>
            <div class="fsplit" role="img" aria-label="Dari setiap Rp 100 penjualan: biaya <?= round($seg($fc['cost'])) ?>, pajak <?= round($seg($fc['pph'])) ?>, laba bersih <?= round($seg($fc['np'])) ?>">
              <i class="fsplit__c" style="width:<?= round($seg($fc['cost']), 2) ?>%"></i><i class="fsplit__t" style="width:<?= round($seg($fc['pph']), 2) ?>%"></i><i class="fsplit__n" style="width:<?= round($seg($fc['np']), 2) ?>%"></i>
            </div>
            <p class="fsplit__leg"><span><i class="fsplit__c"></i>Biaya <?= $pf($pctOf($fc['cost']), 0) ?></span><span><i class="fsplit__t"></i>Pajak <?= $pf($pctOf($fc['pph']), 0) ?></span><span><i class="fsplit__n"></i>Laba bersih <?= $pf($fc['npm'], 0) ?></span></p>
            <dl class="fl">
              <div><dt>Penjualan bersih (DPP)</dt><dd><?= rupiah($net) ?><small>100%</small></dd></div>
              <div class="is-minus"><dt><?= e($hppName) ?> <em>harga pokok</em></dt><dd>− <?= rupiah($fc['hpp']) ?><small><?= $pf($pctOf($fc['hpp'])) ?></small></dd></div>
              <div class="is-sub"><dt>Laba kotor</dt><dd class="<?= trim($neg($fc['gp'])) ?>"><?= rupiah($fc['gp']) ?><small><?= $pf($fc['gm']) ?></small></dd></div>
              <div class="is-minus"><dt>Biaya lainnya</dt><dd>− <?= rupiah($other) ?><small><?= $pf($pctOf($other)) ?></small></dd></div>
              <div class="is-sub"><dt>Laba sebelum pajak <em>markup <?= $pf($fc['markup']) ?> atas biaya</em></dt><dd class="<?= trim($neg($fc['ebt'])) ?>"><?= rupiah($fc['ebt']) ?><small><?= $pf($fc['ebtm']) ?></small></dd></div>
              <div class="is-minus"><dt><?= e($pphLabel) ?></dt><dd>− <?= rupiah($fc['pph']) ?><small><?= $pf($pctOf($fc['pph'])) ?></small></dd></div>
              <div class="is-total"><dt>Net profit</dt><dd class="<?= $fc['np'] < 0 ? 'neg' : 'pos' ?>"><?= rupiah($fc['np']) ?><small><?= $pf($fc['npm']) ?></small></dd></div>
            </dl>
          </details>

          <!-- Rincian biaya -->
          <details class="fsec" open>
            <summary>Rincian biaya <span class="fsec__n"><?= count($rowsD) ?></span></summary>
            <div class="ftable">
              <div class="ftable__head"><span>Biaya</span><span>Nilai (tanpa PPN)</span><span>PPN masukan</span></div>
              <?php foreach ($rowsD as $row): ?>
                <div class="ftable__row">
                  <span class="ftable__name"><?= e($row['name']) ?><?php if ($row['first']): ?> <em class="ftag">harga pokok</em><?php endif; ?><?php if ($row['f']): ?> <em class="ftag ftag--ok">faktur</em><?php endif; ?><small><?= $pf($pctOf($row['dpp'])) ?> dari penjualan<?= $row['note'] ? ' · ' . e($row['note']) : '' ?></small></span>
                  <span class="r"><?= rupiah($row['dpp']) ?></span>
                  <span class="r muted<?= $row['ppn'] > 0 ? '' : ' is-none' ?>"><?= $row['ppn'] > 0 ? rupiah($row['ppn']) : '–' ?></span>
                </div>
              <?php endforeach; ?>
              <div class="ftable__row ftable__tot"><span>Total</span><span class="r"><?= rupiah($fc['cost']) ?></span><span class="r muted<?= $fc['ppnIn'] > 0 ? '' : ' is-none' ?>"><?= rupiah($fc['ppnIn']) ?></span></div>
            </div>
            <p class="fnote"><?php if ($kind === 'real'): ?>Dari bon di tab Biaya, dikelompokkan per kategori. PPN masukan sesuai angka faktur tiap bon; bon tanpa faktur dihitung penuh sebagai biaya.<?php else: ?><?= $fi['costMode'] === 'in' ? 'Nominal berfaktur diisi sudah termasuk PPN; nilai di atas sudah dipisahkan dari PPN.' : 'Nominal berfaktur diisi belum termasuk PPN.' ?> Biaya tanpa faktur dihitung penuh sebagai biaya.<?php endif; ?></p>
          </details>
        </div>

        <div class="fin__col">
          <!-- PPN & tagihan -->
          <details class="fsec" open>
            <summary>PPN &amp; tagihan ke klien</summary>
            <dl class="fl">
              <div><dt>Total tagihan ke klien <em>termasuk PPN <?= (int)$fi['ppn'] ?>%</em></dt><dd><?= rupiah($fc['total']) ?></dd></div>
              <div><dt>PPN keluaran</dt><dd><?= rupiah($fc['ppnOut']) ?></dd></div>
              <div><dt>PPN masukan (dikreditkan)</dt><dd><?= rupiah($fc['ppnIn']) ?></dd></div>
              <?php if ($fc['pem']): ?>
                <div><dt>PPN disetor klien langsung ke negara <em>klien pemungut</em></dt><dd><?= rupiah($fc['ppnByClient']) ?></dd></div>
              <?php endif; ?>
              <div><dt><?= $fc['pn'] > 0 ? 'PPN kurang bayar (disetor sendiri)' : ($fc['pn'] < 0 ? 'PPN lebih bayar (kompensasi/restitusi)' : 'Status PPN') ?></dt><dd><?= $fc['pn'] == 0 ? 'Nihil' : rupiah(abs($fc['pn'])) ?></dd></div>
              <div class="is-minus"><dt><?= e($whLabel) ?></dt><dd>− <?= rupiah($fc['wh']) ?></dd></div>
              <div class="is-total"><dt>Kas diterima dari klien</dt><dd><?= rupiah($fc['cashIn']) ?></dd></div>
            </dl>
            <?php if (!$fc['kon'] && $fc['wh'] > 0): ?><p class="fnote"><?= e(explode(' ', $whLabel)[0] . ' ' . explode(' ', $whLabel)[1]) ?> adalah kredit pajak: mengurangi kas yang diterima, bukan laba.</p><?php endif; ?>
          </details>

          <!-- Arus kas & modal -->
          <details class="fsec" open>
            <summary>Arus kas &amp; modal</summary>
            <dl class="fl">
              <div><dt>Modal keluar <em>barang &amp; biaya, termasuk PPN masukan</em></dt><dd><?= rupiah($fc['cashOut']) ?></dd></div>
              <div><dt>Uang masuk dari klien</dt><dd><?= rupiah($fc['cashIn']) ?></dd></div>
              <div class="is-minus"><dt>PPN disetor sendiri</dt><dd>− <?= rupiah($fc['setor']) ?></dd></div>
              <div class="is-sub"><dt><?= $fc['saldo'] >= 0 ? 'Sisa uang setelah modal kembali' : 'Modal yang belum kembali' ?></dt><dd class="<?= trim($neg($fc['saldo'])) ?>"><?= rupiah(abs($fc['saldo'])) ?></dd></div>
            </dl>
            <?php if ($fc['ret'] !== null): ?>
              <div class="fret"><div class="fret__bar"><i style="width:<?= round($fc['ret'], 1) ?>%"></i></div><span>Modal kembali dari pembayaran klien: <b><?= $pf($fc['ret'], 0) ?></b><?= $fc['ret'] < 100 && $fc['held'] > 0 ? ' — sisanya tertahan sebagai PPN masukan' : '' ?></span></div>
            <?php endif; ?>
            <?php if ($fc['held'] > 0): ?>
              <h5 class="fsub">PPN masukan tertahan di DJP</h5>
              <dl class="fl">
                <div><dt>Total tertahan</dt><dd><?= rupiah($fc['held']) ?></dd></div>
                <?php if ($fc['restMasa'] > 0): ?><div><dt>Bisa diajukan restitusi tiap masa</dt><dd><?= rupiah($fc['restMasa']) ?></dd></div><?php endif; ?>
                <?php if ($fc['restAkhir'] > 0): ?><div><dt>Dikompensasi / restitusi akhir tahun</dt><dd><?= rupiah($fc['restAkhir']) ?></dd></div><?php endif; ?>
              </dl>
            <?php endif; ?>
            <dl class="fl">
              <div class="is-minus"><dt><?= $fc['pphLeft'] >= 0 ? 'PPh masih harus dibayar' : 'PPh lebih bayar' ?> <em>setelah kredit pajak</em></dt><dd><?= $fc['pphLeft'] >= 0 ? '− ' : '+ ' ?><?= rupiah(abs($fc['pphLeft'])) ?></dd></div>
              <div class="is-total"><dt>Uang bersih akhir <em>setelah semua pajak beres</em></dt><dd class="<?= $fc['fin'] < 0 ? 'neg' : 'pos' ?>"><?= rupiah($fc['fin']) ?></dd></div>
            </dl>
          </details>

          <?php if ($kind === 'plan'): ?>
          <!-- Harga jual minimum -->
          <details class="fsec" open>
            <summary>Harga jual untuk target <?= $pf($target) ?></summary>
            <?php if ($fc['need'] !== null): ?>
              <dl class="fl">
                <div><dt>Nilai kontrak minimum (tanpa PPN)</dt><dd><?= rupiah($fc['need']) ?></dd></div>
                <div><dt>Nilai kontrak minimum (termasuk PPN)</dt><dd><?= rupiah($fc['needIncl']) ?></dd></div>
              </dl>
              <p class="ftarget <?= $gap >= 0 ? 'is-ok' : 'is-low' ?>"><?= icon($gap >= 0 ? 'check-circle' : 'alert', 16) ?>
                <span><?= $gap >= 0 ? 'Nilai kontrak sekarang ' . rupiah($gap) . ' di atas minimum — target margin tercapai.' : 'Nilai kontrak sekarang kurang ' . rupiah(-$gap) . ' dari minimum untuk mencapai target.' ?></span></p>
            <?php else: ?>
              <p class="fnote">Target margin terlalu tinggi untuk dicapai dengan skema pajak ini.</p>
            <?php endif; ?>
          </details>
          <?php endif; ?>
        </div>
      </div>

<?php }; ?>
<?php $badge = fn(string $k) => $k === 'plan'
    ? '<p class="fbadge fbadge--plan">' . icon('calc', 14) . ' Rencana · dari Rencana Margin</p>'
    : '<p class="fbadge fbadge--real">' . icon('check', 14) . ' Real · dari bon di tab Biaya &amp; Buku Kas</p>'; ?>
      <?php if ($showReal): ?>
      <div class="fview fview--tone" role="tablist" aria-label="Tampilan rincian">
        <button type="button" role="tab" class="fview__cmp" data-fin-view="cmp" aria-selected="<?= $finView === 'cmp' ? 'true' : 'false' ?>"><?= icon('chart', 16) ?> Perbandingan</button>
        <button type="button" role="tab" class="fview__plan" data-fin-view="plan" aria-selected="<?= $finView === 'plan' ? 'true' : 'false' ?>"><?= icon('calc', 16) ?> Rencana</button>
        <button type="button" role="tab" class="fview__real" data-fin-view="real" aria-selected="<?= $finView === 'real' ? 'true' : 'false' ?>"><?= icon('receipt', 16) ?> Real</button>
      </div>
      <div data-fin-panel="cmp" <?= $finView === 'cmp' ? '' : 'hidden' ?>><?php require APP_ROOT . '/views/finance_compare.php'; ?></div>
      <?php endif; ?>
      <div data-fin-panel="plan" <?= $finView === 'plan' ? '' : 'hidden' ?>><?= $badge('plan') ?><?php $finPanel($fi, $fc, $planRows, 'plan'); ?></div>
      <?php if ($showReal): ?>
      <div data-fin-panel="real" <?= $finView === 'real' ? '' : 'hidden' ?>><?= $badge('real') ?>
        <p class="fnote fnote--top">Dihitung dari <?= $act['exp']['count'] ?> bon yang sudah dicatat dengan nilai kontrak &amp; skema pajak yang sama dengan rencana. Selama masih ada belanja yang belum dicatat, angka real akan berubah.</p>
        <?php $finPanel($ri, $rc, $realRows, 'real'); ?></div>
      <?php endif; ?>
      <div class="fin__foot">
        <p class="fnote">Perhitungan pajak adalah perkiraan; bukan pengganti pertimbangan konsultan pajak.<?= $admin ? ' Biaya yang benar-benar keluar dicatat di tab Biaya.' : '' ?></p>
        <div class="fin__act">
          <?php if ($admin): ?><a class="btn btn--line btn--sm" href="<?= url('kalkulator.php?proyek=' . $id) ?>" data-mp-open><?= icon('edit', 15) ?> Ubah perhitungan</a><?php endif; ?>
          <a class="link small" href="<?= url('kalkulator.php?proyek=' . $id) ?>">Rencana Margin lengkap →</a>
        </div>
      </div>
    </div>
  </details>
</section>
