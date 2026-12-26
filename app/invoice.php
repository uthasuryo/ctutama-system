<?php
declare(strict_types=1);

/* =============================================================
   Invoice & faktur pajak
   - invoices_out (+items, +payments): invoice keluar dibuat dari template
   - invoices_in : tagihan vendor; saat dibayar bisa dicatat sebagai biaya
   - tax_invoices: faktur pajak masukan (in) / keluaran (out)
   PPN mengikuti Coretax: DPP nilai lain = 11/12 x harga jual, PPN = 12% x DPP
   (setara 11% dari harga jual). Pembulatan per langkah seperti di faktur.
   ============================================================= */

/** Halaman invoice & faktur (admin + staf keuangan). */
const INVOICE_PAGES = ['invoice.php', 'invoice-form.php', 'invoice-lihat.php', 'kuitansi-form.php', 'kuitansi-lihat.php'];

/** Nomor kuitansi berikutnya: urut per tahun, format 001/KWT/CTU/XII/2026. */
function rc_next_number(string $date): array
{
    $y = (int)substr($date, 0, 4);
    $seq = (int)q_val('SELECT COALESCE(MAX(seq),0) FROM receipts WHERE rc_year = ?', [$y]) + 1;
    return [$seq, sprintf('%03d/KWT/CTU/%s/%d', $seq, roman_month((int)substr($date, 5, 2)), $y)];
}

/** Tanggal panjang Indonesia: 24 Desember 2026. */
function tgl_panjang(string $d): string
{
    $b = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    $t = strtotime($d);
    return (int)date('j', $t) . ' ' . $b[(int)date('n', $t)] . ' ' . date('Y', $t);
}

/** Pengaturan invoice dengan nilai bawaan. */
function inv_cfg(): array
{
    $def = [
        'banks' => [
            ['key' => 'bri', 'bank' => 'BRI', 'no' => '0407 0108 8799 564', 'name' => 'PT Candaka Tiga Utama'],
            ['key' => 'bni', 'bank' => 'BNI', 'no' => '8886969115', 'name' => 'PT Candaka Tiga Utama'],
        ],
        'signer_name'  => 'Rahmat Suryoputro',
        'signer_title' => 'Direktur',
        'npwp'         => '1000000005797540',
        'address'      => "Jalan Mengger Tengah No 31, Mengger, Bandung Kidul\nKota Bandung, Jawa Barat 40267",
        'phone'        => '(+62) 813-8910-6969',
        'email'        => 'manajemen@ctutama.com',
        'city'         => 'Bandung',
        'note'         => '',
    ];
    $cfg = (array)setting('invoice_cfg', []);
    $out = array_merge($def, array_intersect_key($cfg, $def));
    $out['banks'] = array_values(array_filter((array)$out['banks'], fn($b) => is_array($b) && trim((string)($b['no'] ?? '')) !== ''));
    return $out;
}

function inv_bank(?string $key): ?array
{
    foreach (inv_cfg()['banks'] as $b) if (($b['key'] ?? '') === $key) return $b;
    return null;
}

/** NPWP hanya angka (untuk membandingkan). */
function npwp_digits(?string $v): string
{
    return preg_replace('/\D+/', '', (string)$v);
}

function roman_month(int $m): string
{
    return ['', 'I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'][$m] ?? '';
}

/** Nomor invoice berikutnya: urut per tahun, format 001/INV/CTU/XII/2026. */
function inv_next_number(string $date): array
{
    $y = (int)substr($date, 0, 4);
    $m = (int)substr($date, 5, 2);
    $seq = (int)q_val('SELECT COALESCE(MAX(seq),0) FROM invoices_out WHERE inv_year = ?', [$y]) + 1;
    return [$seq, inv_format_number($seq, $m, $y)];
}

function inv_format_number(int $seq, int $m, int $y): string
{
    return sprintf('%03d/INV/CTU/%s/%d', $seq, roman_month($m), $y);
}

/**
 * Hitung total invoice.
 * @param array $items [['qty'=>, 'price'=>], ...]
 */
