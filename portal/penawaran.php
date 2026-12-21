<?php
/** Atur penawaran investasi sebuah proyek & kelola minat investor (admin). */
require __DIR__ . '/_boot.php';
$me = require_admin();

$id = (int)($_GET['proyek'] ?? $_POST['project_id'] ?? 0);
$p = q_one('SELECT * FROM projects WHERE id = ?', [$id]);
if (!$p) {
    flash('error', 'Proyek tidak ditemukan.');
    redirect('investasi.php');
}
if (!empty($p['is_history'])) {
    flash('error', 'Proyek riwayat pengalaman tidak bisa ditawarkan ke investor.');
    redirect('proyek-detail.php?id=' . $id);
}
$o = offer_get($id);
$calc = offer_calc($id);
$self = 'penawaran.php?proyek=' . $id;

if (is_post()) {
    csrf_check();
    $action = (string)input('action', '');

    if ($action === 'save_offer') {
        $scheme = input('scheme') === 'tetap' ? 'tetap' : 'bagi_hasil';
        $status = array_key_exists((string)input('status'), offer_statuses()) ? (string)input('status') : 'draft';
        $conf = array_key_exists((string)input('confidence'), offer_confidence()) ? (string)input('confidence') : 'kasar';
        $data = [
            'status'             => $status,
            'scheme'             => $scheme,
            'capital_needed'     => max(0, (float)(parse_rupiah(input('capital_needed')) ?? 0)),
            'min_ticket'         => parse_rupiah(input('min_ticket')),
            'investor_share_pct' => $scheme === 'bagi_hasil' ? max(0, min(100, (float)str_replace(',', '.', (string)input('investor_share_pct', '0')))) : null,
            'fixed_return_pct'   => $scheme === 'tetap' ? max(0, min(500, (float)str_replace(',', '.', (string)input('fixed_return_pct', '0')))) : null,
            'duration_months'    => max(1, min(60, (int)input('duration_months', 3))),
            'confidence'         => $conf,
            'range_down_pct'     => max(0, min(100, (int)input('range_down_pct', 30))),
            'range_up_pct'       => max(0, min(100, (int)input('range_up_pct', 10))),
            'deadline'           => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)input('deadline')) ? input('deadline') : null,
            'pitch'              => nullable(mb_substr((string)input('pitch', ''), 0, 3000)),
            'risks'              => nullable(mb_substr((string)input('risks', ''), 0, 3000)),
            'payout_note'        => nullable(mb_substr((string)input('payout_note', ''), 0, 250)),
            'updated_by'         => $me['id'],
        ];
        $errors = [];
        if ($data['capital_needed'] <= 0) $errors[] = 'Isi kebutuhan modal.';
        if ($scheme === 'bagi_hasil' && !$data['investor_share_pct']) $errors[] = 'Isi porsi laba untuk investor.';
        if ($scheme === 'tetap' && !$data['fixed_return_pct']) $errors[] = 'Isi imbal hasil tetap.';
        if ($status !== 'draft' && $scheme === 'bagi_hasil' && !$calc) $errors[] = 'Proyek ini belum punya perhitungan margin. Simpan dulu perhitungannya di kalkulator sebelum membuka penawaran bagi hasil.';
        if ($errors) {
            keep_old($_POST);
            flash('error', implode(' ', $errors));
            redirect($self);
        }
        $cols = array_keys($data);
        q('INSERT INTO project_offers (project_id, ' . implode(', ', $cols) . ') VALUES (?' . str_repeat(', ?', count($cols)) . ')
           ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(fn($c) => "$c = VALUES($c)", $cols)), [$id, ...array_values($data)]);
        log_activity('simpan_penawaran', $p['name'] . ' · ' . offer_statuses()[$status][0]);
        $shared = (int)q_val('SELECT COUNT(*) FROM project_investors WHERE project_id = ?', [$id]);
        flash('success', 'Penawaran disimpan.' . ($status === 'dibuka' && !$shared ? ' Belum ada investor yang diberi akses ke proyek ini — atur di bagian "Akses investor" pada halaman proyek.' : ''));
        redirect($self);
    }

    if ($action === 'interest_status') {
        $iid = (int)input('interest_id');
        $st = (string)input('status');
        if (array_key_exists($st, interest_statuses())) {
            q('UPDATE project_interests SET status = ? WHERE id = ? AND project_id = ?', [$st, $iid, $id]);
            log_activity('status_minat', $p['name'] . ' · ' . interest_statuses()[$st]);
            flash('success', 'Status minat diperbarui.');
        }
        redirect($self . '#minat');
    }
    if ($action === 'delete_offer' && $o) {
        $kom = q_all("SELECT u.name FROM project_interests i JOIN users u ON u.id = i.user_id WHERE i.project_id = ? AND i.status = 'komitmen' ORDER BY u.name", [$id]);
        if ($kom) {
            flash('error', 'Penawaran belum bisa dihapus karena ' . implode(', ', array_column($kom, 'name')) . ' sudah berstatus Komitmen. Ubah dulu statusnya (mis. ke Batal) setelah dibicarakan dengan investor.');
            redirect($self . '#minat');
        }
        $n = (int)q_val('SELECT COUNT(*) FROM project_interests WHERE project_id = ?', [$id]);
        db()->beginTransaction();
        q('DELETE FROM project_interests WHERE project_id = ?', [$id]);
        q('DELETE FROM project_offers WHERE project_id = ?', [$id]);
        db()->commit();
        log_activity('hapus_penawaran', $p['name'] . ($n ? " · $n minat ikut dihapus" : ''));
        flash('success', 'Penawaran investasi untuk ' . $p['name'] . ' dihapus. Proyeknya tetap ada.' . ($n ? ' Jangan lupa kabari investor yang sempat berminat.' : ''));
        redirect('investasi.php');
    }
    redirect($self);
}

