<?php
/** Invoice & faktur pajak: invoice keluar/masuk, faktur masukan/keluaran, rekap PPN per masa (admin + staf keuangan). */
require __DIR__ . '/_boot.php';
$me = require_login();
if (!can_use_cash()) redirect('index.php');
$admin = $me['role'] === 'admin';

$tabs = ['keluar' => 'Invoice keluar', 'kuitansi' => 'Kuitansi', 'masuk' => 'Invoice masuk', 'fmasuk' => 'Faktur masukan', 'fkeluar' => 'Faktur keluaran', 'rekap' => 'Rekap PPN'];
if ($admin) $tabs['atur'] = 'Pengaturan';
$tab = isset($tabs[$_GET['tab'] ?? '']) ? $_GET['tab'] : 'keluar';
$year = (int)($_GET['tahun'] ?? date('Y'));
if ($year < 2020 || $year > 2100) $year = (int)date('Y');
$pf = (string)($_GET['proyek'] ?? '');
$pf = $pf === '0' ? '0' : ((int)$pf > 0 ? (string)(int)$pf : '');
$projTabs = ['keluar', 'masuk', 'fmasuk'];
$lihat = $tab === 'fmasuk' && in_array($_GET['lihat'] ?? '', ['tunggu', 'cek'], true) ? $_GET['lihat'] : '';
$base = 'invoice.php?tab=' . $tab . '&tahun=' . $year . ($pf !== '' && in_array($tab, $projTabs, true) ? '&proyek=' . $pf : '') . ($lihat ? '&lihat=' . $lihat : '');
/** Syarat SQL filter proyek untuk alias tabel $a. */
$projWhere = function (string $a) use ($pf): array {
    if ($pf === '') return ['', []];
    if ($pf === '0') return [" AND $a.project_id IS NULL", []];
    return [" AND $a.project_id = ?", [(int)$pf]];
};
$cfg = inv_cfg();
$validDate = fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d);

