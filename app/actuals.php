<?php
declare(strict_types=1);

/* =============================================================
   Realisasi keuangan proyek
   Rumus sama dengan kalkulator margin (margin_calc), tetapi biaya diganti
   bon nyata (tabel expenses) dengan PPN faktur aktualnya. Uang masuk/keluar
   lain diambil dari Buku Kas (cash_tx yang ditautkan ke proyek).
   ============================================================= */

/** Isian kalkulator bawaan bila proyek belum punya rencana. */
function actuals_default_inputs(array $p): array
{
    $jenis = match ($p['division'] ?? '') { 'konstruksi' => 'k', 'it' => 'j', default => 'b' };
    return margin_normalize(['jual' => (float)$p['contract_value'], 'jualMode' => 'ex', 'jenis' => $jenis, 'rows' => []]);
}

/**
 * @return array{plan: ?array, planInputs: ?array, real: array, realInputs: array, rows: array, exp: array, kas: array, flags: array, hasData: bool}
 */
function project_actuals(array $p, ?array $calcRow, array $expenses): array
{
    $planInputs = $calcRow ? margin_normalize(json_decode((string)$calcRow['inputs'], true) ?: []) : null;
    $plan = $planInputs ? margin_calc($planInputs) : null;
    $base = $planInputs ?? actuals_default_inputs($p);
    if (!$planInputs && (float)$p['contract_value'] <= 0) $base['jual'] = 0;

    // Bon dikelompokkan per kategori; "Pembelian barang" selalu baris pertama (harga pokok)
    $cats = [];
    foreach (EXPENSE_CATS_PROJECT as $c) $cats[$c] = ['n' => $c, 'a' => 0.0, 'p' => 0.0, 'count' => 0, 'noF' => 0];
    $exp = ['count' => 0, 'gross' => 0.0, 'ppnIn' => 0.0, 'noFaktur' => 0, 'noFakturAmt' => 0.0, 'noReceipt' => 0];
    foreach ($expenses as $e) {
        $c = $e['category'];
        $cats[$c] ??= ['n' => $c, 'a' => 0.0, 'p' => 0.0, 'count' => 0, 'noF' => 0];
        $amt = (float)$e['amount'];
        $ppn = $e['has_tax_invoice'] ? (float)$e['ppn_amount'] : 0.0;
        $cats[$c]['a'] += $amt; $cats[$c]['p'] += $ppn; $cats[$c]['count']++;
        $exp['count']++; $exp['gross'] += $amt; $exp['ppnIn'] += $ppn;
        if (!$e['has_tax_invoice']) { $exp['noFaktur']++; $exp['noFakturAmt'] += $amt; $cats[$c]['noF']++; }
        if (empty($e['file_path'])) $exp['noReceipt']++;
    }
    $rows = [];
    $i = 0;
    foreach ($cats as $c) {
        if ($i++ > 0 && $c['count'] === 0) continue;
        $rows[] = ['n' => $c['n'], 'a' => $c['a'], 'f' => $c['p'] > 0, 'p' => $c['p'], 'count' => $c['count'], 'noF' => $c['noF']];
    }
    $realInputs = array_merge($base, ['costMode' => 'in', 'rows' => array_map(fn($r) => ['n' => $r['n'], 'a' => $r['a'], 'f' => $r['f'], 'p' => $r['p']], $rows)]);
    $real = margin_calc($realInputs);

    // Buku Kas: transaksi yang ditautkan ke proyek
    $kas = ['client' => 0.0, 'investor' => 0.0, 'otherIn' => 0.0, 'tax' => 0.0, 'refund' => 0.0, 'otherOut' => 0.0, 'count' => 0];
    try {
        foreach (q_all('SELECT direction, category, SUM(amount) s, COUNT(*) n FROM cash_tx WHERE project_id = ? GROUP BY direction, category', [$p['id']]) as $t) {
            $s = (float)$t['s']; $kas['count'] += (int)$t['n'];
            if ($t['direction'] === 'in') {
                $k = match ($t['category']) { 'Pembayaran klien' => 'client', 'Dana investor', 'Setoran modal' => 'investor', default => 'otherIn' };
            } else {
                $k = match ($t['category']) { 'Setor pajak' => 'tax', 'Pengembalian dana investor' => 'refund', default => 'otherOut' };
            }
            $kas[$k] += $s;
        }
    } catch (Throwable) { /* tabel kas belum ada */ }
    $kas['position'] = $kas['client'] + $kas['investor'] + $kas['otherIn'] - $exp['gross'] - $kas['tax'] - $kas['refund'] - $kas['otherOut'];

    // Catatan selisih yang perlu diperhatikan
    $flags = [];
    if ($exp['noFaktur']) {
        $hidden = $exp['noFakturAmt'] * $base['ppn'] / (100 + $base['ppn']);
        $flags[] = ['warn', $exp['noFaktur'] . ' bon tanpa faktur pajak (' . rupiah($exp['noFakturAmt']) . '). PPN di dalam harganya (±' . rupiah($hidden) . ') tidak bisa dikreditkan, jadi ikut menjadi biaya.'];
    }
    if ($plan && $plan['cashOut'] > 0 && $exp['gross'] > 0) {
        $planShare = $plan['ppnIn'] / $plan['cashOut'];
        $realShare = $exp['ppnIn'] / $exp['gross'];
        if ($planShare - $realShare > 0.005) {
            $flags[] = ['warn', 'Porsi PPN masukan dari belanja lebih kecil dari rencana (' . number_format($realShare * 100, 1, ',', '.') . '% vs ' . number_format($planShare * 100, 1, ',', '.') . '%). PPN yang harus disetor bertambah.'];
        }
    }
    if ($plan && $real['cost'] > $plan['cost'] && $plan['cost'] > 0) {
        $flags[] = ['bad', 'Biaya real sudah melebihi rencana ' . rupiah($real['cost'] - $plan['cost']) . '.'];
    }
    $opsReal = $exp['gross'] - ($cats['Pembelian barang']['a'] ?? 0);
    $opsPlan = $plan ? $plan['cost'] - $plan['hpp'] : 0;
    if ($exp['count'] >= 3 && $opsReal <= 0) {
        $flags[] = ['info', 'Belum ada biaya ongkir, upah, atau sewa alat yang dicatat' . ($opsPlan <= 0 ? ', dan rencana juga belum menganggarkannya' : '') . '. Pastikan memang tidak ada, supaya margin tidak tergerus belakangan.'];
    }
    if ($exp['noReceipt']) $flags[] = ['info', $exp['noReceipt'] . ' biaya belum ada foto bonnya.'];

    return [
        'plan' => $plan, 'planInputs' => $planInputs, 'real' => $real, 'realInputs' => $realInputs,
        'rows' => $rows, 'exp' => $exp, 'kas' => $kas, 'flags' => $flags,
        'hasData' => $exp['count'] > 0 || $kas['count'] > 0,
    ];
}