function inv_calc(array $items, float $discount, string $taxMode): array
{
    $sub = 0.0;
    foreach ($items as $it) $sub += round((float)$it['qty'] * (float)$it['price']);
    $discount = max(0.0, min($discount, $sub));
    $base = $sub - $discount;
    if ($taxMode === 'ppn') {
        $dpp = round($base * 11 / 12);
        $ppn = round($dpp * 0.12);
    } else {
        $dpp = $base;
        $ppn = 0.0;
    }
    return ['subtotal' => $sub, 'discount' => $discount, 'base' => $base, 'dpp' => $dpp, 'ppn' => $ppn, 'total' => $base + $ppn];
}

/** Jumlah diterima + PPh dipotong untuk sekumpulan invoice. */
function inv_paid_map(array $ids): array
{
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (!$ids) return [];
    $rows = q_all('SELECT invoice_id, SUM(amount) a, SUM(pph) p, SUM(ppn_wapu) w, SUM(fee) f, MAX(pay_date) last FROM invoice_out_payments
                   WHERE invoice_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') GROUP BY invoice_id', $ids);
    $out = [];
    foreach ($rows as $r) $out[(int)$r['invoice_id']] = ['amount' => (float)$r['a'], 'pph' => (float)$r['p'], 'ppn' => (float)$r['w'], 'fee' => (float)$r['f'], 'last' => $r['last']];
    return $out;
}

/** Nilai yang dihitung sebagai pelunasan: uang diterima + PPh dipotong + PPN dipungut klien + potongan lain. */
function inv_settled(array $p): float
{
    return (float)($p['amount'] ?? 0) + (float)($p['pph'] ?? 0) + (float)($p['ppn'] ?? $p['ppn_wapu'] ?? 0) + (float)($p['fee'] ?? 0);
}

/**
 * Status invoice keluar.
 * @return array{0:string,1:string,2:string} [kode, label, kelas tag]
 */
function inv_state(array $inv, array $paid = []): array
{
    if ($inv['status'] === 'batal') return ['batal', 'Batal', 'tag'];
    $got = inv_settled($paid);
    if ($got >= (float)$inv['total'] - 1) return ['lunas', 'Lunas', 'tag tag--good'];
    $late = $inv['due_date'] && $inv['due_date'] < date('Y-m-d');
    if ($got > 0) return [$late ? 'lewat' : 'sebagian', $late ? 'Sebagian · lewat tempo' : 'Dibayar sebagian', $late ? 'tag tag--bad' : 'tag tag--blue'];
    return [$late ? 'lewat' : 'belum', $late ? 'Lewat jatuh tempo' : 'Belum dibayar', $late ? 'tag tag--bad' : 'tag tag--warn'];
}

/** Status invoice masuk. */
function invin_state(array $r): array
{
    if ($r['paid_date']) return ['lunas', 'Lunas', 'tag tag--good'];
    if ($r['due_date'] && $r['due_date'] < date('Y-m-d')) return ['lewat', 'Lewat jatuh tempo', 'tag tag--bad'];
    return ['belum', 'Belum dibayar', 'tag tag--warn'];
}

/** Angka ke kata (Indonesia), untuk baris "Terbilang". */
function terbilang(float $n): string
{
    $n = (int)round(abs($n));
    $w = ['', 'satu', 'dua', 'tiga', 'empat', 'lima', 'enam', 'tujuh', 'delapan', 'sembilan', 'sepuluh', 'sebelas'];
    $f = function (int $x) use (&$f, $w): string {
        if ($x < 12) return $w[$x];
        if ($x < 20) return $f($x - 10) . ' belas';
        if ($x < 100) return $f(intdiv($x, 10)) . ' puluh' . ($x % 10 ? ' ' . $f($x % 10) : '');
        if ($x < 200) return 'seratus' . ($x - 100 ? ' ' . $f($x - 100) : '');
        if ($x < 1000) return $f(intdiv($x, 100)) . ' ratus' . ($x % 100 ? ' ' . $f($x % 100) : '');
        if ($x < 2000) return 'seribu' . ($x - 1000 ? ' ' . $f($x - 1000) : '');
        if ($x < 1000000) return $f(intdiv($x, 1000)) . ' ribu' . ($x % 1000 ? ' ' . $f($x % 1000) : '');
        if ($x < 1000000000) return $f(intdiv($x, 1000000)) . ' juta' . ($x % 1000000 ? ' ' . $f($x % 1000000) : '');
        if ($x < 1000000000000) return $f(intdiv($x, 1000000000)) . ' miliar' . ($x % 1000000000 ? ' ' . $f($x % 1000000000) : '');
        return $f(intdiv($x, 1000000000000)) . ' triliun' . ($x % 1000000000000 ? ' ' . $f($x % 1000000000000) : '');
    };
    $s = $n === 0 ? 'nol' : trim(preg_replace('/\s+/', ' ', $f($n)));
    return ucfirst($s) . ' rupiah';
}

