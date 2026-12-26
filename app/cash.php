<?php
declare(strict_types=1);

/* =============================================================
   Buku kas
   - cash_tx  : uang masuk & keluar non-biaya (pajak, pengembalian dana, pinjaman)
   - expenses : biaya proyek & operasional (tabel lama) — ikut tampil di buku kas
   Dilihat per tahun. Saldo awal tahun pertama diisi manual; tahun berikutnya
   otomatis dari saldo akhir tahun sebelumnya (bisa dikoreksi).
   ============================================================= */

const CASH_CATS_IN  = ['Pembayaran klien', 'Setoran modal', 'Dana investor', 'Pinjaman diterima', 'Pendapatan lain'];
const CASH_CATS_OUT = ['Setor pajak', 'Pengembalian dana investor', 'Bayar pinjaman', 'Pengeluaran lain'];
const CASH_FUNDS    = ['rek1' => 'Rekening 1', 'rek2' => 'Rekening 2', 'tunai' => 'Tunai'];
const CASH_START_YEAR = 2026;
const CASH_TRASH_DAYS = 30;
/** Halaman yang boleh dibuka peran Staf keuangan. */
const STAF_PAGES = ['keuangan.php', 'cek-dobel.php', 'invoice.php', 'invoice-form.php', 'invoice-lihat.php', 'kuitansi-form.php', 'kuitansi-lihat.php', 'akun.php', 'logout.php', 'unduh.php', '404.php'];

function setting(string $k, $default = null)
{
    static $cache = null;
    if ($cache === null) {
        try { $cache = array_column(q_all('SELECT k, v FROM app_settings'), 'v', 'k'); } catch (Throwable) { $cache = []; }
    }
    if (!array_key_exists($k, $cache)) return $default;
    $j = json_decode((string)$cache[$k], true);
    return $j === null && $cache[$k] !== 'null' ? $cache[$k] : $j;
}

