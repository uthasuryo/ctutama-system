<?php
/**
 * Cek kemungkinan biaya tercatat dua kali, dipanggil sebelum bon baru disimpan (Buku Kas, tab Biaya, Biaya kantor).
 * Mengembalikan biaya yang nominalnya mirip dan tanggalnya dekat:
 *  - biaya yang dibuat dari invoice masuk yang sudah dilunasi (±Rp1.000 / 0,5%, ±60 hari)
 *  - bon yang sama persis (nominal sama, tanggal sama atau selisih ≤ 3 hari)
 */
require __DIR__ . '/_boot.php';
$me = require_login();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (!can_use_cash()) { http_response_code(403); echo json_encode(['ok' => false]); exit; }

$amount = parse_rupiah((string)($_GET['amount'] ?? '')) ?? 0;
$date = (string)($_GET['date'] ?? '');
if ($amount <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) { echo json_encode(['ok' => true, 'items' => []]); exit; }
$tol = max(1000, $amount * 0.005);

$items = [];
// 1) Sudah tercatat lewat invoice masuk
foreach (q_all("SELECT e.id, e.expense_date, e.amount, e.vendor, e.description, i.vendor inv_vendor, i.number inv_no, i.paid_date, p.name project_name
                FROM invoices_in i JOIN expenses e ON e.id = i.expense_id LEFT JOIN projects p ON p.id = e.project_id
                WHERE ABS(e.amount - ?) <= ? AND e.expense_date BETWEEN DATE_SUB(?, INTERVAL 60 DAY) AND DATE_ADD(?, INTERVAL 60 DAY)
                ORDER BY ABS(e.amount - ?), ABS(DATEDIFF(e.expense_date, ?)) LIMIT 3", [$amount, $tol, $date, $date, $amount, $date]) as $r) {
    $items[(int)$r['id']] = [
        'kind'  => 'invoice',
        'text'  => 'Invoice ' . $r['inv_vendor'] . ($r['inv_no'] ? ' ' . $r['inv_no'] : '') . ' · ' . rupiah($r['amount']) . ' · dibayar ' . tgl($r['paid_date'] ?: $r['expense_date']),
        'where' => $r['project_name'] ?: 'Biaya kantor',
    ];
}
// 2) Bon yang sama persis (salah ketik dua kali)
foreach (q_all("SELECT e.id, e.expense_date, e.amount, e.vendor, e.description, p.name project_name FROM expenses e LEFT JOIN projects p ON p.id = e.project_id
                WHERE ABS(e.amount - ?) < 1 AND ABS(DATEDIFF(e.expense_date, ?)) <= 3 ORDER BY e.id DESC LIMIT 3", [$amount, $date]) as $r) {
    if (isset($items[(int)$r['id']])) continue;
    $items[(int)$r['id']] = [
        'kind'  => 'same',
        'text'  => ($r['vendor'] ?: $r['description'] ?: 'Biaya') . ' · ' . rupiah($r['amount']) . ' · ' . tgl($r['expense_date']),
        'where' => $r['project_name'] ?: 'Biaya kantor',
    ];
}
echo json_encode(['ok' => true, 'items' => array_values($items)]);