/* =================== Aksi =================== */
if (is_post()) {
    csrf_check();
    $action = (string)input('action', '');
    $back = (string)input('back', $base);
    $back = safe_local_path($back) ?? $base;

    /* ---------- Invoice masuk ---------- */
    if ($action === 'save_invin') {
        $id = (int)input('id', 0);
        $ex = $id ? q_one('SELECT * FROM invoices_in WHERE id = ?', [$id]) : null;
        $d = [
            'vendor'      => mb_substr(trim((string)input('vendor', '')), 0, 150),
            'number'      => mb_substr(trim((string)input('number', '')), 0, 80) ?: null,
            'inv_date'    => (string)input('inv_date', date('Y-m-d')),
            'due_date'    => nullable(input('due_date')),
            'project_id'  => (int)input('project_id', 0) ?: null,
            'description' => mb_substr(trim((string)input('description', '')), 0, 255) ?: null,
            'amount'      => parse_rupiah(input('amount')) ?? 0,
            'ppn_amount'  => 0,
        ];
        // PPN: toggle menyala → angka yang diisi, atau otomatis 11/111 dari total bila kosong/0
        if (input('has_ppn')) {
            $pIn = parse_rupiah(input('ppn_amount'));
            $d['ppn_amount'] = $pIn !== null && $pIn > 0 ? $pIn : ($d['amount'] > 0 ? ppn_included($d['amount']) : 0);
        }
        $err = [];
        if ($d['vendor'] === '') $err[] = 'Isi nama vendor.';
        if (!$validDate($d['inv_date'])) $err[] = 'Tanggal invoice tidak valid.';
        if ($d['due_date'] && !$validDate($d['due_date'])) $err[] = 'Jatuh tempo tidak valid.';
        if ($d['amount'] <= 0) $err[] = 'Isi total tagihan.';
        if ($d['ppn_amount'] < 0 || $d['ppn_amount'] > $d['amount']) $err[] = 'PPN tidak boleh melebihi total.';
        if ($d['project_id'] && !q_val('SELECT COUNT(*) FROM projects WHERE id = ?', [$d['project_id']])) $d['project_id'] = null;
        [$f, $ferr] = $err ? [null, null] : store_fin_doc(request_files('file')[0] ?? null, 'invoices-in');
        if ($ferr) $err[] = 'File: ' . $ferr;
        if ($err) { flash('error', implode(' ', $err)); keep_old($_POST); redirect($back . '&' . ($ex ? 'edit=' . $ex['id'] : 'baru=1') . '#form-invin'); }
        if ($ex && ($fkPpn = pair_faktur_ppn($ex['expense_id'] ? (int)$ex['expense_id'] : null, (int)$ex['id'])) !== null) {
            if (abs($fkPpn - $d['ppn_amount']) > 1) flash('info', 'PPN disamakan dengan faktur pajaknya: ' . rupiah($fkPpn) . '.');
            $d['ppn_amount'] = min($fkPpn, $d['amount']);
        }
        if ($ex) {
            $sql = 'UPDATE invoices_in SET ' . implode(', ', array_map(fn($k) => "$k=?", array_keys($d)));
            $par = array_values($d);
            if ($f) { $sql .= ', file_path=?, original_name=?, mime_type=?, file_size=?'; array_push($par, $f['path'], $f['original'], $f['mime'], $f['size']); }
            $par[] = $ex['id'];
            q($sql . ' WHERE id = ?', $par);
            if ($f && $ex['file_path']) delete_stored($ex['file_path']);
            log_activity('ubah_invoice_masuk', $d['vendor'] . ' · ' . rupiah($d['amount']));
            flash('success', 'Invoice masuk diperbarui.');
            if ($msg = pair_sync_from_invin((int)$ex['id'], $ex)) flash('info', $msg);
        } else {
            q('INSERT INTO invoices_in (' . implode(',', array_keys($d)) . ', file_path, original_name, mime_type, file_size, created_by) VALUES (' . implode(',', array_fill(0, count($d) + 5, '?')) . ')',
              [...array_values($d), $f['path'] ?? null, $f['original'] ?? null, $f['mime'] ?? null, $f['size'] ?? null, $me['id']]);
            log_activity('tambah_invoice_masuk', $d['vendor'] . ' · ' . rupiah($d['amount']));
            flash('success', 'Invoice dari ' . $d['vendor'] . ' ' . rupiah($d['amount']) . ' disimpan.');
        }
        redirect($back);
    }
    if ($action === 'pay_invin') {
        $r = q_one('SELECT * FROM invoices_in WHERE id = ?', [(int)input('id')]);
        if (!$r) redirect($back);
        $date = (string)input('paid_date', date('Y-m-d'));
        if (!$validDate($date)) { flash('error', 'Tanggal bayar tidak valid.'); redirect($back); }
        $expenseId = $r['expense_id'];
        $mode = (string)input('pay_mode', 'new');
        if ($mode === 'link' && !$expenseId) {
            $link = q_one('SELECT id FROM expenses WHERE id = ?', [(int)input('link_expense')]);
            if (!$link) { flash('error', 'Pilih bon biaya yang sudah tercatat.'); redirect($back . '&bayar=' . $r['id'] . '#form-bayar'); }
            $expenseId = (int)$link['id'];
            q("UPDATE tax_invoices SET expense_id = ? WHERE direction = 'in' AND invoice_in_id = ? AND expense_id IS NULL", [$expenseId, $r['id']]);
            sync_expense_faktur($expenseId);
        }
        if ($mode === 'new' && !$expenseId) {
            $isProj = (bool)$r['project_id'];
            $cats = $isProj ? EXPENSE_CATS_PROJECT : EXPENSE_CATS_OPS;
            $cat = in_array((string)input('category'), $cats, true) ? (string)input('category') : $cats[0];
            $fund = (string)input('fund', '');
            $hasFaktur = (float)$r['ppn_amount'] > 0;
            q('INSERT INTO expenses (project_id, expense_date, category, vendor, description, amount, has_tax_invoice, ppn_amount, fund, created_by) VALUES (?,?,?,?,?,?,?,?,?,?)', [
                $r['project_id'], $date, $cat, $r['vendor'], mb_substr(($r['description'] ?: 'Invoice') . ($r['number'] ? ' · ' . $r['number'] : ''), 0, 255),
                $r['amount'], $hasFaktur ? 1 : 0, $hasFaktur ? $r['ppn_amount'] : 0, isset(cash_funds()[$fund]) ? $fund : null, $me['id'],
            ]);
            $expenseId = (int)db()->lastInsertId();
            // Faktur masukan yang sudah ditautkan ke invoice ini ikut menaut ke bon baru
            q("UPDATE tax_invoices SET expense_id = ? WHERE direction = 'in' AND invoice_in_id = ? AND expense_id IS NULL", [$expenseId, $r['id']]);
            sync_expense_faktur($expenseId);
        }
        q('UPDATE invoices_in SET paid_date = ?, expense_id = ? WHERE id = ?', [$date, $expenseId, $r['id']]);
        if ($mode === 'link' && $expenseId && pair_faktur_ppn((int)$expenseId, (int)$r['id']) === null) {
            $le = q_one('SELECT has_tax_invoice, ppn_amount FROM expenses WHERE id = ?', [$expenseId]);
            if ($le && abs(pair_ppn_exp($le) - (float)$r['ppn_amount']) >= 1) flash('info', 'PPN di invoice (' . rupiah($r['ppn_amount']) . ') dan di bon (' . rupiah(pair_ppn_exp($le)) . ') berbeda. Samakan di tab Faktur masukan › Menunggu faktur.');
        }
        log_activity('bayar_invoice_masuk', $r['vendor'] . ' · ' . rupiah($r['amount']));
        flash('success', 'Invoice ' . $r['vendor'] . ' ditandai lunas' . match (true) {
            (bool)$r['expense_id'] => '.',
            $mode === 'link' => ' dan ditautkan ke bon yang sudah tercatat (tidak dicatat dua kali).',
            $mode === 'new' && (bool)$expenseId => ' dan dicatat sebagai biaya (masuk Buku Kas).',
            default => '. Tidak dicatat sebagai biaya.',
        });
        redirect($back);
    }
    if ($action === 'unpay_invin') {
        $r = q_one('SELECT * FROM invoices_in WHERE id = ?', [(int)input('id')]);
        if ($r) { q('UPDATE invoices_in SET paid_date = NULL WHERE id = ?', [$r['id']]); flash('success', 'Status lunas dibatalkan. Biaya yang sudah tercatat tidak dihapus.'); }
        redirect($back);
    }
    if ($action === 'del_invin') {
        $r = q_one('SELECT * FROM invoices_in WHERE id = ?', [(int)input('id')]);
        if ($r) {
            q('DELETE FROM invoices_in WHERE id = ?', [$r['id']]);
            if ($r['file_path']) delete_stored($r['file_path']);
            log_activity('hapus_invoice_masuk', $r['vendor'] . ' · ' . rupiah($r['amount']));
            flash('success', 'Invoice masuk dihapus' . ($r['expense_id'] ? '. Biaya yang sudah tercatat tetap ada di Buku Kas.' : '.'));
        }
        redirect($back);
    }

    /* ---------- Sambungkan invoice masuk (sudah lunas) ke bon yang sudah tercatat ---------- */
    if ($action === 'link_invin') {
        $r = q_one('SELECT * FROM invoices_in WHERE id = ?', [(int)input('id')]);
        $e = q_one('SELECT * FROM expenses WHERE id = ?', [(int)input('expense_id')]);
        if (!$r) redirect($back);
        if (!$e) { flash('error', 'Pilih bonnya dulu.'); redirect($back . '&sambung=' . $r['id'] . '#form-sambung'); }
        $used = q_one('SELECT id, vendor, number FROM invoices_in WHERE expense_id = ? AND id <> ?', [$e['id'], $r['id']]);
        if ($used) { flash('error', 'Bon itu sudah tersambung ke ' . pair_label_inv($used) . '.'); redirect($back . '&sambung=' . $r['id'] . '#form-sambung'); }
        q('UPDATE invoices_in SET expense_id = ? WHERE id = ?', [$e['id'], $r['id']]);
        q("UPDATE tax_invoices SET expense_id = ? WHERE direction = 'in' AND invoice_in_id = ? AND expense_id IS NULL", [$e['id'], $r['id']]);
        $fk = pair_faktur_ppn((int)$e['id'], (int)$r['id']);
        if ($fk !== null) pair_apply_faktur((int)$e['id'], (int)$r['id'], $fk);
        log_activity('sambung_invoice_bon', pair_label_inv($r) . ' → ' . pair_label_exp($e));
        flash('success', ucfirst(pair_label_inv($r)) . ' tersambung ke ' . pair_label_exp($e) . ($fk !== null ? '. PPN bon disamakan dengan faktur (' . rupiah($fk) . ').' : '.'));
        if ($fk === null && abs(pair_ppn_exp($e) - (float)$r['ppn_amount']) >= 1) flash('info', 'PPN invoice (' . rupiah($r['ppn_amount']) . ') dan bon (' . rupiah(pair_ppn_exp($e)) . ') berbeda. Samakan di Faktur masukan › Menunggu faktur.');
        if (!((int)$r['project_id'] === (int)$e['project_id'])) flash('info', 'Proyek di invoice dan di bon berbeda. Cek di Faktur masukan › Perlu dicek.');
        if (abs((float)$r['amount'] - (float)$e['amount']) >= 1) flash('info', 'Nominal invoice ' . rupiah($r['amount']) . ' dan bon ' . rupiah($e['amount']) . ' tidak sama. Pastikan bonnya benar.');
        redirect($back);
    }
    if ($action === 'unlink_invin') {
        $r = q_one('SELECT * FROM invoices_in WHERE id = ?', [(int)input('id')]);
        if ($r && $r['expense_id']) {
            q("UPDATE tax_invoices SET expense_id = NULL WHERE direction = 'in' AND invoice_in_id = ? AND expense_id = ?", [$r['id'], $r['expense_id']]);
            q('UPDATE invoices_in SET expense_id = NULL WHERE id = ?', [$r['id']]);
            log_activity('lepas_invoice_bon', pair_label_inv($r));
            flash('success', 'Invoice dilepas dari bonnya. Bon tetap ada di Buku Kas.');
        }
        redirect($back);
    }
    /* ---------- Perlu dicek: samakan proyek invoice & bon ---------- */
    if ($action === 'fix_project') {
        $r = q_one('SELECT * FROM invoices_in WHERE id = ?', [(int)input('id')]);
        $e = $r && $r['expense_id'] ? q_one('SELECT * FROM expenses WHERE id = ?', [$r['expense_id']]) : null;
        if ($r && $e) {
            if (input('side') === 'exp') q('UPDATE invoices_in SET project_id = ? WHERE id = ?', [$e['project_id'], $r['id']]);
            else {
                // Kategori bon menyesuaikan jenisnya (proyek ↔ kantor)
                $cats = $r['project_id'] ? EXPENSE_CATS_PROJECT : EXPENSE_CATS_OPS;
                $cat = in_array($e['category'], $cats, true) ? $e['category'] : ($r['project_id'] ? $cats[0] : 'Lain-lain');
                q('UPDATE expenses SET project_id = ?, category = ? WHERE id = ?', [$r['project_id'], $cat, $e['id']]);
            }
            log_activity('samakan_proyek', pair_label_inv($r));
            flash('success', 'Proyek invoice dan bon sudah disamakan.');
        }
        redirect($back);
    }

    /* ---------- Menunggu faktur: samakan PPN / tidak ada faktur ---------- */
    if ($action === 'pair_fix' || $action === 'no_faktur') {
        $inv = (int)input('inv') ? q_one('SELECT * FROM invoices_in WHERE id = ?', [(int)input('inv')]) : null;
        $exp = $inv && $inv['expense_id'] ? q_one('SELECT * FROM expenses WHERE id = ?', [$inv['expense_id']])
             : ((int)input('exp') && !$inv ? q_one('SELECT * FROM expenses WHERE id = ?', [(int)input('exp')]) : null);
        if (!$inv && !$exp) redirect($back);
        if (pair_faktur_ppn($exp ? (int)$exp['id'] : null, $inv ? (int)$inv['id'] : null) !== null) {
            flash('error', 'Sudah ada faktur pajaknya, jadi PPN mengikuti faktur.');
            redirect($back);
        }
        $name = $inv ? pair_label_inv($inv) : pair_label_exp($exp);
        if ($action === 'no_faktur') {
            if ($inv) q('UPDATE invoices_in SET ppn_amount = 0 WHERE id = ?', [$inv['id']]);
            if ($exp) q('UPDATE expenses SET has_tax_invoice = 0, ppn_amount = 0 WHERE id = ?', [$exp['id']]);
            log_activity('tanpa_faktur', $name);
            flash('success', 'PPN di ' . $name . ($inv && $exp ? ' dan bonnya' : '') . ' dimatikan. Biaya tetap tercatat penuh tanpa PPN masukan.');
            redirect($back);
        }
        if ($inv && $exp) {
            if (input('side') === 'exp') {
                $on = (bool)$exp['has_tax_invoice'];
                $new = !$on ? 0.0 : (abs((float)$inv['amount'] - (float)$exp['amount']) < 1 ? (float)$exp['ppn_amount'] : ppn_included((float)$inv['amount']));
                q('UPDATE invoices_in SET ppn_amount = ? WHERE id = ?', [$new, $inv['id']]);
            } else {
                $on = (float)$inv['ppn_amount'] > 0;
                $new = !$on ? 0.0 : (abs((float)$inv['amount'] - (float)$exp['amount']) < 1 ? (float)$inv['ppn_amount'] : ppn_included((float)$exp['amount']));
                q('UPDATE expenses SET has_tax_invoice = ?, ppn_amount = ? WHERE id = ?', [$on ? 1 : 0, $new, $exp['id']]);
            }
            log_activity('samakan_ppn', $name);
            flash('success', 'PPN ' . $name . ' dan bonnya sudah disamakan.');
        }
        redirect($back);
    }

    /* ---------- Faktur pajak ---------- */
    if ($action === 'save_faktur') {
        $dir = input('direction') === 'out' ? 'out' : 'in';
        $id = (int)input('id', 0);
        $ex = $id ? q_one('SELECT * FROM tax_invoices WHERE id = ? AND direction = ?', [$id, $dir]) : null;
        $fdate = (string)input('fdate', date('Y-m-d'));
        $masa = (string)input('masa', '');
        $d = [
            'number'         => preg_replace('/\s+/', '', mb_substr(trim((string)input('number', '')), 0, 40)),
            'fdate'          => $fdate,
            'party_name'     => mb_substr(trim((string)input('party_name', '')), 0, 200),
            'party_npwp'     => npwp_digits(input('party_npwp')) ?: null,
            'dpp'            => parse_rupiah(input('dpp')) ?? 0,
            'ppn'            => parse_rupiah(input('ppn')) ?? 0,
            'masa'           => preg_match('/^\d{4}-\d{2}$/', $masa) ? $masa : ($validDate($fdate) ? masa_of($fdate) : date('Y-m')),
            'is_done'        => input('is_done') ? 1 : 0,
            'fstatus'        => mb_substr(trim((string)input('fstatus', '')), 0, 20) ?: null,
            'doc_url'        => preg_match('#^https://[a-z0-9.-]*pajak\.go\.id/#i', (string)input('doc_url', '')) ? mb_substr((string)input('doc_url'), 0, 255) : null,
            'note'           => mb_substr(trim((string)input('note', '')), 0, 255) ?: null,
            'invoice_out_id' => $dir === 'out' ? ((int)input('invoice_out_id', 0) ?: null) : null,
            'invoice_in_id'  => $dir === 'in' ? ((int)input('invoice_in_id', 0) ?: null) : null,
            'expense_id'     => $dir === 'in' ? ((int)input('expense_id', 0) ?: null) : null,
        ];
        $err = [];
        if ($d['number'] === '') $err[] = 'Isi nomor faktur.';
        if (!$validDate($fdate)) $err[] = 'Tanggal faktur tidak valid.';
        if ($d['party_name'] === '') $err[] = $dir === 'in' ? 'Isi nama penjual.' : 'Isi nama pembeli.';
        if ($d['ppn'] < 0 || $d['dpp'] < 0) $err[] = 'DPP/PPN tidak valid.';
        $dup = q_one('SELECT id FROM tax_invoices WHERE direction = ? AND number = ? AND id <> ?', [$dir, $d['number'], $ex['id'] ?? 0]);
        if ($dup) $err[] = 'Faktur nomor ' . $d['number'] . ' sudah tercatat.';
        foreach (['invoice_out_id' => 'invoices_out', 'invoice_in_id' => 'invoices_in', 'expense_id' => 'expenses'] as $k => $t) {
            if ($d[$k] && !q_val("SELECT COUNT(*) FROM $t WHERE id = ?", [$d[$k]])) $d[$k] = null;
        }
        [$f, $ferr] = $err ? [null, null] : store_fin_doc(request_files('file')[0] ?? null, 'faktur');
        if ($ferr) $err[] = 'File: ' . $ferr;
        if ($err) { flash('error', implode(' ', $err)); keep_old($_POST); redirect($back . '&' . ($ex ? 'edit=' . $ex['id'] : 'baru=1') . '#form-faktur'); }
        if ($ex) {
            $sql = 'UPDATE tax_invoices SET ' . implode(', ', array_map(fn($k) => "$k=?", array_keys($d)));
            $par = array_values($d);
            if ($f) { $sql .= ', file_path=?, original_name=?, mime_type=?, file_size=?'; array_push($par, $f['path'], $f['original'], $f['mime'], $f['size']); }
            $par[] = $ex['id'];
            q($sql . ' WHERE id = ?', $par);
            if ($f && $ex['file_path']) delete_stored($ex['file_path']);
        } else {
            q('INSERT INTO tax_invoices (direction, ' . implode(',', array_keys($d)) . ', file_path, original_name, mime_type, file_size, created_by) VALUES (' . implode(',', array_fill(0, count($d) + 6, '?')) . ')',
              [$dir, ...array_values($d), $f['path'] ?? null, $f['original'] ?? null, $f['mime'] ?? null, $f['size'] ?? null, $me['id']]);
        }
        // Faktur masukan menaut ke invoice masuk yang sudah jadi biaya → tautkan ke bonnya juga
        if ($dir === 'in' && !$d['expense_id'] && $d['invoice_in_id']) {
            $eid = q_val('SELECT expense_id FROM invoices_in WHERE id = ?', [$d['invoice_in_id']]);
            if ($eid) { $d['expense_id'] = (int)$eid; q("UPDATE tax_invoices SET expense_id = ? WHERE direction = 'in' AND number = ?", [$eid, $d['number']]); }
        }
        if ($dir === 'in') {
            sync_expense_faktur($d['expense_id']);
            if ($ex && $ex['expense_id'] && (int)$ex['expense_id'] !== (int)$d['expense_id']) sync_expense_faktur((int)$ex['expense_id']);
            // PPN invoice masuk mengikuti total faktur yang menaut kepadanya
            foreach (array_unique(array_filter([$d['invoice_in_id'], $ex['invoice_in_id'] ?? null])) as $iid) {
                q("UPDATE invoices_in SET ppn_amount = (SELECT COALESCE(SUM(ppn),0) FROM tax_invoices WHERE direction = 'in' AND invoice_in_id = ?) WHERE id = ? AND EXISTS (SELECT 1 FROM tax_invoices WHERE direction = 'in' AND invoice_in_id = ?)", [$iid, $iid, $iid]);
            }
            // Faktur hanya menaut ke bon → invoice masuk pasangan bon itu ikut
            if ($d['expense_id'] && ($pi = q_one('SELECT id FROM invoices_in WHERE expense_id = ? LIMIT 1', [$d['expense_id']]))) {
                $fk = pair_faktur_ppn((int)$d['expense_id'], (int)$pi['id']);
                if ($fk !== null) pair_apply_faktur((int)$d['expense_id'], (int)$pi['id'], $fk);
            }
        }
        log_activity($ex ? 'ubah_faktur' : 'tambah_faktur', ($dir === 'in' ? 'Masukan ' : 'Keluaran ') . $d['number'] . ' · PPN ' . rupiah($d['ppn']));
        flash('success', 'Faktur ' . ($dir === 'in' ? 'masukan' : 'keluaran') . ' ' . $d['number'] . ' disimpan' . ($dir === 'in' && $d['expense_id'] ? ' dan PPN bonnya disesuaikan.' : '.'));
        redirect($back);
    }
    if ($action === 'toggle_faktur') {
        $r = q_one('SELECT * FROM tax_invoices WHERE id = ?', [(int)input('id')]);
        if ($r) q('UPDATE tax_invoices SET is_done = 1 - is_done WHERE id = ?', [$r['id']]);
        redirect($back);
    }
    if ($action === 'del_faktur') {
        $r = q_one('SELECT * FROM tax_invoices WHERE id = ?', [(int)input('id')]);
        if ($r) {
            q('DELETE FROM tax_invoices WHERE id = ?', [$r['id']]);
            if ($r['file_path']) delete_stored($r['file_path']);
            log_activity('hapus_faktur', $r['number']);
            flash('success', 'Faktur ' . $r['number'] . ' dihapus' . ($r['expense_id'] ? '. PPN di bon tidak diubah.' : '.'));
        }
        redirect($back);
    }

    /* ---------- Pengaturan ---------- */
    if ($action === 'save_cfg' && $admin) {
        $banks = [];
        foreach ((array)($_POST['bank'] ?? []) as $i => $b) {
            $no = trim((string)($_POST['bank_no'][$i] ?? ''));
            if ($no === '' || trim((string)$b) === '') continue;
            $banks[] = ['key' => 'b' . substr(md5(trim((string)$b) . $no), 0, 8), 'bank' => mb_substr(trim((string)$b), 0, 40), 'no' => mb_substr($no, 0, 40),
                        'name' => mb_substr(trim((string)($_POST['bank_name'][$i] ?? 'PT Candaka Tiga Utama')), 0, 100)];
        }
        // Pertahankan kunci lama agar invoice yang sudah dibuat tetap menunjuk rekening yang sama
        foreach ($banks as &$nb) foreach ($cfg['banks'] as $ob) if ($ob['no'] === $nb['no']) $nb['key'] = $ob['key'];
        unset($nb);
        setting_set('invoice_cfg', [
            'banks' => $banks,
            'signer_name' => mb_substr(trim((string)input('signer_name', '')), 0, 150),
            'signer_title' => mb_substr(trim((string)input('signer_title', '')), 0, 100),
            'npwp' => npwp_digits(input('npwp')),
            'address' => mb_substr(trim((string)input('address', '')), 0, 300),
            'phone' => mb_substr(trim((string)input('phone', '')), 0, 60),
            'email' => mb_substr(trim((string)input('email', '')), 0, 120),
            'city' => mb_substr(trim((string)input('city', '')), 0, 60),
            'note' => mb_substr(trim((string)input('note', '')), 0, 500),
        ]);
        log_activity('ubah_pengaturan_invoice');
        flash('success', 'Pengaturan invoice disimpan.');
        redirect('invoice.php?tab=atur');
    }
    redirect($back);
}