function setting_set(string $k, $v): void
{
    q('INSERT INTO app_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$k, json_encode($v, JSON_UNESCAPED_UNICODE)]);
}

/** Sumber dana yang aktif (nama bisa diubah admin; nama kosong = disembunyikan). */
function cash_funds(): array
{
    $names = (array)setting('kas_dana', []);
    $out = [];
    foreach (CASH_FUNDS as $k => $def) {
        $n = trim((string)($names[$k] ?? $def));
        if ($n !== '') $out[$k] = $n;
    }
    return $out;
}

function cash_start_year(): int
{
    return (int)setting('kas_mulai', CASH_START_YEAR);
}

/** Kategori per jenis: in | out (non-biaya) | proyek | ops. Kategori tambahan admin disisipkan sebelum "lain". */
function cash_categories(string $type): array
{
    $base = match ($type) {
        'in'     => CASH_CATS_IN,
        'out'    => CASH_CATS_OUT,
        'proyek' => EXPENSE_CATS_PROJECT,
        'ops'    => EXPENSE_CATS_OPS,
        default  => [],
    };
    if (!in_array($type, ['in', 'out'], true)) return $base;
    $extra = array_values(array_filter(array_map('trim', (array)setting('kas_kat_' . $type, [])), 'strlen'));
    if (!$extra) return $base;
    $last = array_pop($base);
    return array_values(array_unique(array_merge($base, $extra, [$last])));
}

/** Boleh ubah/hapus baris ini? Admin semua; staf hanya miliknya sendiri. */
function cash_can_edit(array $row): bool
{
    $me = current_user();
    if (!$me) return false;
    if ($me['role'] === 'admin') return true;
    return $me['role'] === 'staf' && (int)($row['created_by'] ?? 0) === (int)$me['id'];
}

function can_use_cash(): bool
{
    return in_array(current_user()['role'] ?? '', ['admin', 'staf'], true);
}

/**
 * Semua baris buku kas dalam rentang tanggal, digabung dari cash_tx & expenses.
 * Setiap baris: kind (tx|expense), id, date, dir (in|out), type (in|out|proyek|ops), category, party, description,
 * amount, project_id, project_name, fund, file, created_by, creator, has_tax_invoice, ppn_amount.
 */
function cash_rows(string $from, string $to): array
{
    $tx = q_all("SELECT 'tx' kind, c.id, c.tx_date date, c.direction dir, c.direction type, c.category, c.party, c.description, c.amount,
                        c.project_id, p.name project_name, c.fund, c.file_path, c.original_name, c.created_by, u.name creator, c.created_at,
                        0 has_tax_invoice, 0 ppn_amount
                 FROM cash_tx c LEFT JOIN projects p ON p.id = c.project_id LEFT JOIN users u ON u.id = c.created_by
                 WHERE c.tx_date BETWEEN ? AND ?", [$from, $to]);
    $ex = q_all("SELECT 'expense' kind, e.id, e.expense_date date, 'out' dir, IF(e.project_id IS NULL, 'ops', 'proyek') type, e.category, e.vendor party,
                        e.description, e.amount, e.project_id, p.name project_name, e.fund, e.file_path, e.original_name, e.created_by, u.name creator,
                        e.created_at, e.has_tax_invoice, e.ppn_amount
                 FROM expenses e LEFT JOIN projects p ON p.id = e.project_id LEFT JOIN users u ON u.id = e.created_by
                 WHERE e.expense_date BETWEEN ? AND ?", [$from, $to]);
    $rows = array_merge($tx, $ex);
    // Urut kronologis (untuk saldo berjalan); di tampilan dibalik agar terbaru di atas
    usort($rows, fn($a, $b) => [$a['date'], $a['created_at'], $a['kind'], (int)$a['id']] <=> [$b['date'], $b['created_at'], $b['kind'], (int)$b['id']]);
    return $rows;
}

/** Total masuk & keluar dalam rentang tanggal. */
function cash_sums(string $from, string $to): array
{
    $in = (float)q_val("SELECT COALESCE(SUM(amount),0) FROM cash_tx WHERE direction = 'in' AND tx_date BETWEEN ? AND ?", [$from, $to]);
    $out = (float)q_val("SELECT COALESCE(SUM(amount),0) FROM cash_tx WHERE direction = 'out' AND tx_date BETWEEN ? AND ?", [$from, $to])
         + (float)q_val('SELECT COALESCE(SUM(amount),0) FROM expenses WHERE expense_date BETWEEN ? AND ?', [$from, $to]);
    return ['in' => $in, 'out' => $out];
}

/**
 * Saldo awal tahun. Tahun mulai: dari cash_opening (0 bila belum diisi).
 * Tahun berikutnya: koreksi manual bila ada, selain itu saldo akhir tahun sebelumnya.
 * @return array{amount: float, manual: bool, note: ?string}
 */
function cash_opening(int $year): array
{
    static $memo = [];
    if (isset($memo[$year])) return $memo[$year];
    $start = cash_start_year();
    $row = q_one('SELECT amount, note FROM cash_opening WHERE year = ?', [$year]);
    if ($row || $year <= $start) {
        return $memo[$year] = ['amount' => (float)($row['amount'] ?? 0), 'manual' => (bool)$row, 'note' => $row['note'] ?? null];
    }
    $prev = cash_opening($year - 1);
    $s = cash_sums(($year - 1) . '-01-01', ($year - 1) . '-12-31');
    return $memo[$year] = ['amount' => $prev['amount'] + $s['in'] - $s['out'], 'manual' => false, 'note' => null];
}

/** Tahun yang tersedia di buku kas: dari tahun mulai sampai tahun terakhir yang punya transaksi (minimal tahun ini). */
function cash_years(): array
{
    $start = cash_start_year();
    $max = max((int)date('Y'), (int)q_val('SELECT COALESCE(MAX(YEAR(tx_date)),0) FROM cash_tx'), (int)q_val('SELECT COALESCE(MAX(YEAR(expense_date)),0) FROM expenses'));
    return $max >= $start ? range($max, $start) : [$start];
}

/* ---------- Tempat sampah ---------- */

/** Pindahkan baris ke tempat sampah (file bukti tetap disimpan sampai dihapus permanen). */
function cash_trash_put(string $kind, array $row, string $label): void
{
    $table = $kind === 'tx' ? 'cash_tx' : 'expenses';
    db()->beginTransaction();
    try {
        q('INSERT INTO cash_trash (kind, ref_id, data, label, amount, owner_id, deleted_by) VALUES (?,?,?,?,?,?,?)', [
            $kind, $row['id'], json_encode($row, JSON_UNESCAPED_UNICODE), mb_substr($label, 0, 255), (float)$row['amount'],
            $row['created_by'] ?? null, current_user()['id'] ?? null,
        ]);
        q("DELETE FROM $table WHERE id = ?", [$row['id']]);
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
}

/** Pulihkan dari tempat sampah. @return string|null pesan error */
function cash_trash_restore(array $t): ?string
{
    $data = json_decode((string)$t['data'], true);
    if (!is_array($data)) return 'Data rusak, tidak bisa dipulihkan.';
    $table = $t['kind'] === 'tx' ? 'cash_tx' : 'expenses';
    $cols = array_column(q_all('SELECT column_name c FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ?', [$table]), 'c');
    $data = array_intersect_key($data, array_flip($cols));
    if (!empty($data['project_id']) && !q_val('SELECT COUNT(*) FROM projects WHERE id = ?', [$data['project_id']])) {
        if ($t['kind'] === 'expense') return 'Proyeknya sudah dihapus, biaya ini tidak bisa dipulihkan.';
        $data['project_id'] = null;
    }
    if (!empty($data['created_by']) && !q_val('SELECT COUNT(*) FROM users WHERE id = ?', [$data['created_by']])) $data['created_by'] = null;
    if (q_val("SELECT COUNT(*) FROM $table WHERE id = ?", [$data['id']])) unset($data['id']);
    db()->beginTransaction();
    try {
        q("INSERT INTO $table (`" . implode('`,`', array_keys($data)) . '`) VALUES (' . implode(',', array_fill(0, count($data), '?')) . ')', array_values($data));
        q('DELETE FROM cash_trash WHERE id = ?', [$t['id']]);
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        return 'Gagal memulihkan: ' . $e->getMessage();
    }
    return null;
}

/** Hapus permanen (beserta file bukti). */
function cash_trash_purge(array $t): void
{
    $data = json_decode((string)$t['data'], true) ?: [];
    if (!empty($data['file_path'])) {
        $table = $t['kind'] === 'tx' ? 'cash_tx' : 'expenses';
        // jangan hapus file bila masih dipakai baris lain (mis. setelah dipulihkan dengan id baru)
        if (!q_val("SELECT COUNT(*) FROM $table WHERE file_path = ?", [$data['file_path']])) {
            delete_stored($data['file_path']);
            delete_thumb($data['file_path']);
        }
    }
    q('DELETE FROM cash_trash WHERE id = ?', [$t['id']]);
}

/** Bersihkan otomatis isi tempat sampah yang lebih dari 30 hari. */
function cash_trash_autopurge(): void
{
    if (!empty($_SESSION['_trash_purged']) && $_SESSION['_trash_purged'] > time() - 3600) return;
    $_SESSION['_trash_purged'] = time();
    foreach (q_all('SELECT * FROM cash_trash WHERE deleted_at < (NOW() - INTERVAL ' . CASH_TRASH_DAYS . ' DAY)') as $t) cash_trash_purge($t);
}

/** Label singkat sebuah baris untuk log & tempat sampah. */
function cash_label(array $r, string $type): string
{
    $kind = match ($type) { 'in' => 'Masuk', 'out' => 'Keluar', 'proyek' => 'Biaya proyek', default => 'Biaya kantor' };
    return $kind . ' · ' . ($r['category'] ?? '') . ' · ' . rupiah((float)$r['amount']) . (!empty($r['description']) ? ' · ' . $r['description'] : '');
}
