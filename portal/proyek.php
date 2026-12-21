<?php
require __DIR__ . '/_boot.php';
$me = require_login();
$admin = $me['role'] === 'admin';

$div = isset(divisions()[$_GET['divisi'] ?? '']) ? $_GET['divisi'] : '';
$status = isset(project_statuses()[$_GET['status'] ?? '']) ? $_GET['status'] : '';
$search = trim((string)($_GET['q'] ?? ''));
/* Tahun: 'aktif' (default) = proyek yang masih berjalan + yang selesai tahun ini; 'semua'; atau tahun tertentu.
   Pilihan terakhir diingat selama sesi. Pencarian tanpa pilihan tahun mencari di semua tahun. */
$curYear = (int)date('Y');
$validYear = fn($v) => in_array($v, ['aktif', 'semua'], true) || preg_match('/^\d{4}$/', (string)$v);
if (isset($_GET['tahun']) && $validYear($_GET['tahun'])) {
    $year = (string)$_GET['tahun'];
    $_SESSION['proyek_tahun'] = $year;
} elseif ($search !== '') {
    $year = 'semua';
} else {
    $year = $validYear($_SESSION['proyek_tahun'] ?? '') ? $_SESSION['proyek_tahun'] : 'aktif';
}
const ACTIVE_STATUSES = "'berjalan','persiapan','peluang','tertunda'";
$yearExpr = 'YEAR(COALESCE(p.end_date, p.start_date, p.created_at))';

