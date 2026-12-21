<?php
require __DIR__ . '/_boot.php';
$me = require_admin();

/** Nilai kontrak selalu disimpan sebelum PPN. Bila diisi termasuk PPN, dikonversi: nilai / (1 + tarif). */
function contract_ex(?float $v, string $mode, int $rate): ?float
{
    if ($v === null || $v <= 0 || $mode !== 'in') return $v;
    $rate = in_array($rate, [11, 12], true) ? $rate : 11;
    return round($v / (1 + $rate / 100));
}

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$p = $id ? q_one('SELECT * FROM projects WHERE id = ?', [$id]) : null;
if ($id && !$p) {
    flash('error', 'Proyek tidak ditemukan.');
    redirect('proyek.php');
}

if (is_post() && input('action') === 'delete_project' && $p) {
    csrf_check();
    if (input('confirm_name') !== $p['name']) {
        flash('error', 'Nama proyek yang diketik tidak sama. Proyek tidak dihapus.');
        redirect('proyek-form.php?id=' . $id . '#bahaya');
    }
    $docs = q_all('SELECT * FROM project_documents WHERE project_id = ?', [$id]);
    foreach ($docs as $d) { delete_stored($d['file_path']); delete_thumb($d['file_path']); }
    foreach (q_all('SELECT file_path FROM expenses WHERE project_id = ? AND file_path IS NOT NULL', [$id]) as $b) delete_stored($b['file_path']);
    q('DELETE FROM projects WHERE id = ?', [$id]); // dokumen, album, checklist, perhitungan ikut terhapus (cascade)
    @rmdir(config('storage_path') . '/projects/' . $id);
    @rmdir(config('storage_path') . '/thumbs/projects/' . $id);
    if ($p['cover_image']) @unlink(rtrim(config('cover_path'), '/') . '/' . basename($p['cover_image']));
    log_activity('hapus_proyek', $p['name'] . ' (' . count($docs) . ' file)');
    flash('success', 'Proyek "' . $p['name'] . '" beserta ' . count($docs) . ' dokumen/fotonya dihapus.');
    redirect('proyek.php');
}

