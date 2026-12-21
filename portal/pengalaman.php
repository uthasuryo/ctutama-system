<?php
/** Daftar Pengalaman Perusahaan — tabel siap cetak/PDF untuk lampiran tender & penawaran (admin). */
require __DIR__ . '/_boot.php';
$me = require_admin();

$div = isset(divisions()[$_GET['divisi'] ?? '']) ? $_GET['divisi'] : '';
$year = preg_match('/^\d{4}$/', (string)($_GET['tahun'] ?? '')) ? (int)$_GET['tahun'] : 0;
$yearExpr = 'YEAR(COALESCE(end_date, start_date, created_at))';

// Pengalaman = proyek riwayat + proyek yang sudah selesai
$where = ["status = 'selesai'"];
$params = [];
if ($div) { $where[] = 'division = ?'; $params[] = $div; }
if ($year) { $where[] = "$yearExpr = ?"; $params[] = $year; }
$rows = q_all("SELECT id, name, client, division, location, contract_number, contract_value, start_date, end_date, is_history, $yearExpr y
               FROM projects WHERE " . implode(' AND ', $where) . " ORDER BY y DESC, COALESCE(end_date, start_date) DESC, name", $params);
$years = q_all("SELECT DISTINCT $yearExpr y FROM projects WHERE status = 'selesai' ORDER BY y DESC");
$total = array_sum(array_map(fn($r) => (float)$r['contract_value'], $rows));
$qs = fn(array $over) => '?' . http_build_query(array_filter(array_merge(['divisi' => $div, 'tahun' => $year ?: ''], $over)));
$co = config('company', []);

$pageTitle = 'Daftar Pengalaman';
$active = 'pengalaman';
require APP_ROOT . '/views/app_header.php';
?>
<div class="pagehead noprint">
  <div>
    <h2>Daftar pengalaman perusahaan</h2>
    <p class="muted">Proyek yang sudah selesai, termasuk riwayat pengalaman. Cetak atau simpan sebagai PDF untuk lampiran tender dan penawaran.</p>
  </div>
  <div class="pagehead__act">
    <a class="btn btn--line" href="<?= url('proyek-form.php?riwayat=1') ?>"><?= icon('plus', 17) ?> Tambah riwayat</a>
    <button type="button" class="btn btn--primary" data-print><?= icon('download', 17) ?> Cetak / PDF</button>
  </div>
</div>

<div class="toolbar noprint">
  <select class="select" data-nav aria-label="Divisi">
    <option value="<?= e($qs(['divisi' => ''])) ?>">Semua divisi</option>
    <?php foreach (divisions() as $k => $d): ?><option value="<?= e($qs(['divisi' => $k])) ?>" <?= $div === $k ? 'selected' : '' ?>><?= e($d['name']) ?></option><?php endforeach; ?>
  </select>
  <select class="select" data-nav aria-label="Tahun">
    <option value="<?= e($qs(['tahun' => ''])) ?>">Semua tahun</option>
    <?php foreach ($years as $y): ?><option value="<?= e($qs(['tahun' => $y['y']])) ?>" <?= $year == $y['y'] ? 'selected' : '' ?>><?= e($y['y']) ?></option><?php endforeach; ?>
  </select>
</div>

<article class="card xpdoc">
  <header class="xpdoc__head">
    <img src="<?= asset('img/logo-mark.svg') ?>" alt="" width="40" height="45">
    <div>
      <b><?= e($co['legal_name'] ?? 'PT Candaka Tiga Utama') ?></b>
      <small><?= e(trim(($co['address'] ?? '') . ', ' . ($co['city'] ?? ''), ', ')) ?></small>
    </div>
  </header>
  <h3 class="xpdoc__title">Daftar Pengalaman Perusahaan</h3>
  <p class="xpdoc__sub"><?= $div ? 'Bidang ' . e(divisions()[$div]['name']) : 'Semua bidang' ?> · <?= $year ? 'Tahun ' . $year : 'Semua tahun' ?></p>

  <?php if ($rows): ?>
  <div class="xptable-wrap">
  <table class="xptable">
    <thead><tr><th>No</th><th>Nama paket pekerjaan</th><th>Pemberi kerja</th><th>Lokasi</th><th>No. kontrak</th><th class="num">Nilai kontrak (Rp)</th><th>Tahun / periode</th></tr></thead>
    <tbody>
      <?php foreach ($rows as $n => $r): $per = periode($r['start_date'], $r['end_date']); ?>
      <tr>
        <td data-l="No"><?= $n + 1 ?></td>
        <td data-l="Paket"><a class="link noprint-link" href="<?= url('proyek-detail.php?id=' . (int)$r['id']) ?>"><?= e($r['name']) ?></a><small class="xptable__div"><?= e(divisions()[$r['division']]['name']) ?></small></td>
        <td data-l="Pemberi kerja"><?= e($r['client'] ?: '–') ?></td>
        <td data-l="Lokasi"><?= e($r['location'] ?: '–') ?></td>
        <td data-l="No. kontrak"><?= e($r['contract_number'] ?: '–') ?></td>
        <td data-l="Nilai" class="num"><?= (float)$r['contract_value'] > 0 ? number_format((float)$r['contract_value'], 0, ',', '.') : '–' ?></td>
        <td data-l="Periode"><?= e($per ?: (string)$r['y']) ?></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
    <tfoot><tr><td colspan="5"><?= count($rows) ?> paket pekerjaan</td><td class="num"><?= $total > 0 ? number_format($total, 0, ',', '.') : '–' ?></td><td></td></tr></tfoot>
  </table>
  </div>
  <footer class="xpdoc__foot">
    <span><?= e(($co['city'] ?? '') ? explode(',', $co['city'])[0] : '') ?>, <?= e(tgl(date('Y-m-d'))) ?></span>
    <span class="xpdoc__sign"><?= e($co['legal_name'] ?? 'PT Candaka Tiga Utama') ?><br><br><br><br>(..................................)</span>
  </footer>
  <?php else: ?>
    <div class="empty"><?= icon('award', 32) ?><p>Belum ada proyek selesai<?= $div || $year ? ' untuk filter ini' : '' ?>. Tambahkan proyek lama lewat <a class="link" href="<?= url('proyek-form.php?riwayat=1') ?>">Tambah riwayat</a>.</p></div>
  <?php endif; ?>
</article>
<?php require APP_ROOT . '/views/app_footer.php'; ?>
