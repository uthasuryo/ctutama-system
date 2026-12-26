<?php
/** Buku kas: semua uang masuk & keluar per tahun (admin + staf keuangan). */
require __DIR__ . '/_boot.php';
$me = require_login();
if (!can_use_cash()) redirect('index.php');
$admin = $me['role'] === 'admin';
cash_trash_autopurge();

$years = cash_years();
$year = in_array((int)($_GET['tahun'] ?? 0), $years, true) ? (int)$_GET['tahun'] : (in_array((int)date('Y'), $years, true) ? (int)date('Y') : $years[0]);
$month = (int)($_GET['bulan'] ?? 0);
if ($month < 0 || $month > 12) $month = 0;
$tab = in_array($_GET['tab'] ?? '', ['sampah', 'atur'], true) ? $_GET['tab'] : 'kas';
if ($tab === 'atur' && !$admin) $tab = 'kas';
$fJenis = in_array($_GET['jenis'] ?? '', ['in', 'out'], true) ? $_GET['jenis'] : '';
$fKat = mb_substr(trim((string)($_GET['kat'] ?? '')), 0, 60);
$fProj = (int)($_GET['proyek'] ?? 0);
$fDana = isset(cash_funds()[$_GET['dana'] ?? '']) ? $_GET['dana'] : '';
$fQ = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80);
$qs = function (array $over = []) use ($year, $month, $fJenis, $fKat, $fProj, $fDana, $fQ, $tab): string {
    $p = array_merge(['tahun' => $year, 'bulan' => $month ?: '', 'jenis' => $fJenis, 'kat' => $fKat, 'proyek' => $fProj ?: '', 'dana' => $fDana, 'q' => $fQ, 'tab' => $tab === 'kas' ? '' : $tab], $over);
    return 'keuangan.php?' . http_build_query(array_filter($p, fn($v) => $v !== '' && $v !== null && $v !== 0));
};
$self = $qs();
$bulan = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
$bulanPanjang = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
$typeLabel = ['in' => 'Uang masuk', 'out' => 'Keluar lainnya', 'proyek' => 'Biaya proyek', 'ops' => 'Biaya kantor'];

/** Ambil satu baris (tx-12 / exp-34) yang boleh diubah pengguna ini. */
$loadRow = function (string $ref): ?array {
    if (!preg_match('/^(tx|exp)-(\d+)$/', $ref, $m)) return null;
    $row = $m[1] === 'tx' ? q_one('SELECT * FROM cash_tx WHERE id = ?', [(int)$m[2]]) : q_one('SELECT * FROM expenses WHERE id = ?', [(int)$m[2]]);
    if (!$row || !cash_can_edit($row)) return null;
    $row['_kind'] = $m[1] === 'tx' ? 'tx' : 'expense';
    $row['_type'] = $m[1] === 'tx' ? $row['direction'] : ($row['project_id'] ? 'proyek' : 'ops');
    return $row;
};

