<?php
/**
 * Penerima potongan file (upload bertahap) — admin & staf keuangan.
 * POST (multipart): id (32 hex), offset, size, name, chunk (file) + header X-CSRF-Token. GET ?ping untuk cek koneksi.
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
if (!$me || !in_array($me['role'], ['admin', 'staf'], true)) $fail(403, 'Sesi berakhir. Silakan masuk lagi.');
// GET ?ping: cek koneksi & sesi sebelum formulir dikirim
if (isset($_GET['ping']) || isset($_POST['cek'])) { echo json_encode(['ok' => true]); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $fail(405, 'Metode tidak diizinkan.');
$tok = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if ($tok === '' || !hash_equals(csrf_token(), $tok)) $fail(403, 'Sesi formulir kedaluwarsa. Muat ulang halaman.');
if (post_too_large()) $fail(413, 'Potongan terlalu besar untuk server.');

/* Protokol berbasis posisi byte (offset): potongan boleh berbeda ukuran (klien menyesuaikan
   dengan kecepatan jaringan) dan pengiriman ulang potongan yang sudah diterima aman. */
$id     = (string)($_POST['id'] ?? '');
$offset = (int)($_POST['offset'] ?? -1);
$size   = (int)($_POST['size'] ?? -1);
$name   = basename(str_replace('\\', '/', (string)($_POST['name'] ?? '')));
if (!preg_match('/^[a-f0-9]{32}$/', $id) || $offset < 0 || $size < 1 || $offset >= $size || $name === '') {
    $fail(400, 'Permintaan tidak valid.');
}
if ($size > max_upload_bytes()) $fail(413, 'Ukuran file maksimal ' . config('max_upload_mb', 25) . ' MB.');
$c = $_FILES['chunk'] ?? null;
if (!$c || $c['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($c['tmp_name'])) $fail(400, 'Potongan file gagal diterima. Mencoba lagi…');
$len = (int)$c['size'];
if ($len < 1 || $offset + $len > $size) $fail(400, 'Ukuran potongan tidak sesuai.');

// Bersihkan sisa upload yang ditinggalkan (> 24 jam)
if (random_int(1, 20) === 1) {
    foreach (glob(chunk_dir() . '/u*') ?: [] as $old) {
        if (filemtime($old) < time() - 86400) @unlink($old);
    }
}

$p = chunk_paths($id);
$lock = fopen($p['meta'] . '.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX)) $fail(500, 'Folder penyimpanan tidak dapat ditulis. Periksa izin folder storage.');
$meta = is_file($p['meta']) ? json_decode((string)file_get_contents($p['meta']), true) : null;
if ($offset === 0 && (!$meta || (int)$meta['received'] === 0 || $meta['size'] !== $size)) {
    @unlink($p['part']); @unlink($p['done']);
    $meta = ['name' => mb_substr($name, 0, 250), 'size' => $size, 'received' => 0];
} elseif (!$meta || $meta['size'] !== $size) {
    $fail(409, 'Upload terputus terlalu lama. Ulangi dari awal.');
}
$received = (int)$meta['received'];
$reply = fn(int $r) => json_encode(['ok' => true, 'received' => $r, 'done' => $r === $size, 'token' => $r === $size ? $id : null]);
if ($offset + $len <= $received) { echo $reply($received); exit; }       // sudah diterima (pengiriman ulang)
if ($offset !== $received) { http_response_code(409); echo json_encode(['ok' => false, 'error' => 'resume', 'received' => $received]); exit; }

$in = fopen($c['tmp_name'], 'rb');
$out = fopen($p['part'], 'ab');
if (!$in || !$out) $fail(500, 'Folder penyimpanan tidak dapat ditulis. Periksa izin folder storage.');
stream_copy_to_stream($in, $out);
fclose($in); fclose($out);
clearstatcache(true, $p['part']);
$received = (int)filesize($p['part']);
if ($received !== $offset + $len) { @unlink($p['part']); @unlink($p['meta']); $fail(400, 'File tidak utuh. Ulangi unggahan.'); }
if ($received === $size) rename($p['part'], $p['done']);
$meta['received'] = $received;
file_put_contents($p['meta'], json_encode($meta));
flock($lock, LOCK_UN); fclose($lock);
if ($received === $size) @unlink($p['meta'] . '.lock');
echo $reply($received);
