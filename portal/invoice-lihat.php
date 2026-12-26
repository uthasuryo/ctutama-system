<?php
/** Lihat & cetak invoice keluar + catat pembayaran, tautan faktur keluaran. */
require __DIR__ . '/_boot.php';
$me = require_login();
if (!can_use_cash()) redirect('index.php');
$admin = $me['role'] === 'admin';

$inv = q_one('SELECT i.*, p.name project_name FROM invoices_out i LEFT JOIN projects p ON p.id = i.project_id WHERE i.id = ?', [(int)($_GET['id'] ?? 0)]);
if (!$inv) not_found();
$self = 'invoice-lihat.php?id=' . $inv['id'];

if (is_post()) {
    csrf_check();
    $action = (string)input('action', '');
    if ($action === 'add_pay') {
        $date = (string)input('pay_date', date('Y-m-d'));
        $amount = parse_rupiah(input('amount')) ?? 0;
        $pph = parse_rupiah(input('pph')) ?? 0;
        $ppnW = input('wapu') ? (parse_rupiah(input('ppn_wapu')) ?? 0) : 0;
        $fee = parse_rupiah(input('fee')) ?? 0;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date) || ($amount <= 0 && $pph <= 0 && $ppnW <= 0) || $amount < 0 || $pph < 0 || $ppnW < 0 || $fee < 0) {
            flash('error', 'Isi tanggal dan jumlah yang diterima.');
            redirect($self . '#bayar');
        }
        $cashId = null;
        $cashMode = (string)input('cash_mode', 'new');
        if ($cashMode === 'link') {
            $tx = q_one("SELECT id FROM cash_tx WHERE id = ? AND direction = 'in' AND NOT EXISTS (SELECT 1 FROM invoice_out_payments x WHERE x.cash_tx_id = cash_tx.id)", [(int)input('link_cash')]);
            if (!$tx) { flash('error', 'Pilih uang masuk yang sudah tercatat di Buku Kas.'); redirect($self . '#bayar'); }
            $cashId = (int)$tx['id'];
        }
        if ($cashMode === 'new' && $amount > 0) {
            $fund = (string)input('fund', '');
            q('INSERT INTO cash_tx (tx_date, direction, category, party, description, amount, project_id, fund, created_by) VALUES (?,?,?,?,?,?,?,?,?)', [
                $date, 'in', 'Pembayaran klien', mb_substr($inv['client_name'], 0, 150), mb_substr('Pembayaran invoice ' . $inv['number'], 0, 255),
                $amount, $inv['project_id'], isset(cash_funds()[$fund]) ? $fund : null, $me['id'],
            ]);
            $cashId = (int)db()->lastInsertId();
        }
        q('INSERT INTO invoice_out_payments (invoice_id, pay_date, amount, pph, ppn_wapu, fee, cash_tx_id, note, created_by) VALUES (?,?,?,?,?,?,?,?,?)',
          [$inv['id'], $date, $amount, $pph, $ppnW, $fee, $cashId, mb_substr(trim((string)input('note', '')), 0, 255) ?: null, $me['id']]);
        log_activity('bayar_invoice', $inv['number'] . ' · ' . rupiah($amount) . ($pph ? ' + PPh ' . rupiah($pph) : '') . ($ppnW ? ' + PPN dipungut ' . rupiah($ppnW) : '') . ($fee ? ' + potongan ' . rupiah($fee) : ''));
        flash('success', 'Pembayaran ' . rupiah($amount) . ' dicatat' . match ($cashMode) {
            'link' => ' dan ditautkan ke uang masuk yang sudah ada di Buku Kas (tidak dicatat dua kali).',
            'new' => $cashId ? ' dan masuk Buku Kas.' : '.',
            default => '. Buku Kas tidak diubah.',
        });
        redirect($self);
    }
    /* Lengkapi potongan pembayaran yang sudah dicatat (uang diterima & Buku Kas tidak berubah) */
    if ($action === 'edit_pay') {
        $p = q_one('SELECT * FROM invoice_out_payments WHERE id = ? AND invoice_id = ?', [(int)input('pay_id'), $inv['id']]);
        if ($p) {
            $pph = parse_rupiah(input('pph')) ?? 0;
            $ppnW = parse_rupiah(input('ppn_wapu')) ?? 0;
            $fee = parse_rupiah(input('fee')) ?? 0;
            if ($pph < 0 || $ppnW < 0 || $fee < 0) { flash('error', 'Potongan tidak valid.'); redirect($self . '#bayar'); }
            q('UPDATE invoice_out_payments SET pph = ?, ppn_wapu = ?, fee = ?, note = ? WHERE id = ?', [$pph, $ppnW, $fee, mb_substr(trim((string)input('note', '')), 0, 255) ?: null, $p['id']]);
            log_activity('ubah_bayar_invoice', $inv['number'] . ' · PPh ' . rupiah($pph) . ' · PPN dipungut ' . rupiah($ppnW) . ' · potongan ' . rupiah($fee));
            flash('success', 'Potongan pembayaran diperbarui.');
        }
        redirect($self . '#bayar');
    }
    if ($action === 'del_pay') {
        $p = q_one('SELECT * FROM invoice_out_payments WHERE id = ? AND invoice_id = ?', [(int)input('pay_id'), $inv['id']]);
        if ($p) {
            q('DELETE FROM invoice_out_payments WHERE id = ?', [$p['id']]);
            $tx = $p['cash_tx_id'] ? q_one('SELECT * FROM cash_tx WHERE id = ?', [$p['cash_tx_id']]) : null;
            // Hanya transaksi yang dibuat dari invoice ini yang ikut dihapus; uang masuk lama yang ditautkan dibiarkan
        if ($tx && str_starts_with((string)$tx['description'], 'Pembayaran invoice ' . $inv['number'])) cash_trash_put('tx', $tx, cash_label($tx, 'in'));
        else $tx = null;
            log_activity('hapus_bayar_invoice', $inv['number'] . ' · ' . rupiah($p['amount']));
            flash('success', 'Pembayaran dihapus' . ($tx ? '; transaksinya di Buku Kas dipindah ke Tempat sampah.' : '.'));
        }
        redirect($self);
    }
    if ($action === 'cancel' || $action === 'reactivate') {
        q('UPDATE invoices_out SET status = ? WHERE id = ?', [$action === 'cancel' ? 'batal' : 'terbit', $inv['id']]);
        log_activity($action === 'cancel' ? 'batal_invoice' : 'aktifkan_invoice', $inv['number']);
        flash('success', $action === 'cancel' ? 'Invoice ' . $inv['number'] . ' dibatalkan. Nomornya tetap tercatat agar urutan tidak loncat.' : 'Invoice diaktifkan lagi.');
        redirect($self);
    }
    if ($action === 'delete' && $admin) {
        if (q_val('SELECT COUNT(*) FROM invoice_out_payments WHERE invoice_id = ?', [$inv['id']])) {
            flash('error', 'Invoice yang sudah ada pembayarannya tidak bisa dihapus. Batalkan saja.');
            redirect($self);
        }
        q('DELETE FROM invoices_out WHERE id = ?', [$inv['id']]);
        log_activity('hapus_invoice', $inv['number']);
        flash('success', 'Invoice ' . $inv['number'] . ' dihapus.');
        redirect('invoice.php?tahun=' . $inv['inv_year']);
    }
    redirect($self);
}