/* ======================= Aksi ======================= */
if (is_post()) {
    csrf_check();
    $action = (string)input('action', '');

    if ($action === 'save') {
        $existing = input('ref') ? $loadRow((string)input('ref')) : null;
        if (input('ref') && !$existing) { flash('error', 'Transaksi tidak ditemukan atau bukan milik Anda.'); redirect($self); }
        $type = $existing ? $existing['_type'] : (input('dir') === 'in' ? 'in' : (in_array(input('otype'), ['proyek', 'ops', 'out'], true) ? (string)input('otype') : ''));
        $date = (string)input('tx_date', '');
        $amount = parse_rupiah(input('amount'));
        $projectId = (int)input('project_id') ?: null;
        $fund = isset(cash_funds()[(string)input('fund', '')]) ? (string)input('fund') : null;
        $category = (string)input('cat_' . $type, '');
        $errors = [];
        if (!$type) $errors[] = 'Pilih jenis transaksi.';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) $errors[] = 'Tanggal tidak valid.';
        elseif ((int)substr($date, 0, 4) < cash_start_year()) $errors[] = 'Buku kas dimulai tahun ' . cash_start_year() . '. Transaksi sebelum itu sudah tercakup di saldo awal.';
        if ($projectId && !q_val('SELECT COUNT(*) FROM projects WHERE id = ?', [$projectId])) $projectId = null;
        if ($type === 'proyek' && !$projectId) $errors[] = 'Pilih proyeknya.';

        if (!$errors && in_array($type, ['proyek', 'ops'], true)) {
            // Biaya disimpan di tabel expenses agar tetap muncul di tab Biaya proyek & halaman Biaya Kantor
            $_POST['expense_date'] = $date;
            $_POST['category'] = $category;
            $_POST['vendor'] = (string)input('party', '');
            $_POST['fund'] = (string)$fund;
            $exRow = $existing ? q_one('SELECT * FROM expenses WHERE id = ?', [$existing['id']]) : null;
            [$eid, $errors] = save_expense_from_post($type === 'proyek' ? $projectId : null, $exRow);
            if (!$errors && $type === 'proyek' && $exRow && (int)$exRow['project_id'] !== $projectId) {
                q('UPDATE expenses SET project_id = ? WHERE id = ?', [$projectId, $eid]);
            }
        } elseif (!$errors) {
            if (!in_array($category, cash_categories($type), true)) $errors[] = 'Pilih kategori.';
            if (!$amount || $amount <= 0) $errors[] = 'Isi nominalnya.';
            $file = null;
            $up = request_files('receipt')[0] ?? null;
            if (!$errors && $up) {
                [$file, $err] = store_upload($up, config('storage_path'), 'kas/' . substr($date, 0, 4), EXPENSE_FILE_TYPES);
                if ($err) $errors[] = 'Bukti: ' . $err;
                elseif ($file) optimize_stored_upload($file, 'bon');
            }
            if (!$errors) {
                $data = [
                    'tx_date' => $date, 'direction' => $type, 'category' => $category,
                    'party' => mb_substr(trim((string)input('party', '')), 0, 150) ?: null,
                    'description' => mb_substr(trim((string)input('description', '')), 0, 255) ?: null,
                    'amount' => $amount, 'project_id' => $projectId, 'fund' => $fund,
                ];
                if ($existing) {
                    $sets = array_map(fn($k) => "$k=?", array_keys($data));
                    $params = array_values($data);
                    if ($file) { array_push($sets, 'file_path=?', 'original_name=?', 'mime_type=?', 'file_size=?'); array_push($params, $file['path'], $file['original'], $file['mime'], $file['size']); }
                    elseif (input('remove_receipt')) array_push($sets, 'file_path=NULL', 'original_name=NULL', 'mime_type=NULL', 'file_size=NULL');
                    $params[] = $existing['id'];
                    q('UPDATE cash_tx SET ' . implode(', ', $sets) . ' WHERE id = ?', $params);
                    if (($file || input('remove_receipt')) && $existing['file_path']) { delete_stored($existing['file_path']); delete_thumb($existing['file_path']); }
                } else {
                    q('INSERT INTO cash_tx (' . implode(', ', array_keys($data)) . ', file_path, original_name, mime_type, file_size, created_by) VALUES (' . implode(',', array_fill(0, count($data) + 5, '?')) . ')',
                        [...array_values($data), $file['path'] ?? null, $file['original'] ?? null, $file['mime'] ?? null, $file['size'] ?? null, $me['id']]);
                }
            } elseif ($file) {
                delete_stored($file['path']);
            }
        }

        if ($errors) {
            flash('error', implode(' ', $errors));
            keep_old($_POST);
            redirect($qs(['tab' => '']) . ($existing ? '&edit=' . (string)input('ref') : '&baru=1') . '#catat');
        }
        $label = cash_label(['category' => $category, 'amount' => $amount, 'description' => input('description')], $type);
        log_activity($existing ? 'ubah_kas' : 'catat_kas', $label);
        flash('success', ($existing ? 'Transaksi diperbarui: ' : 'Tercatat: ') . $typeLabel[$type] . ' ' . rupiah($amount) . '.');
        $y = (int)substr($date, 0, 4);
        redirect($qs(['tahun' => $y, 'bulan' => $month ? (int)substr($date, 5, 2) : '', 'tab' => '']) . (input('again') ? '&baru=1#catat' : ''));
    }

    if ($action === 'delete') {
        $row = $loadRow((string)input('ref'));
        if ($row) {
            $label = cash_label($row, $row['_type']);
            unset($row['_kind'], $row['_type']);
            cash_trash_put(str_starts_with((string)input('ref'), 'tx-') ? 'tx' : 'expense', $row, $label);
            log_activity('hapus_kas', $label);
            flash('success', 'Transaksi ' . rupiah((float)$row['amount']) . ' dipindah ke Tempat sampah. Bisa dipulihkan dalam ' . CASH_TRASH_DAYS . ' hari.');
        }
        redirect($self);
    }

    if (in_array($action, ['restore', 'purge'], true)) {
        $t = q_one('SELECT * FROM cash_trash WHERE id = ?', [(int)input('trash_id')]);
        $mine = $t && ($admin || (int)$t['owner_id'] === (int)$me['id']);
        if ($t && $action === 'restore' && $mine) {
            $err = cash_trash_restore($t);
            if ($err) flash('error', $err);
            else { log_activity('pulihkan_kas', (string)$t['label']); flash('success', 'Transaksi dipulihkan.'); }
        }
        if ($t && $action === 'purge' && $admin) {
            cash_trash_purge($t);
            log_activity('hapus_permanen_kas', (string)$t['label']);
            flash('success', 'Dihapus permanen.');
        }
        redirect($qs(['tab' => 'sampah']));
    }

    if ($action === 'purge_all' && $admin) {
        $n = 0;
        foreach (q_all('SELECT * FROM cash_trash') as $t) { cash_trash_purge($t); $n++; }
        log_activity('kosongkan_sampah_kas', $n . ' item');
        flash('success', 'Tempat sampah dikosongkan (' . $n . ' item).');
        redirect($qs(['tab' => 'sampah']));
    }

    if ($action === 'settings' && $admin) {
        $start = (int)input('start_year');
        if ($start >= 2020 && $start <= (int)date('Y') + 1) setting_set('kas_mulai', $start);
        $names = [];
        foreach (CASH_FUNDS as $k => $def) $names[$k] = mb_substr(trim((string)input('fund_' . $k, '')), 0, 40);
        setting_set('kas_dana', $names);
        foreach (['in', 'out'] as $d) {
            $lines = array_values(array_unique(array_filter(array_map(fn($l) => mb_substr(trim($l), 0, 60), preg_split('/\R/', (string)input('cats_' . $d, ''))), 'strlen')));
            setting_set('kas_kat_' . $d, array_slice($lines, 0, 30));
        }
        foreach ((array)($_POST['opening'] ?? []) as $y => $val) {
            $y = (int)$y;
            if ($y < 2000 || $y > 2100) continue;
            $val = trim((string)$val);
            $isStart = $y === cash_start_year() || $y === $start;
            if ($val === '' && !$isStart) { q('DELETE FROM cash_opening WHERE year = ?', [$y]); continue; }
            $amt = parse_rupiah($val) ?? 0;
            if (str_starts_with($val, '-')) $amt = -abs($amt);
            q('INSERT INTO cash_opening (year, amount, note, updated_by) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE amount = VALUES(amount), note = VALUES(note), updated_by = VALUES(updated_by)',
                [$y, $amt, mb_substr(trim((string)($_POST['opening_note'][$y] ?? '')), 0, 255) ?: null, $me['id']]);
        }
        log_activity('atur_kas', 'Pengaturan buku kas');
        flash('success', 'Pengaturan buku kas disimpan.');
        redirect($qs(['tab' => 'atur']));
    }
    redirect($self);
}