if (is_post()) {
    csrf_check();
    $data = [
        'code'            => nullable(input('code')),
        'name'            => (string)input('name', ''),
        'division'        => (string)input('division', ''),
        'client'          => nullable(input('client')),
        'location'        => nullable(input('location')),
        'contract_number' => nullable(input('contract_number')),
        'contract_value'  => contract_ex(parse_rupiah(input('contract_value')), (string)input('cv_mode'), (int)input('cv_ppn')),
        'start_date'      => nullable(input('start_date')),
        'end_date'        => nullable(input('end_date')),
        'status'          => (string)input('status', 'berjalan'),
        'progress'        => max(0, min(100, (int)input('progress', 0))),
        'summary'         => nullable(input('summary')),
        'description'     => nullable(input('description')),
        'is_public'       => input('is_public') ? 1 : 0,
        'is_history'      => input('is_history') === '1' ? 1 : 0,
    ];
    // Riwayat pengalaman: proyek lama yang sudah selesai, hanya untuk portofolio
    if ($data['is_history']) { $data['status'] = 'selesai'; $data['code'] = $data['code'] ?? null; }
    if ($data['status'] === 'selesai') $data['progress'] = 100;

    $errors = [];
    if ($data['name'] === '') $errors[] = 'Nama proyek wajib diisi.';
    if (!isset(divisions()[$data['division']])) $errors[] = 'Pilih divisi.';
    if (!isset(project_statuses()[$data['status']])) $errors[] = 'Status tidak valid.';
    if ($data['start_date'] && $data['end_date'] && $data['end_date'] < $data['start_date']) $errors[] = 'Tanggal selesai tidak boleh sebelum tanggal mulai.';

    $cover = null;
    $coverFile = request_files('cover')[0] ?? null;
    if (!$errors && $coverFile) {
        [$cover, $err] = store_upload($coverFile, config('cover_path'), '', IMAGE_TYPES);
        if ($err) $errors[] = 'Sampul: ' . $err;
        $coverFile = $cover ? rtrim(config('cover_path'), '/') . '/' . $cover['path'] : null;
        // Sampul tampil publik: selalu dibuat ulang (buang EXIF/GPS & isi tersisip), diputar tegak, diperkecil
        if ($cover && optimize_image($coverFile, $cover['mime'], IMG_COVER_MAX_SIDE, IMG_DOC_QUALITY, true) === null) {
            @unlink($coverFile);
            $cover = null;
            $errors[] = 'Sampul: file gambar rusak atau tidak dapat dibaca.';
        }
    }

    if ($errors) {
        flash('error', implode(' ', $errors));
        keep_old(array_merge($data, ['contract_value' => input('contract_value'), 'cv_mode' => input('cv_mode'), 'cv_ppn' => input('cv_ppn')]));
        redirect('proyek-form.php' . ($id ? '?id=' . $id : ''));
    }

    $removeCover = input('remove_cover') && $p && $p['cover_image'];
    $oldCover = $p['cover_image'] ?? null;
    if ($cover) $data['cover_image'] = $cover['path'];
    elseif ($removeCover) $data['cover_image'] = null;

    $cols = array_keys($data);
    if ($id) {
        q('UPDATE projects SET ' . implode(', ', array_map(fn($c) => "$c = ?", $cols)) . ' WHERE id = ?', [...array_values($data), $id]);
        log_activity('ubah_proyek', $data['name']);
        $msg = 'Proyek diperbarui.';
        // Nilai kontrak berubah → perhitungan margin yang tersimpan ikut dihitung ulang dengan nilai baru (biaya tetap)
        $calc = project_margin($id);
        $newCv = (float)($data['contract_value'] ?? 0);
        if ($calc && $newCv > 0 && abs($newCv - (float)$calc['net_sales']) >= 1) {
            $in = margin_normalize(json_decode((string)$calc['inputs'], true) ?: []);
            $in['jual'] = $newCv;
            $in['jualMode'] = 'ex';
            $c = margin_save($id, $in, (int)$me['id']);
            log_activity('simpan_margin', $data['name'] . ' · nilai kontrak baru · net ' . rupiah($c['np']));
            $msg .= ' Perhitungan margin ikut diperbarui dengan nilai kontrak baru: net profit ' . rupiah($c['np']) . ($c['npm'] !== null ? ' (' . number_format($c['npm'], 1, ',', '.') . '%)' : '') . '.';
        } elseif ($calc && $data['name'] !== ($p['name'] ?? '')) {
            margin_save($id, margin_normalize(json_decode((string)$calc['inputs'], true) ?: []), (int)$me['id']);
        }
        flash('success', $msg);
    } else {
        $data['created_by'] = $me['id'];
        $cols = array_keys($data);
        q('INSERT INTO projects (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')', array_values($data));
        $id = (int)db()->lastInsertId();
        log_activity('tambah_proyek', $data['name']);
        flash('success', 'Proyek ditambahkan. Sekarang Anda bisa mengunggah dokumennya.');
    }
    if (($cover || $removeCover) && $oldCover) {
        @unlink(rtrim(config('cover_path'), '/') . '/' . basename($oldCover));
    }
    redirect('proyek-detail.php?id=' . $id);
}

$f = fn($k, $d = '') => old($k, $p[$k] ?? $d);
// Tarif PPN bawaan untuk konversi: ikut perhitungan margin proyek bila ada
$cvRate = (int)old('cv_ppn', 0) ?: 11;
if ($p && !old('cv_ppn') && ($pc = project_margin((int)$p['id']))) {
    $cvRate = (int)((json_decode((string)$pc['inputs'], true) ?: [])['ppn'] ?? 11) === 12 ? 12 : 11;
}
$cvMode = old('cv_mode') === 'in' ? 'in' : 'ex';
$cv = old('contract_value', $p && $p['contract_value'] !== null ? number_format((float)$p['contract_value'], 0, ',', '.') : '');

