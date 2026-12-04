<?php
/** Ringkasan investasi sebuah proyek — bahasa sederhana untuk investor (admin: pratinjau). */
require __DIR__ . '/_boot.php';
$me = require_login();
$admin = $me['role'] === 'admin';

$id = (int)($_GET['id'] ?? $_POST['project_id'] ?? 0);
$p = q_one('SELECT * FROM projects WHERE id = ?', [$id]);
$o = $p ? offer_get($id) : null;
if (!$p || !$o || !can_view_offer($id, $o)) {
    flash('error', 'Penawaran tidak ditemukan atau belum dibagikan kepada Anda.');
    redirect('investasi.php');
}
$self = 'investasi-detail.php?id=' . $id;
$open = $o['status'] === 'dibuka';

/* ---------- Investor menyatakan / membatalkan minat ---------- */
if (is_post()) {
    csrf_check();
    if ($admin) redirect($self);
    if (!$open) {
        flash('error', 'Penawaran ini sudah tidak menerima minat baru.');
        redirect($self);
    }
    $action = (string)input('action', '');
    if ($action === 'interest') {
        $amount = (float)(parse_rupiah(input('amount')) ?? 0);
        $note = nullable(mb_substr((string)input('note', ''), 0, 500));
        $min = (float)($o['min_ticket'] ?? 0);
        if ($amount <= 0) {
            flash('error', 'Isi nominal yang ingin Anda investasikan.');
        } elseif ($min > 0 && $amount < $min) {
            flash('error', 'Minimal investasi untuk proyek ini ' . rupiah($min) . '.');
        } elseif ($amount > max((float)$o['capital_needed'], 1) * 2) {
            flash('error', 'Nominal melebihi kebutuhan modal proyek (' . rupiah((float)$o['capital_needed']) . ').');
        } else {
            $old = q_one('SELECT status FROM project_interests WHERE project_id = ? AND user_id = ?', [$id, $me['id']]);
            if ($old && $old['status'] === 'komitmen') {
                flash('error', 'Komitmen Anda sudah dikonfirmasi. Untuk mengubah nominal, silakan hubungi tim CTU.');
                redirect($self);
            }
            $st = (!$old || $old['status'] === 'batal') ? 'baru' : $old['status'];
            q('INSERT INTO project_interests (project_id, user_id, amount, note, status) VALUES (?,?,?,?,?)
               ON DUPLICATE KEY UPDATE amount = VALUES(amount), note = VALUES(note), status = VALUES(status)', [$id, $me['id'], $amount, $note, $st]);
            log_activity('minat_investasi', $p['name'] . ' · ' . rupiah($amount));
            flash('success', ($old && $old['status'] !== 'batal' ? 'Minat Anda diperbarui: ' : 'Terima kasih! Minat Anda tercatat: ') . rupiah($amount) . '. Tim CTU akan menghubungi Anda untuk langkah berikutnya.');
        }
    } elseif ($action === 'cancel') {
        q("UPDATE project_interests SET status = 'batal' WHERE project_id = ? AND user_id = ? AND status <> 'komitmen'", [$id, $me['id']]);
        log_activity('batal_minat', $p['name']);
        flash('success', 'Minat Anda dibatalkan.');
    }
    redirect($self);
}

$calc = offer_calc($id);
$c = $calc['c'] ?? null;
$n = offer_numbers($o, $calc);
$fund = offer_funding($id);
$mine = $admin ? null : q_one('SELECT * FROM project_interests WHERE project_id = ? AND user_id = ?', [$id, $me['id']]);
$mineActive = $mine && $mine['status'] !== 'batal';
[$confLabel, $confText] = offer_confidence()[$o['confidence']];
$d = divisions()[$p['division']];
$cap = (float)$o['capital_needed'];
$min = (float)($o['min_ticket'] ?? 0);
$daysLeft = $o['deadline'] ? (int)floor((strtotime($o['deadline']) - strtotime('today')) / 86400) : null;
$docs = q_all('SELECT id, title, doc_type, file_size, original_name, mime_type FROM project_documents
               WHERE project_id = ? AND album_id IS NULL AND visible_to_investor = 1 ORDER BY doc_date DESC, created_at DESC LIMIT 6', [$id]);
$docTotal = (int)q_val('SELECT COUNT(*) FROM project_documents WHERE project_id = ? AND visible_to_investor = 1', [$id]);
$fundPct = $cap > 0 ? min(100, $fund['komitmen'] / $cap * 100) : 0;
$wa = preg_replace('/\D/', '', (string)(config('company')['whatsapp'] ?? ''));
$range = fn(?float $lo, ?float $hi) => $lo === null ? '–' : (($hi === null || abs($hi - $lo) < 1) ? rupiah($lo, true) : rupiah($lo, true) . ' – ' . rupiah($hi, true));

$pageTitle = 'Ringkasan Investasi';
$active = 'investasi';
require APP_ROOT . '/views/app_header.php';
?>
<?php if ($admin): ?>
  <div class="alert alert--info previewbar"><?= icon('eye', 18) ?> <span>Pratinjau: beginilah investor melihat penawaran ini<?= $o['status'] === 'draft' ? ' (masih <b>draf</b>, belum terlihat investor)' : '' ?>.</span> <a class="btn btn--sm btn--line" href="<?= url('penawaran.php?proyek=' . $id) ?>"><?= icon('edit', 15) ?> Atur penawaran</a></div>
<?php endif; ?>

<a class="backlink" href="<?= url('investasi.php') ?>">← Peluang investasi</a>

<!-- ============ Kepala ============ -->
<section class="ihero" style="--dc:<?= e($d['color']) ?>">
  <div class="ihero__tags">
    <span class="chip" style="--c:<?= e($d['color']) ?>"><?= icon($d['icon'], 14) ?> <?= e($d['name']) ?></span>
    <span class="status status--<?= e($p['status']) ?>"><?= e(project_statuses()[$p['status']]) ?></span>
    <span class="conf conf--<?= e($o['confidence']) ?>" tabindex="0" title="<?= e($confText) ?>"><?= icon($o['confidence'] === 'pasti' ? 'check-circle' : 'info', 14) ?> <?= e($confLabel) ?></span>
  </div>
  <h2><?= e($p['name']) ?></h2>
  <p class="muted"><?= e(implode(' · ', array_filter([$p['client'], $p['location']]))) ?></p>
  <?php if ($o['status'] !== 'dibuka'): ?>
    <p class="ihero__closed"><?= icon('lock', 15) ?> <?= e(offer_statuses()[$o['status']][1]) ?>.</p>
  <?php elseif ($daysLeft !== null): ?>
    <p class="ihero__dl <?= $daysLeft <= 7 ? 'is-soon' : '' ?>"><?= icon('clock', 15) ?> <?= $daysLeft >= 0 ? 'Dibuka sampai ' . e(tgl($o['deadline'])) . ' · ' . ($daysLeft === 0 ? 'hari terakhir' : $daysLeft . ' hari lagi') : 'Batas waktu sudah lewat (' . e(tgl($o['deadline'])) . ')' ?></p>
  <?php endif; ?>
</section>

<!-- ============ 4 angka utama ============ -->
<section class="itiles">
  <div class="itile itile--hero">
    <small>Perkiraan imbal hasil</small>
    <b><?= $n['ready'] ? e(pct_range($n['roiLow'], $n['roiHigh'])) : 'Sedang dihitung' ?></b>
    <span><?= $n['ready'] ? 'dari modal, dalam ±' . e(months_h($n['months'])) : 'Angka akan tampil setelah perhitungan selesai' ?></span>
  </div>
  <div class="itile">
    <small>Kebutuhan modal</small>
    <b><?= rupiah($cap, true) ?></b>
    <span><?= $min > 0 ? 'Minimal ' . rupiah($min, true) . ' per investor' : 'Bisa dibagi beberapa investor' ?></span>
  </div>
  <div class="itile">
    <small>Dana kembali</small>
    <b>±<?= e(months_h($n['months'])) ?></b>
    <span><?= $o['payout_note'] ? e($o['payout_note']) : 'Modal + bagian keuntungan dibayar di akhir' ?></span>
  </div>
  <div class="itile">
    <small>Skema</small>
    <b><?= $o['scheme'] === 'tetap' ? 'Imbal hasil tetap' : 'Bagi hasil' ?></b>
    <span><?= $o['scheme'] === 'tetap' ? e(pct((float)$o['fixed_return_pct'] / 100)) . ' dari modal, berapa pun laba proyek' : e(pct((float)$o['investor_share_pct'] / 100)) . ' laba bersih untuk investor' ?></span>
  </div>
</section>

<?php if ($cap > 0 && ($fund['komitmen'] > 0 || $o['status'] === 'terpenuhi')): ?>
  <div class="fundbar fundbar--lg">
    <div class="fundbar__head"><b>Modal terkumpul</b><span><?= $o['status'] === 'terpenuhi' ? '100' : number_format($fundPct, 0, ',', '.') ?>%</span></div>
    <div class="fundbar__track"><i style="width:<?= $o['status'] === 'terpenuhi' ? 100 : round($fundPct, 1) ?>%"></i></div>
    <small class="muted">Dari komitmen investor yang sudah dikonfirmasi.</small>
  </div>
<?php endif; ?>

<div class="inv">
  <!-- ============ Simulasi + minat ============ -->
  <aside class="inv__side">
    <section class="card isim" id="simulasi">
      <h3 class="card__title"><?= icon('calc', 18) ?> Simulasi untuk Anda</h3>
      <?php if ($n['ready']): ?>
      <form method="post" class="form" id="simForm">
        <?= csrf_field() ?><input type="hidden" name="action" value="interest"><input type="hidden" name="project_id" value="<?= $id ?>">
        <label class="f"><span>Jika saya berinvestasi</span>
          <input name="amount" id="simAmount" inputmode="numeric" data-rupiah autocomplete="off" value="<?= e(number_format($mineActive ? (float)$mine['amount'] : min(max($min, 100000000), $cap ?: 100000000), 0, ',', '.')) ?>"></label>
        <div class="chips" id="simChips">
          <?php foreach ([25, 50, 100, 250, 500] as $jt): $v = $jt * 1000000; if ($cap > 0 && $v > $cap) continue; if ($min > 0 && $v < $min) continue; ?>
            <button type="button" class="chipbtn" data-amount="<?= $v ?>"><?= $jt ?> jt</button>
          <?php endforeach; ?>
        </div>
        <div class="simout" aria-live="polite">
          <div class="simout__big"><small>Perkiraan dana kembali</small><b id="simTotal">–</b></div>
          <dl>
            <div><dt>Modal Anda kembali</dt><dd id="simCap">–</dd></div>
            <div><dt>Bagian keuntungan</dt><dd id="simGain" class="pos">–</dd></div>
            <div><dt>Waktu</dt><dd>±<?= e(months_h($n['months'])) ?></dd></div>
          </dl>
          <p class="simout__note" id="simNote"></p>
        </div>
        <?php if (!$admin && $open && ($mine['status'] ?? '') === 'komitmen'): ?>
          <p class="note center">Komitmen Anda sudah dikonfirmasi. Untuk mengubah nominal, hubungi tim CTU.</p>
        <?php elseif (!$admin && $open): ?>
          <details class="simnote"><summary>Tambah catatan (opsional)</summary>
            <label class="f"><textarea name="note" rows="2" maxlength="500" placeholder="mis. Bisa transfer minggu depan"><?= e($mine['note'] ?? '') ?></textarea></label></details>
          <button class="btn btn--primary btn--block btn--lg"><?= icon('hand', 18) ?> <?= $mineActive ? 'Perbarui minat saya' : 'Saya tertarik' ?></button>
          <p class="note center">Belum mengikat. Tim CTU akan menghubungi Anda untuk perjanjian dan rekening.</p>
        <?php endif; ?>
      </form>
      <?php else: ?>
        <p class="muted small">Simulasi tersedia setelah perhitungan proyek selesai.</p>
      <?php endif; ?>

      <?php if ($mineActive): ?>
        <div class="mine">
          <div><small>Minat Anda</small><b><?= rupiah((float)$mine['amount']) ?></b><span class="pill <?= $mine['status'] === 'komitmen' ? 'pill--green' : 'pill--blue' ?>"><?= e(interest_statuses()[$mine['status']]) ?></span></div>
          <?php if ($open && $mine['status'] !== 'komitmen'): ?>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="project_id" value="<?= $id ?>">
              <button class="link link--danger small" data-confirm="Batalkan minat Anda pada proyek ini?">Batalkan minat</button></form>
          <?php endif; ?>
        </div>
      <?php endif; ?>
      <?php if ($wa): ?>
        <a class="btn btn--line btn--block" href="https://wa.me/<?= e($wa) ?>?text=<?= rawurlencode('Halo CTU, saya ingin bertanya tentang peluang investasi proyek "' . $p['name'] . '".') ?>" target="_blank" rel="noopener"><?= icon('whatsapp', 18) ?> Tanya via WhatsApp</a>
      <?php endif; ?>
    </section>
  </aside>

  <div class="inv__main">
    <!-- ============ Alur uang ============ -->
    <section class="card">
      <h3 class="card__title">Ke mana uang Anda & kapan kembali</h3>
      <ol class="flow">
        <li><span class="flow__n"><?= icon('coins', 18) ?></span><div><b>Modal masuk</b><small>Anda transfer setelah perjanjian ditandatangani.</small></div></li>
        <li><span class="flow__n"><?= icon($d['icon'], 18) ?></span><div><b><?= $p['division'] === 'konstruksi' ? 'Material & pengerjaan' : ($p['division'] === 'it' ? 'Perangkat & pengerjaan' : 'Pembelian barang') ?></b><small>Modal dipakai untuk belanja <?= $p['division'] === 'pengadaan' ? 'barang ke principal/vendor' : 'kebutuhan proyek' ?> dan pengiriman.</small></div></li>
        <li><span class="flow__n"><?= icon('file', 18) ?></span><div><b>Serah terima & tagihan</b><small>Pekerjaan diserahkan ke <?= e($p['client'] ?: 'klien') ?>, lalu CTU menagih pembayaran.</small></div></li>
        <li class="is-end"><span class="flow__n"><?= icon('trend', 18) ?></span><div><b>Modal + keuntungan kembali</b><small>± bulan ke-<?= (int)$n['months'] ?><?= $o['payout_note'] ? ' · ' . e($o['payout_note']) : '' ?></small></div></li>
      </ol>
    </section>

    <!-- ============ Dari mana keuntungannya ============ -->
    <?php if ($c && $c['net'] > 0): $net = $c['net']; $seg = fn($v) => max(0, $v) / $net * 100; $np = $c['np']; ?>
    <section class="card">
      <h3 class="card__title">Dari mana keuntungannya</h3>
      <p class="muted small">Setiap <b>Rp 100</b> yang dibayar <?= e($p['client'] ?: 'klien') ?> (sebelum PPN) kira-kira dipakai untuk:</p>
      <div class="split" role="img" aria-label="Biaya <?= round($seg($c['cost'])) ?> persen, pajak <?= round($seg($c['pph'])) ?> persen, laba bersih <?= round($seg($np)) ?> persen">
        <i class="split__cost" style="width:<?= round($seg($c['cost']), 2) ?>%"></i><i class="split__tax" style="width:<?= round($seg($c['pph']), 2) ?>%"></i><i class="split__np" style="width:<?= round($seg($np), 2) ?>%"></i>
      </div>
      <ul class="legend">
        <li><span class="sw sw--cost"></span><div><b>Rp <?= number_format($seg($c['cost']), 0, ',', '.') ?></b> biaya proyek<small><?= rupiah($c['cost'], true) ?> · barang, pengiriman, tenaga kerja</small></div></li>
        <li><span class="sw sw--tax"></span><div><b>Rp <?= number_format($seg($c['pph']), 0, ',', '.') ?></b> pajak penghasilan<small><?= rupiah($c['pph'], true) ?></small></div></li>
        <li><span class="sw sw--np"></span><div><b>Rp <?= number_format($seg($np), 0, ',', '.') ?></b> laba bersih<small><?= rupiah($np, true) ?><?= $n['ranged'] && $o['scheme'] === 'bagi_hasil' ? ' (perkiraan tengah)' : '' ?></small></div></li>
      </ul>
      <?php if ($o['scheme'] === 'bagi_hasil' && $np > 0): $sh = (float)$o['investor_share_pct']; ?>
        <div class="share">
          <p class="small"><b>Laba bersih dibagi:</b></p>
          <div class="share__bar"><i style="width:<?= $sh ?>%"><?= e(pct($sh / 100, 0)) ?> investor</i><i style="width:<?= 100 - $sh ?>%"><?= e(pct((100 - $sh) / 100, 0)) ?> CTU</i></div>
          <p class="note">Bagian investor (<?= rupiah($n['pool'], true) ?>) dibagi sesuai besar modal masing-masing. Contoh: modal <?= rupiah($cap * .1, true) ?> (10% dari kebutuhan) mendapat 10% dari bagian investor.</p>
        </div>
      <?php elseif ($o['scheme'] === 'tetap' && $n['cover'] !== null): ?>
        <p class="safety <?= $n['cover'] >= 1.5 ? 'is-ok' : 'is-warn' ?>"><?= icon($n['cover'] >= 1.5 ? 'shield' : 'alert', 16) ?>
          <span>Perkiraan laba proyek <b><?= number_format($n['cover'], 1, ',', '.') ?>×</b> dari total imbal hasil yang dijanjikan ke investor (<?= rupiah($n['pool'], true) ?>).<?= $n['cover'] >= 1.5 ? ' Ada ruang aman bila biaya sedikit naik.' : ' Ruangnya tipis; perhatikan risikonya.' ?></span></p>
      <?php endif; ?>
      <?php if ($np <= 0): ?><p class="safety is-warn"><?= icon('alert', 16) ?> <span>Perhitungan saat ini belum menunjukkan laba. Tanyakan ke tim CTU sebelum memutuskan.</span></p><?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($o['confidence'] !== 'pasti'): ?>
      <div class="callout callout--<?= e($o['confidence']) ?>"><?= icon('info', 18) ?><div><b>Kenapa angkanya berupa rentang?</b><p><?= e($confText) ?><?= $n['ranged'] ? ' Rentang memperhitungkan laba ' . (int)$o['range_down_pct'] . '% lebih rendah sampai ' . (int)$o['range_up_pct'] . '% lebih tinggi dari perkiraan.' : '' ?></p></div></div>
    <?php endif; ?>

    <?php if ($o['pitch'] || $p['description'] || $p['summary']): ?>
    <section class="card prose">
      <h3 class="card__title">Kenapa proyek ini</h3>
      <?= nl2br(e($o['pitch'] ?: ($p['description'] ?: $p['summary']))) ?>
    </section>
    <?php endif; ?>

    <?php if ($o['risks']): ?>
    <section class="card prose">
      <h3 class="card__title">Risiko & cara kami mengelolanya</h3>
      <?= nl2br(e($o['risks'])) ?>
    </section>
    <?php endif; ?>

    <?php if ($docTotal): ?>
    <section class="card">
      <div class="card__head"><h3>Dokumen pendukung <span class="count"><?= $docTotal ?></span></h3><a class="link" href="<?= url('proyek-detail.php?id=' . $id . '&tab=dokumen') ?>">Semua →</a></div>
      <ul class="dlist">
        <?php foreach ($docs as $doc): ?>
          <li><span class="fi fi--sm fi--<?= file_icon($doc['original_name']) ?>"><?= e(strtoupper(pathinfo($doc['original_name'], PATHINFO_EXTENSION))) ?></span>
            <a class="dlist__main" href="<?= url('unduh.php?t=proyek&id=' . $doc['id'] . '&lihat=1') ?>" target="_blank" rel="noopener"><b><?= e($doc['title']) ?></b><small><?= e($doc['doc_type']) ?> · <?= filesize_h((int)$doc['file_size']) ?></small></a></li>
        <?php endforeach; ?>
      </ul>
    </section>
    <?php endif; ?>

    <!-- ============ Rincian teknis (dilipat) ============ -->
    <?php if ($c): ?>
    <details class="card techd">
      <summary><span><?= icon('chart', 18) ?> Rincian perhitungan lengkap</span><small>Untuk yang ingin mengecek angka secara detail</small></summary>
      <table class="table table--sm">
        <tbody>
          <tr><td>Nilai proyek (sebelum PPN)</td><td class="r nowrap"><?= rupiah($c['net']) ?></td></tr>
          <?php foreach ($calc['in']['rows'] as $row): ?>
            <tr class="sub"><td><?= e($row['n']) ?></td><td class="r nowrap">− <?= rupiah((float)$row['a']) ?></td></tr>
          <?php endforeach; ?>
          <tr><td>Total biaya (sebelum PPN)</td><td class="r nowrap">− <?= rupiah($c['cost']) ?></td></tr>
          <tr><td>Laba kotor</td><td class="r nowrap"><?= rupiah($c['gp']) ?></td></tr>
          <tr><td>Pajak penghasilan (<?= $c['kon'] ? 'PPh final' : 'PPh Badan' ?>)</td><td class="r nowrap">− <?= rupiah($c['pph']) ?></td></tr>
          <tr class="tot"><td>Laba bersih</td><td class="r nowrap"><?= rupiah($c['np']) ?> <small class="muted">(<?= e(pct($c['npm'] !== null ? $c['npm'] / 100 : null)) ?>)</small></td></tr>
          <tr><td>Uang keluar untuk belanja (termasuk PPN)</td><td class="r nowrap"><?= rupiah($c['cashOut']) ?></td></tr>
        </tbody>
      </table>
      <p class="note">PPN dipungut dari klien dan disetor ke negara, jadi tidak dihitung sebagai keuntungan. <a class="link" href="<?= url('kalkulator.php?proyek=' . $id) ?>">Buka di kalkulator lengkap →</a></p>
    </details>
    <?php endif; ?>
  </div>
</div>

<?php if (!$admin && $open && $n['ready'] && ($mine['status'] ?? '') !== 'komitmen'): ?>
  <a class="isticky" href="#simulasi"><span><small>Perkiraan imbal hasil</small><b><?= e(pct_range($n['roiLow'], $n['roiHigh'])) ?></b></span><span class="btn btn--primary"><?= $mineActive ? 'Minat saya' : 'Saya tertarik' ?></span></a>
<?php endif; ?>

<script type="application/json" id="simData"><?= json_encode([
    'lo' => $n['roiLow'], 'mid' => $n['roiMid'], 'hi' => $n['roiHigh'], 'ranged' => $n['ranged'],
    'cap' => $cap, 'min' => $min, 'months' => $n['months'], 'scheme' => $o['scheme'],
], JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script src="<?= asset('js/investasi.js') ?>" defer></script>
<?php require APP_ROOT . '/views/app_footer.php'; ?>