/* ======================= Data ======================= */
$opening = cash_opening($year);
$all = cash_rows($year . '-01-01', $year . '-12-31');
$bal = $opening['amount'];
$perMonth = array_fill(1, 12, ['in' => 0.0, 'out' => 0.0]);
foreach ($all as &$r) {
    $amt = (float)$r['amount'];
    $bal += $r['dir'] === 'in' ? $amt : -$amt;
    $r['saldo'] = $bal;
    $perMonth[(int)substr($r['date'], 5, 2)][$r['dir']] += $amt;
}
unset($r);
$closing = $bal;
$yearIn = array_sum(array_column($perMonth, 'in'));
$yearOut = array_sum(array_column($perMonth, 'out'));

// Periode yang dilihat (setahun atau satu bulan)
$periodOpen = $opening['amount'];
for ($m = 1; $m < max(1, $month); $m++) $periodOpen += $perMonth[$m]['in'] - $perMonth[$m]['out'];
$periodRows = $month ? array_values(array_filter($all, fn($r) => (int)substr($r['date'], 5, 2) === $month)) : $all;
$pIn = $month ? $perMonth[$month]['in'] : $yearIn;
$pOut = $month ? $perMonth[$month]['out'] : $yearOut;
$periodClose = $periodOpen + $pIn - $pOut;

// Filter tampilan
$filtered = $fJenis || $fKat !== '' || $fProj || $fDana || $fQ !== '';
$rows = array_values(array_filter($periodRows, function ($r) use ($fJenis, $fKat, $fProj, $fDana, $fQ) {
    if ($fJenis && $r['dir'] !== $fJenis) return false;
    if ($fKat !== '' && $r['category'] !== $fKat) return false;
    if ($fProj && (int)$r['project_id'] !== $fProj) return false;
    if ($fDana && $r['fund'] !== $fDana) return false;
    if ($fQ !== '' && mb_stripos($r['description'] . ' ' . $r['party'] . ' ' . $r['category'] . ' ' . $r['project_name'] . ' ' . $r['creator'], $fQ) === false) return false;
    return true;
}));
$fIn = array_sum(array_map(fn($r) => $r['dir'] === 'in' ? (float)$r['amount'] : 0, $rows));
$fOut = array_sum(array_map(fn($r) => $r['dir'] === 'out' ? (float)$r['amount'] : 0, $rows));

// Rekap kategori periode
$catIn = $catOut = [];
foreach ($periodRows as $r) {
    if ($r['dir'] === 'in') $catIn[$r['category']] = ($catIn[$r['category']] ?? 0) + (float)$r['amount'];
    else $catOut[$r['category']] = ($catOut[$r['category']] ?? 0) + (float)$r['amount'];
}
arsort($catIn); arsort($catOut);

/* ---------- Ekspor CSV (dibuka Excel) ---------- */
if (($_GET['export'] ?? '') === 'csv' && $tab === 'kas') {
    $cell = fn($v) => preg_match('/^[=+\-@\t\r]/', (string)$v) ? "'" . $v : (string)$v;
    $num = fn($n) => $n ? number_format((float)$n, 0, ',', '') : '';
    $name = 'buku-kas-ctu-' . $year . ($month ? '-' . str_pad((string)$month, 2, '0', STR_PAD_LEFT) : '') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Cache-Control: private, no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Buku kas PT Candaka Tiga Utama · ' . ($month ? $bulanPanjang[$month] . ' ' : '') . $year], ';');
    fputcsv($out, ['Tanggal', 'Jenis', 'Kategori', 'Dari / kepada', 'Keterangan', 'Proyek', 'Sumber dana', 'Masuk', 'Keluar', 'Saldo', 'Faktur pajak', 'PPN masukan', 'Bukti', 'Dicatat oleh'], ';');
    fputcsv($out, [($month ? $year . '-' . str_pad((string)$month, 2, '0', STR_PAD_LEFT) : $year) . '-01', 'Saldo awal', '', '', '', '', '', '', '', $num($periodOpen) ?: '0'], ';');
    foreach ($rows as $r) {
        fputcsv($out, array_map($cell, [
            $r['date'], $typeLabel[$r['type']], $r['category'], $r['party'] ?? '', $r['description'] ?? '', $r['project_name'] ?? '', cash_funds()[$r['fund'] ?? ''] ?? '',
            $r['dir'] === 'in' ? $num($r['amount']) : '', $r['dir'] === 'out' ? $num($r['amount']) : '', $filtered ? '' : number_format($r['saldo'], 0, ',', ''),
            $r['has_tax_invoice'] ? 'Ya' : '', $r['has_tax_invoice'] ? $num($r['ppn_amount']) : '', $r['file_path'] ? 'Ya' : 'Tidak', $r['creator'] ?? '',
        ]), ';');
    }
    fputcsv($out, ['', 'Total', '', '', '', '', '', $num($fIn) ?: '0', $num($fOut) ?: '0', $filtered ? '' : number_format($periodClose, 0, ',', '')], ';');
    fclose($out);
    log_activity('ekspor_kas', $name);
    exit;
}

