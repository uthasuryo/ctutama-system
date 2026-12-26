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
    $rows = q_all('SELECT invoice_id, SUM(amount) a, SUM(pph) p, MAX(pay_date) last FROM invoice_out_payments
                   WHERE invoice_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') GROUP BY invoice_id', $ids);
    $out = [];
    foreach ($rows as $r) $out[(int)$r['invoice_id']] = ['amount' => (float)$r['a'], 'pph' => (float)$r['p'], 'last' => $r['last']];
    return $out;
}

/**
 * Status invoice keluar.
 * @return array{0:string,1:string,2:string} [kode, label, kelas tag]
 */
function inv_state(array $inv, array $paid = []): array
{
    if ($inv['status'] === 'batal') return ['batal', 'Batal', 'tag'];
    $got = ($paid['amount'] ?? 0) + ($paid['pph'] ?? 0);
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