$pageTitle = $p ? 'Ubah Proyek' : 'Proyek Baru';
$active = 'proyek';
require APP_ROOT . '/views/app_header.php';
?>
<a class="backlink" href="<?= url($p ? 'proyek-detail.php?id=' . $p['id'] : 'proyek.php') ?>">← Kembali</a>

<form method="post" enctype="multipart/form-data" class="form formpage">
  <?= csrf_field() ?>
  <input type="hidden" name="id" value="<?= (int)($p['id'] ?? 0) ?>">

  <?php $hist = (string)$f('is_history', $_GET['riwayat'] ?? '0') === '1'; ?>
  <section class="card">
    <h3 class="card__title">Jenis entri</h3>
    <div class="kindpick">
      <label><input type="radio" name="is_history" value="0" <?= !$hist ? 'checked' : '' ?>>
        <span><?= icon('folder', 22) ?><b>Proyek</b><small>Dikelola penuh: dokumen, checklist, perhitungan margin, biaya, investor.</small></span></label>
      <label><input type="radio" name="is_history" value="1" <?= $hist ? 'checked' : '' ?>>
        <span><?= icon('award', 22) ?><b>Riwayat pengalaman</b><small>Proyek lama yang sudah selesai, untuk portofolio &amp; daftar pengalaman. Tanpa dokumen dan perhitungan.</small></span></label>
    </div>
  </section>

  <section class="card">
    <h3 class="card__title">Divisi</h3>
    <div class="divpick">
      <?php $curDiv = $f('division', $_GET['divisi'] ?? ''); foreach (divisions() as $slug => $d): ?>
        <label style="--dc:<?= e($d['color']) ?>"><input type="radio" name="division" value="<?= e($slug) ?>" required <?= $curDiv === $slug ? 'checked' : '' ?>>
          <span><?= icon($d['icon'], 24) ?><b><?= e($d['name']) ?></b></span></label>
      <?php endforeach; ?>
    </div>
  </section>

  <section class="card">
    <h3 class="card__title">Informasi proyek</h3>
    <div class="fgrid fgrid--3">
      <label class="f f--span2"><span>Nama proyek *</span><input name="name" required maxlength="200" value="<?= e($f('name')) ?>"></label>
      <label class="f" data-hist-hide><span>Kode internal</span><input name="code" maxlength="40" value="<?= e($f('code')) ?>" placeholder="CTU-PB-2026-001"></label>
      <label class="f"><span>Klien / Pemberi kerja</span><input name="client" maxlength="200" value="<?= e($f('client')) ?>"></label>
      <label class="f"><span>Lokasi</span><input name="location" maxlength="200" value="<?= e($f('location')) ?>"></label>
      <label class="f"><span>Nomor kontrak / SPK / PO</span><input name="contract_number" maxlength="120" value="<?= e($f('contract_number')) ?>"></label>
      <div class="f cvfield" data-cv>
        <label for="cvInput"><span>Nilai kontrak (Rp)<em class="opt" data-hist-show hidden> · opsional</em></span></label>
        <input id="cvInput" name="contract_value" inputmode="numeric" data-rupiah value="<?= e($cv) ?>" placeholder="0" aria-describedby="cvHint">
        <div class="cvopt">
          <div class="rseg" role="radiogroup" aria-label="Nilai yang diisi">
            <label><input type="radio" name="cv_mode" value="ex" <?= $cvMode === 'ex' ? 'checked' : '' ?>><span>Belum termasuk PPN</span></label>
            <label><input type="radio" name="cv_mode" value="in" <?= $cvMode === 'in' ? 'checked' : '' ?>><span>Sudah termasuk PPN</span></label>
          </div>
          <div class="rseg rseg--sm" role="radiogroup" aria-label="Tarif PPN">
            <label><input type="radio" name="cv_ppn" value="11" <?= $cvRate === 11 ? 'checked' : '' ?>><span>11%</span></label>
            <label><input type="radio" name="cv_ppn" value="12" <?= $cvRate === 12 ? 'checked' : '' ?>><span>12%</span></label>
          </div>
        </div>
        <small class="cvhint" id="cvHint" aria-live="polite"></small>
      </div>
      <label class="f"><span>Tanggal mulai</span><input type="date" name="start_date" value="<?= e($f('start_date')) ?>"></label>
      <label class="f"><span>Tanggal selesai</span><input type="date" name="end_date" data-after="start_date" value="<?= e($f('end_date')) ?>"></label>
      <label class="f" data-hist-hide><span>Status</span>
        <select name="status"><?php foreach (project_statuses() as $k => $v): ?><option value="<?= $k ?>" <?= $f('status', 'berjalan') === $k ? 'selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?></select>
      </label>
      <label class="f f--span2" data-hist-hide><span>Progres: <output data-out><?= (int)$f('progress', 0) ?></output>%</span><input type="range" name="progress" min="0" max="100" step="5" value="<?= (int)$f('progress', 0) ?>" data-range></label>
    </div>
    <label class="f"><span>Deskripsi internal</span><textarea name="description" rows="4" placeholder="Lingkup pekerjaan, catatan teknis, kendala…"><?= e($f('description')) ?></textarea></label>
  </section>

  <section class="card">
    <h3 class="card__title">Tampilan di website</h3>
    <label class="switch"><input type="checkbox" name="is_public" value="1" <?= ($p ? $f('is_public') : ($f('is_public') || $hist)) ? 'checked' : '' ?>><i></i><span>Tampilkan di halaman portofolio publik</span></label>
    <p class="muted small">Yang tampil di website hanya nama, divisi, klien, lokasi, tahun, ringkasan, dan sampul. Nilai kontrak dan dokumen tidak pernah ditampilkan.</p>
    <div class="fgrid">
      <label class="f"><span>Ringkasan publik (maks. 300 karakter)</span><textarea name="summary" rows="3" maxlength="300"><?= e($f('summary')) ?></textarea></label>
      <div class="f">
        <span>Foto sampul</span>
        <?php if (!empty($p['cover_image'])): ?>
          <img class="coverprev" src="<?= e(site_url(trim((string)config('cover_url'), '/') . '/' . $p['cover_image'])) ?>" alt="">
          <label class="check"><input type="checkbox" name="remove_cover" value="1"> Hapus sampul</label>
        <?php endif; ?>
        <input type="file" name="cover" accept=".jpg,.jpeg,.png,.webp">
      </div>
    </div>
  </section>

  <div class="formbar">
    <a class="btn btn--line" href="<?= url('proyek.php') ?>">Batal</a>
    <button class="btn btn--primary"><?= icon('check', 18) ?> <?= $p ? 'Simpan Perubahan' : 'Simpan Proyek' ?></button>
  </div>
</form>

<?php if ($p): ?>
<section class="card card--danger formpage" id="bahaya">
  <h3 class="card__title"><?= icon('trash', 18) ?> Hapus proyek</h3>
  <p class="small muted">Semua dokumen, album foto, checklist, biaya beserta bonnya, dan perhitungan margin proyek ini ikut terhapus permanen. Ketik nama proyek untuk konfirmasi.</p>
  <form method="post" class="form">
    <?= csrf_field() ?><input type="hidden" name="action" value="delete_project"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
    <label class="f"><input name="confirm_name" placeholder="<?= e($p['name']) ?>" autocomplete="off" required></label>
    <button class="btn btn--danger btn--sm"><?= icon('trash', 16) ?> Hapus proyek ini</button>
  </form>
</section>
<?php endif; ?>

<?php require APP_ROOT . '/views/app_footer.php'; ?>