$edit = !empty($_GET['edit']) ? $loadRow((string)$_GET['edit']) : null;
$showForm = $edit || !empty($_GET['baru']);
$projects = q_all("SELECT id, name, status FROM projects WHERE is_history = 0 ORDER BY status IN ('berjalan','persiapan','peluang','tertunda') DESC, COALESCE(start_date, created_at) DESC");
$funds = cash_funds();
$trash = $tab === 'sampah' ? q_all('SELECT t.*, u.name deleter FROM cash_trash t LEFT JOIN users u ON u.id = t.deleted_by' . ($admin ? '' : ' WHERE t.owner_id = ' . (int)$me['id']) . ' ORDER BY t.deleted_at DESC') : [];
$trashCount = (int)q_val('SELECT COUNT(*) FROM cash_trash' . ($admin ? '' : ' WHERE owner_id = ?'), $admin ? [] : [$me['id']]);
$allCats = array_values(array_unique(array_column($periodRows, 'category')));
sort($allCats);
$maxBar = max(1, ...array_map(fn($m) => max($m['in'], $m['out']), $perMonth));

$pageTitle = 'Buku Kas';
$active = 'keuangan';
require APP_ROOT . '/views/app_header.php';

/* ---------- Form transaksi ---------- */
$v = function (string $k, $d = '') use ($edit) {
    $map = ['tx_date' => $edit['tx_date'] ?? $edit['expense_date'] ?? null, 'party' => $edit['party'] ?? $edit['vendor'] ?? null];
    return old($k, $map[$k] ?? ($edit[$k] ?? $d));
};
$money = fn($n) => ($n === '' || $n === null) ? '' : number_format((float)$n, 0, ',', '.');
$tipeGet = in_array($_GET['tipe'] ?? '', ['in', 'proyek', 'ops', 'out'], true) ? $_GET['tipe'] : null;
$curType = $edit ? $edit['_type'] : (old('dir') ? (old('dir') === 'in' ? 'in' : (old('otype') ?: 'ops')) : ($tipeGet ?? 'in'));
$curDir = $curType === 'in' ? 'in' : 'out';
?>
<nav class="ychips" aria-label="Pilih tahun">
  <?php foreach ($years as $y): ?><a href="<?= e($qs(['tahun' => $y, 'bulan' => ''])) ?>" class="<?= $y === $year ? 'is-on' : '' ?>"><?= $y ?></a><?php endforeach; ?>
</nav>

<div class="toolbar ktool">
  <nav class="segtabs" aria-label="Bagian">
    <a href="<?= e($qs(['tab' => ''])) ?>" class="<?= $tab === 'kas' ? 'is-on' : '' ?>"><?= icon('wallet', 16) ?> Transaksi</a>
    <a href="<?= e($qs(['tab' => 'sampah'])) ?>" class="<?= $tab === 'sampah' ? 'is-on' : '' ?>"><?= icon('trash', 16) ?> Tempat sampah<?= $trashCount ? ' <em>' . $trashCount . '</em>' : '' ?></a>
    <?php if ($admin): ?><a href="<?= e($qs(['tab' => 'atur'])) ?>" class="<?= $tab === 'atur' ? 'is-on' : '' ?>"><?= icon('chip', 16) ?> Pengaturan</a><?php endif; ?>
  </nav>
  <?php if ($tab === 'kas'): ?>
    <a class="btn btn--line" href="<?= e($qs(['export' => 'csv'])) ?>"><?= icon('download', 17) ?> <span class="hide-sm">Ekspor</span> Excel</a>
    <?php if (!$edit): ?><button type="button" class="btn btn--primary" data-toggle="catat" <?= $showForm ? 'hidden' : '' ?>><?= icon('plus', 17) ?> Catat transaksi</button><?php endif; ?>
  <?php endif; ?>
</div>

<?php if ($tab === 'kas'): ?>

