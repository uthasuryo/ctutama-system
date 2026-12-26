<?php
/** Buat / ubah invoice keluar (template berkop CTU). */
require __DIR__ . '/_boot.php';
$me = require_login();
if (!can_use_cash()) redirect('index.php');
$cfg = inv_cfg();

$inv = !empty($_GET['id']) ? q_one('SELECT * FROM invoices_out WHERE id = ?', [(int)$_GET['id']]) : null;
if (!empty($_GET['id']) && !$inv) not_found();
$lines = $inv ? q_all('SELECT * FROM invoice_out_items WHERE invoice_id = ? ORDER BY sort, id', [$inv['id']]) : [];
$validDate = fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d);

if (is_post()) {
    csrf_check();
    $date = (string)input('inv_date', date('Y-m-d'));
    $due = nullable(input('due_date'));
    $taxMode = input('tax_mode') === 'none' ? 'none' : 'ppn';
    $its = [];
    foreach ((array)($_POST['it_desc'] ?? []) as $i => $desc) {
        $desc = mb_substr(trim((string)$desc), 0, 255);
        $qty = (float)str_replace(',', '.', str_replace('.', '', (string)($_POST['it_qty'][$i] ?? '1')));
        $price = parse_rupiah((string)($_POST['it_price'][$i] ?? '')) ?? 0;
        // Harga diketik termasuk PPN → harga satuan sebelum PPN (dibulatkan ke rupiah, seperti faktur Coretax)
        if (input('price_incl') && input('tax_mode') !== 'none') $price = round($price / 1.11);
        if ($desc === '' && !$price) continue;
        $its[] = ['description' => $desc !== '' ? $desc : 'Item', 'qty' => $qty > 0 ? $qty : 1, 'unit' => mb_substr(trim((string)($_POST['it_unit'][$i] ?? '')), 0, 30) ?: null, 'price' => $price];
    }
    $calc = inv_calc($its, parse_rupiah(input('discount')) ?? 0, $taxMode);
    $bank = (string)input('bank_key', '');
    $d = [
        'inv_date'       => $date,
        'due_date'       => $due,
        'project_id'     => (int)input('project_id', 0) ?: null,
        'client_name'    => mb_substr(trim((string)input('client_name', '')), 0, 150),
        'client_address' => mb_substr(trim((string)input('client_address', '')), 0, 255) ?: null,
        'client_npwp'    => mb_substr(trim((string)input('client_npwp', '')), 0, 30) ?: null,
        'subject'        => mb_substr(trim((string)input('subject', '')), 0, 255) ?: null,
        'tax_mode'       => $taxMode,
        'discount'       => $calc['discount'],
        'subtotal'       => $calc['subtotal'],
        'dpp'            => $calc['dpp'],
        'ppn'            => $calc['ppn'],
        'total'          => $calc['total'],
        'bank_key'       => inv_bank($bank) ? $bank : null,
        'signer_name'    => mb_substr(trim((string)input('signer_name', '')), 0, 150) ?: null,
        'signer_title'   => mb_substr(trim((string)input('signer_title', '')), 0, 100) ?: null,
        'notes'          => mb_substr(trim((string)input('notes', '')), 0, 1000) ?: null,
    ];
    $err = [];
    if (!$validDate($date)) $err[] = 'Tanggal invoice tidak valid.';
    if ($due && (!$validDate($due) || $due < $date)) $err[] = 'Jatuh tempo tidak boleh sebelum tanggal invoice.';
    if ($d['client_name'] === '') $err[] = 'Isi nama klien.';
    if (!$its) $err[] = 'Isi minimal satu item.';
    if ($calc['total'] <= 0) $err[] = 'Total invoice harus lebih dari 0.';
    if ($d['project_id'] && !q_val('SELECT COUNT(*) FROM projects WHERE id = ?', [$d['project_id']])) $d['project_id'] = null;

    // Nomor: otomatis; bisa diganti manual (mis. menyamakan dengan invoice lama)
    $number = preg_replace('/\s+/', '', mb_substr(trim((string)input('number', '')), 0, 60));
    if (!$err) {
        if ($inv) {
            if ($number === '') $number = $inv['number'];
            $seq = (int)$inv['seq'];
            $year = (int)$inv['inv_year'];
            // Ganti tahun → nomor baru di tahun itu (bila nomor tidak diganti manual)
            if ((int)substr($date, 0, 4) !== $year && $number === $inv['number']) {
                [$seq, $number] = inv_next_number($date);
                $year = (int)substr($date, 0, 4);
            }
        } else {
            [$seq, $auto] = inv_next_number($date);
            $year = (int)substr($date, 0, 4);
            if ($number === '' || $number === (string)input('auto_number')) $number = $auto;
        }
        if (q_val('SELECT COUNT(*) FROM invoices_out WHERE number = ? AND id <> ?', [$number, $inv['id'] ?? 0])) $err[] = 'Nomor ' . $number . ' sudah dipakai invoice lain.';
    }
    if ($err) {
        flash('error', implode(' ', $err));
        keep_old($_POST);
        redirect('invoice-form.php' . ($inv ? '?id=' . $inv['id'] : ''));
    }
    db()->beginTransaction();
    try {
        if ($inv) {
            q('UPDATE invoices_out SET number=?, seq=?, inv_year=?, ' . implode(', ', array_map(fn($k) => "$k=?", array_keys($d))) . ' WHERE id = ?', [$number, $seq, $year, ...array_values($d), $inv['id']]);
            q('DELETE FROM invoice_out_items WHERE invoice_id = ?', [$inv['id']]);
            $id = (int)$inv['id'];
        } else {
            q('INSERT INTO invoices_out (number, seq, inv_year, ' . implode(',', array_keys($d)) . ', status, created_by) VALUES (?,?,?,' . implode(',', array_fill(0, count($d), '?')) . ",'terbit',?)",
              [$number, $seq, $year, ...array_values($d), $me['id']]);
            $id = (int)db()->lastInsertId();
        }
        foreach ($its as $i => $it) {
            q('INSERT INTO invoice_out_items (invoice_id, sort, description, qty, unit, price) VALUES (?,?,?,?,?,?)', [$id, $i, $it['description'], $it['qty'], $it['unit'], $it['price']]);
        }
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
    log_activity($inv ? 'ubah_invoice' : 'buat_invoice', $number . ' · ' . rupiah($calc['total']));
    flash('success', 'Invoice ' . $number . ($inv ? ' diperbarui.' : ' dibuat. Cek tampilannya lalu cetak atau simpan sebagai PDF.'));
    redirect('invoice-lihat.php?id=' . $id);
}

/* ---------- Isian awal ---------- */
$projects = q_all("SELECT id, name, client, contract_value, status FROM projects WHERE is_history = 0 ORDER BY FIELD(status,'berjalan','persiapan','selesai','peluang','tertunda','batal'), created_at DESC");
$pre = !$inv && !empty($_GET['proyek']) ? q_one('SELECT * FROM projects WHERE id = ?', [(int)$_GET['proyek']]) : null;
$o = fn($k, $d = '') => old($k, $inv[$k] ?? $d);
$today = date('Y-m-d');
[, $autoNo] = $inv ? [0, $inv['number']] : inv_next_number($o('inv_date', $today));
if (old('it_desc', null) !== null) {
    $lines = [];
    foreach ((array)old('it_desc', []) as $i => $desc) $lines[] = ['description' => $desc, 'qty' => old('it_qty', [])[$i] ?? 1, 'unit' => old('it_unit', [])[$i] ?? '', 'price' => parse_rupiah((string)(old('it_price', [])[$i] ?? '')) ?? 0];
}
if (!$lines) $lines = [['description' => $pre ? $pre['name'] : '', 'qty' => 1, 'unit' => $pre ? 'paket' : '', 'price' => $pre && $pre['contract_value'] ? (float)$pre['contract_value'] : 0]];
$qtyFmt = fn($q) => rtrim(rtrim(number_format((float)$q, 2, ',', '.'), '0'), ',');
$money = fn($n) => (float)$n ? number_format((float)$n, 0, ',', '.') : '';
$bankKey = $o('bank_key', $cfg['banks'][0]['key'] ?? '');

$pageTitle = $inv ? 'Ubah invoice' : 'Buat invoice';
$active = 'invoice';
require APP_ROOT . '/views/app_header.php';
?>
<div class="toolbar">
  <a class="btn btn--ghost" href="<?= url($inv ? 'invoice-lihat.php?id=' . $inv['id'] : 'invoice.php') ?>"><?= icon('arrow', 16) ?> Kembali</a>
</div>
<form method="post" class="form invform" id="invform" data-invform>
  <?= csrf_field() ?>
  <input type="hidden" name="auto_number" value="<?= e($autoNo) ?>">
  <div class="cols invcols">
    <div>
      <section class="card">
        <h3 class="card__title">Invoice</h3>
        <div class="fgrid fgrid--3">
          <label class="f"><span>Nomor</span><input name="number" maxlength="60" value="<?= e($o('number', $autoNo)) ?>" data-inv-number></label>
          <label class="f"><span>Tanggal</span><input type="date" name="inv_date" required value="<?= e($o('inv_date', $today)) ?>"></label>
          <label class="f"><span>Jatuh tempo <small class="muted">(opsional)</small></span><input type="date" name="due_date" value="<?= e($o('due_date')) ?>"></label>
        </div>
        <p class="note">Nomor terisi otomatis (urut per tahun). Boleh diganti bila perlu.</p>
      </section>

      <section class="card">
        <h3 class="card__title">Klien</h3>
        <label class="f"><span>Proyek <small class="muted">(opsional)</small></span>
          <select name="project_id" data-search data-inv-project>
            <option value="">— Tidak terkait proyek —</option>
            <?php foreach ($projects as $p): ?><option value="<?= (int)$p['id'] ?>" <?= (int)$o('project_id', $pre['id'] ?? 0) === (int)$p['id'] ? 'selected' : '' ?> data-client="<?= e($p['client'] ?? '') ?>" data-name="<?= e($p['name']) ?>" data-value="<?= e((string)(float)$p['contract_value']) ?>"><?= e($p['name']) ?></option><?php endforeach; ?>
          </select></label>
        <div class="fgrid">
          <label class="f"><span>Nama klien</span><input name="client_name" required maxlength="150" value="<?= e($o('client_name', $pre['client'] ?? '')) ?>" placeholder="mis. PT Pos Properti Indonesia" data-inv-client></label>
          <label class="f"><span>NPWP klien <small class="muted">(opsional)</small></span><input name="client_npwp" maxlength="30" inputmode="numeric" value="<?= e($o('client_npwp')) ?>"></label>
        </div>
        <label class="f"><span>Alamat klien <small class="muted">(opsional)</small></span><input name="client_address" maxlength="255" value="<?= e($o('client_address')) ?>"></label>
        <label class="f"><span>Perihal <small class="muted">(opsional)</small></span><input name="subject" maxlength="255" value="<?= e($o('subject', $pre ? 'Tagihan ' . $pre['name'] : '')) ?>" placeholder="mis. Tagihan termin 1 pengadaan furnitur"></label>
      </section>

      <section class="card">
        <div class="card__head invrinci-head"><h3>Rincian <span class="count" data-inv-count><?= count($lines) ?></span></h3>
          <span class="row-gap"><button type="button" class="btn btn--line btn--sm" data-inv-paste-open><?= icon('list', 15) ?> Tempel dari Excel</button>
          <button type="button" class="btn btn--line btn--sm" data-inv-add><?= icon('plus', 15) ?> Tambah baris</button></span></div>
        <div class="invpaste" data-inv-paste hidden>
          <label class="f"><span>Salin baris dari Excel / Google Sheets lalu tempel di sini</span>
            <textarea rows="6" data-inv-paste-text placeholder="Uraian&#9;Jumlah&#9;Satuan&#9;Harga satuan&#10;Kursi kerja ergonomis&#9;10&#9;unit&#9;1.250.000&#10;Meja rapat 8 orang&#9;2&#9;unit&#9;4.500.000"></textarea></label>
          <div class="invpaste__foot">
            <p class="note">Urutan kolom: <b>Uraian · Jumlah · Satuan · Harga satuan</b> (kolom No di depan boleh ikut). Baris judul diabaikan.</p>
            <button type="button" class="btn btn--ghost btn--sm" data-inv-paste-close>Batal</button>
            <button type="button" class="btn btn--primary btn--sm" data-inv-paste-go><?= icon('check', 15) ?> Masukkan baris</button>
          </div>
        </div>
        <p class="fkscan" data-inv-paste-msg hidden></p>
        <div class="invitems" data-inv-items>
          <?php foreach ($lines as $it): ?>
          <div class="invit" data-inv-row>
            <label class="f invit__desc"><span>Uraian</span><input name="it_desc[]" maxlength="255" value="<?= e($it['description']) ?>" placeholder="Nama barang / pekerjaan"></label>
            <label class="f invit__qty"><span>Jumlah</span><input name="it_qty[]" inputmode="decimal" value="<?= e($qtyFmt($it['qty'])) ?>" data-inv-qty></label>
            <label class="f invit__unit"><span>Satuan</span><input name="it_unit[]" maxlength="30" value="<?= e((string)$it['unit']) ?>" placeholder="unit"></label>
            <label class="f invit__price"><span>Harga satuan (Rp)</span><input name="it_price[]" inputmode="numeric" data-rupiah value="<?= e($money($it['price'])) ?>" placeholder="sebelum PPN" data-inv-price></label>
            <div class="invit__sum"><small>Jumlah</small><b data-inv-line>Rp0</b></div>
            <button type="button" class="iconbtn invit__x" data-inv-del aria-label="Hapus baris"><?= icon('x', 16) ?></button>
          </div>
          <?php endforeach; ?>
        </div>
        <button type="button" class="invadd" data-inv-add><?= icon('plus', 17) ?> Tambah baris</button>
        <label class="switch invincl" data-inv-inclwrap><input type="checkbox" name="price_incl" value="1" data-inv-incl <?= old('price_incl') ? 'checked' : '' ?>><i></i><span>Harga yang saya ketik <b>sudah termasuk PPN</b></span></label>
        <p class="note" data-inv-note-excl>Isi harga <b>sebelum PPN</b>, PPN dihitung otomatis di bawah. Kalau harga Mas sudah termasuk PPN (mis. harga toko/penawaran), nyalakan pilihan di atas.</p>
        <p class="note" data-inv-note-incl hidden>Harga satuan sebelum PPN dihitung otomatis (harga ÷ 1,11, dibulatkan) dan itulah yang tercetak di invoice. Karena pembulatan, total bisa selisih beberapa rupiah dari harga termasuk PPN.</p>
      </section>
    </div>

    <div>
      <section class="card invsum">
        <h3 class="card__title">Total</h3>
        <label class="f"><span>Potongan harga (Rp)</span><input name="discount" inputmode="numeric" data-rupiah value="<?= e($money($o('discount', 0))) ?>" placeholder="0" data-inv-disc></label>
        <div class="seg seg--2 invtax" role="radiogroup" aria-label="PPN">
          <label><input type="radio" name="tax_mode" value="ppn" <?= $o('tax_mode', 'ppn') !== 'none' ? 'checked' : '' ?> data-inv-tax><span>Dengan PPN</span></label>
          <label><input type="radio" name="tax_mode" value="none" <?= $o('tax_mode', 'ppn') === 'none' ? 'checked' : '' ?> data-inv-tax><span>Tanpa PPN</span></label>
        </div>
        <dl class="invtot">
          <div><dt>Subtotal</dt><dd data-inv-sub>Rp0</dd></div>
          <div data-inv-discrow hidden><dt>Potongan</dt><dd data-inv-discv>Rp0</dd></div>
          <div data-inv-ppnrow><dt>DPP nilai lain (11/12)</dt><dd data-inv-dpp>Rp0</dd></div>
          <div data-inv-ppnrow><dt>PPN 12%</dt><dd data-inv-ppn>Rp0</dd></div>
          <div class="invtot__grand"><dt>Total tagihan</dt><dd data-inv-total>Rp0</dd></div>
        </dl>
        <p class="note">PPN mengikuti cara hitung faktur Coretax (12% × DPP nilai lain 11/12, setara 11%), jadi angkanya sama dengan faktur keluarannya nanti.</p>
      </section>

      <section class="card">
        <h3 class="card__title">Pembayaran & tanda tangan</h3>
        <fieldset class="invbanks">
          <legend>Transfer ke rekening</legend>
          <?php foreach ($cfg['banks'] as $b): ?>
            <label class="radio"><input type="radio" name="bank_key" value="<?= e($b['key']) ?>" <?= $bankKey === $b['key'] ? 'checked' : '' ?>><span><b><?= e($b['bank']) ?> <?= e($b['no']) ?></b><small>a.n. <?= e($b['name']) ?></small></span></label>
          <?php endforeach; ?>
          <label class="radio"><input type="radio" name="bank_key" value="" <?= $bankKey === '' ? 'checked' : '' ?>><span><b>Tidak dicantumkan</b></span></label>
        </fieldset>
        <div class="fgrid">
          <label class="f"><span>Penanda tangan</span><input name="signer_name" maxlength="150" value="<?= e($o('signer_name', $cfg['signer_name'])) ?>"></label>
          <label class="f"><span>Jabatan</span><input name="signer_title" maxlength="100" value="<?= e($o('signer_title', $cfg['signer_title'])) ?>"></label>
        </div>
        <label class="f"><span>Catatan <small class="muted">(opsional)</small></span><textarea name="notes" rows="3" maxlength="1000"><?= e($o('notes', $inv ? '' : $cfg['note'])) ?></textarea></label>
      </section>

      <div class="invactions">
        <button class="btn btn--primary btn--block"><?= icon('check', 17) ?> <?= $inv ? 'Simpan perubahan' : 'Simpan & lihat invoice' ?></button>
      </div>
    </div>
  </div>
</form>
<template id="invRowTpl">
  <div class="invit" data-inv-row>
    <label class="f invit__desc"><span>Uraian</span><input name="it_desc[]" maxlength="255" placeholder="Nama barang / pekerjaan"></label>
    <label class="f invit__qty"><span>Jumlah</span><input name="it_qty[]" inputmode="decimal" value="1" data-inv-qty></label>
    <label class="f invit__unit"><span>Satuan</span><input name="it_unit[]" maxlength="30" placeholder="unit"></label>
    <label class="f invit__price"><span>Harga satuan (Rp)</span><input name="it_price[]" inputmode="numeric" data-rupiah placeholder="sebelum PPN" data-inv-price></label>
    <div class="invit__sum"><small>Jumlah</small><b data-inv-line>Rp0</b></div>
    <button type="button" class="iconbtn invit__x" data-inv-del aria-label="Hapus baris"><?= icon('x', 16) ?></button>
  </div>
</template>
<script src="<?= asset('js/invoice.js') ?>" defer></script>
<?php require APP_ROOT . '/views/app_footer.php'; ?>