/** Format angka faktur "62.053.108,00" → float. */
function parse_id_number(?string $v): ?float
{
    $v = trim((string)$v);
    if ($v === '') return null;
    if (preg_match('/^-?[\d.]+(,\d+)?$/', $v)) return (float)str_replace(['.', ','], ['', '.'], $v);
    return parse_rupiah($v);
}

/** Masa pajak dari tanggal (YYYY-MM). */
function masa_of(string $date): string
{
    return substr($date, 0, 7);
}

function masa_label(string $masa): string
{
    $b = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    return ($b[(int)substr($masa, 5, 2)] ?? '') . ' ' . substr($masa, 0, 4);
}

/** Samakan PPN bon dengan total faktur masukan yang ditautkan ke bon itu. */
function sync_expense_faktur(?int $expenseId): void
{
    if (!$expenseId) return;
    $r = q_one("SELECT COUNT(*) n, COALESCE(SUM(ppn),0) s FROM tax_invoices WHERE direction = 'in' AND expense_id = ?", [$expenseId]);
    if ((int)$r['n'] > 0) q('UPDATE expenses SET has_tax_invoice = 1, ppn_amount = LEAST(amount, ?) WHERE id = ?', [(float)$r['s'], $expenseId]);
}

/** Simpan file dokumen (invoice/faktur). */
function store_fin_doc(?array $file, string $sub): array
{
    if (!$file) return [null, null];
    [$f, $err] = store_upload($file, config('storage_path'), $sub . '/' . date('Y'), EXPENSE_FILE_TYPES);
    if ($f && !$err && str_starts_with((string)$f['mime'], 'image/')) optimize_stored_upload($f, 'bon');
    return [$f, $err];
}

/* =============================================================
   Pasangan invoice masuk ↔ bon: PPN satu suara.
   - Ada faktur masukan (menaut ke salah satunya) → PPN keduanya mengikuti faktur, terkunci.
   - Belum ada faktur → bila toggle/PPN diubah di satu sisi, sisi lain ikut.
     Angka PPN disalin bila nominal sama; bila beda, dihitung 11/111 dari nominal sendiri.
   ============================================================= */

/** Jumlah PPN faktur masukan untuk pasangan bon/invoice; null bila belum ada faktur. */
function pair_faktur_ppn(?int $expenseId, ?int $invId): ?float
{
    if (!$expenseId && !$invId) return null;
    $r = q_one("SELECT COUNT(*) n, COALESCE(SUM(ppn),0) s FROM tax_invoices WHERE direction = 'in' AND (expense_id = ? OR invoice_in_id = ?)", [$expenseId ?: 0, $invId ?: 0]);
    return (int)$r['n'] > 0 ? (float)$r['s'] : null;
}

/** Label singkat sebuah invoice masuk / bon untuk pesan. */
function pair_label_inv(array $i): string { return 'invoice ' . $i['vendor'] . ($i['number'] ? ' ' . $i['number'] : ''); }
function pair_label_exp(array $e): string { return 'bon ' . ($e['vendor'] ?: ($e['description'] ?: 'biaya')) . ' ' . date('d/m', strtotime((string)$e['expense_date'])); }

/** Info pasangan untuk formulir bon: ['label' => ..., 'faktur' => ?float] atau null. */
function pair_info_for_expense(?array $e): ?array
{
    if (!$e || empty($e['id'])) return null;
    $inv = q_one('SELECT * FROM invoices_in WHERE expense_id = ? LIMIT 1', [$e['id']]);
    $fk = pair_faktur_ppn((int)$e['id'], $inv ? (int)$inv['id'] : null);
    if (!$inv && $fk === null) return null;
    return ['label' => $inv ? pair_label_inv($inv) : null, 'faktur' => $fk];
}

/** Info pasangan untuk formulir invoice masuk. */
function pair_info_for_invin(?array $i): ?array
{
    if (!$i || empty($i['id'])) return null;
    $e = $i['expense_id'] ? q_one('SELECT * FROM expenses WHERE id = ?', [$i['expense_id']]) : null;
    $fk = pair_faktur_ppn($e ? (int)$e['id'] : null, (int)$i['id']);
    if (!$e && $fk === null) return null;
    return ['label' => $e ? pair_label_exp($e) : null, 'faktur' => $fk];
}