/* =================== Data =================== */
$bulan = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
$years = array_map('intval', array_column(q_all('SELECT inv_year y FROM invoices_out UNION SELECT YEAR(inv_date) FROM invoices_in UNION SELECT YEAR(fdate) FROM tax_invoices'), 'y'));
$years = array_values(array_unique(array_merge($years, [(int)date('Y'), $year])));
rsort($years);
$projects = q_all("SELECT id, name, status FROM projects WHERE is_history = 0 ORDER BY FIELD(status,'berjalan','persiapan','peluang','selesai','tertunda','batal'), created_at DESC");
$money = fn($n) => ($n === '' || $n === null || (float)$n == 0) ? '' : number_format((float)$n, 0, ',', '.');
$edit = null;

$pageTitle = 'Invoice & Faktur';
$active = 'invoice';
require APP_ROOT . '/views/app_header.php';
?>
<nav class="tabs invtabs" aria-label="Bagian">
  <?php foreach ($tabs as $k => $l): ?><a href="?tab=<?= $k ?>&amp;tahun=<?= $year ?>" class="<?= $tab === $k ? 'is-on' : '' ?>"<?= $tab === $k ? ' aria-current="page"' : '' ?>><?= e($l) ?></a><?php endforeach; ?>
</nav>

<?php if ($tab !== 'atur'): ?>
<div class="toolbar">
  <label class="pickproj pickproj--year"><?= icon('clock', 18) ?>
    <select class="select" data-nav aria-label="Tahun">
      <?php foreach ($years as $y): ?><option value="?tab=<?= $tab ?>&amp;tahun=<?= $y ?><?= $pf !== '' && in_array($tab, $projTabs, true) ? '&amp;proyek=' . $pf : '' ?><?= $lihat ? '&amp;lihat=' . $lihat : '' ?>" <?= $y === $year ? 'selected' : '' ?>>Tahun <?= $y ?></option><?php endforeach; ?>
    </select>
  </label>
  <?php if (in_array($tab, $projTabs, true)):
    // Proyek yang punya invoice / faktur di tahun ini, beserta jumlahnya
    if ($tab === 'fmasuk') {
        if ($lihat) {
            $pc = [];
            $src = $lihat === 'tunggu' ? awaiting_faktur('') : (function () {
                $ci = check_issues('');
                $o = [];
                foreach ($ci['nolink'] as $r) $o[] = ['project_id' => $r['project_id'], 'project' => $r['project_name']];
                foreach ($ci['proj'] as $r) $o[] = ['project_id' => $r['project_id'], 'project' => $r['inv_project']];
                foreach ($ci['orphan'] as $r) $o[] = ['project_id' => null, 'project' => null];
                return $o;
            })();
            foreach ($src as $a) { $k = $a['project_id'] === null ? null : (int)$a['project_id']; $pc[$k ?? 'x']['id'] = $k; $pc[$k ?? 'x']['name'] = $a['project']; $pc[$k ?? 'x']['n'] = ($pc[$k ?? 'x']['n'] ?? 0) + 1; }
            $pOpts = array_values($pc);
            usort($pOpts, fn($a, $b) => [$a['id'] === null, (string)$a['name']] <=> [$b['id'] === null, (string)$b['name']]);
        } else {
            $pOpts = q_all("SELECT x.pid id, p.name, COUNT(*) n FROM (SELECT COALESCE(e.project_id, ii.project_id) pid FROM tax_invoices t LEFT JOIN expenses e ON e.id = t.expense_id LEFT JOIN invoices_in ii ON ii.id = t.invoice_in_id WHERE t.direction = 'in' AND LEFT(t.masa, 4) = ?) x LEFT JOIN projects p ON p.id = x.pid GROUP BY x.pid, p.name ORDER BY p.name IS NULL, p.name", [(string)$year]);
        }
    } else $pOpts = $tab === 'keluar'
        ? q_all("SELECT i.project_id id, p.name, p.status, COUNT(*) n FROM invoices_out i LEFT JOIN projects p ON p.id = i.project_id WHERE i.inv_year = ? GROUP BY i.project_id, p.name, p.status ORDER BY p.name IS NULL, p.name", [$year])
        : q_all("SELECT i.project_id id, p.name, p.status, COUNT(*) n FROM invoices_in i LEFT JOIN projects p ON p.id = i.project_id WHERE YEAR(i.inv_date) = ? OR (i.paid_date IS NULL AND YEAR(i.inv_date) < ?) GROUP BY i.project_id, p.name, p.status ORDER BY p.name IS NULL, p.name", [$year, $year]);
    $fq = $tab === 'keluar' && !empty($_GET['f']) && in_array($_GET['f'], ['belum', 'lunas', 'lewat'], true) ? '&amp;f=' . $_GET['f'] : ($lihat ? '&amp;lihat=' . $lihat : '');
    $pUrl = fn($v) => '?tab=' . $tab . '&amp;tahun=' . $year . ($v !== '' ? '&amp;proyek=' . $v : '') . $fq;
    $total = array_sum(array_column($pOpts, 'n')); ?>
  <label class="pickproj pickproj--wide"><?= icon('folder', 18) ?>
    <select class="select" data-nav data-search aria-label="Saring proyek">
      <option value="<?= $pUrl('') ?>" <?= $pf === '' ? 'selected' : '' ?> data-badge="<?= $total ?>">Semua proyek</option>
      <?php foreach ($pOpts as $o): $v = $o['id'] === null ? '0' : (string)(int)$o['id']; ?>
        <option value="<?= $pUrl($v) ?>" <?= $pf === $v ? 'selected' : '' ?> data-badge="<?= (int)$o['n'] ?>"><?= $o['id'] === null ? ($tab === 'keluar' ? 'Tanpa proyek' : 'Biaya kantor / tanpa proyek') : e($o['name']) ?></option>
      <?php endforeach; ?>
      <?php if ($pf !== '' && !in_array($pf, array_map(fn($o) => $o['id'] === null ? '0' : (string)(int)$o['id'], $pOpts), true)): ?>
        <option value="<?= $pUrl($pf) ?>" selected data-badge="0"><?= $pf === '0' ? 'Tanpa proyek' : e((string)q_val('SELECT name FROM projects WHERE id = ?', [(int)$pf])) ?></option>
      <?php endif; ?>
    </select>
  </label>
  <?php if ($pf !== ''): ?><a class="btn btn--ghost btn--sm" href="<?= $pUrl('') ?>"><?= icon('x', 15) ?> Hapus filter</a><?php endif; ?>
  <?php endif; ?>
  <?php if ($tab === 'keluar'): ?><a class="btn btn--primary" href="<?= url('invoice-form.php' . ((int)$pf > 0 ? '?proyek=' . (int)$pf : '')) ?>"><?= icon('plus', 17) ?> Buat invoice</a><?php endif; ?>
  <?php if ($tab === 'kuitansi'): ?><a class="btn btn--primary" href="<?= url('kuitansi-form.php?baru=1') ?>"><?= icon('plus', 17) ?> Buat kuitansi manual</a><?php endif; ?>
  <?php if ($tab === 'masuk'): ?><button type="button" class="btn btn--primary" data-toggle="form-invin"><?= icon('plus', 17) ?> Catat invoice masuk</button><?php endif; ?>
  <?php if ($tab === 'fmasuk' || $tab === 'fkeluar'): ?><button type="button" class="btn btn--primary" data-toggle="form-faktur"><?= icon('qr', 17) ?> Unggah faktur</button><?php endif; ?>
</div>
<?php endif; ?>

<?php if ((int)$pf > 0 && in_array($tab, $projTabs, true) && ($pfRow = q_one('SELECT id, name FROM projects WHERE id = ?', [(int)$pf]))): ?>
<details class="card pinvcard" open>
  <summary><?= icon('folder', 17) ?> Ringkasan proyek <?= e($pfRow['name']) ?> <small class="muted">· semua tahun</small><span class="chev"><?= icon('chevron-down', 18) ?></span></summary>
  <?= render_project_invoices((int)$pfRow['id'], false) ?>
</details>
<?php endif; ?>

<?php
/* ======================================================= INVOICE KELUAR */
if ($tab === 'keluar'):
    $filter = in_array($_GET['f'] ?? '', ['belum', 'lunas', 'lewat'], true) ? $_GET['f'] : '';
    [$pw, $pp] = $projWhere('i');
    $rows = q_all('SELECT i.*, p.name project_name FROM invoices_out i LEFT JOIN projects p ON p.id = i.project_id WHERE i.inv_year = ?' . $pw . ' ORDER BY i.seq DESC', [$year, ...$pp]);
    $paid = inv_paid_map(array_column($rows, 'id'));
    $fk = array_column(q_all("SELECT invoice_out_id, COUNT(*) n FROM tax_invoices WHERE direction = 'out' AND invoice_out_id IS NOT NULL GROUP BY invoice_out_id"), 'n', 'invoice_out_id');
    $sum = ['tagih' => 0, 'terima' => 0, 'piutang' => 0, 'lewat' => 0];
    foreach ($rows as &$r) {
        $pd = $paid[(int)$r['id']] ?? [];
        $r['_st'] = inv_state($r, $pd);
        $r['_got'] = inv_settled($pd);
        $r['_rest'] = max(0, (float)$r['total'] - $r['_got']);
        if ($r['status'] === 'batal') continue;
        $sum['tagih'] += (float)$r['total'];
        $sum['terima'] += $pd['amount'] ?? 0;
        $sum['piutang'] += $r['_rest'];
        if ($r['_st'][0] === 'lewat') $sum['lewat']++;
    }
    unset($r);
    $inF = fn($r, $f) => !$f || ($f === 'belum' ? in_array($r['_st'][0], ['belum', 'sebagian', 'lewat'], true) : $r['_st'][0] === $f);
    $shown = array_values(array_filter($rows, fn($r) => $inF($r, $filter)));
    $fCount = [];
    foreach (['', 'belum', 'lewat', 'lunas'] as $k) $fCount[$k] = count(array_filter($rows, fn($r) => $inF($r, $k)));
?>
<section class="kpis">
  <div class="kpi"><span class="kpi__ic" style="--c:#14222D"><?= icon('receipt', 20) ?></span><div><small>Ditagihkan <?= $year ?></small><b><?= rupiah($sum['tagih'], true) ?></b></div></div>
  <div class="kpi"><span class="kpi__ic" style="--c:#1A64A8"><?= icon('download', 20) ?></span><div><small>Sudah diterima</small><b><?= rupiah($sum['terima'], true) ?></b></div></div>
  <div class="kpi"><span class="kpi__ic" style="--c:#998675"><?= icon('clock', 20) ?></span><div><small>Belum dibayar klien</small><b><?= rupiah($sum['piutang'], true) ?></b></div></div>
  <div class="kpi"><span class="kpi__ic" style="--c:#B4530A"><?= icon('alert', 20) ?></span><div><small>Lewat jatuh tempo</small><b><?= $sum['lewat'] ?></b></div></div>
</section>
<section class="card">
  <div class="card__head"><h3>Invoice keluar <?= $year ?><?php if ($pf !== ''): ?> <span class="muted">· <?= $pf === '0' ? 'tanpa proyek' : e((string)q_val('SELECT name FROM projects WHERE id = ?', [(int)$pf])) ?></span><?php endif; ?></h3></div>
  <nav class="chipbar" aria-label="Saring status">
    <?php foreach (['' => 'Semua', 'belum' => 'Belum lunas', 'lewat' => 'Lewat tempo', 'lunas' => 'Lunas'] as $k => $l): ?>
      <a href="?tab=keluar&amp;tahun=<?= $year ?><?= $pf !== '' ? '&amp;proyek=' . $pf : '' ?><?= $k ? '&amp;f=' . $k : '' ?>" class="chip<?= $filter === $k ? ' is-on' : '' ?><?= $k === 'lewat' && $fCount[$k] ? ' chip--bad' : '' ?>"<?= $filter === $k ? ' aria-current="true"' : '' ?>><?= $l ?> <b><?= $fCount[$k] ?></b></a>
    <?php endforeach; ?>
  </nav>
  <?php if (!$shown): ?>
    <div class="empty"><?= icon('receipt', 40) ?><p><?= $rows ? 'Tidak ada invoice dengan status ini.' : 'Belum ada invoice keluar tahun ' . $year . '. Buat invoice dari template berkop CTU, nomor terisi otomatis.' ?></p>
      <?php if (!$rows): ?><p><a class="btn btn--primary btn--sm" href="<?= url('invoice-form.php') ?>"><?= icon('plus', 16) ?> Buat invoice pertama</a></p><?php endif; ?></div>
  <?php else: ?>
  <div class="tablewrap">
    <table class="table table--click invtbl">
      <thead><tr><th>Nomor</th><th>Tanggal</th><th>Klien / proyek</th><th class="num">Total</th><th class="num">Sisa</th><th>Status</th></tr></thead>
      <tbody>
      <?php foreach ($shown as $r): ?>
        <tr data-href="<?= url('invoice-lihat.php?id=' . $r['id']) ?>" class="<?= $r['status'] === 'batal' ? 'is-dim' : '' ?>">
          <td><a class="link" href="<?= url('invoice-lihat.php?id=' . $r['id']) ?>"><b><?= e($r['number']) ?></b></a></td>
          <td><?= tgl($r['inv_date']) ?><?php if ($r['due_date']): ?><br><small class="muted">tempo <?= tgl($r['due_date']) ?></small><?php endif; ?></td>
          <td><?= e($r['client_name']) ?><?php if ($r['project_name']): ?><br><small class="muted"><?= e($r['project_name']) ?></small><?php endif; ?></td>
          <td class="num"><b><?= rupiah($r['total']) ?></b><?php if ((float)$r['ppn'] > 0): ?><br><small class="muted"><?= !empty($fk[$r['id']]) ? '✓ faktur' : 'belum ada faktur' ?></small><?php endif; ?></td>
          <td class="num"><?= $r['status'] === 'batal' ? '–' : ($r['_rest'] > 0 ? rupiah($r['_rest']) : '✓') ?></td>
          <td><span class="<?= $r['_st'][2] ?>"><?= e($r['_st'][1]) ?></span></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>