$where = [];
$params = [];
$join = '';
if (!$admin) {
    $join = ' JOIN project_investors pi ON pi.project_id = p.id AND pi.user_id = ?';
    $params[] = $me['id'];
}
if ($div) { $where[] = 'p.division = ?'; $params[] = $div; }
if ($status) { $where[] = 'p.status = ?'; $params[] = $status; }
if ($year === 'aktif') { $where[] = "(p.status IN (" . ACTIVE_STATUSES . ") OR $yearExpr = ?)"; $params[] = $curYear; }
elseif ($year !== 'semua') { $where[] = "$yearExpr = ?"; $params[] = (int)$year; }
if ($search !== '') {
    $where[] = '(p.name LIKE ? OR p.client LIKE ? OR p.code LIKE ? OR p.contract_number LIKE ?)';
    array_push($params, "%$search%", "%$search%", "%$search%", "%$search%");
}
$projects = q_all('SELECT p.*, c.net_margin, c.net_profit, (SELECT COUNT(*) FROM project_documents d WHERE d.project_id = p.id' . ($admin ? '' : ' AND d.visible_to_investor = 1') . ') docs
                   FROM projects p LEFT JOIN project_calculations c ON c.project_id = p.id' . $join . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . '
                   ORDER BY FIELD(p.status, \'berjalan\', \'persiapan\', \'peluang\', \'tertunda\', \'selesai\', \'batal\'), COALESCE(p.start_date, p.created_at) DESC', $params);
// Jumlah per pilihan tahun (mengikuti filter divisi & hak akses)
$cw = []; $cp = [];
if (!$admin) $cp[] = $me['id'];
if ($div) { $cw[] = 'p.division = ?'; $cp[] = $div; }
$yrRows = q_all("SELECT $yearExpr y, p.status IN (" . ACTIVE_STATUSES . ") act, COUNT(*) n FROM projects p" . $join . ($cw ? ' WHERE ' . implode(' AND ', $cw) : '') . ' GROUP BY y, act', $cp);
$yearCounts = []; $countAktif = 0; $countAll = 0;
foreach ($yrRows as $r) {
    $yearCounts[(int)$r['y']] = ($yearCounts[(int)$r['y']] ?? 0) + (int)$r['n'];
    $countAll += (int)$r['n'];
    if ($r['act'] || (int)$r['y'] === $curYear) $countAktif += (int)$r['n'];
}
krsort($yearCounts);
unset($yearCounts[$curYear]); // tahun berjalan sudah tercakup di "Aktif & tahun ini" 
// Nilai kontrak hanya dari proyek yang sudah jadi; peluang dihitung terpisah sebagai pipeline
$isDeal = fn($p) => !in_array($p['status'], ['peluang', 'batal'], true) && empty($p['is_history']);
$sum = array_sum(array_map(fn($p) => (float)$p['contract_value'], array_filter($projects, $isDeal)));
$pipe = array_filter($projects, fn($p) => $p['status'] === 'peluang');
$pipeSum = array_sum(array_map(fn($p) => (float)$p['contract_value'], $pipe));

$qs = fn(array $over) => '?' . http_build_query(array_filter(array_merge(['divisi' => $div, 'status' => $status, 'q' => $search, 'tahun' => $year], $over)));

$pageTitle = 'Proyek';
$active = 'proyek';
require APP_ROOT . '/views/app_header.php';
?>
<div class="tabs">
  <a href="<?= e($qs(['divisi' => ''])) ?>" class="<?= !$div ? 'is-on' : '' ?>">Semua</a>
  <?php foreach (divisions() as $slug => $d): ?>
    <a href="<?= e($qs(['divisi' => $slug])) ?>" class="<?= $div === $slug ? 'is-on' : '' ?>" style="--dc:<?= e($d['color']) ?>"><span class="dot"></span><?= e($d['name']) ?></a>
  <?php endforeach; ?>
</div>

<nav class="ychips" aria-label="Pilih tahun">
  <a href="<?= e($qs(['tahun' => 'aktif'])) ?>" class="<?= $year === 'aktif' ? 'is-on' : '' ?>">Aktif &amp; <?= $curYear ?> <span><?= $countAktif ?></span></a>
  <?php foreach ($yearCounts as $y => $n): ?><a href="<?= e($qs(['tahun' => (string)$y])) ?>" class="<?= $year === (string)$y ? 'is-on' : '' ?>"><?= $y ?> <span><?= $n ?></span></a><?php endforeach; ?>
  <a href="<?= e($qs(['tahun' => 'semua'])) ?>" class="<?= $year === 'semua' ? 'is-on' : '' ?>">Semua <span><?= $countAll ?></span></a>
</nav>

<div class="toolbar">
  <form class="search" method="get">
    <?= icon('search', 18) ?>
    <input name="q" placeholder="Cari nama proyek, klien, nomor kontrak…" value="<?= e($search) ?>">
    <?php foreach (['divisi' => $div, 'status' => $status, 'tahun' => $year] as $k => $v) if ($v) echo '<input type="hidden" name="' . $k . '" value="' . e($v) . '">'; ?>
  </form>
  <select class="select" data-nav>
    <option value="<?= e($qs(['status' => ''])) ?>">Semua status</option>
    <?php foreach (project_statuses() as $k => $v): ?><option value="<?= e($qs(['status' => $k])) ?>" <?= $status === $k ? 'selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?>
  </select>
  <?php if ($admin): ?><a class="btn btn--primary fab-m" href="<?= url('proyek-form.php' . ($div ? '?divisi=' . $div : '')) ?>" aria-label="Proyek baru"><?= icon('plus', 18) ?> <span>Proyek Baru</span></a><?php endif; ?>
</div>

<?php if ($projects): ?>
<p class="lsum"><b><?= count($projects) ?> proyek</b><?php if ($sum > 0): ?> · nilai kontrak <?= rupiah($sum, true) ?><?php endif; ?><?php if ($pipe): ?> · <?= count($pipe) ?> peluang<?= $pipeSum > 0 ? ' (' . rupiah($pipeSum, true) . ')' : '' ?><?php endif; ?></p>

<!-- Tampilan kartu (HP) -->
<ul class="pcards">
  <?php foreach ($projects as $p): $d = divisions()[$p['division']]; $per = periode($p['start_date'], $p['end_date']); ?>
    <li>
      <a class="pcard" href="<?= url('proyek-detail.php?id=' . $p['id']) ?>" style="--dc:<?= e($d['color']) ?>">
        <span class="pcard__top">
          <span class="divmark"><?= icon($d['icon'], 17) ?></span>
          <span class="pcard__name">
            <b><?= e($p['name']) ?></b>
            <small><?= e($p['client'] ?: $d['name']) ?><?= $p['code'] ? ' · ' . e($p['code']) : '' ?></small>
          </span>
          <span class="pcard__go" aria-hidden="true">›</span>
        </span>
        <span class="pcard__state">
          <?php if (!empty($p['is_history'])): ?><span class="tag tag--hist"><?= icon('award', 12) ?> Riwayat</span><?php else: ?><span class="status status--<?= e($p['status']) ?>"><?= e(project_statuses()[$p['status']]) ?></span><?php endif; ?>
          <?php if ($p['status'] === 'berjalan'): ?><span class="pcard__prog"><span class="bar bar--sm"><i style="width:<?= (int)$p['progress'] ?>%"></i></span><b><?= (int)$p['progress'] ?>%</b></span><?php endif; ?>
          <?php if ($admin && $p['is_public']): ?><span class="tag tag--blue"><?= icon('globe', 12) ?> Publik</span><?php endif; ?>
          <?php if ($per): ?><small class="pcard__per"><?= e($per) ?></small><?php endif; ?>
        </span>
        <span class="pcard__stats">
          <span><small>Nilai kontrak</small><b><?= $p['contract_value'] ? rupiah($p['contract_value'], true) : '–' ?></b></span>
          <span><small>Net margin</small><?php if ($p['net_margin'] !== null): ?><b class="<?= $p['net_profit'] < 0 ? 'neg' : 'pos' ?>"><?= number_format((float)$p['net_margin'], 1, ',', '.') ?>%</b><?php else: ?><b class="muted">–</b><?php endif; ?></span>
          <span><small>Dokumen</small><b><?= (int)$p['docs'] ?></b></span>
        </span>
      </a>
    </li>
  <?php endforeach; ?>
</ul>
<?php endif; ?>

<section class="card card--flush <?= $projects ? 'ptable' : '' ?>">
  <?php if ($projects): ?>
    <div class="tablewrap">
      <table class="table table--click">
        <thead><tr><th>Proyek</th><th>Klien</th><th>Periode</th><th>Status</th><th class="r">Nilai Kontrak</th><th class="r">Net Margin</th><th class="c">Dok.</th></tr></thead>
        <tbody>
        <?php foreach ($projects as $p): $d = divisions()[$p['division']]; ?>
          <tr data-href="<?= url('proyek-detail.php?id=' . $p['id']) ?>">
            <td>
              <div class="doc">
                <span class="divmark" style="--dc:<?= e($d['color']) ?>"><?= icon($d['icon'], 17) ?></span>
                <div><a href="<?= url('proyek-detail.php?id=' . $p['id']) ?>"><b><?= e($p['name']) ?></b></a>
                  <small><?= e($p['code'] ?: $d['name']) ?><?php if ($admin && $p['is_public']): ?> · <span class="tag tag--blue">Publik</span><?php endif; ?></small></div>
              </div>
            </td>
            <td class="small"><?= e($p['client'] ?: '–') ?></td>
            <td class="nowrap small"><?= tgl($p['start_date']) ?><br><span class="muted">s.d. <?= tgl($p['end_date']) ?></span></td>
            <td><?php if (!empty($p['is_history'])): ?><span class="tag tag--hist"><?= icon('award', 12) ?> Riwayat</span><?php else: ?><span class="status status--<?= e($p['status']) ?>"><?= e(project_statuses()[$p['status']]) ?></span><?php endif; ?>
              <?php if ($p['status'] === 'berjalan'): ?><div class="bar bar--sm"><i style="width:<?= (int)$p['progress'] ?>%"></i></div><?php endif; ?></td>
            <td class="r nowrap"><b><?= rupiah($p['contract_value']) ?></b></td>
            <td class="r nowrap"><?php if ($p['net_margin'] !== null): ?><span class="mpill <?= $p['net_profit'] < 0 ? 'mpill--neg' : '' ?>" title="Net profit <?= e(rupiah($p['net_profit'])) ?>"><?= number_format((float)$p['net_margin'], 1, ',', '.') ?>%</span><?php else: ?><a class="mpill mpill--none" href="<?= url('kalkulator.php?proyek=' . $p['id']) ?>">Hitung</a><?php endif; ?></td>
            <td class="c"><span class="count"><?= (int)$p['docs'] ?></span></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><td colspan="4"><?= count($projects) ?> proyek</td><td class="r nowrap"><b><?= rupiah($sum) ?></b></td><td></td><td></td></tr></tfoot>
      </table>
    </div>
  <?php else: ?>
    <div class="empty"><?= icon('folder', 32) ?><p><?= $year === 'aktif' && !$div && !$status && $search === '' ? 'Tidak ada proyek yang sedang berjalan atau tercatat di tahun ' . $curYear . '. Pilih tahun lain di atas.' : (($div || $status || $search || $year !== 'semua') ? 'Tidak ada proyek yang cocok dengan filter.' : ($admin ? 'Belum ada proyek. Klik "Proyek Baru" untuk menambahkan.' : 'Belum ada proyek yang dibagikan kepada Anda.')) ?></p></div>
  <?php endif; ?>
</section>

<?php require APP_ROOT . '/views/app_footer.php'; ?>
