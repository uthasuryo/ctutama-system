<?php
declare(strict_types=1);

/**
 * Kalkulator Margin & Net Profit.
 * Rumus di file ini adalah salinan 1:1 dari assets/js/kalkulator.js (fungsi ctuCalc).
 * Bila mengubah salah satunya, ubah juga yang lain.
 */

const MARGIN_JENIS = [
    'b' => 'Pengadaan barang',
    'k' => 'Konstruksi',
    'j' => 'Jasa / IT',
];

const MARGIN_K_RATES = [
    '1.75' => '1,75% – pelaksana, SBU kecil',
    '2.65' => '2,65% – pelaksana menengah/besar, atau terintegrasi ber-SBU',
    '4'    => '4% – tanpa SBU/SKK, atau terintegrasi tanpa SBU',
    '3.5'  => '3,5% – konsultansi ber-SBU',
    '6'    => '6% – konsultansi tanpa SBU',
];

/** Baris biaya bawaan per jenis proyek. Nominal berfaktur sudah termasuk PPN 11% (sesuai bon). */
function margin_default_rows(string $jenis, float $base = 100000000): array
{
    $r = fn($pct) => round($base * $pct);
    $rows = match ($jenis) {
        'k' => [
            ['n' => 'Material (beli dari vendor PKP)', 'a' => $r(.40), 'f' => true],
            ['n' => 'Upah tukang & subkontraktor', 'a' => $r(.25), 'f' => false],
            ['n' => 'Sewa alat & biaya lain', 'a' => $r(.05), 'f' => false],
        ],
        'j' => [
            ['n' => 'Perangkat / lisensi (vendor PKP)', 'a' => $r(.35), 'f' => true],
            ['n' => 'Tenaga ahli / developer', 'a' => $r(.25), 'f' => false],
            ['n' => 'Biaya lain (cloud, transport, dll.)', 'a' => $r(.05), 'f' => false],
        ],
        default => [
            ['n' => 'Harga barang (HPP)', 'a' => $r(.60), 'f' => true],
            ['n' => 'Ongkos kirim / logistik', 'a' => $r(.02), 'f' => false],
            ['n' => 'Biaya lain (admin, garansi, dll.)', 'a' => $r(.01), 'f' => false],
        ],
    };
    foreach ($rows as &$x) { if ($x['f']) $x['a'] = round($x['a'] * 1.11); }
    unset($x);
    return $rows;
}

/** Isian awal untuk proyek yang belum pernah dihitung. */
function margin_defaults(?array $project = null): array
{
    $jenis = match ($project['division'] ?? 'pengadaan') {
        'konstruksi' => 'k',
        'it'         => 'j',
        default      => 'b',
    };
    $jual = (float)($project['contract_value'] ?? 0) ?: 100000000;
    $date = $project['start_date'] ?? $project['created_at'] ?? null;
    return margin_normalize([
        'name'     => $project['name'] ?? 'Simulasi',
        'jenis'    => $jenis,
        'jual'     => $jual,
        'jualMode' => 'ex',
        'ppn'      => 11,
        'wh'       => $jenis === 'j' ? 2 : 0,
        'kRate'    => '2.65',
        'pem'      => 0,
        'costMode' => 'in',
        'rows'     => margin_default_rows($jenis, $jual),
        'scheme'   => 'badan',
        'rate'     => 22,
        'target'   => 10,
        'year'     => (int)($date ? date('Y', strtotime((string)$date)) : date('Y')),
    ]);
}