<form method="post" enctype="multipart/form-data" class="form card kform" id="catat" data-cashform data-dupcheck="cash" <?= $showForm ? '' : 'hidden' ?>>
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save">
  <?php if ($edit): ?><input type="hidden" name="ref" value="<?= e($_GET['edit']) ?>"><?php endif; ?>
  <div class="kform__head">
    <h3 class="card__title"><?= $edit ? 'Ubah transaksi' : 'Catat transaksi' ?></h3>
    <?php if ($edit): ?><span class="tag <?= $curDir === 'in' ? 'tag--in' : 'tag--out' ?>"><?= e($typeLabel[$curType]) ?></span><?php endif; ?>
  </div>
  <?php if (!$edit): ?>
  <div class="kdir" role="radiogroup" aria-label="Jenis">
    <label class="kdir--in"><input type="radio" name="dir" value="in" <?= $curDir === 'in' ? 'checked' : '' ?>><span><?= icon('download', 18) ?> Uang masuk</span></label>
    <label class="kdir--out"><input type="radio" name="dir" value="out" <?= $curDir === 'out' ? 'checked' : '' ?>><span><?= icon('upload', 18) ?> Uang keluar</span></label>
  </div>
  <div class="rseg kotype" data-show="out" role="radiogroup" aria-label="Jenis pengeluaran">
    <label><input type="radio" name="otype" value="proyek" <?= $curType === 'proyek' ? 'checked' : '' ?>><span>Biaya proyek</span></label>
    <label><input type="radio" name="otype" value="ops" <?= $curType === 'ops' || $curType === 'in' ? 'checked' : '' ?>><span>Biaya kantor</span></label>
    <label><input type="radio" name="otype" value="out" <?= $curType === 'out' ? 'checked' : '' ?>><span>Lainnya</span></label>
  </div>
  <p class="khint small muted" data-show="out" data-otype-hint></p>
  <?php else: ?>
    <input type="hidden" name="dir" value="<?= $curDir ?>"><input type="hidden" name="otype" value="<?= $curType === 'in' ? '' : $curType ?>">
  <?php endif; ?>

  <div class="fgrid">
    <label class="f"><span>Tanggal</span><input type="date" name="tx_date" required min="<?= cash_start_year() ?>-01-01" max="<?= date('Y-m-d', strtotime('+1 day')) ?>" value="<?= e($v('tx_date', date('Y-m-d'))) ?>"></label>
    <label class="f"><span>Nominal (Rp)</span><input name="amount" required inputmode="numeric" data-rupiah data-amount placeholder="0" value="<?= e($money($v('amount'))) ?>"></label>
    <?php foreach (['in', 'out', 'proyek', 'ops'] as $t): $cats = cash_categories($t); $curCat = $curType === $t ? (string)$v('category', old('cat_' . $t, '')) : old('cat_' . $t, ''); ?>
      <label class="f" data-type="<?= $t ?>"><span>Kategori</span>
        <select name="cat_<?= $t ?>">
          <?php foreach ($cats as $c): ?><option <?= $curCat === $c ? 'selected' : '' ?>><?= e($c) ?></option><?php endforeach; ?>
          <?php if ($curCat !== '' && !in_array($curCat, $cats, true)): ?><option selected><?= e($curCat) ?></option><?php endif; ?>
        </select></label>
    <?php endforeach; ?>
    <label class="f"><span data-party-label>Dari / kepada</span><input name="party" maxlength="150" value="<?= e($v('party')) ?>" placeholder="Nama klien, toko, atau orang"></label>
  </div>
  <label class="f"><span>Keterangan</span><input name="description" maxlength="255" value="<?= e($v('description')) ?>" placeholder="mis. Termin 1 proyek KPU, token listrik kantor…"></label>
  <div class="fgrid">
    <label class="f"><span>Proyek <em class="opt" data-proj-opt>· opsional</em></span>
      <select name="project_id" data-search>
        <option value="">— Tidak terkait proyek —</option>
        <?php foreach ($projects as $p): ?><option value="<?= (int)$p['id'] ?>" <?= (int)$v('project_id', $edit ? '' : $fProj) === (int)$p['id'] ? 'selected' : '' ?>><?= e($p['name']) ?><?= in_array($p['status'], ['selesai', 'batal'], true) ? ' (' . e(project_statuses()[$p['status']]) . ')' : '' ?></option><?php endforeach; ?>
      </select></label>
    <?php if ($funds): ?>
    <div class="f"><span>Sumber dana <em class="opt">· opsional</em></span>
      <div class="rseg rseg--wrap" role="radiogroup" aria-label="Sumber dana">
        <label><input type="radio" name="fund" value="" <?= !$v('fund') ? 'checked' : '' ?>><span>Tidak diisi</span></label>
        <?php foreach ($funds as $k => $n): ?><label><input type="radio" name="fund" value="<?= e($k) ?>" <?= $v('fund') === $k ? 'checked' : '' ?>><span><?= e($n) ?></span></label><?php endforeach; ?>
      </div>
    </div>
    <?php endif; ?>
  </div>
  <div class="fakt" data-type="proyek ops">
    <label class="switch"><input type="checkbox" name="has_tax_invoice" value="1" data-faktur <?= $v('has_tax_invoice') ? 'checked' : '' ?>><i></i><span>Ada faktur pajak dari vendor PKP</span></label>
    <label class="f fakt__ppn" <?= $v('has_tax_invoice') ? '' : 'hidden' ?>><span>PPN di faktur (Rp)</span><input name="ppn_amount" inputmode="numeric" data-rupiah data-ppn value="<?= e($v('has_tax_invoice') && (float)str_replace(['.', ','], ['', '.'], (string)$v('ppn_amount')) > 0 ? $money($v('ppn_amount')) : '') ?>" placeholder="otomatis 11/111 dari nominal"></label>
  </div>
  <label class="drop drop--sm" data-drop>
    <input type="file" name="receipt" accept=".pdf,.jpg,.jpeg,.png,.webp" capture="environment">
    <?= icon('image', 20) ?><b data-drop-label><?= !empty($edit['file_path']) ? 'Ganti bukti (opsional)' : 'Foto bukti: bon, kuitansi, bukti transfer (opsional)' ?></b><small>Bisa langsung memotret dari HP · foto otomatis dikompres</small>
  </label>
  <?php if (!empty($edit['file_path'])): ?><label class="check"><input type="checkbox" name="remove_receipt" value="1"> Hapus bukti terlampir (<?= e($edit['original_name']) ?>)</label><?php endif; ?>
  <div class="upbox__foot">
    <?php if ($edit): ?><a class="btn btn--ghost btn--sm" href="<?= e($self) ?>">Batal</a><?php else: ?><button type="button" class="btn btn--ghost btn--sm" data-toggle="catat">Batal</button><?php endif; ?>
    <span class="kform__btns">
      <?php if (!$edit): ?><button class="btn btn--line btn--sm" name="again" value="1"><?= icon('plus', 15) ?> Simpan &amp; catat lagi</button><?php endif; ?>
      <button class="btn btn--primary btn--sm"><?= icon('check', 16) ?> <?= $edit ? 'Simpan perubahan' : 'Simpan' ?></button>
    </span>
  </div>
</form>

