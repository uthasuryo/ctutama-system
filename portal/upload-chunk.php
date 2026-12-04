<?php
/**
 * Penerima potongan file (upload bertahap) — hanya admin.
 * POST (multipart): id (32 hex), index, total, name, size, chunk (file) + header X-CSRF-Token.
 * Balasan JSON. Potongan terakhir menghasilkan file .done yang dipakai formulir lewat <field>__chunked[].
 */
require __DIR__ . '/_boot.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$fail = function (int $code, string $msg): never {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
};

$me = current_user();
if (!$me || $me['role'] !== 'admin') $fail(403, 'Sesi berakhir. Silakan masuk lagi.');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $fail(405, 'Metode tidak diizinkan.');
$tok = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if ($tok === '' || !hash_equals(csrf_token(), $tok)) $fail(403, 'Sesi formulir kedaluwarsa. Muat ulang halaman.');
if (post_too_large()) $fail(413, 'Potongan terlalu besar untuk server.');

$id    = (string)($_POST['id'] ?? '');
$index = (int)($_POST['index'] ?? -1);
$total = (int)($_POST['total'] ?? 0);
$size  = (int)($_POST['size'] ?? -1);
$name  = basename(str_replace('\\', '/', (string)($_POST['name'] ?? '')));
if (!preg_match('/^[a-f0-9]{32}$/', $id) || $total < 1 || $total > 20000 || $index < 0 || $index >= $total || $size < 0 || $name === '') {
    $fail(400, 'Permintaan tidak valid.');
}
if ($size > max_upload_bytes()) $fail(413, 'Ukuran file maksimal ' . config('max_upload_mb', 25) . ' MB.');
$c = $_FILES['chunk'] ?? null;
if (!$c || $c['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($c['tmp_name'])) $fail(400, 'Potongan file gagal diterima. Mencoba lagi…');

// Bersihkan sisa upload yang ditinggalkan (> 24 jam)
if (random_int(1, 20) === 1) {
    foreach (glob(chunk_dir() . '/u*') ?: [] as $old) {
        if (filemtime($old) < time() - 86400) @unlink($old);
    }
}

$p = chunk_paths($id);
$meta = is_file($p['meta']) ? json_decode((string)file_get_contents($p['meta']), true) : null;
if ($index === 0) {
    @unlink($p['part']); @unlink($p['done']);
    $meta = ['name' => mb_substr($name, 0, 250), 'size' => $size, 'total' => $total, 'next' => 0];
} elseif (!$meta || $meta['size'] !== $size || $meta['total'] !== $total) {
    $fail(409, 'Upload terputus terlalu lama. Ulangi dari awal.');
}
if ($index < $meta['next']) {
    echo json_encode(['ok' => true, 'next' => $meta['next']]); // potongan ini sudah diterima (pengiriman ulang)
    exit;
}
if ($index > $meta['next']) $fail(409, 'Urutan potongan tidak sesuai.');

$in = fopen($c['tmp_name'], 'rb');
$out = fopen($p['part'], 'ab');
if (!$in || !$out) $fail(500, 'Folder penyimpanan tidak dapat ditulis. Periksa izin folder storage.');
stream_copy_to_stream($in, $out);
fclose($in); fclose($out);
clearstatcache(true, $p['part']);
if (filesize($p['part']) > $size) { @unlink($p['part']); $fail(400, 'Ukuran file tidak sesuai.'); }

$meta['next'] = $index + 1;
if ($meta['next'] === $total) {
    if (filesize($p['part']) !== $size) { @unlink($p['part']); @unlink($p['meta']); $fail(400, 'File tidak utuh. Ulangi unggahan.'); }
    rename($p['part'], $p['done']);
}
file_put_contents($p['meta'], json_encode($meta));
echo json_encode(['ok' => true, 'next' => $meta['next'], 'done' => $meta['next'] === $total, 'token' => $meta['next'] === $total ? $id : null]);
