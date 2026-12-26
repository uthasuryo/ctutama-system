<?php
/** Buat / ubah kuitansi: dari pembayaran invoice keluar (?bayar=ID) atau manual. */
require __DIR__ . '/_boot.php';
$me = require_login();
if (!can_use_cash()) redirect('index.php');
$cfg = inv_cfg();

$rc = !empty($_GET['id']) ? q_one('SELECT * FROM receipts WHERE id = ?', [(int)$_GET['id']]) : null;
if (!empty($_GET['id']) && !$rc) not_found();
$validDate = fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d);

// Sumber: pembayaran invoice
$payId = (int)($rc['payment_id'] ?? ($_GET['bayar'] ?? 0));
$pay = $payId ? q_one('SELECT p.*, i.number inv_no, i.client_name, i.subject, i.project_id, i.bank_key, i.total inv_total, i.id inv_id
                       FROM invoice_out_payments p JOIN invoices_out i ON i.id = p.invoice_id WHERE p.id = ?', [$payId]) : null;
if (!$rc && $pay && ($exist = q_val("SELECT id FROM receipts WHERE payment_id = ? AND status <> 'batal'", [$pay['id']]))) {
    flash('info', 'Pembayaran ini sudah punya kuitansi.');
    redirect('kuitansi-lihat.php?id=' . $exist);
}

if (is_post()) {
    csrf_check();
    $date = (string)input('rc_date', date('Y-m-d'));
    $d = [
        'rc_date'        => $date,
        'received_from'  => mb_substr(trim((string)input('received_from', '')), 0, 150),
        'amount'         => parse_rupiah(input('amount')) ?? 0,
        'purpose'        => mb_substr(trim((string)input('purpose', '')), 0, 255),
        'pay_method'     => mb_substr(trim((string)input('pay_method', '')), 0, 255) ?: null,
        'project_id'     => (int)input('project_id', 0) ?: null,
        'signer_name'    => mb_substr(trim((string)input('signer_name', '')), 0, 150) ?: null,
        'signer_title'   => mb_substr(trim((string)input('signer_title', '')), 0, 100) ?: null,
        'payment_id'     => $pay['id'] ?? null,
        'invoice_out_id' => $pay['inv_id'] ?? ($rc['invoice_out_id'] ?? null),
    ];
    $err = [];
    if (!$validDate($date)) $err[] = 'Tanggal tidak valid.';
    if ($d['received_from'] === '') $err[] = 'Isi nama pemberi uang.';
    if ($d['amount'] <= 0) $err[] = 'Isi jumlah uang.';
    if ($d['purpose'] === '') $err[] = 'Isi keterangan "untuk pembayaran".';
    if ($d['project_id'] && !q_val('SELECT COUNT(*) FROM projects WHERE id = ?', [$d['project_id']])) $d['project_id'] = null;
    $number = preg_replace('/\s+/', '', mb_substr(trim((string)input('number', '')), 0, 60));
    if (!$err) {
        if ($rc) {
            $seq = (int)$rc['seq']; $year = (int)$rc['rc_year'];
            if ($number === '') $number = $rc['number'];
            if ((int)substr($date, 0, 4) !== $year && $number === $rc['number']) { [$seq, $number] = rc_next_number($date); $year = (int)substr($date, 0, 4); }
        } else {
            [$seq, $auto] = rc_next_number($date);
            $year = (int)substr($date, 0, 4);
            if ($number === '' || $number === (string)input('auto_number')) $number = $auto;
        }
        if (q_val('SELECT COUNT(*) FROM receipts WHERE number = ? AND id <> ?', [$number, $rc['id'] ?? 0])) $err[] = 'Nomor ' . $number . ' sudah dipakai.';
    }
    if ($err) { flash('error', implode(' ', $err)); keep_old($_POST); redirect('kuitansi-form.php?' . ($rc ? 'id=' . $rc['id'] : ($pay ? 'bayar=' . $pay['id'] : 'baru=1'))); }
    if ($rc) {
        q('UPDATE receipts SET number=?, seq=?, rc_year=?, ' . implode(', ', array_map(fn($k) => "$k=?", array_keys($d))) . ' WHERE id = ?', [$number, $seq, $year, ...array_values($d), $rc['id']]);
        $id = (int)$rc['id'];
    } else {
        q('INSERT INTO receipts (number, seq, rc_year, ' . implode(',', array_keys($d)) . ', created_by) VALUES (?,?,?,' . implode(',', array_fill(0, count($d), '?')) . ',?)', [$number, $seq, $year, ...array_values($d), $me['id']]);
        $id = (int)db()->lastInsertId();
    }
    log_activity($rc ? 'ubah_kuitansi' : 'buat_kuitansi', $number . ' · ' . rupiah($d['amount']));
    flash('success', 'Kuitansi ' . $number . ($rc ? ' diperbarui.' : ' dibuat. Cetak atau simpan sebagai PDF (A5).'));
    redirect('kuitansi-lihat.php?id=' . $id);
}

/* ---------- Isian awal ---------- */
$o = fn($k, $d = '') => old($k, $rc[$k] ?? $d);
$today = date('Y-m-d');
[, $autoNo] = $rc ? [0, $rc['number']] : rc_next_number($o('rc_date', $pay['pay_date'] ?? $today));
$projects = q_all("SELECT id, name FROM projects WHERE is_history = 0 ORDER BY FIELD(status,'berjalan','persiapan','selesai','peluang','tertunda','batal'), created_at DESC");
$money = fn($n) => (float)$n ? number_format((float)$n, 0, ',', '.') : '';
$pre = ['from' => '', 'purpose' => '', 'method' => '', 'project' => 0, 'amount' => 0];
if ($pay) {
    $bank = inv_bank($pay['bank_key']);
    $paidBefore = (float)q_val('SELECT COALESCE(SUM(amount + pph + ppn_wapu + fee),0) FROM invoice_out_payments WHERE invoice_id = ? AND (pay_date < ? OR (pay_date = ? AND id < ?))', [$pay['inv_id'], $pay['pay_date'], $pay['pay_date'], $pay['id']]);
    $gross = inv_settled($pay); // uang diterima + PPh + PPN dipungut + potongan lain
    $cut = $gross - (float)$pay['amount'];
    $isFull = $paidBefore <= 0 && $gross >= (float)$pay['inv_total'] - 1;
    $cutTxt = implode(', ', array_filter([
        (float)$pay['pph'] > 0 ? 'PPh dipotong klien ' . rupiah($pay['pph']) : '',
        (float)$pay['ppn_wapu'] > 0 ? 'PPN dipungut klien ' . rupiah($pay['ppn_wapu']) : '',
        (float)$pay['fee'] > 0 ? 'biaya transfer ' . rupiah($pay['fee']) : '',
    ]));
    $pre = [
        'from'    => $pay['client_name'],
        'purpose' => ($isFull ? 'Pembayaran' : ($paidBefore + $gross >= (float)$pay['inv_total'] - 1 ? 'Pelunasan' : 'Pembayaran sebagian')) . ' invoice ' . $pay['inv_no'] . ($pay['subject'] ? ' · ' . preg_replace('/^Tagihan\s+/i', '', $pay['subject']) : ''),
        'method'  => ($bank ? 'Transfer ke ' . $bank['bank'] . ' ' . $bank['no'] : 'Transfer') . ($cutTxt ? ' · ' . $cutTxt : ''),
        'project' => (int)$pay['project_id'],
        'amount'  => $gross,
    ];
}
$amt = $o('amount', $pre['amount']);
$amtMode = $pay && $cut > 0 ? (abs((float)$amt - (float)$pay['amount']) < 1 ? 'net' : 'gross') : '';

$pageTitle = $rc ? 'Ubah kuitansi' : 'Buat kuitansi';
$active = 'invoice';
require APP_ROOT . '/views/app_header.php';
?>
<div class="toolbar">
  <a class="btn btn--ghost" href="<?= url($rc ? 'kuitansi-lihat.php?id=' . $rc['id'] : ($pay ? 'invoice-lihat.php?id=' . $pay['inv_id'] : 'invoice.php?tab=kuitansi')) ?>"><?= icon('arrow', 16) ?> Kembali</a>
</div>
<form method="post" class="form card rcform" data-rcform>
  <?= csrf_field() ?>
  <input type="hidden" name="auto_number" value="<?= e($autoNo) ?>">
  <h3 class="card__title"><?= $rc ? 'Ubah kuitansi' : 'Buat kuitansi' ?><?= $pay ? ' · dari pembayaran invoice ' . e($pay['inv_no']) : '' ?></h3>
  <div class="fgrid fgrid--3">
    <label class="f"><span>Nomor</span><input name="number" maxlength="60" value="<?= e($o('number', $autoNo)) ?>"></label>
    <label class="f"><span>Tanggal</span><input type="date" name="rc_date" required value="<?= e($o('rc_date', $pay['pay_date'] ?? $today)) ?>"></label>
    <label class="f"><span>Proyek <small class="muted">(opsional)</small></span>
      <select name="project_id" data-search>
        <option value="">— Tidak terkait proyek —</option>
        <?php foreach ($projects as $p): ?><option value="<?= (int)$p['id'] ?>" <?= (int)$o('project_id', $pre['project']) === (int)$p['id'] ? 'selected' : '' ?>><?= e($p['name']) ?></option><?php endforeach; ?>
      </select></label>
  </div>
  <label class="f"><span>Telah terima dari</span><input name="received_from" required maxlength="150" value="<?= e($o('received_from', $pre['from'])) ?>" placeholder="mis. PT Pos Properti Indonesia"></label>

  <?php if ($pay && $cut > 0): ?>
    <fieldset class="paymode rcamt" data-rcamt>
      <legend>Jumlah di kuitansi</legend>
      <label class="radio"><input type="radio" name="amt_mode" value="gross" data-v="<?= $gross ?>" <?= $amtMode !== 'net' ? 'checked' : '' ?>><span><b>Termasuk potongan klien · <?= rupiah($gross) ?></b><small>Uang diterima + <?= e($cutTxt) ?>. Umum untuk klien BUMN/instansi.</small></span></label>
      <label class="radio"><input type="radio" name="amt_mode" value="net" data-v="<?= (float)$pay['amount'] ?>" <?= $amtMode === 'net' ? 'checked' : '' ?>><span><b>Uang yang diterima saja · <?= rupiah($pay['amount']) ?></b><small>Hanya yang masuk ke rekening.</small></span></label>
    </fieldset>
  <?php endif; ?>
  <div class="fgrid">
    <label class="f"><span>Jumlah (Rp)</span><input name="amount" required inputmode="numeric" data-rupiah value="<?= e($money($amt)) ?>" data-rc-amount></label>
    <div class="rcterb"><small>Terbilang</small><em data-rc-terbilang>–</em></div>
  </div>
  <label class="f"><span>Untuk pembayaran</span><input name="purpose" required maxlength="255" value="<?= e($o('purpose', $pre['purpose'])) ?>" placeholder="mis. Uang muka pengadaan furnitur Deputi 5"></label>
  <label class="f"><span>Cara bayar <small class="muted">(opsional)</small></span><input name="pay_method" maxlength="255" value="<?= e($o('pay_method', $pre['method'])) ?>" placeholder="mis. Transfer ke BRI 0407 0108 8799 564 / Tunai"></label>
  <div class="fgrid">
    <label class="f"><span>Penanda tangan</span><input name="signer_name" maxlength="150" value="<?= e($o('signer_name', $cfg['signer_name'])) ?>"></label>
    <label class="f"><span>Jabatan</span><input name="signer_title" maxlength="100" value="<?= e($o('signer_title', $cfg['signer_title'])) ?>"></label>
  </div>
  <div class="upbox__foot"><span></span><button class="btn btn--primary"><?= icon('check', 16) ?> <?= $rc ? 'Simpan perubahan' : 'Simpan & lihat kuitansi' ?></button></div>
</form>
<script src="<?= asset('js/kuitansi.js') ?>" defer></script>
<?php require APP_ROOT . '/views/app_footer.php'; ?>
