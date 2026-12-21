<?php
/**
 * Panel "Ubah perhitungan" di halaman proyek (admin).
 * Terbuka di atas halaman: panel bawah di HP, panel samping di desktop.
 * Butuh: $p (proyek), $id, $calc (perhitungan tersimpan atau null).
 */
$mpInputs = $calc ? margin_normalize(json_decode((string)$calc['inputs'], true) ?: []) : margin_defaults($p);
$mpInputs['name'] = $p['name'];
$seg = function (string $name, array $opts, string $label) {
    $h = '<div class="mseg" role="radiogroup" aria-label="' . e($label) . '" data-field="' . e($name) . '">';
    foreach ($opts as $v => $t) {
        $h .= '<button type="button" role="radio" aria-checked="false" data-v="' . e((string)$v) . '">' . $t . '</button>';
    }
    return $h . '</div>';
};
?>
<div class="mp" id="marginPanel" hidden>
  <div class="mp__scrim" data-mp-close></div>
  <section class="mp__sheet" role="dialog" aria-modal="true" aria-labelledby="mpTitle">
    <header class="mp__head" id="mpHead">
      <span class="mp__grip" aria-hidden="true"></span>
      <div class="mp__title"><small><?= $calc ? 'Ubah perhitungan margin' : 'Hitung margin' ?></small><h3 id="mpTitle"><?= e($p['name']) ?></h3></div>
      <button type="button" class="mp__x" data-mp-close aria-label="Tutup"><?= icon('x', 20) ?></button>
    </header>

    <div class="mp__body" id="mpBody">
      <!-- 1. Penjualan -->
      <section class="mp__sec">
        <h4><span class="stepn">1</span> Penjualan ke klien</h4>
        <label class="f"><span>Nilai kontrak (Rp)</span><input id="mpJual" class="mp__money" inputmode="numeric" autocomplete="off"></label>
        <?= $seg('jualMode', ['ex' => 'Belum termasuk PPN', 'in' => 'Sudah termasuk PPN'], 'Nilai kontrak') ?>
        <div class="f"><span>Jenis proyek</span><?= $seg('jenis', ['b' => 'Barang', 'j' => 'Jasa / IT', 'k' => 'Konstruksi'], 'Jenis proyek') ?></div>
        <p class="mp__hint" id="mpJenisHint"></p>
      </section>

      <!-- 2. Biaya -->
      <section class="mp__sec">
        <div class="mp__sechead"><h4><span class="stepn">2</span> Biaya proyek</h4><span class="mp__sum" id="mpCostSum"></span></div>
        <div class="mp__rows" id="mpRows"></div>
        <button type="button" class="btn btn--line btn--sm btn--block" id="mpAdd"><?= icon('plus', 16) ?> Tambah biaya</button>
        <div class="f mp__costmode"><span>Nominal biaya yang berfaktur</span><?= $seg('costMode', ['ex' => 'Belum termasuk PPN', 'in' => 'Sudah termasuk PPN'], 'Nominal biaya berfaktur') ?></div>
        <p class="mp__hint">Nyalakan <b>Faktur PPN</b> bila vendor PKP dan faktur pajaknya sah, agar PPN masukan bisa dikreditkan. Tanpa faktur, PPN dianggap biaya. Baris pertama dihitung sebagai harga pokok.</p>
      </section>

      <!-- 3. Pajak -->
      <section class="mp__sec">
        <h4><span class="stepn">3</span> Pajak</h4>
        <div class="f"><span>Tarif PPN</span><?= $seg('ppn', ['11' => '11%', '12' => '12% <small>barang mewah</small>'], 'Tarif PPN') ?></div>
        <div class="f"><span>Siapa yang menyetor PPN?</span><?= $seg('pem', ['0' => 'Kami sendiri', '1' => 'Klien pemungut <small>BUMN / instansi</small>'], 'Penyetor PPN') ?></div>
        <div class="mp__grid" data-show="nonk">
          <label class="f"><span id="mpWhLabel">PPh 22 dipungut klien (%)</span><input id="mpWh" type="number" step="0.1" min="0" inputmode="decimal"></label>
          <label class="f"><span id="mpRateLabel">Tarif PPh Badan (%)</span><input id="mpRate" type="number" step="0.1" min="0" inputmode="decimal"></label>
        </div>
        <div class="f" data-show="nonk"><span>Skema PPh</span><?= $seg('scheme', ['badan' => 'PPh Badan <small>atas laba</small>', 'final' => 'PPh Final 0,5% <small>UMKM</small>'], 'Skema PPh') ?></div>
        <label class="f" data-show="k"><span>Tarif PPh final konstruksi</span>
          <select id="mpKRate" class="select"><?php foreach (MARGIN_K_RATES as $k => $v): ?><option value="<?= e((string)$k) ?>"><?= e($v) ?></option><?php endforeach; ?></select></label>
        <p class="mp__hint" id="mpTaxHint"></p>
      </section>

      <details class="mp__sec mp__more">
        <summary>Target margin &amp; tahun pajak</summary>
        <div class="mp__grid">
          <label class="f"><span>Target net margin (%)</span><input id="mpTarget" type="number" step="0.5" min="0" inputmode="decimal"></label>
          <label class="f"><span>Tahun pajak</span><input id="mpYear" type="number" min="2000" max="2100" inputmode="numeric"></label>
        </div>
      </details>

      <!-- Ringkasan hasil -->
      <section class="mp__sec mp__sum2">
        <h4>Ringkasan</h4>
        <dl class="mp__res">
          <div><dt>Penjualan bersih (DPP)</dt><dd id="mpRNet"></dd></div>
          <div><dt>Total biaya</dt><dd id="mpRCost"></dd></div>
          <div><dt>Laba sebelum pajak</dt><dd id="mpREbt"></dd></div>
          <div><dt id="mpRPphL">PPh</dt><dd id="mpRPph"></dd></div>
          <div><dt>PPN</dt><dd id="mpRPpn"></dd></div>
          <div><dt>Modal keluar (termasuk PPN masukan)</dt><dd id="mpRCash"></dd></div>
        </dl>
        <a class="link small" href="<?= url('kalkulator.php?proyek=' . $id) ?>" id="mpFull">Buka kalkulator lengkap (arus kas, PPN tertahan, harga jual minimum) →</a>
      </section>
    </div>

    <footer class="mp__foot" id="mpFoot">
      <div class="mp__out">
        <small>Net profit</small>
        <b id="mpNp">–</b>
        <span id="mpMeta"></span>
      </div>
      <button type="button" class="btn btn--primary" id="mpSave"><?= icon('check', 18) ?> <span>Simpan</span></button>
      <div class="mp__confirm" id="mpConfirm" hidden>
        <span>Buang perubahan yang belum disimpan?</span>
        <div><button type="button" class="btn btn--line btn--sm" id="mpKeep">Lanjut edit</button><button type="button" class="btn btn--danger btn--sm" id="mpDiscard">Buang</button></div>
      </div>
    </footer>
  </section>
</div>
<div class="toast" id="toast" role="status" aria-live="polite" hidden></div>
<script type="application/json" id="mpData"><?= json_encode([
    'inputs'   => $mpInputs,
    'defaults' => ['b' => margin_default_rows('b'), 'k' => margin_default_rows('k'), 'j' => margin_default_rows('j')],
    'saved'    => $calc ? ['np' => (float)$calc['net_profit'], 'npm' => $calc['net_margin'] !== null ? (float)$calc['net_margin'] : null] : null,
    'project'  => $id,
    'url'      => url('kalkulator.php'),
    'csrf'     => csrf_token(),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
<script src="<?= asset('js/margin-calc.js') ?>" defer></script>
<script src="<?= asset('js/margin-panel.js') ?>" defer></script>