/** Terapkan faktur ke pasangan (dipanggil saat ada faktur). */
function pair_apply_faktur(?int $expenseId, ?int $invId, float $fk): void
{
    if ($expenseId) q('UPDATE expenses SET has_tax_invoice = 1, ppn_amount = LEAST(amount, ?) WHERE id = ?', [$fk, $expenseId]);
    if ($invId) q('UPDATE invoices_in SET ppn_amount = LEAST(amount, ?) WHERE id = ?', [$fk, $invId]);
}

/**
 * Setelah bon diubah. $before = baris sebelum disimpan (null = bon baru).
 * @return ?string pesan untuk pengguna
 */
function pair_sync_from_expense(int $eid, ?array $before): ?string
{
    $e = q_one('SELECT * FROM expenses WHERE id = ?', [$eid]);
    if (!$e) return null;
    $inv = q_one('SELECT * FROM invoices_in WHERE expense_id = ? LIMIT 1', [$eid]);
    $fk = pair_faktur_ppn($eid, $inv ? (int)$inv['id'] : null);
    if ($fk !== null) {
        $want = min($fk, (float)$e['amount']);
        $changed = !$e['has_tax_invoice'] || abs((float)$e['ppn_amount'] - $want) >= 1;
        pair_apply_faktur($eid, $inv ? (int)$inv['id'] : null, $fk);
        return $changed ? 'PPN bon tetap mengikuti faktur pajaknya (' . rupiah($fk) . '). Untuk mengubahnya, lepaskan atau hapus fakturnya dulu.' : null;
    }
    if (!$inv || !$before) return null;
    $on = (bool)$e['has_tax_invoice'];
    $wasOn = (bool)$before['has_tax_invoice'];
    $ppnNow = $on ? (float)$e['ppn_amount'] : 0.0;
    $ppnWas = $wasOn ? (float)$before['ppn_amount'] : 0.0;
    if ($on === $wasOn && abs($ppnNow - $ppnWas) < 1) return null; // bagian PPN tidak diubah
    $new = !$on ? 0.0 : (abs((float)$inv['amount'] - (float)$e['amount']) < 1 ? $ppnNow : ppn_included((float)$inv['amount']));
    if (abs((float)$inv['ppn_amount'] - $new) < 1) return null;
    q('UPDATE invoices_in SET ppn_amount = ? WHERE id = ?', [$new, $inv['id']]);
    return 'PPN di ' . pair_label_inv($inv) . ' ikut ' . ($on ? 'disamakan: ' . rupiah($new) : 'dimatikan') . '.';
}

/** Setelah invoice masuk diubah. */
function pair_sync_from_invin(int $iid, ?array $before): ?string
{
    $i = q_one('SELECT * FROM invoices_in WHERE id = ?', [$iid]);
    if (!$i || !$i['expense_id']) return null;
    $e = q_one('SELECT * FROM expenses WHERE id = ?', [$i['expense_id']]);
    if (!$e) return null;
    $fk = pair_faktur_ppn((int)$e['id'], $iid);
    if ($fk !== null) { pair_apply_faktur((int)$e['id'], $iid, $fk); return null; }
    if (!$before || abs((float)$before['ppn_amount'] - (float)$i['ppn_amount']) < 1) return null;
    $on = (float)$i['ppn_amount'] > 0;
    $new = !$on ? 0.0 : (abs((float)$e['amount'] - (float)$i['amount']) < 1 ? (float)$i['ppn_amount'] : ppn_included((float)$e['amount']));
    if ((bool)$e['has_tax_invoice'] === $on && abs((float)$e['ppn_amount'] - $new) < 1) return null;
    q('UPDATE expenses SET has_tax_invoice = ?, ppn_amount = ? WHERE id = ?', [$on ? 1 : 0, $new, $e['id']]);
    return 'PPN di ' . pair_label_exp($e) . ' ikut ' . ($on ? 'disamakan: ' . rupiah($new) : 'dimatikan') . '.';
}

/** PPN efektif sebuah bon / invoice (0 bila tidak ber-PPN). */
function pair_ppn_exp(array $e): float { return $e['has_tax_invoice'] ? (float)$e['ppn_amount'] : 0.0; }