<?php
/* ======================================================= KUITANSI */
elseif ($tab === 'kuitansi'):
    $rows = q_all('SELECT r.*, p.name project_name, i.number inv_no FROM receipts r LEFT JOIN projects p ON p.id = r.project_id LEFT JOIN invoices_out i ON i.id = r.invoice_out_id WHERE r.rc_year = ? ORDER BY r.seq DESC', [$year]);
    $live = array_filter($rows, fn($r) => $r['status'] !== 'batal');
?>
<section class="kpis kpis--3">
  <div class="kpi"><span class="kpi__ic" style="--c:#14222D"><?= icon('receipt', 20) ?></span><div><small>Kuitansi <?= $year ?></small><b><?= count($live) ?></b></div></div>
  <div class="kpi"><span class="kpi__ic" style="--c:#1A64A8"><?= icon('download', 20) ?></span><div><small>Total diterima</small><b><?= rupiah(array_sum(array_column($live, 'amount')), true) ?></b></div></div>
  <div class="kpi"><span class="kpi__ic" style="--c:#998675"><?= icon('file', 20) ?></span><div><small>Dari invoice</small><b><?= count(array_filter($live, fn($r) => $r['invoice_out_id'])) ?> / <?= count($live) ?></b></div></div>
</section>
<section class="card">
  <div class="card__head"><h3>Kuitansi <?= $year ?> <span class="count"><?= count($rows) ?></span></h3><small class="muted">Kuitansi dari pembayaran invoice dibuat lewat tombol <b>Kuitansi</b> di halaman invoice</small></div>
  <?php if (!$rows): ?>
    <div class="empty"><?= icon('receipt', 40) ?><p>Belum ada kuitansi tahun <?= $year ?>. Buka invoice yang sudah dibayar lalu tekan <b>Kuitansi</b> di daftar pembayarannya, atau buat kuitansi manual untuk penerimaan tanpa invoice.</p></div>
  <?php else: ?>
  <div class="tablewrap">
    <table class="table table--click invtbl rctbl">
      <thead><tr><th>Nomor</th><th>Tanggal</th><th>Diterima dari / untuk</th><th class="num">Jumlah</th><th>Invoice</th><th>Status</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr data-href="<?= url('kuitansi-lihat.php?id=' . $r['id']) ?>" class="<?= $r['status'] === 'batal' ? 'is-dim' : '' ?>">
          <td><a class="link" href="<?= url('kuitansi-lihat.php?id=' . $r['id']) ?>"><b><?= e($r['number']) ?></b></a></td>
          <td><?= tgl($r['rc_date']) ?></td>
          <td><?= e($r['received_from']) ?><br><small class="muted"><?= e($r['purpose']) ?></small></td>
          <td class="num"><b><?= rupiah($r['amount']) ?></b></td>
          <td><?= $r['inv_no'] ? e($r['inv_no']) : '<span class="muted">manual</span>' ?></td>
          <td><?= $r['status'] === 'batal' ? '<span class="tag">Batal</span>' : '<span class="tag tag--good">Terbit</span>' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>