/** Bersihkan isian dari browser agar aman disimpan & dihitung. */
function margin_normalize(array $in): array
{
    $num = fn($v) => is_numeric($v) ? (float)$v : 0.0;
    $rows = [];
    foreach (array_slice((array)($in['rows'] ?? []), 0, 60) as $row) {
        if (!is_array($row)) continue;
        $rows[] = [
            'n' => mb_substr(trim((string)($row['n'] ?? '')), 0, 120),
            'a' => max(0, $num($row['a'] ?? 0)),
            'f' => !empty($row['f']),
        ];
    }
    $jenis = isset(MARGIN_JENIS[$in['jenis'] ?? '']) ? $in['jenis'] : 'b';
    $year = (int)($in['year'] ?? date('Y'));
    $ppn = (int)($in['ppn'] ?? 11) === 12 ? 12 : 11;
    // Nominal biaya berfaktur selalu "sesuai bon" (sudah termasuk PPN).
    // Data lama yang diisi "belum termasuk PPN" dinaikkan ke nilai termasuk PPN; hasil hitung tetap sama.
    if (($in['costMode'] ?? 'in') !== 'in') {
        foreach ($rows as &$r) { if ($r['f']) $r['a'] = round($r['a'] * (1 + $ppn / 100), 2); }
        unset($r);
    }
    return [
        'name'     => mb_substr(trim((string)($in['name'] ?? '')), 0, 200),
        'jenis'    => $jenis,
        'jual'     => max(0, $num($in['jual'] ?? 0)),
        'jualMode' => ($in['jualMode'] ?? '') === 'in' ? 'in' : 'ex',
        'ppn'      => $ppn,
        'wh'       => min(100, max(0, $num($in['wh'] ?? 0))),
        'kRate'    => isset(MARGIN_K_RATES[(string)($in['kRate'] ?? '')]) ? (string)$in['kRate'] : '2.65',
        'pem'      => !empty($in['pem']) ? 1 : 0,
        'costMode' => 'in',
        'rows'     => $rows,
        'scheme'   => ($in['scheme'] ?? '') === 'final' ? 'final' : 'badan',
        'rate'     => min(100, max(0, $num($in['rate'] ?? 22))),
        'target'   => min(99, max(0, $num($in['target'] ?? 10))),
        'year'     => ($year >= 2000 && $year <= 2100) ? $year : (int)date('Y'),
    ];
}

/** Hitung margin, pajak, dan arus kas satu proyek. */
function margin_calc(array $i): array
{
    $r = $i['ppn'] / 100;
    $S = $i['jual'];
    $net = $i['jualMode'] === 'in' ? $S / (1 + $r) : $S;
    $ppnOut = $net * $r;
    $total = $net + $ppnOut;
    $inc = $i['costMode'] === 'in';

    $cost = $ppnIn = $hpp = $cashOut = 0.0;
    foreach ($i['rows'] as $k => $x) {
        $a = (float)$x['a'];
        $n = $a;
        $p = 0.0;
        if ($x['f'] && isset($x['p'])) {
            // Realisasi: PPN masukan sesuai faktur (nominal termasuk PPN)
            $p = min($a, max(0.0, (float)$x['p'])); $n = $a - $p;
        } elseif ($x['f']) {
            if ($inc) { $n = $a / (1 + $r); $p = $a - $n; } else { $p = $a * $r; }
        }
        $cost += $n; $ppnIn += $p; $cashOut += $n + $p;
        if ($k === 0) $hpp = $n;
    }

    $gp = $net - $hpp;
    $ebt = $net - $cost;
    $kon = $i['jenis'] === 'k';
    $scheme = $kon ? 'final' : $i['scheme'];
    $t = ($kon ? (float)$i['kRate'] : $i['rate']) / 100;
    $pph = $scheme === 'badan' ? max(0, $ebt) * $t : $net * $t;
    $np = $ebt - $pph;
    $wh = $net * ($kon ? $t : $i['wh'] / 100);
    $m = $i['target'] / 100;

    $pem = (bool)$i['pem'];
    $pn = $pem ? -$ppnIn : $ppnOut - $ppnIn;
    $cashIn = ($pem ? $net : $total) - $wh;
    $setor = $pem ? 0 : max(0, $ppnOut - $ppnIn);
    $held = $pem ? $ppnIn : max(0, $ppnIn - $ppnOut);
    $saldo = $cashIn - $cashOut - $setor;
    $pphLeft = $kon ? 0 : ($scheme === 'badan' ? $pph - $wh : $pph);

    $den = 1 - $t - $m;
    $need = $den > 0 ? ($scheme === 'badan' ? $cost * (1 - $t) / $den : $cost / $den) : null;
    $pct = fn($a, $b) => $b ? $a / $b * 100 : null;

    return [
        'net' => $net, 'ppnOut' => $ppnOut, 'total' => $total, 'cost' => $cost, 'ppnIn' => $ppnIn,
        'hpp' => $hpp, 'cashOut' => $cashOut, 'gp' => $gp, 'gm' => $pct($gp, $net),
        'ebt' => $ebt, 'ebtm' => $pct($ebt, $net), 'markup' => $pct($ebt, $cost),
        'kon' => $kon, 'scheme' => $scheme, 't' => $t, 'pph' => $pph, 'np' => $np, 'npm' => $pct($np, $net),
        'wh' => $wh, 'pem' => $pem, 'pn' => $pn, 'ppnByClient' => $pem ? $ppnOut : 0,
        'cashIn' => $cashIn, 'setor' => $setor, 'held' => $held,
        'restMasa' => $pem ? $held : 0, 'restAkhir' => $pem ? 0 : $held,
        'saldo' => $saldo, 'ret' => $cashOut ? min(100, max(0, ($cashIn - $setor) / $cashOut * 100)) : null,
        'pphLeft' => $pphLeft, 'fin' => $saldo + $held - $pphLeft,
        'need' => $need, 'needIncl' => $need !== null ? $need * (1 + $r) : null,
    ];
}