<section class="ksum">
  <div class="ksum__item"><small>Saldo awal <?= $month ? e($bulanPanjang[$month]) : $year ?></small><b class="<?= $periodOpen < 0 ? 'neg' : '' ?>"><?= ($periodOpen < 0 ? '−' : '') . rupiah(abs($periodOpen)) ?></b>
    <?php if (!$month && !$opening['manual'] && $year > cash_start_year()): ?><em>dari saldo akhir <?= $year - 1 ?></em><?php elseif (!$month && $year === cash_start_year() && !$opening['manual']): ?><em class="warn"><?= $admin ? '<a href="' . e($qs(['tab' => 'atur'])) . '">Isi saldo awal →</a>' : 'Belum diisi admin' ?></em><?php endif; ?></div>
  <div class="ksum__item ksum__item--in"><small><?= icon('download', 13) ?> Masuk</small><b>+<?= rupiah($pIn) ?></b></div>
  <div class="ksum__item ksum__item--out"><small><?= icon('upload', 13) ?> Keluar</small><b>−<?= rupiah($pOut) ?></b></div>
  <div class="ksum__item ksum__item--end"><small>Saldo akhir <?= $month ? e($bulanPanjang[$month]) : $year ?></small><b class="<?= $periodClose < 0 ? 'neg' : '' ?>"><?= ($periodClose < 0 ? '−' : '') . rupiah(abs($periodClose)) ?></b></div>
</section>

<section class="card kchart" aria-label="Arus kas per bulan">
  <div class="card__head"><h3>Arus kas <?= $year ?></h3><span class="kchart__key"><i class="in"></i>Masuk (penuh) <i class="out"></i>Keluar (arsir)</span></div>
  <div class="kbars">
    <?php for ($m = 1; $m <= 12; $m++): $pm = $perMonth[$m]; ?>
      <a href="<?= e($qs(['bulan' => $month === $m ? '' : $m])) ?>" class="kbar <?= $month === $m ? 'is-on' : '' ?>" title="<?= e($bulanPanjang[$m]) ?>: masuk <?= e(rupiah($pm['in'])) ?>, keluar <?= e(rupiah($pm['out'])) ?>">
        <span class="kbar__cols"><i class="in" style="height:<?= round($pm['in'] / $maxBar * 100, 1) ?>%"></i><i class="out" style="height:<?= round($pm['out'] / $maxBar * 100, 1) ?>%"></i></span>
        <small><?= $bulan[$m] ?></small>
      </a>
    <?php endfor; ?>
  </div>
</section>

