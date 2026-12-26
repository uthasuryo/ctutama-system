<?php
/** Penyaji file privat dengan pemeriksaan hak akses. */
require __DIR__ . '/_boot.php';
$me = require_login();
$admin = $me['role'] === 'admin';

$type = (string)($_GET['t'] ?? '');
$id = (int)($_GET['id'] ?? 0);
$inline = !empty($_GET['lihat']);

$deny = function (): never {
    not_found();
};
// Staf keuangan hanya boleh mengunduh bukti transaksi (kas & bon)
if ($me['role'] === 'staf' && !in_array($type, ['kas', 'bon', 'invin', 'faktur'], true)) $deny();

if ($type === 'legal') {
    $doc = q_one('SELECT * FROM legal_documents WHERE id = ?', [$id]);
    if (!$doc || (!$admin && !$doc['visible_to_investor'])) $deny();
    log_activity('unduh_legal', $doc['title']);
    send_file(storage_file($doc['file_path']), $doc['original_name'], $doc['mime_type'], $inline);
}

if ($type === 'proyek') {
    $doc = q_one('SELECT * FROM project_documents WHERE id = ?', [$id]);
    if (!$doc || !can_view_project((int)$doc['project_id']) || (!$admin && !$doc['visible_to_investor'])) $deny();
    log_activity('unduh_dok_proyek', $doc['title']);
    send_file(storage_file($doc['file_path']), $doc['original_name'], $doc['mime_type'], $inline);
}

if ($type === 'kas') {
    if (!can_use_cash()) $deny();
    $tx = q_one('SELECT * FROM cash_tx WHERE id = ? AND file_path IS NOT NULL', [$id]);
    if (!$tx) $deny();
    log_activity('unduh_bukti_kas', (string)$tx['id']);
    send_file(storage_file($tx['file_path']), $tx['original_name'], $tx['mime_type'], $inline);
}

if ($type === 'bon') {
    if (!can_use_cash()) $deny(); // bon & rincian biaya hanya untuk admin & staf keuangan
    $ex = q_one('SELECT * FROM expenses WHERE id = ? AND file_path IS NOT NULL', [$id]);
    if (!$ex) $deny();
    log_activity('unduh_bon', (string)$ex['id']);
    send_file(storage_file($ex['file_path']), $ex['original_name'], $ex['mime_type'], $inline);
}

if ($type === 'invin' || $type === 'faktur') {
    if (!can_use_cash()) $deny(); // invoice vendor & faktur pajak: admin & staf keuangan
    $row = q_one('SELECT * FROM ' . ($type === 'invin' ? 'invoices_in' : 'tax_invoices') . ' WHERE id = ? AND file_path IS NOT NULL', [$id]);
    if (!$row) $deny();
    log_activity($type === 'invin' ? 'unduh_invoice_masuk' : 'unduh_faktur', (string)$row['id']);
    send_file(storage_file($row['file_path']), $row['original_name'], $row['mime_type'], $inline);
}

if ($type === 'thumb') {
    $doc = q_one('SELECT * FROM project_documents WHERE id = ?', [$id]);
    if (!$doc || !is_image_mime($doc['mime_type']) || !can_view_project((int)$doc['project_id']) || (!$admin && !$doc['visible_to_investor'])) $deny();
    $src = storage_file($doc['file_path']);
    $thumb = thumb_path($doc['file_path']);
    if (!$src) $deny();
    if (!is_file($thumb) || filemtime($thumb) < filemtime($src)) {
        if (!make_thumb($src, $doc['mime_type'], $thumb)) {
            send_file($src, $doc['original_name'], $doc['mime_type'], true); // GD tidak ada: kirim aslinya
        }
    }
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . filesize($thumb));
    header('Cache-Control: private, max-age=86400');
    header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'");
    readfile($thumb);
    exit;
}

if ($type === 'zip') {
    if (!class_exists('ZipArchive')) exit('Ekstensi ZIP tidak tersedia di server.');
    $p = q_one('SELECT * FROM projects WHERE id = ?', [$id]);
    if (!$p || !can_view_project($id)) $deny();
    $docs = q_all('SELECT * FROM project_documents WHERE project_id = ?' . ($admin ? '' : ' AND visible_to_investor = 1'), [$id]);
    if (!$docs) $deny();
    $tmp = tempnam(sys_get_temp_dir(), 'ctu');
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::OVERWRITE);
    $used = [];
    foreach ($docs as $d) {
        $f = storage_file($d['file_path']);
        if (!$f) continue;
        $name = preg_replace('#[\\\\/:*?"<>|]#', '_', $d['doc_type']) . '/' . $d['original_name'];
        $base = $name; $n = 1;
        while (isset($used[$name])) { $name = preg_replace('/(\.\w+)$/', " ($n)$1", $base); $n++; }
        $used[$name] = true;
        $zip->addFile($f, $name);
    }
    $zip->close();
    log_activity('unduh_zip_proyek', $p['name']);
    $fname = 'Dokumen - ' . preg_replace('#[\\\\/:*?"<>|]#', '', $p['name']) . '.zip';
    register_shutdown_function(fn() => @unlink($tmp));
    send_file($tmp, $fname, 'application/zip');
}

$deny();