/** Bawaan isian tahunan. */
function annual_defaults(): array
{
    return ['omLain' => 0, 'opex' => 0, 'kor' => 0, 'komp' => 0, 'p23' => 0, 'p25' => 0, 'rate' => 22];
}

function annual_normalize(array $in): array
{
    $out = [];
    foreach (annual_defaults() as $k => $d) {
        $v = $in[$k] ?? $d;
        $v = is_numeric($v) ? (float)$v : (float)$d;
        $out[$k] = $k === 'kor' ? $v : max(0, $v);
    }
    $out['rate'] = min(100, $out['rate']);
    return $out;
}

/** Buat tabel/kolom yang belum ada bila database dipasang dari versi lama. */
function ensure_schema(): void
{
    if (!empty($_SESSION['_schema_v15'])) return;
    $need = ['project_calculations', 'security_events', 'media_optimized', 'project_albums', 'project_checklist', 'expenses', 'project_offers', 'project_interests'];
    $have = (int)q_val('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN (' . implode(',', array_fill(0, count($need), '?')) . ')', $need);
    if ($have < count($need)) {
        db()->exec(file_get_contents(dirname(APP_ROOT) . '/database/schema.sql'));
    }
    $hasAlbumCol = (bool)q_val("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'project_documents' AND column_name = 'album_id'");
    if (!$hasAlbumCol) {
        db()->exec('ALTER TABLE project_documents ADD COLUMN album_id INT UNSIGNED NULL AFTER project_id, ADD INDEX idx_pdoc_album (album_id), MODIFY doc_type VARCHAR(100) NOT NULL');
        backfill_albums();
    }
    $hasCostCol = (bool)q_val("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'projects' AND column_name = 'costs_visible_to_investor'");
    if (!$hasCostCol) {
        db()->exec('ALTER TABLE projects ADD COLUMN costs_visible_to_investor TINYINT(1) NOT NULL DEFAULT 0 AFTER is_public');
    }
    $statusType = (string)q_val("SELECT column_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'projects' AND column_name = 'status'");
    if ($statusType && !str_contains($statusType, "'peluang'")) {
        db()->exec("ALTER TABLE projects MODIFY status ENUM('peluang','persiapan','berjalan','selesai','tertunda','batal') NOT NULL DEFAULT 'berjalan'");
    }
    // v8: proyek riwayat (pengalaman lama tanpa dokumen & perhitungan)
    if (!q_val("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'projects' AND column_name = 'is_history'")) {
        db()->exec("ALTER TABLE projects ADD COLUMN is_history TINYINT(1) NOT NULL DEFAULT 0 AFTER contract_value");
    }
    // v9: buku kas, peran staf keuangan, sumber dana pada biaya
    $col = fn(string $t, string $c) => (bool)q_val('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?', [$t, $c]);
    $roleType = (string)q_val("SELECT column_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'role'");
    if ($roleType && !str_contains($roleType, "'staf'")) {
        db()->exec("ALTER TABLE users MODIFY role ENUM('admin','investor','staf') NOT NULL DEFAULT 'investor'");
    }
    if (!$col('expenses', 'fund')) db()->exec('ALTER TABLE expenses ADD COLUMN fund VARCHAR(20) NULL AFTER ppn_amount');
    $sql = file_get_contents(dirname(APP_ROOT) . '/database/schema.sql');
    $pos = strpos($sql, '-- ===== Buku kas (v9) =====');
    if ($pos !== false && !q_val("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'app_settings'")) {
        db()->exec(substr($sql, $pos));
    }
    $_SESSION['_schema_v9'] = true;
    // v10: sesi & perangkat
    $pos = strpos($sql, '-- ===== Sesi & perangkat (v10) =====');
    if ($pos !== false && !q_val("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'user_sessions'")) {
        db()->exec(substr($sql, $pos));
    }
    $_SESSION['_schema_v10'] = true;
    // v11: verifikasi 2 langkah
    if (!$col('users', 'totp_secret')) {
        db()->exec('ALTER TABLE users ADD COLUMN totp_secret VARCHAR(64) NULL, ADD COLUMN totp_enabled_at DATETIME NULL, ADD COLUMN totp_last_step BIGINT NULL, ADD COLUMN totp_recovery TEXT NULL');
    }
    $_SESSION['_schema_v11'] = true;
    // v12: invoice & faktur pajak
    $pos = strpos($sql, '-- ===== Invoice & faktur (v12) =====');
    if ($pos !== false && !q_val("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'tax_invoices'")) {
        $endPos = strpos($sql, '-- ===== Kuitansi (v14) =====', $pos);
        db()->exec($endPos === false ? substr($sql, $pos) : substr($sql, $pos, $endPos - $pos));
    }
    $_SESSION['_schema_v12'] = true;
    // v13: perbaiki bon bertanda Faktur yang tersimpan dengan PPN 0 (bug toggle lama) → 11/111 dari nominal,
    // kecuali yang PPN-nya sudah diambil dari faktur pajak tertaut
    q("UPDATE expenses e SET e.ppn_amount = ROUND(e.amount - e.amount / 1.11)
       WHERE e.has_tax_invoice = 1 AND e.ppn_amount = 0 AND e.amount > 0
         AND NOT EXISTS (SELECT 1 FROM tax_invoices t WHERE t.direction = 'in' AND t.expense_id = e.id)");
    $_SESSION['_schema_v13'] = true;
    // v14: kuitansi
    $pos = strpos($sql, '-- ===== Kuitansi (v14) =====');
    if ($pos !== false && !q_val("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'receipts'")) {
        db()->exec(substr($sql, $pos));
    }
    $_SESSION['_schema_v14'] = true;
    // v15: pembayaran invoice keluar — PPN dipungut klien (pemungut) & potongan lain (biaya transfer)
    if ($col('invoice_out_payments', 'id') && !$col('invoice_out_payments', 'ppn_wapu')) {
        db()->exec('ALTER TABLE invoice_out_payments ADD COLUMN ppn_wapu DECIMAL(18,2) NOT NULL DEFAULT 0 AFTER pph, ADD COLUMN fee DECIMAL(18,2) NOT NULL DEFAULT 0 AFTER ppn_wapu');
    }
    $_SESSION['_schema_v15'] = true;
}

/**
 * Sekali jalan: kelompokkan foto dokumentasi lama ke album berdasarkan proyek, judul dasar, dan tanggal unggah.
 * Demi keamanan, album hanya terlihat investor bila SEMUA fotonya sebelumnya terlihat.
 */
function backfill_albums(): void
{
    $rows = q_all("SELECT id, project_id, title, doc_date, created_at, visible_to_investor, uploaded_by FROM project_documents
                   WHERE album_id IS NULL AND doc_type = 'Foto Dokumentasi' AND mime_type IN ('image/jpeg','image/png','image/webp')
                   ORDER BY project_id, created_at");
    $groups = [];
    foreach ($rows as $r) {
        $base = trim(preg_replace('/\s*\(\d+\)$/', '', (string)$r['title']));
        $day = substr((string)($r['doc_date'] ?: $r['created_at']), 0, 10);
        $groups[$r['project_id'] . '|' . mb_strtolower($base) . '|' . $day][] = $r + ['base' => $base, 'day' => $day];
    }
    foreach ($groups as $g) {
        $first = $g[0];
        $visible = min(array_map(fn($r) => (int)$r['visible_to_investor'], $g));
        q('INSERT INTO project_albums (project_id, name, album_date, visible_to_investor, created_by, created_at) VALUES (?,?,?,?,?,?)',
            [$first['project_id'], mb_substr($first['base'] ?: 'Foto ' . tgl($first['day']), 0, 150), $first['day'], $visible, $first['uploaded_by'], $first['created_at']]);
        $aid = (int)db()->lastInsertId();
        $ids = array_column($g, 'id');
        q('UPDATE project_documents SET album_id = ?, visible_to_investor = ? WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')', [$aid, $visible]);
    }
}

/** Ringkasan margin tersimpan untuk satu proyek (atau null). */
function project_margin(int $projectId): ?array
{
    return q_one('SELECT * FROM project_calculations WHERE project_id = ?', [$projectId]);
}


/**
 * Hitung lalu simpan perhitungan margin sebuah proyek (insert atau timpa).
 * Dipakai kalkulator dan form proyek (saat nilai kontrak diubah).
 */
function margin_save(int $projectId, array $in, ?int $userId): array
{
    $p = q_one('SELECT name FROM projects WHERE id = ?', [$projectId]);
    $in['name'] = $p['name'] ?? ($in['name'] ?? '');
    $c = margin_calc($in);
    q('INSERT INTO project_calculations (project_id, tax_year, inputs, net_sales, total_cost, gross_profit, ebt, pph, net_profit, net_margin, withholding, ppn_out, ppn_in, ppn_by_client, is_final, updated_by)
       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
       ON DUPLICATE KEY UPDATE tax_year=VALUES(tax_year), inputs=VALUES(inputs), net_sales=VALUES(net_sales), total_cost=VALUES(total_cost),
         gross_profit=VALUES(gross_profit), ebt=VALUES(ebt), pph=VALUES(pph), net_profit=VALUES(net_profit), net_margin=VALUES(net_margin),
         withholding=VALUES(withholding), ppn_out=VALUES(ppn_out), ppn_in=VALUES(ppn_in), ppn_by_client=VALUES(ppn_by_client),
         is_final=VALUES(is_final), updated_by=VALUES(updated_by), updated_at=NOW()', [
        $projectId, $in['year'], json_encode($in, JSON_UNESCAPED_UNICODE), round($c['net'], 2), round($c['cost'], 2), round($c['gp'], 2),
        round($c['ebt'], 2), round($c['pph'], 2), round($c['np'], 2), $c['npm'] !== null ? round($c['npm'], 4) : null,
        round($c['wh'], 2), round($c['ppnOut'], 2), round($c['ppnIn'], 2), $c['pem'] ? 1 : 0, $c['kon'] ? 1 : 0, $userId,
    ]);
    return $c;
}