<?php
/* ======================================================= INVOICE MASUK */
elseif ($tab === 'masuk'):
    $edit = !empty($_GET['edit']) ? q_one('SELECT * FROM invoices_in WHERE id = ?', [(int)$_GET['edit']]) : null;
    $linkRow = !empty($_GET['sambung']) ? q_one('SELECT i.*, p.name project_name FROM invoices_in i LEFT JOIN projects p ON p.id = i.project_id WHERE i.id = ? AND i.expense_id IS NULL', [(int)$_GET['sambung']]) : null;
    $payRow = !empty($_GET['bayar']) ? q_one('SELECT i.*, p.name project_name FROM invoices_in i LEFT JOIN projects p ON p.id = i.project_id WHERE i.id = ?', [(int)$_GET['bayar']]) : null;
    [$pw, $pp] = $projWhere('i');
    $rows = q_all('SELECT i.*, p.name project_name FROM invoices_in i LEFT JOIN projects p ON p.id = i.project_id WHERE (YEAR(i.inv_date) = ? OR (i.paid_date IS NULL AND YEAR(i.inv_date) < ?))' . $pw . ' ORDER BY (i.paid_date IS NULL) DESC, COALESCE(i.due_date, i.inv_date), i.id DESC', [$year, $year, ...$pp]);
    // Faktur masukan per invoice: ditautkan langsung ke invoice, atau ke bon yang sama dengan invoice
    $fkInDocs = $fkIn = $fkInPpn = [];
    foreach (q_all("SELECT DISTINCT t.id, i.id inv_id, t.number, t.ppn, t.masa, t.file_path, t.doc_url, t.fdate
                    FROM tax_invoices t JOIN invoices_in i ON (t.invoice_in_id = i.id OR (i.expense_id IS NOT NULL AND t.expense_id = i.expense_id))
                    WHERE t.direction = 'in' ORDER BY t.fdate, t.id") as $fr) {
        $k = (int)$fr['inv_id'];
        $fkInDocs[$k][] = $fr;
        $fkIn[$k] = $fkIn[$k] ?? $fr['number'];
        $fkInPpn[$k] = ($fkInPpn[$k] ?? 0) + (float)$fr['ppn'];
    }
    $fkHref = fn($fr) => $fr['file_path'] ? url('unduh.php?t=faktur&id=' . $fr['id'] . '&lihat=1') : ($fr['doc_url'] ?: null);
    $unpaid = array_filter($rows, fn($r) => !$r['paid_date']);
    $late = array_filter($unpaid, fn($r) => $r['due_date'] && $r['due_date'] < date('Y-m-d'));
    $v = fn($k, $d = '') => old($k, $edit[$k] ?? $d);
?>
<section class="kpis kpis--3">
  <div class="kpi"><span class="kpi__ic" style="--c:#998675"><?= icon('clock', 20) ?></span><div><small>Belum dibayar</small><b><?= rupiah(array_sum(array_column($unpaid, 'amount')), true) ?></b></div></div>
  <div class="kpi"><span class="kpi__ic" style="--c:#B4530A"><?= icon('alert', 20) ?></span><div><small>Lewat jatuh tempo</small><b><?= count($late) ?></b></div></div>
  <div class="kpi"><span class="kpi__ic" style="--c:#1A64A8"><?= icon('check', 20) ?></span><div><small>Lunas <?= $year ?></small><b><?= count($rows) - count($unpaid) ?></b></div></div>
</section>

<?php if ($payRow && !$payRow['paid_date']):
    $cats = $payRow['project_id'] ? EXPENSE_CATS_PROJECT : EXPENSE_CATS_OPS;
    // Bon yang mungkin sudah dicatat untuk tagihan ini (nominal mirip, 120 hari sekitar tanggal invoice)
    $cands = $payRow['expense_id'] ? [] : q_all("SELECT e.id, e.expense_date, e.vendor, e.description, e.amount, p.name project_name,
            (SELECT COUNT(*) FROM invoices_in x WHERE x.expense_id = e.id) used
        FROM expenses e LEFT JOIN projects p ON p.id = e.project_id
        WHERE e.expense_date BETWEEN DATE_SUB(?, INTERVAL 60 DAY) AND DATE_ADD(?, INTERVAL 120 DAY)
        ORDER BY ABS(e.amount - ?) ASC, ABS(DATEDIFF(e.expense_date, ?)) ASC LIMIT 60",
        [$payRow['inv_date'], $payRow['inv_date'], $payRow['amount'], $payRow['inv_date']]);
    $match = null;
    foreach ($cands as $c) {
        if ($c['used']) continue;
        $near = abs((float)$c['amount'] - (float)$payRow['amount']) <= max(1000, (float)$payRow['amount'] * 0.005);
        $sameVendor = $c['vendor'] && mb_stripos($c['vendor'], mb_substr($payRow['vendor'], 0, 6)) !== false;
        if ($near && ($sameVendor || !$match)) { $match = $c; if ($sameVendor) break; }
    }
    $mode0 = $match ? 'link' : 'new'; ?>
<form method="post" class="form upbox upbox--card card" id="form-bayar">
  <?= csrf_field() ?><input type="hidden" name="action" value="pay_invin"><input type="hidden" name="id" value="<?= (int)$payRow['id'] ?>"><input type="hidden" name="back" value="<?= e($base) ?>">
  <h3 class="card__title">Tandai lunas · <?= e($payRow['vendor']) ?> <?= rupiah($payRow['amount']) ?></h3>
  <div class="fgrid">
    <label class="f"><span>Tanggal dibayar</span><input type="date" name="paid_date" required value="<?= date('Y-m-d') ?>"></label>
  </div>
  <?php if (!$payRow['expense_id']): ?>
    <?php if ($match): ?><p class="fkscan fkscan--warn">Sepertinya tagihan ini sudah Mas catat: <b><?= e(($match['vendor'] ?: $match['description'] ?: 'Biaya') . ' · ' . rupiah($match['amount'])) ?></b> (<?= tgl($match['expense_date']) ?>). Pilih "Sudah tercatat" agar tidak dihitung dua kali.</p><?php endif; ?>
    <fieldset class="paymode" data-paymode>
      <label class="radio"><input type="radio" name="pay_mode" value="new" <?= $mode0 === 'new' ? 'checked' : '' ?>><span><b>Catat sebagai biaya baru</b><small><?= $payRow['project_id'] ? 'Biaya proyek ' . e($payRow['project_name']) : 'Biaya kantor' ?>, masuk Buku Kas<?= (float)$payRow['ppn_amount'] > 0 ? ' · PPN ' . rupiah($payRow['ppn_amount']) . ' berfaktur' : '' ?></small></span></label>
      <label class="radio"><input type="radio" name="pay_mode" value="link" <?= $mode0 === 'link' ? 'checked' : '' ?>><span><b>Sudah tercatat sebelumnya</b><small>Tautkan ke bon yang sudah ada, tidak dicatat lagi</small></span></label>
      <label class="radio"><input type="radio" name="pay_mode" value="none"><span><b>Tandai lunas saja</b><small>Tanpa mencatat biaya</small></span></label>
    </fieldset>
    <div class="fgrid" data-paymode-new <?= $mode0 === 'new' ? '' : 'hidden' ?>>
      <label class="f"><span>Kategori biaya</span><select name="category"><?php foreach ($cats as $c): ?><option><?= e($c) ?></option><?php endforeach; ?></select></label>
      <label class="f"><span>Dibayar dari</span><select name="fund"><option value="">— Tidak diisi —</option><?php foreach (cash_funds() as $k => $n): ?><option value="<?= e($k) ?>"><?= e($n) ?></option><?php endforeach; ?></select></label>
    </div>
    <label class="f" data-paymode-link <?= $mode0 === 'link' ? '' : 'hidden' ?>><span>Bon yang sudah tercatat</span>
      <select name="link_expense" data-search>
        <option value="">— Pilih bon —</option>
        <?php foreach ($cands as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $match && (int)$match['id'] === (int)$c['id'] ? 'selected' : '' ?> data-sub="<?= e(tgl($c['expense_date']) . ' · ' . ($c['project_name'] ?: 'Biaya kantor') . ($c['used'] ? ' · sudah ditautkan ke invoice lain' : '')) ?>"><?= e(($c['vendor'] ?: $c['description'] ?: 'Biaya') . ' · ' . rupiah($c['amount'])) ?></option><?php endforeach; ?>
      </select></label>
  <?php else: ?><p class="note">Sudah tercatat sebagai biaya, jadi tidak dicatat dua kali.</p><?php endif; ?>
  <div class="upbox__foot"><a class="btn btn--ghost btn--sm" href="<?= url($base) ?>">Batal</a><button class="btn btn--primary btn--sm"><?= icon('check', 16) ?> Tandai lunas</button></div>
</form>
<?php endif; ?>

<?php if ($linkRow):
    // Semua bon di sekitar tanggal invoice; proyek yang sama di atas. Tidak ada yang dipilih otomatis.
    $lc = q_all("SELECT e.id, e.expense_date, e.vendor, e.description, e.amount, e.project_id, e.has_tax_invoice, e.ppn_amount, p.name project_name,
            (SELECT x.vendor FROM invoices_in x WHERE x.expense_id = e.id LIMIT 1) used_by
        FROM expenses e LEFT JOIN projects p ON p.id = e.project_id
        WHERE e.expense_date BETWEEN DATE_SUB(?, INTERVAL 120 DAY) AND DATE_ADD(?, INTERVAL 180 DAY)
        ORDER BY (e.project_id <=> ?) DESC, ABS(e.amount - ?) ASC, e.expense_date DESC LIMIT 200",
        [$linkRow['inv_date'], $linkRow['inv_date'], $linkRow['project_id'], $linkRow['amount']]);
    $tol = max(1000, (float)$linkRow['amount'] * 0.005); ?>
<form method="post" class="form upbox upbox--card card" id="form-sambung">
  <?= csrf_field() ?><input type="hidden" name="action" value="link_invin"><input type="hidden" name="id" value="<?= (int)$linkRow['id'] ?>"><input type="hidden" name="back" value="<?= e($base) ?>">
  <h3 class="card__title">Sambungkan ke bon · <?= e($linkRow['vendor']) ?> <?= rupiah($linkRow['amount']) ?></h3>
  <p class="note">Pilih bon di Buku Kas yang mencatat pembayaran invoice ini (<?= $linkRow['project_name'] ? e($linkRow['project_name']) : 'biaya kantor' ?>, <?= tgl($linkRow['inv_date']) ?>). Bon dari proyek yang sama tampil paling atas, yang nominalnya sama diberi tanda <b>nominal sama</b>. Tidak ada yang dipilih otomatis.</p>
  <label class="f"><span>Bon yang sudah tercatat</span>
    <select name="expense_id" required data-search>
      <option value="">— Pilih bon —</option>
      <?php foreach ($lc as $c): $same = abs((float)$c['amount'] - (float)$linkRow['amount']) <= $tol; ?>
        <option value="<?= (int)$c['id'] ?>" <?= $c['used_by'] ? 'disabled' : '' ?> data-sub="<?= e(tgl($c['expense_date']) . ' · ' . ($c['project_name'] ?: 'Biaya kantor') . ($same ? ' · nominal sama' : '') . ($c['has_tax_invoice'] ? ' · PPN ' . rupiah($c['ppn_amount']) : '') . ($c['used_by'] ? ' · sudah tersambung ke invoice ' . $c['used_by'] : '')) ?>"><?= e(($c['vendor'] ?: $c['description'] ?: 'Biaya') . ' · ' . rupiah($c['amount'])) ?></option>
      <?php endforeach; ?>
    </select></label>
  <div class="upbox__foot"><a class="btn btn--ghost btn--sm" href="<?= url($base) ?>">Batal</a><button class="btn btn--primary btn--sm"><?= icon('link', 16) ?> Sambungkan</button></div>
</form>
<?php endif; ?>

<form method="post" enctype="multipart/form-data" class="form upbox upbox--card card" id="form-invin" <?= !$edit && empty($_GET['baru']) ? 'hidden' : '' ?>>
  <?= csrf_field() ?><input type="hidden" name="action" value="save_invin"><input type="hidden" name="back" value="<?= e($base) ?>">
  <?php if ($edit): ?><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>"><?php endif; ?>
  <h3 class="card__title"><?= $edit ? 'Ubah invoice masuk' : 'Catat invoice masuk' ?></h3>
  <div class="fgrid">
    <label class="f"><span>Vendor / supplier</span><input name="vendor" required maxlength="150" value="<?= e($v('vendor')) ?>" placeholder="mis. PT Home Center Indonesia"></label>
    <label class="f"><span>Nomor invoice vendor</span><input name="number" maxlength="80" value="<?= e($v('number')) ?>" placeholder="opsional"></label>
    <label class="f"><span>Tanggal invoice</span><input type="date" name="inv_date" required value="<?= e($v('inv_date', date('Y-m-d'))) ?>"></label>
    <label class="f"><span>Jatuh tempo</span><input type="date" name="due_date" value="<?= e($v('due_date')) ?>"></label>
    <label class="f"><span>Total tagihan (Rp)</span><input name="amount" required inputmode="numeric" data-rupiah data-amount value="<?= e($money($v('amount'))) ?>" placeholder="sesuai invoice, termasuk PPN"></label>
  </div>
  <?php $hasPpn = old('has_ppn', null) !== null ? (bool)old('has_ppn') : (float)($edit['ppn_amount'] ?? 0) > 0; ?>
  <?= render_faktur_toggle($hasPpn, $v('ppn_amount'), pair_info_for_invin($edit ?: null),
        ['name' => 'has_ppn', 'label' => 'Ada PPN / faktur pajak dari vendor PKP', 'ppnLabel' => 'PPN di dalam total (Rp)', 'hint' => 'otomatis 11/111 dari total']) ?>
  <label class="f"><span>Proyek</span>
    <select name="project_id" data-search><option value="">— Biaya kantor (tidak terkait proyek) —</option>
      <?php foreach ($projects as $p): ?><option value="<?= (int)$p['id'] ?>" <?= (int)$v('project_id') === (int)$p['id'] ? 'selected' : '' ?>><?= e($p['name']) ?></option><?php endforeach; ?>
    </select></label>
  <label class="f"><span>Keterangan</span><input name="description" maxlength="255" value="<?= e($v('description')) ?>" placeholder="mis. Sofa & meja untuk proyek Deputi 5"></label>
  <label class="drop drop--sm" data-drop>
    <input type="file" name="file" accept=".pdf,.jpg,.jpeg,.png,.webp">
    <?= icon('upload', 20) ?><b data-drop-label><?= !empty($edit['file_path']) ? 'Ganti file invoice (opsional)' : 'File invoice (PDF/foto, opsional)' ?></b><small>PDF atau foto dari HP</small>
  </label>
  <div class="upbox__foot">
    <a class="btn btn--ghost btn--sm" href="<?= url($base) ?>">Batal</a>
    <button class="btn btn--primary btn--sm"><?= icon('check', 16) ?> <?= $edit ? 'Simpan perubahan' : 'Simpan invoice' ?></button>
  </div>
</form>

<section class="card">
  <div class="card__head"><h3>Invoice masuk<?php if ($pf !== ''): ?> <span class="muted">· <?= $pf === '0' ? 'biaya kantor' : e((string)q_val('SELECT name FROM projects WHERE id = ?', [(int)$pf])) ?></span><?php endif; ?> <span class="count"><?= count($rows) ?></span></h3><small class="muted">Yang belum lunas dari tahun sebelumnya ikut tampil</small></div>
  <?php if (!$rows): ?>
    <div class="empty"><?= icon('receipt', 40) ?><p>Belum ada invoice dari vendor. Catat di sini supaya tagihan yang belum dibayar dan jatuh temponya terpantau.</p></div>
  <?php else: ?>
  <ul class="xlist">
    <?php foreach ($rows as $r): $st = invin_state($r); ?>
      <li class="xrow">
        <span class="xrow__date"><b><?= date('j', strtotime($r['inv_date'])) ?></b><small><?= $bulan[(int)date('n', strtotime($r['inv_date']))] ?></small></span>
        <div class="xrow__main">
          <b><?= e($r['vendor']) ?><?= $r['number'] ? ' · ' . e($r['number']) : '' ?></b>
          <small><?= $r['project_name'] ? e($r['project_name']) : 'Biaya kantor' ?><?= $r['description'] ? ' · ' . e($r['description']) : '' ?>
            <?php if ($r['due_date'] && !$r['paid_date']): ?> · tempo <?= tgl($r['due_date']) ?><?php endif; ?>
            <?php if ($r['paid_date']): ?> · dibayar <?= tgl($r['paid_date']) ?><?php endif; ?></small>
        </div>
        <div class="xrow__amt">
          <b><?= rupiah($r['amount']) ?></b>
          <small>
            <span class="<?= $st[2] ?>"><?= $st[1] ?></span>
            <?php if (!empty($fkIn[$r['id']]) && abs((float)$fkInPpn[$r['id']] - (float)$r['ppn_amount']) > 1): ?><span class="tag tag--bad" title="PPN di invoice <?= e(rupiah($r['ppn_amount'])) ?>, di faktur <?= e(rupiah($fkInPpn[$r['id']])) ?>">⚠ PPN beda faktur</span>
            <?php elseif (!empty($fkIn[$r['id']])): $f0 = $fkInDocs[(int)$r['id']][0] ?? null; $h0 = $f0 ? $fkHref($f0) : null; ?>
              <?php if ($h0): ?><a class="tag tag--blue tag--link" href="<?= e($h0) ?>" target="_blank" rel="noopener noreferrer" title="Lihat faktur <?= e($fkIn[$r['id']]) ?>"><?= icon('eye', 12) ?> Faktur</a>
              <?php else: ?><span class="tag tag--blue" title="Faktur <?= e($fkIn[$r['id']]) ?>">Faktur</span><?php endif; ?><?php elseif ((float)$r['ppn_amount'] > 0): ?><span class="tag tag--warn" title="Ada PPN tapi faktur masukannya belum diunggah">Faktur?</span><?php endif; ?>
            <?php if ($r['expense_id']): ?><span class="tag" title="Sudah tercatat sebagai biaya">Biaya ✓</span>
            <?php elseif ($r['paid_date']): ?><a class="tag tag--bad tag--link" href="<?= url($base . '&sambung=' . $r['id']) ?>#form-sambung" title="Sudah lunas tapi belum tersambung ke bon di Buku Kas">Belum tersambung ke bon</a><?php endif; ?>
          </small>
        </div>
        <details class="dd">
          <summary class="iconbtn" aria-label="Opsi invoice"><?= icon('dots', 18) ?></summary>
          <div class="dd__menu">
            <?php if (!$r['paid_date']): ?><a class="dd__item" href="<?= url($base . '&bayar=' . $r['id']) ?>#form-bayar"><?= icon('check', 16) ?> Tandai lunas</a><?php endif; ?>
            <?php if ($r['file_path']): ?><a class="dd__item" href="<?= url('unduh.php?t=invin&id=' . $r['id'] . '&lihat=1') ?>" target="_blank" rel="noopener"><?= icon('eye', 16) ?> Lihat file</a><?php endif; ?>
            <?php foreach ($fkInDocs[(int)$r['id']] ?? [] as $fr): $h = $fkHref($fr); if (!$h) continue; ?>
              <a class="dd__item" href="<?= e($h) ?>" target="_blank" rel="noopener noreferrer"><?= icon('qr', 16) ?> Lihat faktur <?= count($fkInDocs[(int)$r['id']]) > 1 ? '…' . e(substr($fr['number'], -6)) : '' ?><small class="muted"><?= $fr['file_path'] ? '' : ' (Coretax)' ?></small></a>
            <?php endforeach; ?>
            <?php if (empty($fkInDocs[(int)$r['id']])): ?><a class="dd__item" href="<?= url('invoice.php?tab=fmasuk&tahun=' . $year . '&baru=1&invin=' . $r['id']) ?>#form-faktur"><?= icon('qr', 16) ?> Unggah fakturnya</a>
            <?php else: ?><a class="dd__item" href="<?= url('invoice.php?tab=fmasuk&tahun=' . substr($fkInDocs[(int)$r['id']][0]['masa'], 0, 4) . '&edit=' . $fkInDocs[(int)$r['id']][0]['id']) ?>#form-faktur"><?= icon('edit', 16) ?> Data fakturnya</a><?php endif; ?>
            <a class="dd__item" href="<?= url($base . '&edit=' . $r['id']) ?>#form-invin"><?= icon('edit', 16) ?> Ubah</a>
            <?php if ($r['paid_date'] && !$r['expense_id']): ?><a class="dd__item" href="<?= url($base . '&sambung=' . $r['id']) ?>#form-sambung"><?= icon('link', 16) ?> Sambungkan ke bon</a><?php endif; ?>
            <?php if ($r['expense_id']): ?>
              <form method="post" data-confirm="Lepaskan invoice ini dari bonnya?&#10;&#10;Bon tetap ada di Buku Kas. Pakai ini bila tadi tersambung ke bon yang salah."><?= csrf_field() ?><input type="hidden" name="action" value="unlink_invin"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="back" value="<?= e($base) ?>"><button class="dd__item"><?= icon('x', 16) ?> Lepaskan dari bon</button></form>
            <?php endif; ?>
            <?php if ($r['paid_date']): ?>
              <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="unpay_invin"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="back" value="<?= e($base) ?>"><button class="dd__item"><?= icon('undo', 16) ?> Batalkan lunas</button></form>
            <?php endif; ?>
            <form method="post" data-confirm="Hapus invoice <?= e($r['vendor']) ?> <?= e(rupiah($r['amount'])) ?>?<?= $r['expense_id'] ? ' Biaya yang sudah tercatat tidak ikut terhapus.' : '' ?>">
              <?= csrf_field() ?><input type="hidden" name="action" value="del_invin"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="back" value="<?= e($base) ?>">
              <button class="dd__item dd__item--danger"><?= icon('trash', 16) ?> Hapus</button>
            </form>
          </div>
        </details>
      </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>

<?php
/* ======================================================= FAKTUR MASUKAN / KELUARAN */
elseif ($tab === 'fmasuk' || $tab === 'fkeluar'):
    $dir = $tab === 'fmasuk' ? 'in' : 'out';
    $edit = !empty($_GET['edit']) ? q_one('SELECT * FROM tax_invoices WHERE id = ? AND direction = ?', [(int)$_GET['edit'], $dir]) : null;
    $rows = q_all("SELECT t.*, io.number inv_out_no, ii.vendor inv_in_vendor, ii.number inv_in_no, e.description exp_desc, e.amount exp_amount, e.project_id exp_project
                   FROM tax_invoices t
                   LEFT JOIN invoices_out io ON io.id = t.invoice_out_id
                   LEFT JOIN invoices_in ii ON ii.id = t.invoice_in_id
                   LEFT JOIN expenses e ON e.id = t.expense_id
                   WHERE t.direction = ? AND LEFT(t.masa, 4) = ?"
                   . ($dir === 'in' && $pf === '0' ? ' AND e.project_id IS NULL AND ii.project_id IS NULL' : '')
                   . ($dir === 'in' && (int)$pf > 0 ? ' AND COALESCE(e.project_id, ii.project_id) = ' . (int)$pf : '')
                   . " ORDER BY t.masa DESC, t.fdate DESC, t.id DESC", [$dir, (string)$year]);
    $await = $dir === 'in' ? awaiting_faktur($pf) : [];
    $issues = $dir === 'in' ? check_issues($pf) : ['n' => 0];
    $pfName = $pf === '' ? '' : ($pf === '0' ? 'biaya kantor / tanpa proyek' : (string)q_val('SELECT name FROM projects WHERE id = ?', [(int)$pf]));
    $tot = ['dpp' => array_sum(array_column($rows, 'dpp')), 'ppn' => array_sum(array_column($rows, 'ppn'))];
    $v = fn($k, $d = '') => old($k, $edit[$k] ?? $d);
    $preInvIn = (int)($_GET['invin'] ?? 0);
    $preInvOut = (int)($_GET['invout'] ?? 0);
    $preExp = (int)($_GET['bon'] ?? 0);
    if ($dir === 'in') {
        $expOpts = q_all("SELECT e.id, e.expense_date, e.vendor, e.description, e.amount, e.ppn_amount, e.has_tax_invoice, p.name project_name,
                                 (SELECT COUNT(*) FROM tax_invoices t WHERE t.direction = 'in' AND t.expense_id = e.id) linked
                          FROM expenses e LEFT JOIN projects p ON p.id = e.project_id
                          WHERE e.expense_date >= ? ORDER BY e.expense_date DESC LIMIT 400", [($year - 1) . '-07-01']);
        $invInOpts = q_all('SELECT id, vendor, number, amount, ppn_amount, inv_date FROM invoices_in ORDER BY inv_date DESC LIMIT 300');
    } else {
        $invOutOpts = q_all("SELECT id, number, client_name, total, ppn, dpp FROM invoices_out WHERE status <> 'batal' ORDER BY inv_year DESC, seq DESC LIMIT 300");
    }
?>
<section class="kpis kpis--3">
  <div class="kpi"><span class="kpi__ic" style="--c:#14222D"><?= icon('file', 20) ?></span><div><small>Faktur <?= $dir === 'in' ? 'masukan' : 'keluaran' ?> <?= $year ?></small><b><?= count($rows) ?></b></div></div>
  <div class="kpi"><span class="kpi__ic" style="--c:#998675"><?= icon('coins', 20) ?></span><div><small>Total DPP</small><b><?= rupiah($tot['dpp'], true) ?></b></div></div>
  <div class="kpi"><span class="kpi__ic" style="--c:#1A64A8"><?= icon('receipt', 20) ?></span><div><small>PPN <?= $dir === 'in' ? 'masukan' : 'keluaran' ?></small><b><?= rupiah($tot['ppn'], true) ?></b></div></div>
</section>

<form method="post" enctype="multipart/form-data" class="form upbox upbox--card card fkform" id="form-faktur" data-faktur-form data-dir="<?= $dir ?>" data-npwp="<?= e(npwp_digits($cfg['npwp'])) ?>" <?= !$edit && empty($_GET['baru']) ? 'hidden' : '' ?>>
  <?= csrf_field() ?><input type="hidden" name="action" value="save_faktur"><input type="hidden" name="direction" value="<?= $dir ?>"><input type="hidden" name="back" value="<?= e($base) ?>">
  <?php if ($edit): ?><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>"><?php endif; ?>
  <input type="hidden" name="fstatus" value="<?= e($v('fstatus')) ?>"><input type="hidden" name="doc_url" value="<?= e($v('doc_url')) ?>">
  <h3 class="card__title"><?= $edit ? 'Ubah faktur ' . ($dir === 'in' ? 'masukan' : 'keluaran') : 'Unggah faktur ' . ($dir === 'in' ? 'masukan' : 'keluaran') ?></h3>
  <label class="drop" data-drop>
    <input type="file" name="file" accept=".pdf,.jpg,.jpeg,.png,.webp" data-faktur-file>
    <?= icon('qr', 22) ?><b data-drop-label><?= !empty($edit['file_path']) ? 'Ganti PDF faktur (opsional)' : 'Pilih PDF faktur dari Coretax' ?></b><small>Nomor, tanggal, NPWP, DPP dan PPN terisi otomatis dari QR faktur</small>
  </label>
  <p class="fkscan" data-faktur-msg hidden></p>
  <div class="fgrid">
    <label class="f"><span>Nomor faktur</span><input name="number" required maxlength="40" inputmode="numeric" value="<?= e($v('number')) ?>" placeholder="mis. 04002600485265678" data-fk="number"></label>
    <label class="f"><span>Tanggal faktur</span><input type="date" name="fdate" required value="<?= e($v('fdate', date('Y-m-d'))) ?>" data-fk="fdate"></label>
    <label class="f"><span><?= $dir === 'in' ? 'Penjual (PKP)' : 'Pembeli' ?></span><input name="party_name" required maxlength="200" value="<?= e($v('party_name')) ?>" data-fk="party_name"></label>
    <label class="f"><span>NPWP <?= $dir === 'in' ? 'penjual' : 'pembeli' ?></span><input name="party_npwp" maxlength="30" inputmode="numeric" value="<?= e($v('party_npwp')) ?>" data-fk="party_npwp"></label>
    <label class="f"><span>DPP (Rp)</span><input name="dpp" inputmode="numeric" data-rupiah value="<?= e($money($v('dpp'))) ?>" data-fk="dpp"></label>
    <label class="f"><span>PPN (Rp)</span><input name="ppn" required inputmode="numeric" data-rupiah value="<?= e($money($v('ppn'))) ?>" data-fk="ppn"></label>
    <label class="f"><span>Masa pajak</span><input type="month" name="masa" value="<?= e($v('masa', date('Y-m'))) ?>" data-fk="masa"></label>
    <?php if ($dir === 'in'): ?>
      <label class="f"><span>Bon biaya yang terkait</span>
        <select name="expense_id" data-search>
          <option value="">— Belum ditautkan —</option>
          <?php foreach ($expOpts as $o): $sel = (int)$v('expense_id', $preExp) === (int)$o['id']; ?>
            <option value="<?= (int)$o['id'] ?>" <?= $sel ? 'selected' : '' ?> data-amount="<?= (float)$o['amount'] ?>" data-ppn="<?= $o['has_tax_invoice'] ? (float)$o['ppn_amount'] : 0 ?>" data-vendor="<?= e((string)$o['vendor']) ?>" data-linked="<?= $o['linked'] && !$sel ? 1 : 0 ?>" data-sub="<?= e(tgl($o['expense_date']) . ' · ' . ($o['project_name'] ?: 'Biaya kantor') . ($o['linked'] && !$sel ? ' · sudah ada faktur' : '')) ?>"><?= e(($o['vendor'] ?: $o['description'] ?: 'Biaya') . ' · ' . rupiah($o['amount'])) ?></option>
          <?php endforeach; ?>
        </select></label>
    <?php else: ?>
      <label class="f"><span>Invoice keluar yang terkait</span>
        <select name="invoice_out_id" data-search>
          <option value="">— Belum ditautkan —</option>
          <?php foreach ($invOutOpts as $o): ?><option value="<?= (int)$o['id'] ?>" <?= (int)$v('invoice_out_id', $preInvOut) === (int)$o['id'] ? 'selected' : '' ?> data-ppn="<?= (float)$o['ppn'] ?>" data-dpp="<?= (float)$o['dpp'] ?>" data-client="<?= e($o['client_name']) ?>" data-sub="<?= e($o['client_name'] . ' · PPN ' . rupiah($o['ppn'])) ?>"><?= e($o['number'] . ' · ' . rupiah($o['total'])) ?></option><?php endforeach; ?>
        </select></label>
    <?php endif; ?>
  </div>
  <?php if ($dir === 'in'): ?>
    <label class="f"><span>Invoice masuk yang terkait</span>
      <select name="invoice_in_id" data-search>
        <option value="">— Tidak ada —</option>
        <?php foreach ($invInOpts as $o): ?><option value="<?= (int)$o['id'] ?>" <?= (int)$v('invoice_in_id', $preInvIn) === (int)$o['id'] ? 'selected' : '' ?> data-ppn="<?= (float)$o['ppn_amount'] ?>" data-amount="<?= (float)$o['amount'] ?>" data-sub="<?= e(tgl($o['inv_date']) . ($o['number'] ? ' · ' . $o['number'] : '')) ?>"><?= e($o['vendor'] . ' · ' . rupiah($o['amount'])) ?></option><?php endforeach; ?>
      </select></label>
  <?php endif; ?>
  <label class="f"><span>Catatan</span><input name="note" maxlength="255" value="<?= e($v('note')) ?>" placeholder="opsional"></label>
  <label class="switch"><input type="checkbox" name="is_done" value="1" <?= $v('is_done') ? 'checked' : '' ?>><i></i><span><?= $dir === 'in' ? 'Sudah dikreditkan di SPT Masa PPN' : 'Sudah dilaporkan di SPT Masa PPN' ?></span></label>
  <?php if ($dir === 'in'): ?><p class="note">Bila ditautkan ke bon, PPN bon otomatis disamakan dengan PPN di faktur ini.</p><?php endif; ?>
  <div class="upbox__foot">
    <a class="btn btn--ghost btn--sm" href="<?= url($base) ?>">Batal</a>
    <button class="btn btn--primary btn--sm"><?= icon('check', 16) ?> <?= $edit ? 'Simpan perubahan' : 'Simpan faktur' ?></button>
  </div>
</form>

<?php if ($dir === 'in'):
  $vUrl = fn($l) => '?tab=fmasuk&amp;tahun=' . $year . ($pf !== '' ? '&amp;proyek=' . $pf : '') . ($l ? '&amp;lihat=' . $l : ''); ?>
<nav class="chipbar" aria-label="Tampilan faktur masukan">
  <a href="<?= $vUrl('') ?>" class="chip<?= !$lihat ? ' is-on' : '' ?>"<?= !$lihat ? ' aria-current="true"' : '' ?>>Sudah masuk <b><?= count($rows) ?></b></a>
  <a href="<?= $vUrl('tunggu') ?>" class="chip<?= $lihat === 'tunggu' ? ' is-on' : '' ?><?= $await ? ' chip--bad' : '' ?>"<?= $lihat === 'tunggu' ? ' aria-current="true"' : '' ?>>Menunggu faktur <b><?= count($await) ?></b></a>
  <a href="<?= $vUrl('cek') ?>" class="chip<?= $lihat === 'cek' ? ' is-on' : '' ?><?= $issues['n'] ? ' chip--bad' : '' ?>"<?= $lihat === 'cek' ? ' aria-current="true"' : '' ?>>Perlu dicek <b><?= $issues['n'] ?></b></a>
</nav>
<?php endif; ?>

<?php if ($lihat === 'cek'): ?>
<section class="card">
  <div class="card__head"><h3>Perlu dicek <span class="count"><?= $issues['n'] ?></span><?php if ($pfName): ?> <span class="muted">· <?= e($pfName) ?></span><?php endif; ?></h3></div>
  <?php if (!$issues['n']): ?>
    <div class="empty"><?= icon('check', 40) ?><p>Semua rapi. Tidak ada invoice yang lepas dari bonnya, faktur tanpa tautan, atau proyek yang berbeda.</p></div>
  <?php endif; ?>

  <?php if ($issues['nolink']): ?>
  <div class="ckgrp"><b>Invoice lunas belum tersambung ke bon</b><span>Faktur yang ditautkan ke invoice ini tidak akan sampai ke bon, jadi PPN masukannya tidak masuk perhitungan proyek. Sambungkan ke bon pembayarannya.</span></div>
  <ul class="xlist">
    <?php foreach ($issues['nolink'] as $r): $ts = strtotime($r['inv_date']); ?>
      <li class="xrow">
        <span class="xrow__date"><b><?= date('j', $ts) ?></b><small><?= $bulan[(int)date('n', $ts)] ?> <?= date('y', $ts) ?></small></span>
        <div class="xrow__main"><b><?= e($r['vendor']) ?><?= $r['number'] ? ' <span class="muted mono">' . e($r['number']) . '</span>' : '' ?></b><small><?= $r['project_name'] ? e($r['project_name']) : 'Biaya kantor' ?> · dibayar <?= tgl($r['paid_date']) ?></small></div>
        <div class="xrow__amt"><b><?= rupiah($r['amount']) ?></b></div>
        <a class="btn btn--line btn--sm" href="<?= url('invoice.php?tab=masuk&tahun=' . date('Y', $ts) . '&sambung=' . $r['id']) ?>#form-sambung"><?= icon('link', 15) ?> Sambungkan</a>
      </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>

  <?php if ($issues['proj']): ?>
  <div class="ckgrp"><b>Proyek di invoice dan di bon berbeda</b><span>PPN dan biaya terhitung di proyek bon, sedangkan invoicenya tampil di proyek lain. Pilih mana yang benar.</span></div>
  <ul class="xlist">
    <?php foreach ($issues['proj'] as $r): $ts = strtotime($r['inv_date']); ?>
      <li class="xrow">
        <span class="xrow__date"><b><?= date('j', $ts) ?></b><small><?= $bulan[(int)date('n', $ts)] ?> <?= date('y', $ts) ?></small></span>
        <div class="xrow__main"><b><?= e($r['vendor']) ?> · <?= rupiah($r['amount']) ?></b>
          <small>Invoice: <b><?= $r['inv_project'] ? e($r['inv_project']) : 'Biaya kantor' ?></b> · Bon: <b><?= $r['exp_project'] ? e($r['exp_project']) : 'Biaya kantor' ?></b></small></div>
        <details class="dd">
          <summary class="btn btn--line btn--sm">Samakan <?= icon('chevron-down', 14) ?></summary>
          <div class="dd__menu">
            <?php foreach (['inv' => 'Pakai proyek invoice (' . ($r['inv_project'] ?: 'Biaya kantor') . ')', 'exp' => 'Pakai proyek bon (' . ($r['exp_project'] ?: 'Biaya kantor') . ')'] as $side => $lbl): ?>
              <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="fix_project"><input type="hidden" name="side" value="<?= $side ?>"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="back" value="<?= e($base) ?>">
                <button class="dd__item"><?= icon('check', 16) ?> <?= e($lbl) ?></button></form>
            <?php endforeach; ?>
          </div>
        </details>
      </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>

  <?php if ($issues['orphan']): ?>
  <div class="ckgrp"><b>Faktur masukan belum ditautkan</b><span>Tetap terhitung di rekap PPN, tapi tidak masuk ke proyek mana pun. Tautkan ke bon atau invoicenya.</span></div>
  <ul class="xlist">
    <?php foreach ($issues['orphan'] as $r): $ts = strtotime($r['fdate']); ?>
      <li class="xrow">
        <span class="xrow__date"><b><?= date('j', $ts) ?></b><small><?= $bulan[(int)date('n', $ts)] ?> <?= date('y', $ts) ?></small></span>
        <div class="xrow__main"><b><?= e($r['party_name']) ?></b><small class="mono"><?= e($r['number']) ?> · masa <?= e(masa_label($r['masa'])) ?></small></div>
        <div class="xrow__amt"><b><?= rupiah($r['ppn']) ?></b><small><span class="muted">DPP <?= rupiah($r['dpp'], true) ?></span></small></div>
        <a class="btn btn--line btn--sm" href="<?= url('invoice.php?tab=fmasuk&tahun=' . substr($r['masa'], 0, 4) . '&edit=' . $r['id']) ?>#form-faktur"><?= icon('link', 15) ?> Tautkan</a>
      </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <?php if ($pf !== '' && $pf !== '0'): ?><p class="note">Faktur yang belum ditautkan tidak punya proyek, jadi hanya tampil saat filter "Semua proyek".</p><?php endif; ?>
</section>
<?php elseif ($lihat === 'tunggu'):
  $awPpn = array_sum(array_column($await, 'ppn'));
  $nMis = count(array_filter($await, fn($a) => $a['mismatch'])); ?>
<section class="card">
  <div class="card__head"><h3>Menunggu faktur dari vendor <span class="count"><?= count($await) ?></span><?php if ($pfName): ?> <span class="muted">· <?= e($pfName) ?></span><?php endif; ?></h3><b>±PPN <?= rupiah($awPpn) ?></b></div>
  <p class="note">Invoice masuk dan bon yang PPN-nya menyala tapi faktur pajaknya belum diinput (semua tahun). Hubungi vendornya untuk minta faktur atas NPWP CTU. Sampai faktur masuk, PPN di perhitungan proyek masih perkiraan.<?php if ($nMis): ?> <b><?= $nMis ?> pasangan PPN-nya berbeda</b> antara invoice dan bon. Samakan lewat menu ⋯.<?php endif; ?></p>
  <?php if (!$await): ?>
    <div class="empty"><?= icon('check', 40) ?><p>Tidak ada yang menunggu. Semua invoice dan bon ber-PPN<?= $pfName ? ' di ' . e($pfName) : '' ?> sudah punya faktur pajaknya.</p></div>
  <?php else: ?>
  <ul class="xlist">
    <?php foreach ($await as $a): $ts = strtotime($a['date']); ?>
      <li class="xrow">
        <span class="xrow__date"><b><?= date('j', $ts) ?></b><small><?= $bulan[(int)date('n', $ts)] ?> <?= date('y', $ts) ?></small></span>
        <div class="xrow__main">
          <b><?= e($a['vendor']) ?><?= $a['number'] ? ' <span class="muted mono">' . e($a['number']) . '</span>' : '' ?></b>
          <small><?= $a['kind'] === 'inv' ? 'Invoice masuk' . ($a['exp'] ? ' + bon' : '') : 'Bon biaya' ?> · <?= $a['project'] ? e($a['project']) : 'Biaya kantor' ?> · total <?= rupiah($a['amount']) ?></small>
          <?php if ($a['mismatch']): ?><small class="awmis"><?= icon('alert', 13) ?> PPN beda: invoice <?= rupiah($a['ppnInv']) ?> · bon <?= rupiah($a['ppnExp']) ?></small><?php endif; ?>
        </div>
        <div class="xrow__amt">
          <b><?= rupiah($a['ppn']) ?></b>
          <small><span class="tag <?= $a['days'] >= 30 ? 'tag--bad' : ($a['days'] >= 14 ? 'tag--warn' : 'tag--muted') ?>"><?= $a['days'] === 0 ? 'hari ini' : $a['days'] . ' hari' ?></span></small>
        </div>
        <details class="dd">
          <summary class="iconbtn" aria-label="Opsi"><?= icon('dots', 18) ?></summary>
          <div class="dd__menu">
            <a class="dd__item" href="<?= url('invoice.php?tab=fmasuk&tahun=' . date('Y') . '&baru=1' . ($a['inv'] ? '&invin=' . $a['inv'] : '') . ($a['exp'] ? '&bon=' . $a['exp'] : '')) ?>#form-faktur"><?= icon('qr', 16) ?> Input fakturnya</a>
            <?php if ($a['inv']): ?><a class="dd__item" href="<?= url('invoice.php?tab=masuk&tahun=' . date('Y', $ts) . '&edit=' . $a['inv']) ?>#form-invin"><?= icon('edit', 16) ?> Buka invoice</a><?php endif; ?>
            <?php if ($a['exp']): ?><a class="dd__item" href="<?= url('keuangan.php?edit=exp-' . $a['exp']) ?>"><?= icon('edit', 16) ?> Buka bon</a><?php endif; ?>
            <?php if ($a['mismatch']): foreach (['inv' => 'Pakai PPN invoice (' . rupiah($a['ppnInv']) . ')', 'exp' => 'Pakai PPN bon (' . rupiah((float)$a['ppnExp']) . ')'] as $side => $lbl): ?>
              <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="pair_fix"><input type="hidden" name="side" value="<?= $side ?>"><input type="hidden" name="inv" value="<?= (int)$a['inv'] ?>"><input type="hidden" name="back" value="<?= e($base) ?>">
                <button class="dd__item"><?= icon('check', 16) ?> <?= e($lbl) ?></button></form>
            <?php endforeach; endif; ?>
            <form method="post" data-confirm="Vendor tidak menerbitkan faktur untuk <?= e($a['vendor']) ?>?&#10;&#10;PPN di <?= $a['kind'] === 'inv' && $a['exp'] ? 'invoice dan bonnya' : ($a['kind'] === 'inv' ? 'invoice ini' : 'bon ini') ?> dimatikan, jadi seluruh nilai dihitung sebagai biaya tanpa PPN masukan.">
              <?= csrf_field() ?><input type="hidden" name="action" value="no_faktur"><input type="hidden" name="inv" value="<?= (int)$a['inv'] ?>"><input type="hidden" name="exp" value="<?= (int)$a['exp'] ?>"><input type="hidden" name="back" value="<?= e($base) ?>">
              <button class="dd__item dd__item--danger"><?= icon('x', 16) ?> Vendor tidak menerbitkan faktur</button>
            </form>
          </div>
        </details>
      </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>
<?php else: ?>
<section class="card">
  <div class="card__head"><h3>Faktur <?= $dir === 'in' ? 'masukan' : 'keluaran' ?> <?= $year ?> <span class="count"><?= count($rows) ?></span><?php if (!empty($pfName)): ?> <span class="muted">· <?= e($pfName) ?></span><?php endif; ?></h3><b>PPN <?= rupiah($tot['ppn']) ?></b></div>
  <?php if (!$rows): ?>
    <div class="empty"><?= icon('qr', 40) ?><p><?= $dir === 'in' ? 'Belum ada faktur masukan. Unggah PDF faktur dari vendor; isiannya terbaca otomatis dari QR.' : 'Belum ada faktur keluaran. Unggah PDF faktur yang CTU terbitkan di Coretax lalu tautkan ke invoicenya.' ?></p></div>
  <?php else:
    $byMasa = [];
    foreach ($rows as $r) $byMasa[$r['masa']][] = $r;
    foreach ($byMasa as $m => $list): ?>
    <div class="fkmasa"><b><?= e(masa_label($m)) ?></b><span><?= count($list) ?> faktur · PPN <?= rupiah(array_sum(array_column($list, 'ppn'))) ?></span></div>
    <ul class="xlist">
      <?php foreach ($list as $r): ?>
        <li class="xrow">
          <span class="xrow__date"><b><?= date('j', strtotime($r['fdate'])) ?></b><small><?= $bulan[(int)date('n', strtotime($r['fdate']))] ?></small></span>
          <div class="xrow__main">
            <b><?= e($r['party_name']) ?></b>
            <small><span class="mono"><?= e($r['number']) ?></span>
              <?php if ($dir === 'out' && $r['inv_out_no']): ?> · <a class="link" href="<?= url('invoice-lihat.php?id=' . $r['invoice_out_id']) ?>"><?= e($r['inv_out_no']) ?></a><?php endif; ?>
              <?php if ($dir === 'in' && $r['expense_id']): ?> · bon <?= e($r['exp_desc'] ?: '') ?> <?= rupiah($r['exp_amount']) ?><?php endif; ?>
              <?php if ($dir === 'in' && !$r['expense_id'] && $r['inv_in_vendor']): ?> · invoice <?= e($r['inv_in_vendor']) ?><?php endif; ?>
            </small>
          </div>
          <div class="xrow__amt">
            <b><?= rupiah($r['ppn']) ?></b>
            <small>
              <span class="muted">DPP <?= rupiah($r['dpp'], true) ?></span>
              <?php if ($r['is_done']): ?><span class="tag tag--good"><?= $dir === 'in' ? 'Dikreditkan' : 'Dilaporkan' ?></span><?php endif; ?>
              <?php if ($dir === 'in' && !$r['expense_id'] && !$r['invoice_in_id']): ?><span class="tag tag--warn" title="Belum ditautkan ke bon biaya">Tanpa bon</span><?php endif; ?>
              <?php if ($dir === 'out' && ($ns = fk_not_self((string)$r['number']))): ?><span class="tag tag--blue" title="Kode <?= e(fk_kode($r['number'])) ?>: <?= e(FK_KODE_LABEL[fk_kode($r['number'])] ?? '') ?>"><?= $ns === 'dipungut' ? 'Dipungut klien' : 'Tidak dipungut' ?></span><?php endif; ?>
              <?php if ($dir === 'out' && !$r['invoice_out_id']): ?><span class="tag tag--warn">Tanpa invoice</span><?php endif; ?>
            </small>
          </div>
          <details class="dd">
            <summary class="iconbtn" aria-label="Opsi faktur"><?= icon('dots', 18) ?></summary>
            <div class="dd__menu">
              <?php if ($r['file_path']): ?><a class="dd__item" href="<?= url('unduh.php?t=faktur&id=' . $r['id'] . '&lihat=1') ?>" target="_blank" rel="noopener"><?= icon('eye', 16) ?> Lihat PDF</a><?php endif; ?>
              <?php if ($r['doc_url']): ?><a class="dd__item" href="<?= e($r['doc_url']) ?>" target="_blank" rel="noopener noreferrer"><?= icon('link', 16) ?> Buka di Coretax</a><?php endif; ?>
              <a class="dd__item" href="<?= url($base . '&edit=' . $r['id']) ?>#form-faktur"><?= icon('edit', 16) ?> Ubah / tautkan</a>
              <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="toggle_faktur"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="back" value="<?= e($base) ?>">
                <button class="dd__item"><?= icon('check', 16) ?> <?= $r['is_done'] ? 'Tandai belum ' . ($dir === 'in' ? 'dikreditkan' : 'dilaporkan') : 'Tandai sudah ' . ($dir === 'in' ? 'dikreditkan' : 'dilaporkan') ?></button></form>
              <form method="post" data-confirm="Hapus faktur <?= e($r['number']) ?>?">
                <?= csrf_field() ?><input type="hidden" name="action" value="del_faktur"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="back" value="<?= e($base) ?>">
                <button class="dd__item dd__item--danger"><?= icon('trash', 16) ?> Hapus</button>
              </form>
            </div>
          </details>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endforeach; endif; ?>
</section>
<?php endif; ?>

<?php
/* ======================================================= REKAP PPN */
elseif ($tab === 'rekap'):
    $per = [];
    for ($m = 1; $m <= 12; $m++) $per[sprintf('%d-%02d', $year, $m)] = ['out' => 0.0, 'wapu' => 0.0, 'in' => 0.0, 'nout' => 0, 'nin' => 0, 'pending' => 0];
    foreach (q_all("SELECT direction, masa, number, ppn, is_done FROM tax_invoices WHERE LEFT(masa,4) = ?", [(string)$year]) as $r) {
        if (!isset($per[$r['masa']])) continue;
        $x = &$per[$r['masa']];
        $x[$r['direction']] += (float)$r['ppn'];
        $x['n' . $r['direction']]++;
        if (!$r['is_done']) $x['pending']++;
        // PPN keluaran yang dipungut klien (kode 02/03) atau tidak dipungut (07/08) tidak disetor CTU
        if ($r['direction'] === 'out' && fk_not_self((string)$r['number'])) $x['wapu'] += (float)$r['ppn'];
        unset($x);
    }
    $sumOut = array_sum(array_column($per, 'out'));
    $sumWapu = array_sum(array_column($per, 'wapu'));
    $sumIn = array_sum(array_column($per, 'in'));
    $sumNet = $sumOut - $sumWapu - $sumIn;
    // Kode faktur tidak cocok dengan pembayaran: klien memungut PPN tapi faktur bukan 02/03, atau sebaliknya
    $kodeIssues = [];
    foreach (q_all("SELECT t.id, t.number, t.masa, t.invoice_out_id, i.number inv_no, (SELECT COALESCE(SUM(p.ppn_wapu),0) FROM invoice_out_payments p WHERE p.invoice_id = i.id) wapu_paid,
                           (SELECT COUNT(*) FROM invoice_out_payments p WHERE p.invoice_id = i.id) npay
                    FROM tax_invoices t JOIN invoices_out i ON i.id = t.invoice_out_id WHERE t.direction = 'out' AND LEFT(t.masa,4) = ?", [(string)$year]) as $r) {
        $isW = fk_not_self((string)$r['number']) === 'dipungut';
        if ((float)$r['wapu_paid'] > 0 && !$isW) $kodeIssues[] = $r + ['why' => 'kode'];
        elseif ($isW && (int)$r['npay'] > 0 && (float)$r['wapu_paid'] <= 0) $kodeIssues[] = $r + ['why' => 'bayar'];
    }
    // Pemeriksaan kelengkapan
    $invNoFk = q_all("SELECT i.id, i.number, i.client_name, i.ppn FROM invoices_out i WHERE i.inv_year = ? AND i.status <> 'batal' AND i.ppn > 0
                      AND NOT EXISTS (SELECT 1 FROM tax_invoices t WHERE t.direction = 'out' AND t.invoice_out_id = i.id) ORDER BY i.seq", [$year]);
    $bonNoFk = q_one("SELECT COUNT(*) n, COALESCE(SUM(e.ppn_amount),0) s FROM expenses e WHERE YEAR(e.expense_date) = ? AND e.has_tax_invoice = 1
                      AND NOT EXISTS (SELECT 1 FROM tax_invoices t WHERE t.direction = 'in' AND t.expense_id = e.id)", [$year]);
    $nowMasa = date('Y-m');
?>
<section class="kpis kpis--3">
  <div class="kpi"><span class="kpi__ic" style="--c:#14222D"><?= icon('arrow-up', 20) ?></span><div><small>PPN keluaran <?= $year ?></small><b><?= rupiah($sumOut, true) ?></b><?php if ($sumWapu > 0): ?><small class="kpi__sub">dipungut klien <?= rupiah($sumWapu, true) ?></small><?php endif; ?></div></div>
  <div class="kpi"><span class="kpi__ic" style="--c:#1A64A8"><?= icon('arrow-down', 20) ?></span><div><small>PPN masukan <?= $year ?></small><b><?= rupiah($sumIn, true) ?></b></div></div>
  <div class="kpi"><span class="kpi__ic" style="--c:<?= $sumNet > 0 ? '#B4530A' : '#1A64A8' ?>"><?= icon('coins', 20) ?></span><div><small><?= $sumNet > 0 ? 'Kurang bayar setahun' : 'Lebih bayar setahun' ?></small><b><?= rupiah(abs($sumNet), true) ?></b></div></div>
</section>

<?php if ($invNoFk || (int)$bonNoFk['n'] > 0 || $kodeIssues): ?>
<section class="card fkcheck">
  <h3 class="card__title"><?= icon('alert', 18) ?> Perlu dilengkapi</h3>
  <ul>
    <?php if ($invNoFk): ?><li><b><?= count($invNoFk) ?> invoice keluar ber-PPN belum ada faktur keluarannya</b> (PPN <?= rupiah(array_sum(array_column($invNoFk, 'ppn'))) ?>):
      <?php foreach (array_slice($invNoFk, 0, 6) as $i => $r): ?><?= $i ? ', ' : ' ' ?><a class="link" href="<?= url('invoice-lihat.php?id=' . $r['id']) ?>"><?= e($r['number']) ?></a><?php endforeach; ?><?= count($invNoFk) > 6 ? ', …' : '' ?></li><?php endif; ?>
    <?php foreach ($kodeIssues as $r): ?><li>
      <?php if ($r['why'] === 'kode'): ?><b>Faktur <span class="mono"><?= e($r['number']) ?></span> berkode <?= e(fk_kode($r['number'])) ?></b>, padahal di invoice <a class="link" href="<?= url('invoice-lihat.php?id=' . $r['invoice_out_id']) ?>"><?= e($r['inv_no']) ?></a> PPN-nya dicatat dipungut klien. Faktur untuk pemungut seharusnya berkode 02 (instansi pemerintah) atau 03 (BUMN dll.), jadi mungkin perlu faktur pengganti. Sampai itu dibetulkan, rekap menghitungnya sebagai PPN yang disetor sendiri.
      <?php else: ?><b>Faktur <span class="mono"><?= e($r['number']) ?></span> berkode <?= e(fk_kode($r['number'])) ?> (dipungut klien)</b>, tapi di pembayaran invoice <a class="link" href="<?= url('invoice-lihat.php?id=' . $r['invoice_out_id']) ?>#bayar"><?= e($r['inv_no']) ?></a> PPN dipungutnya belum diisi. Isi lewat "Tambah potongan klien" supaya invoice tidak tampil kurang bayar.<?php endif; ?>
    </li><?php endforeach; ?>
    <?php if ((int)$bonNoFk['n'] > 0): ?><li><b><?= (int)$bonNoFk['n'] ?> bon bertanda Faktur belum diunggah faktur masukannya</b> (PPN ±<?= rupiah($bonNoFk['s']) ?>). Tanpa faktur, PPN ini tidak bisa dikreditkan. <a class="link" href="<?= url('invoice.php?tab=fmasuk&tahun=' . $year . '&baru=1') ?>#form-faktur">Unggah faktur</a></li><?php endif; ?>
  </ul>
</section>
<?php endif; ?>

<section class="card">
  <div class="card__head"><h3>PPN per masa <?= $year ?></h3><small class="muted">Dari faktur yang tercatat · cocokkan dengan Coretax sebelum lapor</small></div>
  <div class="tablewrap">
    <table class="table rekap">
      <thead><tr><th>Masa</th><th class="num">PPN keluaran</th><th class="num">PPN masukan</th><th class="num">Selisih (disetor CTU)</th><th>Catatan</th></tr></thead>
      <tbody>
        <?php foreach ($per as $m => $r): $diff = $r['out'] - $r['wapu'] - $r['in']; $empty = !$r['nout'] && !$r['nin']; ?>
          <tr class="<?= $empty ? 'is-dim' : '' ?>">
            <td><b><?= e(masa_label($m)) ?></b><?= $m === $nowMasa ? ' <span class="tag tag--blue">berjalan</span>' : '' ?></td>
            <td class="num"><?= $r['nout'] ? rupiah($r['out']) . '<br><small class="muted">' . $r['nout'] . ' faktur</small>' . ($r['wapu'] > 0 ? '<br><small class="rekap__wapu">− dipungut klien ' . rupiah($r['wapu']) . '</small>' : '') : '–' ?></td>
            <td class="num"><?= $r['nin'] ? rupiah($r['in']) . '<br><small class="muted">' . $r['nin'] . ' faktur</small>' : '–' ?></td>
            <td class="num"><?php if ($empty): ?>–<?php elseif (abs($diff) < 1): ?><b class="pos">✓ Nihil</b><?php else: ?><b class="<?= $diff > 0 ? 'neg' : 'pos' ?>"><?= $diff > 0 ? '⚠ Kurang bayar ' : '✓ Lebih bayar ' ?><?= rupiah(abs($diff)) ?></b><?php endif; ?></td>
            <td><?php if ($r['pending']): ?><span class="tag tag--warn"><?= $r['pending'] ?> belum dilaporkan/dikreditkan</span><?php elseif (!$empty): ?><span class="tag tag--good">Semua ditandai selesai</span><?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
      <tfoot><tr><td>Total</td><td class="num"><?= rupiah($sumOut) ?><?= $sumWapu > 0 ? '<br><small class="rekap__wapu">− dipungut klien ' . rupiah($sumWapu) . '</small>' : '' ?></td><td class="num"><?= rupiah($sumIn) ?></td><td class="num"><?= $sumNet < 0 ? '− ' : '' ?><?= rupiah(abs($sumNet)) ?></td><td></td></tr></tfoot>
    </table>
  </div>
  <p class="note">PPN keluaran dari faktur berkode 02/03 sudah dipungut dan disetor klien (instansi pemerintah/BUMN), dan kode 07/08 tidak dipungut, jadi keduanya tidak ikut disetor CTU, tapi fakturnya tetap dilaporkan di SPT Masa. Kode faktur dibaca dari 2 digit pertama nomornya. Kurang bayar = PPN keluaran yang disetor sendiri lebih besar dari masukan, selisihnya disetor. Lebih bayar bisa dikompensasikan ke masa berikutnya. Faktur masukan boleh dikreditkan di masa yang berbeda dengan tanggal faktur (maks. 3 masa), atur lewat isian Masa pajak.</p>
</section>

<?php
/* ======================================================= PENGATURAN */
elseif ($tab === 'atur' && $admin):
    $banks = $cfg['banks'];
    while (count($banks) < 3) $banks[] = ['bank' => '', 'no' => '', 'name' => 'PT Candaka Tiga Utama'];
?>
<form method="post" class="form card upbox--card" id="form-cfg">
  <?= csrf_field() ?><input type="hidden" name="action" value="save_cfg">
  <h3 class="card__title">Rekening pembayaran</h3>
  <p class="note">Rekening yang bisa dipilih di setiap invoice.</p>
  <?php foreach ($banks as $b): ?>
    <div class="fgrid fgrid--3">
      <label class="f"><span>Bank</span><input name="bank[]" maxlength="40" value="<?= e($b['bank']) ?>" placeholder="mis. BRI"></label>
      <label class="f"><span>Nomor rekening</span><input name="bank_no[]" maxlength="40" value="<?= e($b['no']) ?>"></label>
      <label class="f"><span>Atas nama</span><input name="bank_name[]" maxlength="100" value="<?= e($b['name']) ?>"></label>
    </div>
  <?php endforeach; ?>
  <h3 class="card__title">Penanda tangan & identitas</h3>
  <div class="fgrid">
    <label class="f"><span>Nama penanda tangan</span><input name="signer_name" maxlength="150" value="<?= e($cfg['signer_name']) ?>"></label>
    <label class="f"><span>Jabatan</span><input name="signer_title" maxlength="100" value="<?= e($cfg['signer_title']) ?>"></label>
    <label class="f"><span>NPWP CTU</span><input name="npwp" maxlength="30" inputmode="numeric" value="<?= e($cfg['npwp']) ?>"></label>
    <label class="f"><span>Kota (untuk tanggal tanda tangan)</span><input name="city" maxlength="60" value="<?= e($cfg['city']) ?>"></label>
    <label class="f"><span>Telepon</span><input name="phone" maxlength="60" value="<?= e($cfg['phone']) ?>"></label>
    <label class="f"><span>Email</span><input name="email" maxlength="120" value="<?= e($cfg['email']) ?>"></label>
  </div>
  <label class="f"><span>Alamat</span><textarea name="address" rows="2" maxlength="300"><?= e($cfg['address']) ?></textarea></label>
  <label class="f"><span>Catatan bawaan di invoice</span><textarea name="note" rows="2" maxlength="500" placeholder="opsional, mis. Pembayaran dianggap sah setelah dana diterima."><?= e($cfg['note']) ?></textarea></label>
  <p class="note">NPWP CTU dipakai untuk mengenali faktur masukan/keluaran secara otomatis saat PDF faktur diunggah.</p>
  <div class="upbox__foot"><span></span><button class="btn btn--primary btn--sm"><?= icon('check', 16) ?> Simpan pengaturan</button></div>
</form>
<?php endif; ?>

<?php if ($tab === 'fmasuk' || $tab === 'fkeluar'): ?>
<script src="<?= asset('js/vendor/jsqr.js') ?>" defer></script>
<script type="module" src="<?= asset('js/faktur.js') ?>"></script>
<?php endif; ?>
<?php require APP_ROOT . '/views/app_footer.php'; ?>