/**
 * Daftar yang menunggu faktur masukan: invoice masuk & bon ber-PPN tanpa faktur.
 * Pasangan invoice+bon dihitung satu baris. Juga pasangan yang PPN-nya beda (salah satu menyala).
 * @return array<int,array> baris: kind(inv|exp), inv, exp, vendor, date, amount, ppn, ppnInv, ppnExp, mismatch, project_id, days
 */
function awaiting_faktur(string $pf = ''): array
{
    $pw = ''; $pp = [];
    if ($pf === '0') $pw = ' AND x.project_id IS NULL';
    elseif ($pf !== '') { $pw = ' AND x.project_id = ?'; $pp = [(int)$pf]; }
    $out = [];
    // 1) Invoice masuk tanpa faktur (berpasangan dengan bon atau tidak)
    $invs = q_all("SELECT x.*, e.id e_id, e.expense_date e_date, e.amount e_amount, e.has_tax_invoice e_has, e.ppn_amount e_ppn, e.vendor e_vendor, e.description e_desc, pr.name project_name
        FROM invoices_in x LEFT JOIN expenses e ON e.id = x.expense_id LEFT JOIN projects pr ON pr.id = x.project_id
        WHERE NOT EXISTS (SELECT 1 FROM tax_invoices t WHERE t.direction = 'in' AND (t.invoice_in_id = x.id OR (x.expense_id IS NOT NULL AND t.expense_id = x.expense_id)))
          AND (x.ppn_amount > 0 OR (e.id IS NOT NULL AND e.has_tax_invoice = 1 AND e.ppn_amount > 0))$pw
        ORDER BY x.inv_date", $pp);
    foreach ($invs as $r) {
        $pi = (float)$r['ppn_amount'];
        $pe = $r['e_id'] ? ($r['e_has'] ? (float)$r['e_ppn'] : 0.0) : null;
        $out[] = [
            'kind' => 'inv', 'inv' => (int)$r['id'], 'exp' => $r['e_id'] ? (int)$r['e_id'] : null,
            'vendor' => $r['vendor'], 'number' => $r['number'], 'desc' => $r['description'], 'date' => $r['inv_date'],
            'amount' => (float)$r['amount'], 'ppn' => max($pi, (float)$pe),
            'ppnInv' => $pi, 'ppnExp' => $pe,
            // Beda = satu menyala & satu mati, atau nominal sama tapi PPN-nya tidak sama
            'mismatch' => $pe !== null && (($pi > 0) !== ($pe > 0) || (abs((float)$r['amount'] - (float)$r['e_amount']) < 1 && abs($pi - $pe) >= 1)),
            'project_id' => $r['project_id'], 'project' => $r['project_name'],
        ];
    }
    // 2) Bon ber-PPN tanpa faktur dan tanpa invoice masuk
    $exps = q_all("SELECT x.*, pr.name project_name FROM expenses x LEFT JOIN projects pr ON pr.id = x.project_id
        WHERE x.has_tax_invoice = 1 AND x.ppn_amount > 0
          AND NOT EXISTS (SELECT 1 FROM invoices_in i WHERE i.expense_id = x.id)
          AND NOT EXISTS (SELECT 1 FROM tax_invoices t WHERE t.direction = 'in' AND t.expense_id = x.id)$pw
        ORDER BY x.expense_date", $pp);
    foreach ($exps as $r) {
        $out[] = [
            'kind' => 'exp', 'inv' => null, 'exp' => (int)$r['id'],
            'vendor' => $r['vendor'] ?: ($r['description'] ?: 'Bon'), 'number' => null, 'desc' => $r['description'], 'date' => $r['expense_date'],
            'amount' => (float)$r['amount'], 'ppn' => (float)$r['ppn_amount'],
            'ppnInv' => null, 'ppnExp' => (float)$r['ppn_amount'], 'mismatch' => false,
            'project_id' => $r['project_id'], 'project' => $r['project_name'],
        ];
    }
    $today = new DateTimeImmutable('today');
    foreach ($out as &$o) $o['days'] = (int)$today->diff(new DateTimeImmutable($o['date']))->format('%a');
    unset($o);
    usort($out, fn($a, $b) => $b['days'] <=> $a['days']);
    return $out;
}

/** Angka ringkasan invoice & faktur sebuah proyek (semua tahun). */
function project_invoice_summary(int $pid): array
{
    $out = q_all("SELECT * FROM invoices_out WHERE project_id = ? AND status <> 'batal' ORDER BY inv_date DESC, seq DESC", [$pid]);
    $paid = inv_paid_map(array_column($out, 'id'));
    $s = ['out' => $out, 'paidMap' => $paid, 'tagih' => 0.0, 'terima' => 0.0, 'lunas' => 0.0, 'potong' => 0.0, 'outLate' => 0];
    foreach ($out as $o) {
        $p = $paid[(int)$o['id']] ?? [];
        $s['tagih'] += (float)$o['total'];
        $s['terima'] += (float)($p['amount'] ?? 0);
        $s['lunas'] += min((float)$o['total'], inv_settled($p));
        $s['potong'] += (float)($p['pph'] ?? 0) + (float)($p['ppn'] ?? 0) + (float)($p['fee'] ?? 0);
        if (inv_state($o, $p)[0] === 'lewat') $s['outLate']++;
    }
    $s['piutang'] = max(0, $s['tagih'] - $s['lunas']);
    $s['in'] = q_all("SELECT i.*, (SELECT COUNT(*) FROM tax_invoices t WHERE t.direction = 'in' AND (t.invoice_in_id = i.id OR (i.expense_id IS NOT NULL AND t.expense_id = i.expense_id))) fk
                      FROM invoices_in i WHERE i.project_id = ? ORDER BY i.inv_date DESC, i.id DESC", [$pid]);
    $s['vendor'] = array_sum(array_map(fn($r) => (float)$r['amount'], $s['in']));
    $unpaid = array_filter($s['in'], fn($r) => !$r['paid_date']);
    $s['vendorOpen'] = array_sum(array_map(fn($r) => (float)$r['amount'], $unpaid));
    $s['vendorOpenN'] = count($unpaid);
    $s['ppnOut'] = 0.0; $s['ppnWapu'] = 0.0;
    foreach (q_all("SELECT t.number, t.ppn FROM tax_invoices t JOIN invoices_out o ON o.id = t.invoice_out_id WHERE t.direction = 'out' AND o.project_id = ?", [$pid]) as $t) {
        $s['ppnOut'] += (float)$t['ppn'];
        if (fk_not_self((string)$t['number'])) $s['ppnWapu'] += (float)$t['ppn'];
    }
    $s['ppnIn'] = (float)q_val("SELECT COALESCE(SUM(t.ppn),0) FROM tax_invoices t LEFT JOIN expenses e ON e.id = t.expense_id LEFT JOIN invoices_in ii ON ii.id = t.invoice_in_id
                                WHERE t.direction = 'in' AND COALESCE(e.project_id, ii.project_id) = ?", [$pid]);
    $aw = awaiting_faktur((string)$pid);
    $s['await'] = count($aw);
    $s['awaitPpn'] = array_sum(array_column($aw, 'ppn'));
    $s['check'] = check_issues((string)$pid)['n'];
    $s['invNoFk'] = (int)q_val("SELECT COUNT(*) FROM invoices_out i WHERE i.project_id = ? AND i.status <> 'batal' AND i.ppn > 0 AND NOT EXISTS (SELECT 1 FROM tax_invoices t WHERE t.direction = 'out' AND t.invoice_out_id = i.id)", [$pid]);
    return $s;
}

/** Tiga kotak ringkasan + (bila $full) daftar invoice keluar & masuk proyek. */
function render_project_invoices(int $pid, bool $full = true): string
{
    $s = project_invoice_summary($pid);
    $y = date('Y');
    $lnk = fn($tab, $extra = '') => url('invoice.php?tab=' . $tab . '&tahun=' . $y . '&proyek=' . $pid . $extra);
    ob_start(); ?>
    <div class="pinv">
      <a class="pinv__box" href="<?= $lnk('keluar') ?>">
        <small><?= icon('receipt', 15) ?> Ditagih ke klien</small>
        <b><?= rupiah($s['tagih']) ?></b>
        <span>Diterima <?= rupiah($s['terima'], true) ?><?= $s['potong'] > 0 ? ' + dipotong klien ' . rupiah($s['potong'], true) : '' ?></span>
        <span class="<?= $s['piutang'] > 0 ? 'pinv__warn' : 'pinv__ok' ?>"><?= $s['piutang'] > 0 ? 'Sisa piutang ' . rupiah($s['piutang'], true) . ($s['outLate'] ? ' · ' . $s['outLate'] . ' lewat tempo' : '') : ($s['out'] ? 'Lunas semua' : 'Belum ada invoice') ?></span>
      </a>
      <a class="pinv__box" href="<?= $lnk('masuk') ?>">
        <small><?= icon('download', 15) ?> Tagihan vendor</small>
        <b><?= rupiah($s['vendor']) ?></b>
        <span><?= count($s['in']) ?> invoice masuk</span>
        <span class="<?= $s['vendorOpenN'] ? 'pinv__warn' : 'pinv__ok' ?>"><?= $s['vendorOpenN'] ? $s['vendorOpenN'] . ' belum dibayar · ' . rupiah($s['vendorOpen'], true) : ($s['in'] ? 'Semua sudah dibayar' : 'Belum ada') ?></span>
      </a>
      <a class="pinv__box" href="<?= $lnk('fmasuk', $s['await'] ? '&lihat=tunggu' : '') ?>">
        <small><?= icon('qr', 15) ?> Faktur pajak · PPN netto</small>
        <b><?= rupiah($s['ppnOut'] - $s['ppnWapu'] - $s['ppnIn']) ?></b>
        <span>Keluaran <?= rupiah($s['ppnOut'], true) ?><?= $s['ppnWapu'] > 0 ? ' (dipungut klien ' . rupiah($s['ppnWapu'], true) . ')' : '' ?> − masukan <?= rupiah($s['ppnIn'], true) ?></span>
        <span class="<?= $s['await'] ? 'pinv__warn' : 'pinv__ok' ?>"><?= $s['await'] ? $s['await'] . ' menunggu faktur vendor · ±' . rupiah($s['awaitPpn'], true) : 'Tidak ada faktur yang ditunggu' ?><?= $s['invNoFk'] ? ' · ' . $s['invNoFk'] . ' invoice keluar belum berfaktur' : '' ?></span>
        <?php if ($s['check']): ?><span class="pinv__bad"><?= icon('alert', 12) ?> <?= $s['check'] ?> perlu dicek</span><?php endif; ?>
      </a>
    </div>
    <?php if ($full): ?>
    <div class="pinv__lists">
      <section>
        <div class="pinv__head"><h4>Invoice keluar <span class="count"><?= count($s['out']) ?></span></h4><a class="btn btn--ghost btn--sm" href="<?= url('invoice-form.php?proyek=' . $pid) ?>"><?= icon('plus', 15) ?> Buat</a></div>
        <?php if (!$s['out']): ?><p class="muted small">Belum ada invoice keluar untuk proyek ini.</p><?php else: ?>
        <ul class="xlist">
          <?php foreach ($s['out'] as $o): [, $lbl, $cls] = inv_state($o, $s['paidMap'][(int)$o['id']] ?? []); ?>
            <li class="xrow xrow--link"><a href="<?= url('invoice-lihat.php?id=' . $o['id']) ?>">
              <div class="xrow__main"><b class="mono"><?= e($o['number']) ?></b><small><?= tgl($o['inv_date']) ?> · <?= e($o['client_name']) ?></small></div>
              <div class="xrow__amt"><b><?= rupiah($o['total']) ?></b><small><span class="<?= $cls ?>"><?= e($lbl) ?></span></small></div>
            </a></li>
          <?php endforeach; ?>
        </ul><?php endif; ?>
      </section>
      <section>
        <div class="pinv__head"><h4>Invoice masuk <span class="count"><?= count($s['in']) ?></span></h4><a class="btn btn--ghost btn--sm" href="<?= url('invoice.php?tab=masuk&tahun=' . $y . '&proyek=' . $pid . '&baru=1') ?>#form-invin"><?= icon('plus', 15) ?> Catat</a></div>
        <?php if (!$s['in']): ?><p class="muted small">Belum ada invoice masuk untuk proyek ini.</p><?php else: ?>
        <ul class="xlist">
          <?php foreach ($s['in'] as $r): [, $lbl, $cls] = invin_state($r); ?>
            <li class="xrow xrow--link"><a href="<?= url('invoice.php?tab=masuk&tahun=' . date('Y', strtotime($r['inv_date'])) . '&proyek=' . $pid . '&edit=' . $r['id']) ?>#form-invin">
              <div class="xrow__main"><b><?= e($r['vendor']) ?></b><small><?= tgl($r['inv_date']) ?><?= $r['number'] ? ' · ' . e($r['number']) : '' ?></small></div>
              <div class="xrow__amt"><b><?= rupiah($r['amount']) ?></b><small>
                <span class="<?= $cls ?>"><?= e($lbl) ?></span>
                <?php if ((float)$r['ppn_amount'] > 0): ?><span class="tag <?= $r['fk'] ? 'tag--good' : 'tag--warn' ?>"><?= $r['fk'] ? 'Ada faktur' : 'Menunggu faktur' ?></span><?php endif; ?>
              </small></div>
            </a></li>
          <?php endforeach; ?>
        </ul><?php endif; ?>
      </section>
    </div>
    <?php endif;
    return (string)ob_get_clean();
}

/**
 * Daftar periksa faktur masukan / invoice masuk.
 * nolink: invoice lunas belum tersambung ke bon · orphan: faktur masukan tanpa tautan · proj: proyek invoice ≠ bon
 */
function check_issues(string $pf = ''): array
{
    $pw = ''; $pp = [];
    if ($pf === '0') $pw = ' AND i.project_id IS NULL';
    elseif ($pf !== '') { $pw = ' AND i.project_id = ?'; $pp = [(int)$pf]; }
    $nolink = q_all("SELECT i.*, p.name project_name FROM invoices_in i LEFT JOIN projects p ON p.id = i.project_id
                     WHERE i.paid_date IS NOT NULL AND i.expense_id IS NULL$pw ORDER BY i.inv_date DESC", $pp);
    $orphan = $pf === '' || $pf === '0'
        ? q_all("SELECT * FROM tax_invoices WHERE direction = 'in' AND invoice_in_id IS NULL AND expense_id IS NULL ORDER BY fdate DESC")
        : [];
    $pw2 = ''; $pp2 = [];
    if ($pf === '0') { $pw2 = ' AND (i.project_id IS NULL OR e.project_id IS NULL)'; }
    elseif ($pf !== '') { $pw2 = ' AND (i.project_id = ? OR e.project_id = ?)'; $pp2 = [(int)$pf, (int)$pf]; }
    $proj = q_all("SELECT i.id, i.vendor, i.number, i.inv_date, i.amount, i.project_id, pi.name inv_project, e.id exp_id, e.vendor e_vendor, e.description e_desc, e.expense_date, e.amount e_amount, e.project_id e_project_id, pe.name exp_project
                   FROM invoices_in i JOIN expenses e ON e.id = i.expense_id
                   LEFT JOIN projects pi ON pi.id = i.project_id LEFT JOIN projects pe ON pe.id = e.project_id
                   WHERE NOT (i.project_id <=> e.project_id)$pw2 ORDER BY i.inv_date DESC", $pp2);
    return ['nolink' => $nolink, 'orphan' => $orphan, 'proj' => $proj, 'n' => count($nolink) + count($orphan) + count($proj)];
}

/* =============================================================
   Kode transaksi faktur Coretax = 2 digit pertama nomor faktur.
   02 pemungut instansi pemerintah · 03 pemungut selain instansi pemerintah (BUMN dll.)
   07 tidak dipungut · 08 dibebaskan → PPN keluaran ini tidak disetor sendiri oleh CTU.
   ============================================================= */
const FK_KODE_LABEL = [
    '01' => 'bukan pemungut', '02' => 'dipungut instansi pemerintah', '03' => 'dipungut pemungut selain instansi pemerintah',
    '04' => 'DPP nilai lain', '05' => 'besaran tertentu', '06' => 'turis asing', '07' => 'tidak dipungut', '08' => 'dibebaskan',
    '09' => 'penyerahan aktiva', '10' => 'lainnya',
];
function fk_kode(string $number): string { $d = preg_replace('/\D+/', '', $number); return strlen($d) >= 13 ? substr($d, 0, 2) : ''; }
/** PPN keluaran yang tidak disetor CTU: dipungut pembeli (02/03) atau tidak dipungut/dibebaskan (07/08). */
function fk_not_self(string $number): ?string
{
    $k = fk_kode($number);
    if ($k === '02' || $k === '03') return 'dipungut';
    if ($k === '07' || $k === '08') return 'tidak';
    return null;
}