$cfg = inv_cfg();
$lines = q_all('SELECT * FROM invoice_out_items WHERE invoice_id = ? ORDER BY sort, id', [$inv['id']]);
$pays = q_all('SELECT * FROM invoice_out_payments WHERE invoice_id = ? ORDER BY pay_date, id', [$inv['id']]);
$rcByPay = array_column(q_all("SELECT payment_id, id FROM receipts WHERE invoice_out_id = ? AND payment_id IS NOT NULL AND status <> 'batal'", [$inv['id']]), 'id', 'payment_id');
$paid = ['amount' => array_sum(array_column($pays, 'amount')), 'pph' => array_sum(array_column($pays, 'pph')),
         'ppn' => array_sum(array_column($pays, 'ppn_wapu')), 'fee' => array_sum(array_column($pays, 'fee'))];
$st = inv_state($inv, $paid);
$rest = max(0, (float)$inv['total'] - inv_settled($paid));
$ppnLeft = max(0, (float)$inv['ppn'] - $paid['ppn']); // PPN invoice yang belum tercatat dipungut klien
$fks = q_all("SELECT * FROM tax_invoices WHERE direction = 'out' AND invoice_out_id = ? ORDER BY fdate", [$inv['id']]);
$cashCands = $rest > 0 ? q_all("SELECT t.id, t.tx_date, t.party, t.description, t.amount, t.category FROM cash_tx t
    WHERE t.direction = 'in' AND t.tx_date >= DATE_SUB(?, INTERVAL 30 DAY)
      AND NOT EXISTS (SELECT 1 FROM invoice_out_payments x WHERE x.cash_tx_id = t.id)
    ORDER BY (t.project_id <=> ?) DESC, ABS(t.amount - ?) ASC LIMIT 40", [$inv['inv_date'], $inv['project_id'], $rest]) : [];
$cashMatch = null;
// Sudah ada pembayaran → sisa biasanya potongan klien, jangan menebak uang masuk lain
if (!$pays) foreach ($cashCands as $c) {
    $near = (float)$c['amount'] > 0 && (float)$c['amount'] <= $rest + 1 && (float)$c['amount'] >= $rest * 0.9; // diterima setelah dipotong PPh
    if ($near) { $cashMatch = $c; break; }
}
$bank = inv_bank($inv['bank_key']);
$qtyFmt = fn($q) => rtrim(rtrim(number_format((float)$q, 2, ',', '.'), '0'), ',');
$rpp = fn($n) => 'Rp ' . number_format((float)$n, 0, ',', '.');
$bulanPanjang = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
$tglPanjang = fn($d) => (int)date('j', strtotime($d)) . ' ' . $bulanPanjang[(int)date('n', strtotime($d))] . ' ' . date('Y', strtotime($d));

$pageTitle = 'Invoice ' . $inv['number'];
$docTitle = 'Invoice ' . str_replace('/', '-', $inv['number']) . ' - ' . $inv['client_name']; // nama file PDF bawaan
$active = 'invoice';
require APP_ROOT . '/views/app_header.php';
?>

<div class="toolbar noprint">
  <a class="btn btn--ghost" href="<?= url('invoice.php?tahun=' . $inv['inv_year']) ?>"><?= icon('arrow', 16) ?> Semua invoice</a>
  <button type="button" class="btn btn--primary" data-print><?= icon('printer', 17) ?> Cetak / simpan PDF</button>
  <?php if ($inv['status'] !== 'batal'): ?><a class="btn btn--line" href="<?= url('invoice-form.php?id=' . $inv['id']) ?>"><?= icon('edit', 16) ?> Ubah</a><?php endif; ?>
</div>

<div class="cols cols--detail invview">
  <div class="invpaper-wrap">
    <article class="invdoc <?= $inv['status'] === 'batal' ? 'is-void' : '' ?> <?= count($lines) > 12 ? 'invdoc--dense' : '' ?>" aria-label="Invoice <?= e($inv['number']) ?>">
      <table class="invsheet" role="presentation"><thead><tr><td><div class="invsheet__top"></div></td></tr></thead><tfoot><tr><td><div class="invsheet__space"></div></td></tr></tfoot><tbody><tr><td>
      <header class="invdoc__head">
        <img src="<?= asset('img/kop-logo.png') ?>" alt="PT Candaka Tiga Utama" class="invdoc__logo">
        <div class="invdoc__title">
          <h1>INVOICE</h1>
          <table class="invdoc__meta">
            <tr><th>Nomor</th><td><?= e($inv['number']) ?></td></tr>
            <tr><th>Tanggal</th><td><?= e($tglPanjang($inv['inv_date'])) ?></td></tr>
            <?php if ($inv['due_date']): ?><tr><th>Jatuh tempo</th><td><?= e($tglPanjang($inv['due_date'])) ?></td></tr><?php endif; ?>
          </table>
        </div>
      </header>

      <section class="invdoc__parties">
        <div>
          <small>Dari</small>
          <b>PT Candaka Tiga Utama</b>
          <p><?= nl2br(e($cfg['address'])) ?></p>
          <?php if ($cfg['npwp']): ?><p>NPWP: <?= e($cfg['npwp']) ?></p><?php endif; ?>
          <p><?= e(implode(' · ', array_filter([$cfg['phone'], $cfg['email']]))) ?></p>
        </div>
        <div>
          <small>Kepada</small>
          <b><?= e($inv['client_name']) ?></b>
          <?php if ($inv['client_address']): ?><p><?= e($inv['client_address']) ?></p><?php endif; ?>
          <?php if ($inv['client_npwp']): ?><p>NPWP: <?= e($inv['client_npwp']) ?></p><?php endif; ?>
        </div>
      </section>
      <?php if ($inv['subject']): ?><p class="invdoc__subject"><b>Perihal:</b> <?= e($inv['subject']) ?></p><?php endif; ?>

      <table class="invdoc__items">
        <thead><tr><th class="c">No</th><th>Uraian</th><th class="r">Jumlah</th><th class="r">Harga satuan</th><th class="r">Total</th></tr></thead>
        <tbody>
          <?php foreach ($lines as $i => $it): ?>
            <tr><td class="c"><?= $i + 1 ?></td><td><?= e($it['description']) ?></td><td class="r"><?= e($qtyFmt($it['qty'])) ?><?= $it['unit'] ? ' ' . e($it['unit']) : '' ?></td><td class="r"><?= $rpp($it['price']) ?></td><td class="r"><?= $rpp(round((float)$it['qty'] * (float)$it['price'])) ?></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php if (count($lines) > 5): ?><p class="invdoc__items-count"><?= count($lines) ?> item</p><?php endif; ?>

      <div class="invdoc__end">
      <div class="invdoc__bottom">
        <div class="invdoc__words">
          <small>Terbilang</small>
          <p><em><?= e(terbilang((float)$inv['total'])) ?></em></p>
          <?php if ($bank): ?>
            <small>Pembayaran ditransfer ke</small>
            <p><b><?= e($bank['bank']) ?> <?= e($bank['no']) ?></b><br>a.n. <?= e($bank['name']) ?></p>
          <?php endif; ?>
          <?php if ($inv['notes']): ?><small>Catatan</small><p><?= nl2br(e($inv['notes'])) ?></p><?php endif; ?>
        </div>
        <table class="invdoc__tot">
          <tr><th>Subtotal</th><td><?= $rpp($inv['subtotal']) ?></td></tr>
          <?php if ((float)$inv['discount'] > 0): ?><tr><th>Potongan</th><td>−<?= $rpp($inv['discount']) ?></td></tr><?php endif; ?>
          <?php if ($inv['tax_mode'] === 'ppn'): ?>
            <tr class="sub"><th>DPP nilai lain (11/12)</th><td><?= $rpp($inv['dpp']) ?></td></tr>
            <tr><th>PPN 12%</th><td><?= $rpp($inv['ppn']) ?></td></tr>
          <?php endif; ?>
          <tr class="grand"><th>Total</th><td><?= $rpp($inv['total']) ?></td></tr>
        </table>
      </div>

      <section class="invdoc__sign">
        <p><?= e($cfg['city'] ?: 'Bandung') ?>, <?= e($tglPanjang($inv['inv_date'])) ?></p>
        <p>Hormat kami,<br><b>PT Candaka Tiga Utama</b></p>
        <div class="invdoc__space"></div>
        <p><b class="u"><?= e($inv['signer_name'] ?: $cfg['signer_name']) ?></b><br><?= e($inv['signer_title'] ?: $cfg['signer_title']) ?></p>
      </section>
      </div>
      </td></tr></tbody></table>
      <img src="<?= asset('img/kop-footer.png') ?>" alt="" class="invdoc__foot">
      <span class="invdoc__ref" aria-hidden="true"><?= e($inv['number']) ?></span>
      <?php if ($inv['status'] === 'batal'): ?><div class="invdoc__void" aria-hidden="true">DIBATALKAN</div><?php endif; ?>
    </article>
  </div>

  <aside class="noprint">
    <section class="card invstat">
      <div class="card__head"><h3>Status</h3><span class="<?= $st[2] ?>"><?= e($st[1]) ?></span></div>
      <dl class="invtot">
        <div><dt>Total tagihan</dt><dd><?= rupiah($inv['total']) ?></dd></div>
        <div><dt>Sudah diterima</dt><dd><?= rupiah($paid['amount']) ?></dd></div>
        <?php if ($paid['pph'] > 0): ?><div><dt>PPh dipotong klien</dt><dd><?= rupiah($paid['pph']) ?></dd></div><?php endif; ?>
        <?php if ($paid['ppn'] > 0): ?><div><dt>PPN dipungut klien</dt><dd><?= rupiah($paid['ppn']) ?></dd></div><?php endif; ?>
        <?php if ($paid['fee'] > 0): ?><div><dt>Potongan lain (biaya transfer)</dt><dd><?= rupiah($paid['fee']) ?></dd></div><?php endif; ?>
        <div class="invtot__grand"><dt>Sisa</dt><dd><?= rupiah($rest) ?></dd></div>
      </dl>
      <?php if ($inv['project_name']): ?><p class="note">Proyek: <a class="link" href="<?= url('proyek-detail.php?id=' . $inv['project_id']) ?>"><?= e($inv['project_name']) ?></a></p><?php endif; ?>
    </section>

    <?php if ($inv['status'] !== 'batal'): ?>
    <section class="card" id="bayar">
      <h3 class="card__title">Pembayaran diterima</h3>
      <?php if ($pays): ?>
        <ul class="invpays">
          <?php foreach ($pays as $p): ?>
            <li class="invpay">
              <div class="invpay__top">
                <div class="invpay__info"><b><?= rupiah($p['amount']) ?></b><small><?= tgl($p['pay_date']) ?><?= $p['cash_tx_id'] ? ' · di Buku Kas' : '' ?><?= $p['note'] ? ' · ' . e($p['note']) : '' ?></small></div>
                <div class="invpay__act">
                  <?php if (!empty($rcByPay[$p['id']])): ?><a class="btn btn--line btn--sm" href="<?= url('kuitansi-lihat.php?id=' . $rcByPay[$p['id']]) ?>"><?= icon('receipt', 14) ?> Lihat kuitansi</a>
                  <?php else: ?><a class="btn btn--line btn--sm" href="<?= url('kuitansi-form.php?bayar=' . $p['id']) ?>"><?= icon('receipt', 14) ?> Kuitansi</a><?php endif; ?>
                  <form method="post" data-confirm="Hapus pembayaran <?= e(rupiah($p['amount'])) ?>?<?= $p['cash_tx_id'] ? ' Transaksinya di Buku Kas ikut dipindah ke Tempat sampah.' : '' ?>">
                    <?= csrf_field() ?><input type="hidden" name="action" value="del_pay"><input type="hidden" name="pay_id" value="<?= (int)$p['id'] ?>">
                    <button class="iconbtn" aria-label="Hapus pembayaran"><?= icon('trash', 16) ?></button>
                  </form>
                </div>
              </div>
              <?php $cuts = array_filter(['PPh dipotong' => (float)$p['pph'], 'PPN dipungut' => (float)$p['ppn_wapu'], 'Biaya transfer' => (float)$p['fee']]); ?>
              <?php if ($cuts): ?><dl class="invpay__cuts"><?php foreach ($cuts as $k => $n): ?><div><dt><?= $k ?></dt><dd><?= rupiah($n) ?></dd></div><?php endforeach; ?></dl><?php endif; ?>
              <details class="payedit">
                <summary><?= icon('edit', 13) ?> <?= $cuts ? 'Ubah potongan' : 'Tambah potongan klien (PPh, PPN, biaya transfer)' ?></summary>
                <form method="post" class="form payedit__form">
                  <?= csrf_field() ?><input type="hidden" name="action" value="edit_pay"><input type="hidden" name="pay_id" value="<?= (int)$p['id'] ?>">
                  <label class="f"><span>PPh dipotong klien (Rp)</span><input name="pph" inputmode="numeric" data-rupiah value="<?= (float)$p['pph'] > 0 ? e(number_format((float)$p['pph'], 0, ',', '.')) : '' ?>" placeholder="0"></label>
                  <label class="f"><span>PPN dipungut klien (Rp)</span><input name="ppn_wapu" inputmode="numeric" data-rupiah value="<?= (float)$p['ppn_wapu'] > 0 ? e(number_format((float)$p['ppn_wapu'], 0, ',', '.')) : '' ?>" placeholder="0"><?php if ((float)$inv['ppn'] > 0): ?><small class="f__hint">PPN di invoice: <?= rupiah($inv['ppn']) ?></small><?php endif; ?></label>
                  <label class="f"><span>Biaya transfer / potongan lain (Rp)</span><input name="fee" inputmode="numeric" data-rupiah value="<?= (float)$p['fee'] > 0 ? e(number_format((float)$p['fee'], 0, ',', '.')) : '' ?>" placeholder="0"></label>
                  <label class="f"><span>Catatan</span><input name="note" maxlength="255" value="<?= e((string)$p['note']) ?>" placeholder="opsional"></label>
                  <p class="note">Uang diterima (<?= rupiah($p['amount']) ?>) dan Buku Kas tidak berubah.</p>
                  <button class="btn btn--primary btn--sm"><?= icon('check', 15) ?> Simpan potongan</button>
                </form>
              </details>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <?php if ($rest > 0): ?>
      <?php if ($pays): ?><p class="fkscan fkscan--warn">Kurang <b><?= rupiah($rest) ?></b>. Kalau kekurangan ini potongan klien (PPh, PPN dipungut, biaya transfer), isi lewat <b>"Tambah potongan klien"</b> di pembayaran di atas, bukan di sini.</p>
      <details class="paynext"><summary><?= icon('plus', 15) ?> Catat uang masuk berikutnya</summary><?php endif; ?>
      <form method="post" class="form invpayform">
        <?= csrf_field() ?><input type="hidden" name="action" value="add_pay">
        <?php if (!$pays): ?><h4 class="invpayform__h">Catat pembayaran</h4><?php endif; ?>
        <div class="fgrid fgrid--pay">
          <label class="f"><span>Tanggal diterima</span><input type="date" name="pay_date" required value="<?= date('Y-m-d') ?>"></label>
          <label class="f"><span>Uang masuk (Rp)</span><input name="amount" inputmode="numeric" data-rupiah data-settle value="<?= $pays ? '' : e(number_format($rest, 0, ',', '.')) ?>" placeholder="0"></label>
          <label class="f"><span>Masuk ke</span><select name="fund"><option value="">— Tidak diisi —</option><?php foreach (cash_funds() as $k => $n): ?><option value="<?= e($k) ?>"><?= e($n) ?></option><?php endforeach; ?></select></label>
          <label class="f"><span>Catatan</span><input name="note" maxlength="255" placeholder="opsional, mis. termin 1"></label>
        </div>
        <fieldset class="paycut">
          <legend>Dipotong klien <small>(bila ada)</small></legend>
          <div class="fgrid fgrid--pay">
            <label class="f"><span>PPh (Rp)</span><input name="pph" inputmode="numeric" data-rupiah placeholder="0" data-settle></label>
            <label class="f"><span>Biaya transfer (Rp)</span><input name="fee" inputmode="numeric" data-rupiah placeholder="0" data-settle></label>
          </div>
          <?php if ((float)$inv['ppn'] > 0): ?>
          <label class="switch"><input type="checkbox" name="wapu" value="1" data-wapu><i></i><span>Klien memungut PPN <small class="muted">(instansi pemerintah / BUMN)</small></span></label>
          <label class="f" data-wapu-field hidden><span>PPN dipungut (Rp)</span><input name="ppn_wapu" inputmode="numeric" data-rupiah data-settle value="<?= e(number_format($ppnLeft, 0, ',', '.')) ?>"></label>
          <?php endif; ?>
        </fieldset>
        <p class="settle" data-settle-out data-total="<?= (float)$rest ?>" hidden></p>
        <?php if ($cashMatch): ?><p class="fkscan fkscan--warn">Di Buku Kas sudah ada uang masuk <b><?= rupiah($cashMatch['amount']) ?></b> (<?= tgl($cashMatch['tx_date']) ?><?= $cashMatch['party'] ? ' · ' . e($cashMatch['party']) : '' ?>). Kalau itu pembayaran invoice ini, pilih "Sudah tercatat" agar tidak dihitung dua kali.</p><?php endif; ?>
        <fieldset class="paymode" data-paymode>
          <label class="radio"><input type="radio" name="cash_mode" value="new" <?= $cashMatch ? '' : 'checked' ?>><span><b>Catat di Buku Kas</b><small>Sebagai uang masuk baru</small></span></label>
          <?php if ($cashCands): ?><label class="radio"><input type="radio" name="cash_mode" value="link" <?= $cashMatch ? 'checked' : '' ?>><span><b>Sudah tercatat di Buku Kas</b><small>Tautkan ke uang masuk yang ada</small></span></label><?php endif; ?>
          <label class="radio"><input type="radio" name="cash_mode" value="none"><span><b>Jangan ubah Buku Kas</b></span></label>
        </fieldset>
        <?php if ($cashCands): ?>
        <label class="f" data-paymode-link <?= $cashMatch ? '' : 'hidden' ?>><span>Uang masuk yang sudah tercatat</span>
          <select name="link_cash" data-search>
            <option value="">— Pilih transaksi —</option>
            <?php foreach ($cashCands as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $cashMatch && (int)$cashMatch['id'] === (int)$c['id'] ? 'selected' : '' ?> data-sub="<?= e(tgl($c['tx_date']) . ' · ' . $c['category'] . ($c['description'] ? ' · ' . $c['description'] : '')) ?>"><?= e(rupiah($c['amount']) . ($c['party'] ? ' · ' . $c['party'] : '')) ?></option><?php endforeach; ?>
          </select></label>
        <?php endif; ?>
        <p class="note">Isi <b>uang yang benar-benar masuk</b> ke rekening (itu yang dicatat di Buku Kas), lalu potongannya: PPh yang dipotong klien (minta bukti potongnya), PPN yang dipungut bendahara, dan biaya transfer bila ada. Semuanya dihitung sebagai pelunasan.</p>
        <div class="upbox__foot"><span></span><button class="btn btn--primary btn--sm"><?= icon('check', 16) ?> Catat pembayaran</button></div>
      </form>
      <?php if ($pays): ?></details><?php endif; ?>
      <?php else: ?><p class="note">Sudah lunas.</p><?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ((float)$inv['ppn'] > 0): ?>
    <section class="card">
      <h3 class="card__title">Faktur pajak keluaran</h3>
      <?php if ($fks): ?>
        <ul class="invpays">
          <?php foreach ($fks as $f): ?><li><div><b class="mono"><?= e($f['number']) ?></b><small><?= tgl($f['fdate']) ?> · PPN <?= rupiah($f['ppn']) ?> · masa <?= e(masa_label($f['masa'])) ?><?= abs((float)$f['ppn'] - (float)$inv['ppn']) > 1 ? ' · ⚠ PPN beda dengan invoice' : '' ?></small></div>
            <?php if ($f['file_path']): ?><a class="iconbtn" href="<?= url('unduh.php?t=faktur&id=' . $f['id'] . '&lihat=1') ?>" target="_blank" rel="noopener" aria-label="Lihat PDF faktur"><?= icon('eye', 16) ?></a><?php endif; ?></li><?php endforeach; ?>
        </ul>
      <?php else: ?>
        <p class="note">Belum ada. Terbitkan fakturnya di Coretax (PPN <?= rupiah($inv['ppn']) ?>), lalu unggah PDF-nya di sini.</p>
      <?php endif; ?>
      <a class="btn btn--line btn--sm btn--block" href="<?= url('invoice.php?tab=fkeluar&tahun=' . substr($inv['inv_date'], 0, 4) . '&baru=1&invout=' . $inv['id']) ?>#form-faktur"><?= icon('qr', 16) ?> Unggah faktur keluaran</a>
    </section>
    <?php endif; ?>

    <section class="card invdanger">
      <?php if ($inv['status'] === 'batal'): ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="reactivate"><button class="btn btn--line btn--sm btn--block"><?= icon('undo', 16) ?> Aktifkan lagi</button></form>
      <?php else: ?>
        <form method="post" data-confirm="Batalkan invoice <?= e($inv['number']) ?>? Nomornya tetap tercatat dengan tanda DIBATALKAN."><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><button class="btn btn--ghost btn--sm btn--block"><?= icon('x', 16) ?> Batalkan invoice</button></form>
      <?php endif; ?>
      <?php if ($admin && !$pays): ?>
        <form method="post" data-confirm="Hapus invoice <?= e($inv['number']) ?> permanen? Sebaiknya batalkan saja agar urutan nomor tetap rapi."><?= csrf_field() ?><input type="hidden" name="action" value="delete"><button class="btn btn--ghost btn--sm btn--block danger"><?= icon('trash', 16) ?> Hapus permanen</button></form>
      <?php endif; ?>
    </section>
  </aside>
</div>
<?php require APP_ROOT . '/views/app_footer.php'; ?>