<div class="cols">
  <section class="card klist">
    <div class="card__head">
      <h3><?= $month ? e($bulanPanjang[$month]) . ' ' . $year : 'Semua bulan ' . $year ?> <span class="count"><?= count($rows) ?></span></h3>
      <?php if ($filtered): ?><span class="small"><b class="pos">+<?= rupiah($fIn) ?></b> · <b class="negc">−<?= rupiah($fOut) ?></b></span><?php endif; ?>
    </div>
    <nav class="months months--flat" aria-label="Pilih bulan">
      <a href="<?= e($qs(['bulan' => ''])) ?>" class="<?= !$month ? 'is-on' : '' ?>">Semua</a>
      <?php for ($m = 1; $m <= 12; $m++): ?><a href="<?= e($qs(['bulan' => $m])) ?>" class="<?= $month === $m ? 'is-on' : '' ?>"><?= $bulan[$m] ?></a><?php endfor; ?>
    </nav>
    <form class="kfilter" method="get" action="keuangan.php">
      <input type="hidden" name="tahun" value="<?= $year ?>"><?php if ($month): ?><input type="hidden" name="bulan" value="<?= $month ?>"><?php endif; ?>
      <label class="search"><?= icon('search', 17) ?><input type="search" name="q" value="<?= e($fQ) ?>" placeholder="Cari keterangan, nama, proyek…"></label>
      <select name="jenis" class="select" data-filter-submit aria-label="Jenis"><option value="">Masuk &amp; keluar</option><option value="in" <?= $fJenis === 'in' ? 'selected' : '' ?>>Masuk saja</option><option value="out" <?= $fJenis === 'out' ? 'selected' : '' ?>>Keluar saja</option></select>
      <select name="kat" class="select" data-filter-submit aria-label="Kategori"><option value="">Semua kategori</option><?php foreach ($allCats as $c): ?><option <?= $fKat === $c ? 'selected' : '' ?>><?= e($c) ?></option><?php endforeach; ?></select>
      <select name="proyek" class="select" data-search data-filter-submit aria-label="Proyek"><option value="">Semua proyek</option><?php foreach ($projects as $p): ?><option value="<?= (int)$p['id'] ?>" <?= $fProj === (int)$p['id'] ? 'selected' : '' ?>><?= e($p['name']) ?></option><?php endforeach; ?></select>
      <?php if ($funds): ?><select name="dana" class="select" data-filter-submit aria-label="Sumber dana"><option value="">Semua sumber dana</option><?php foreach ($funds as $k => $n): ?><option value="<?= e($k) ?>" <?= $fDana === $k ? 'selected' : '' ?>><?= e($n) ?></option><?php endforeach; ?></select><?php endif; ?>
      <?php if ($filtered): ?><a class="link small" href="<?= e($qs(['jenis' => '', 'kat' => '', 'proyek' => '', 'dana' => '', 'q' => ''])) ?>">Hapus filter</a><?php endif; ?>
    </form>

    <?php if ($rows): ?>
    <ul class="xlist klist__rows">
      <?php foreach (array_reverse($rows) as $r): $ref = ($r['kind'] === 'tx' ? 'tx-' : 'exp-') . $r['id']; $can = cash_can_edit($r); ?>
        <li class="xrow krow krow--<?= $r['dir'] ?>">
          <span class="xrow__date"><b><?= (int)substr($r['date'], 8, 2) ?></b><small><?= $bulan[(int)substr($r['date'], 5, 2)] ?></small></span>
          <div class="xrow__main">
            <b><?= e($r['description'] ?: $r['category']) ?></b>
            <small>
              <span class="ktype ktype--<?= $r['type'] ?>"><?= e($r['type'] === 'in' ? 'Masuk' : ($r['type'] === 'out' ? 'Keluar' : ($r['type'] === 'proyek' ? 'Biaya proyek' : 'Biaya kantor'))) ?></span>
              <?= $r['description'] ? e($r['category']) : '' ?><?= $r['party'] ? ($r['description'] ? ' · ' : '') . e($r['party']) : '' ?>
              <?php if ($r['project_name']): ?> · <?php if ($admin): ?><a class="link" href="<?= url('proyek-detail.php?id=' . (int)$r['project_id']) ?>"><?= e($r['project_name']) ?></a><?php else: ?><?= e($r['project_name']) ?><?php endif; ?><?php endif; ?>
            </small>
            <small class="krow__meta">
              <?php if ($r['fund'] && isset($funds[$r['fund']])): ?><span class="tag"><?= e($funds[$r['fund']]) ?></span><?php endif; ?>
              <?php if ($r['has_tax_invoice']): ?><span class="tag tag--blue" title="PPN masukan <?= e(rupiah($r['ppn_amount'])) ?>">Faktur</span><?php endif; ?>
              <?php if (!$r['file_path']): ?><span class="tag tag--warn">Tanpa bukti</span><?php endif; ?>
              <?php if ($r['creator']): ?><span class="krow__by"><?= e($r['creator']) ?></span><?php endif; ?>
            </small>
          </div>
          <div class="xrow__amt">
            <b class="kamt <?= $r['dir'] === 'in' ? 'pos' : 'negc' ?>"><?= icon($r['dir'] === 'in' ? 'download' : 'upload', 13) ?><?= $r['dir'] === 'in' ? '+' : '−' ?><?= rupiah($r['amount']) ?></b>
            <?php if (!$filtered): ?><small class="krow__bal<?= $r['saldo'] < 0 ? ' is-neg' : '' ?>" title="Saldo setelah transaksi ini">Saldo <?= ($r['saldo'] < 0 ? '−' : '') . rupiah(abs($r['saldo'])) ?></small><?php endif; ?>
          </div>
          <?php if ($r['file_path'] || $can): ?>
          <details class="dd">
            <summary class="iconbtn" aria-label="Opsi transaksi"><?= icon('dots', 18) ?></summary>
            <div class="dd__menu">
              <?php if ($r['file_path']): ?><a class="dd__item" href="<?= url('unduh.php?t=' . ($r['kind'] === 'tx' ? 'kas' : 'bon') . '&id=' . (int)$r['id'] . '&lihat=1') ?>" target="_blank" rel="noopener"><?= icon('eye', 16) ?> Lihat bukti</a><?php endif; ?>
              <?php if ($can): ?>
                <a class="dd__item" href="<?= e($self . '&edit=' . $ref . '#catat') ?>"><?= icon('edit', 16) ?> Ubah</a>
                <form method="post" data-confirm="Hapus transaksi <?= e(rupiah($r['amount'])) ?><?= $r['description'] ? ' (' . e($r['description']) . ')' : '' ?>? Masih bisa dipulihkan dari Tempat sampah selama <?= CASH_TRASH_DAYS ?> hari.">
                  <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="ref" value="<?= e($ref) ?>">
                  <button class="dd__item dd__item--danger"><?= icon('trash', 16) ?> Hapus</button>
                </form>
              <?php endif; ?>
            </div>
          </details>
          <?php else: ?><span></span><?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
    <?php else: ?>
      <div class="empty"><?= icon('wallet', 30) ?><p><?= $filtered ? 'Tidak ada transaksi yang cocok dengan filter.' : 'Belum ada transaksi ' . ($month ? 'di ' . e($bulanPanjang[$month]) . ' ' : '') . $year . '.' ?></p>
        <?php if (!$filtered): ?><a class="btn btn--primary btn--sm" href="<?= e($qs() . '&baru=1#catat') ?>"><?= icon('plus', 15) ?> Catat transaksi pertama</a><?php endif; ?></div>
    <?php endif; ?>
  </section>

  <aside class="stack">
    <section class="card">
      <h3 class="card__title">Uang masuk per kategori</h3>
      <?= $catIn ? render_category_bars($catIn, $pIn) : '<p class="muted small">Belum ada uang masuk.</p>' ?>
    </section>
    <section class="card">
      <h3 class="card__title">Uang keluar per kategori</h3>
      <?= $catOut ? render_category_bars($catOut, $pOut) : '<p class="muted small">Belum ada uang keluar.</p>' ?>
    </section>
    <section class="card kinfo">
      <p class="small muted"><?= icon('info', 15) ?> Biaya proyek &amp; biaya kantor yang dicatat di halaman lain otomatis ikut di sini, jadi tidak perlu dicatat dua kali.</p>
    </section>
  </aside>
</div>