$f = function (string $k, $d = '') use ($o) {
    $v = old($k);
    if ($v !== null && $v !== '') return $v;
    return $o[$k] ?? $d;
};
$num = fn($v) => ($v === '' || $v === null) ? '' : rtrim(rtrim(number_format((float)str_replace(',', '.', (string)$v), 2, ',', ''), '0'), ',');
$suggestCap = $calc ? (float)$calc['c']['cashOut'] : 0;
$interests = q_all('SELECT i.*, u.name, u.email, u.phone FROM project_interests i JOIN users u ON u.id = i.user_id WHERE i.project_id = ?
                    ORDER BY FIELD(i.status, "baru", "dihubungi", "komitmen", "batal"), i.updated_at DESC, i.created_at DESC', [$id]);
$fund = offer_funding($id);
$investors = q_all("SELECT u.name FROM project_investors pi JOIN users u ON u.id = pi.user_id WHERE pi.project_id = ? ORDER BY u.name", [$id]);
$d = divisions()[$p['division']];

$pageTitle = 'Penawaran Investasi';
$active = 'investasi';
require APP_ROOT . '/views/app_header.php';
?>
<a class="backlink" href="<?= url('proyek-detail.php?id=' . $id) ?>">← <?= e($p['name']) ?></a>

<div class="pagehead">
  <div>
    <h2><?= $o ? 'Atur penawaran investasi' : 'Buat penawaran investasi' ?></h2>
    <p class="muted">Investor akan melihat ringkasan sederhana dari isian ini: kebutuhan modal, perkiraan imbal hasil, durasi, dan risikonya.</p>
  </div>
  <?php if ($o): ?><a class="btn btn--line" href="<?= url('investasi-detail.php?id=' . $id) ?>"><?= icon('eye', 17) ?> Lihat sebagai investor</a><?php endif; ?>
</div>

<?php if (!$calc): ?>
  <div class="alert alert--error"><?= icon('alert', 18) ?> <span>Proyek ini belum punya perhitungan margin, jadi imbal hasil bagi hasil belum bisa dihitung. <a class="link" href="<?= url('kalkulator.php?proyek=' . $id) ?>">Hitung di kalkulator →</a> (perhitungan kasar pun tidak apa-apa)</span></div>
<?php endif; ?>

<div class="offerform">
<form method="post" class="form card" id="offerForm">
  <?= csrf_field() ?><input type="hidden" name="action" value="save_offer"><input type="hidden" name="project_id" value="<?= $id ?>">

  <div class="f"><span>Status penawaran</span>
    <div class="seg seg--wrap">
      <?php foreach (offer_statuses() as $k => [$label, $hint]): ?>
        <label title="<?= e($hint) ?>"><input type="radio" name="status" value="<?= $k ?>" <?= $f('status', 'draft') === $k ? 'checked' : '' ?>><span><?= e($label) ?></span></label>
      <?php endforeach; ?>
    </div>
    <small class="muted">Draf belum terlihat investor. Pilih <b>Dibuka</b> agar investor yang diberi akses bisa melihat dan menyatakan minat.</small>
  </div>

  <div class="f"><span>Skema imbal hasil</span>
    <div class="seg">
      <label><input type="radio" name="scheme" value="bagi_hasil" <?= $f('scheme', 'bagi_hasil') === 'bagi_hasil' ? 'checked' : '' ?>><span>Bagi hasil laba</span></label>
      <label><input type="radio" name="scheme" value="tetap" <?= $f('scheme') === 'tetap' ? 'checked' : '' ?>><span>Imbal hasil tetap</span></label>
    </div>
  </div>

  <div class="fgrid">
    <label class="f" data-scheme="bagi_hasil"><span>Porsi laba bersih untuk investor (%)</span><input name="investor_share_pct" inputmode="decimal" value="<?= e($num($f('investor_share_pct', '50'))) ?>">
      <small class="muted">Dibagi ke semua investor sesuai besar modal masing-masing.</small></label>
    <label class="f" data-scheme="tetap"><span>Imbal hasil tetap (% dari modal, untuk seluruh durasi)</span><input name="fixed_return_pct" inputmode="decimal" value="<?= e($num($f('fixed_return_pct', ''))) ?>" placeholder="mis. 8"></label>
    <label class="f"><span>Durasi sampai dana kembali (bulan)</span><input type="number" name="duration_months" min="1" max="60" value="<?= (int)$f('duration_months', 3) ?>"></label>
    <label class="f"><span>Kebutuhan modal (Rp)</span><input name="capital_needed" inputmode="numeric" data-rupiah value="<?= e($f('capital_needed') ? number_format((float)$f('capital_needed'), 0, ',', '.') : '') ?>" placeholder="0">
      <?php if ($suggestCap > 0): ?><button type="button" class="hint-btn" data-fill-rupiah="capital_needed" data-value="<?= (int)round($suggestCap) ?>"><?= icon('calc', 13) ?> Pakai total belanja di perhitungan: <?= rupiah($suggestCap) ?></button><?php endif; ?></label>
    <label class="f"><span>Minimal per investor (Rp, opsional)</span><input name="min_ticket" inputmode="numeric" data-rupiah value="<?= e($f('min_ticket') ? number_format((float)$f('min_ticket'), 0, ',', '.') : '') ?>" placeholder="mis. 25.000.000"></label>
    <label class="f f--span2"><span>Kapan & bagaimana dana kembali</span><input name="payout_note" maxlength="250" value="<?= e($f('payout_note')) ?>" placeholder="mis. ± 30 hari setelah serah terima barang, saat klien membayar invoice"></label>
  </div>

  <div class="f"><span>Seberapa pasti angkanya?</span>
    <div class="seg seg--wrap">
      <?php foreach (offer_confidence() as $k => [$label, $hint]): ?>
        <label title="<?= e($hint) ?>"><input type="radio" name="confidence" value="<?= $k ?>" <?= $f('confidence', 'kasar') === $k ? 'checked' : '' ?>><span><?= e($label) ?></span></label>
      <?php endforeach; ?>
    </div>
    <small class="muted" id="confHint"></small>
  </div>
  <div class="fgrid" data-ranged>
    <label class="f"><span>Laba bisa lebih rendah sampai (%)</span><input type="number" name="range_down_pct" min="0" max="100" value="<?= (int)$f('range_down_pct', 30) ?>"></label>
    <label class="f"><span>Laba bisa lebih tinggi sampai (%)</span><input type="number" name="range_up_pct" min="0" max="100" value="<?= (int)$f('range_up_pct', 10) ?>"></label>
  </div>

  <div class="preview" id="offerPreview" aria-live="polite"></div>

  <div class="fgrid">
    <label class="f"><span>Penawaran dibuka sampai (opsional)</span><input type="date" name="deadline" value="<?= e($f('deadline')) ?>"></label>
    <div></div>
    <label class="f f--span2"><span>Kenapa proyek ini menarik?</span><textarea name="pitch" rows="4" maxlength="3000" placeholder="mis. Klien BUMN dengan riwayat pembayaran lancar · barang sudah tersedia di principal · proyek sejenis sudah 3 kali kami kerjakan"><?= e($f('pitch')) ?></textarea></label>
    <label class="f f--span2"><span>Risiko & cara kami mengelolanya</span><textarea name="risks" rows="4" maxlength="3000" placeholder="mis. Harga principal bisa naik → kami kunci harga saat PO · Pembayaran klien terlambat → termin 30 hari tercantum di kontrak"><?= e($f('risks')) ?></textarea></label>
  </div>

  <button class="btn btn--primary"><?= icon('check', 18) ?> Simpan penawaran</button>
</form>

<div class="stack">
  <section class="card" id="minat">
    <div class="card__head"><h3>Minat investor <span class="count"><?= $fund['jumlah'] ?></span></h3></div>
    <?php if ($o && $o['capital_needed'] > 0): $pc = min(100, $fund['komitmen'] / $o['capital_needed'] * 100); $pm = min(100, $fund['minat'] / $o['capital_needed'] * 100); ?>
      <div class="fundbar"><div class="fundbar__track"><i class="is-soft" style="width:<?= round($pm, 1) ?>%"></i><i style="width:<?= round($pc, 1) ?>%"></i></div>
        <small><b><?= rupiah($fund['komitmen'], true) ?></b> komitmen · <?= rupiah($fund['minat'], true) ?> total minat · dari <?= rupiah((float)$o['capital_needed'], true) ?></small></div>
    <?php endif; ?>
    <?php if ($interests): ?>
      <ul class="ilist">
        <?php foreach ($interests as $i): $wa = preg_replace('/\D/', '', (string)$i['phone']); if (str_starts_with($wa, '0')) $wa = '62' . substr($wa, 1); ?>
          <li class="<?= $i['status'] === 'batal' ? 'is-off' : '' ?>">
            <div class="ilist__main">
              <b><?= e($i['name']) ?></b>
              <span class="ilist__amt"><?= rupiah((float)$i['amount']) ?></span>
              <small class="muted"><?= e(tgl($i['updated_at'] ?: $i['created_at'])) ?><?= $i['note'] ? ' · “' . e($i['note']) . '”' : '' ?></small>
            </div>
            <div class="ilist__act">
              <?php if ($wa): ?><a class="iconbtn" href="https://wa.me/<?= e($wa) ?>?text=<?= rawurlencode('Halo ' . $i['name'] . ', terima kasih atas minat Anda pada proyek ' . $p['name'] . '.') ?>" target="_blank" rel="noopener" aria-label="WhatsApp <?= e($i['name']) ?>"><?= icon('whatsapp', 17) ?></a><?php endif; ?>
              <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="interest_status"><input type="hidden" name="project_id" value="<?= $id ?>"><input type="hidden" name="interest_id" value="<?= (int)$i['id'] ?>">
                <select name="status" class="select select--sm" data-change-submit aria-label="Status minat <?= e($i['name']) ?>">
                  <?php foreach (interest_statuses() as $k => $v): ?><option value="<?= $k ?>" <?= $i['status'] === $k ? 'selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?>
                </select></form>
            </div>
          </li>
        <?php endforeach; ?>
      </ul>
      <p class="note">Ubah ke <b>Komitmen</b> setelah investor setuju; angkanya masuk ke "modal terkumpul" yang dilihat investor lain.</p>
    <?php else: ?>
      <p class="muted small">Belum ada investor yang menyatakan minat.</p>
    <?php endif; ?>
  </section>

  <section class="card">
    <h3 class="card__title">Siapa yang bisa melihat</h3>
    <?php if ($investors): ?>
      <p class="small"><?= e(implode(', ', array_column($investors, 'name'))) ?></p>
    <?php else: ?>
      <p class="muted small">Belum ada investor yang diberi akses ke proyek ini.</p>
    <?php endif; ?>
    <a class="link small" href="<?= url('proyek-detail.php?id=' . $id . '#akses') ?>">Atur akses investor →</a>
  </section>

  <?php if ($o):
    $komit = array_filter($interests, fn($i) => $i['status'] === 'komitmen');
    $aktif = array_filter($interests, fn($i) => $i['status'] !== 'batal');
    $msg = 'Hapus penawaran investasi untuk "' . $p['name'] . '"?' . "\n\nProyeknya tetap ada, hanya penawarannya yang dihapus dan hilang dari akun investor.";
    if ($interests) $msg .= "\n\nMinat yang ikut terhapus:\n" . implode("\n", array_map(fn($i) => '• ' . $i['name'] . ' — ' . rupiah((float)$i['amount']) . ' (' . interest_statuses()[$i['status']] . ')', $interests)) . "\n\nSebaiknya kabari mereka dulu.";
  ?>
  <section class="card card--danger" id="hapus">
    <h3 class="card__title">Tidak jadi ditawarkan?</h3>
    <?php if ($komit): ?>
      <p class="small"><?= icon('alert', 15) ?> Belum bisa dihapus: <b><?= e(implode(', ', array_column($komit, 'name'))) ?></b> sudah berstatus <b>Komitmen</b>. Bicarakan dengan investor tersebut, lalu ubah statusnya ke <b>Batal</b> di daftar minat.</p>
      <button type="button" class="btn btn--danger btn--sm" disabled><?= icon('trash', 16) ?> Hapus penawaran</button>
    <?php else: ?>
      <p class="small muted">Penawaran dihapus dari halaman investor. Proyek, dokumen, dan perhitungannya tidak terpengaruh.<?= $aktif ? ' ' . count($aktif) . ' minat investor akan ikut terhapus.' : '' ?></p>
      <form method="post" data-confirm="<?= e($msg) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="delete_offer"><input type="hidden" name="project_id" value="<?= $id ?>">
        <button class="btn btn--danger btn--sm"><?= icon('trash', 16) ?> Hapus penawaran</button></form>
    <?php endif; ?>
  </section>
  <?php endif; ?>
</div>
</div>

<script type="application/json" id="offerData"><?= json_encode([
    'np' => $calc ? round($calc['c']['np']) : null,
    'net' => $calc ? round($calc['c']['net']) : null,
    'conf' => array_map(fn($c) => $c[1], offer_confidence()),
], JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script src="<?= asset('js/investasi.js') ?>" defer></script>
<?php require APP_ROOT . '/views/app_footer.php'; ?>