<?php elseif ($tab === 'sampah'): ?>
<section class="card">
  <div class="card__head">
    <h3>Tempat sampah <span class="count"><?= count($trash) ?></span></h3>
    <?php if ($admin && $trash): ?>
      <form method="post" data-confirm="Hapus permanen semua isi tempat sampah? Bukti terlampir ikut terhapus dan tidak bisa dikembalikan."><?= csrf_field() ?><input type="hidden" name="action" value="purge_all"><button class="btn btn--danger btn--sm"><?= icon('trash', 15) ?> Kosongkan</button></form>
    <?php endif; ?>
  </div>
  <p class="small muted">Transaksi yang dihapus disimpan di sini selama <?= CASH_TRASH_DAYS ?> hari, lalu terhapus permanen otomatis.<?= $admin ? '' : ' Anda hanya melihat transaksi yang Anda catat sendiri.' ?></p>
  <?php if ($trash): ?>
  <ul class="xlist">
    <?php foreach ($trash as $t): $left = max(0, CASH_TRASH_DAYS - (int)floor((time() - strtotime($t['deleted_at'])) / 86400)); ?>
      <li class="xrow ktrash">
        <span class="xrow__date"><?= icon('trash', 18) ?></span>
        <div class="xrow__main">
          <b><?= e($t['label']) ?></b>
          <small>Dihapus <?= e(tgl(substr($t['deleted_at'], 0, 10))) ?><?= $t['deleter'] ? ' oleh ' . e($t['deleter']) : '' ?> · terhapus permanen dalam <?= $left ?> hari</small>
        </div>
        <div class="ktrash__act">
          <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="restore"><input type="hidden" name="trash_id" value="<?= (int)$t['id'] ?>"><button class="btn btn--line btn--sm"><?= icon('undo', 15) ?> Pulihkan</button></form>
          <?php if ($admin): ?><form method="post" data-confirm="Hapus permanen? Tidak bisa dikembalikan."><?= csrf_field() ?><input type="hidden" name="action" value="purge"><input type="hidden" name="trash_id" value="<?= (int)$t['id'] ?>"><button class="iconbtn" aria-label="Hapus permanen"><?= icon('x', 17) ?></button></form><?php endif; ?>
        </div>
      </li>
    <?php endforeach; ?>
  </ul>
  <?php else: ?><div class="empty"><?= icon('trash', 28) ?><p>Tempat sampah kosong.</p></div><?php endif; ?>
</section>

<?php else: /* ======================= PENGATURAN (admin) ======================= */
  $start = cash_start_year();
  $openRows = array_column(q_all('SELECT * FROM cash_opening ORDER BY year'), null, 'year');
  $names = (array)setting('kas_dana', []);
?>
<form method="post" class="form kset">
  <?= csrf_field() ?><input type="hidden" name="action" value="settings">
  <section class="card">
    <h3 class="card__title">Saldo awal</h3>
    <p class="small muted">Isi saldo kas &amp; rekening pada 1 Januari tahun mulai (gabungan semua rekening). Tahun berikutnya otomatis memakai saldo akhir tahun sebelumnya. Isi kolomnya hanya bila perlu dikoreksi.</p>
    <label class="f kset__start"><span>Buku kas mulai tahun</span>
      <select name="start_year"><?php for ($y = (int)date('Y') + 1; $y >= 2020; $y--): ?><option value="<?= $y ?>" <?= $y === $start ? 'selected' : '' ?>><?= $y ?></option><?php endfor; ?></select></label>
    <div class="kopen">
      <?php foreach (array_reverse($years) as $y): $o = cash_opening($y); $manual = isset($openRows[$y]); ?>
        <div class="kopen__row">
          <b><?= $y ?></b>
          <label class="f"><span><?= $y === $start ? 'Saldo awal 1 Jan ' . $y : 'Koreksi saldo awal (kosongkan = otomatis)' ?></span>
            <input name="opening[<?= $y ?>]" inputmode="numeric" data-rupiah value="<?= $manual ? e(number_format((float)$openRows[$y]['amount'], 0, ',', '.')) : '' ?>" placeholder="<?= $y === $start ? '0' : 'Otomatis: ' . e(number_format($o['amount'], 0, ',', '.')) ?>"></label>
          <label class="f"><span>Catatan</span><input name="opening_note[<?= $y ?>]" maxlength="255" value="<?= e($openRows[$y]['note'] ?? '') ?>" placeholder="mis. sesuai rekening koran 31 Des"></label>
        </div>
      <?php endforeach; ?>
    </div>
  </section>
  <section class="card">
    <h3 class="card__title">Sumber dana</h3>
    <p class="small muted">Untuk sementara saldo digabung. Nama ini hanya penanda opsional di tiap transaksi supaya nanti bisa dipisah per rekening. Kosongkan nama untuk menyembunyikan pilihan.</p>
    <div class="fgrid fgrid--3">
      <?php foreach (CASH_FUNDS as $k => $def): ?><label class="f"><span><?= e($def) ?></span><input name="fund_<?= $k ?>" maxlength="40" value="<?= e((string)($names[$k] ?? $def)) ?>" placeholder="(disembunyikan)"></label><?php endforeach; ?>
    </div>
  </section>
  <section class="card">
    <h3 class="card__title">Kategori tambahan</h3>
    <p class="small muted">Satu kategori per baris. Kategori bawaan tetap ada. Kategori biaya proyek &amp; operasional mengikuti halaman Biaya Kantor.</p>
    <div class="fgrid">
      <label class="f"><span>Uang masuk</span><textarea name="cats_in" rows="4" placeholder="mis. Jasa giro"><?= e(implode("\n", (array)setting('kas_kat_in', []))) ?></textarea><small class="muted">Bawaan: <?= e(implode(', ', CASH_CATS_IN)) ?></small></label>
      <label class="f"><span>Uang keluar lainnya</span><textarea name="cats_out" rows="4" placeholder="mis. Transfer antar rekening"><?= e(implode("\n", (array)setting('kas_kat_out', []))) ?></textarea><small class="muted">Bawaan: <?= e(implode(', ', CASH_CATS_OUT)) ?></small></label>
    </div>
  </section>
  <div class="formbar"><span class="small muted">Staf keuangan ditambahkan di menu <a class="link" href="<?= url('pengguna.php') ?>">Pengguna</a>.</span><button class="btn btn--primary"><?= icon('check', 17) ?> Simpan pengaturan</button></div>
</form>
<?php endif; ?>
<?php require APP_ROOT . '/views/app_footer.php'; ?>
