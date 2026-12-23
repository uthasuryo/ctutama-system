<?php
declare(strict_types=1);

/* =============================================================
   Verifikasi 2 langkah (TOTP, RFC 6238) — kompatibel dengan
   Google Authenticator, Microsoft Authenticator, Authy, dll.
   ============================================================= */

const TOTP_DIGITS = 6;
const TOTP_PERIOD = 30;
const TOTP_MAX_FAIL = 5; // per 15 menit per akun

function b32_encode(string $bin): string
{
    $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($bin) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    $out = '';
    foreach (str_split($bits, 5) as $chunk) $out .= $alpha[bindec(str_pad($chunk, 5, '0'))];
    return $out;
}

function b32_decode(string $b32): string
{
    $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $b32 = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $b32));
    $bits = '';
    foreach (str_split($b32) as $c) { $v = strpos($alpha, $c); if ($v === false) continue; $bits .= str_pad(decbin($v), 5, '0', STR_PAD_LEFT); }
    $out = '';
    foreach (str_split($bits, 8) as $byte) if (strlen($byte) === 8) $out .= chr(bindec($byte));
    return $out;
}

function totp_new_secret(): string
{
    return b32_encode(random_bytes(20));
}

function totp_code(string $secret, int $step): string
{
    $h = hash_hmac('sha1', pack('N*', 0, $step), b32_decode($secret), true);
    $o = ord($h[19]) & 0x0F;
    $n = ((ord($h[$o]) & 0x7F) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
    return str_pad((string)($n % (10 ** TOTP_DIGITS)), TOTP_DIGITS, '0', STR_PAD_LEFT);
}

/** Cocokkan kode (toleransi ±1 periode). Mengembalikan langkah waktu yang cocok, atau null. */
function totp_match(string $secret, string $code, int $notAfterStep = 0): ?int
{
    $code = preg_replace('/\D/', '', $code);
    if (strlen($code) !== TOTP_DIGITS) return null;
    $now = intdiv(time(), TOTP_PERIOD);
    foreach ([0, -1, 1] as $d) {
        $s = $now + $d;
        if ($s <= $notAfterStep) continue; // kode yang sudah dipakai tidak bisa dipakai ulang
        if (hash_equals(totp_code($secret, $s), $code)) return $s;
    }
    return null;
}

function totp_uri(string $secret, string $email): string
{
    $issuer = 'Portal CTU';
    return 'otpauth://totp/' . rawurlencode($issuer . ':' . $email) . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer) . '&digits=' . TOTP_DIGITS . '&period=' . TOTP_PERIOD;
}

/** 8 kode cadangan sekali pakai: [teks untuk ditampilkan sekali, daftar hash untuk disimpan]. */
function totp_recovery_codes(): array
{
    $plain = $hashed = [];
    for ($i = 0; $i < 8; $i++) {
        $c = strtoupper(bin2hex(random_bytes(5)));
        $c = substr($c, 0, 5) . '-' . substr($c, 5, 5);
        $plain[] = $c;
        $hashed[] = password_hash($c, PASSWORD_DEFAULT);
    }
    return [$plain, $hashed];
}

/**
 * Verifikasi kode login untuk pengguna: kode authenticator atau kode cadangan.
 * @return string|null null bila berhasil, pesan error bila gagal
 */
function totp_verify_user(array $u, string $input): ?string
{
    $key = 'u:' . $u['id'];
    if (throttle_count('totp_fail', $key, 900) >= TOTP_MAX_FAIL) return 'Terlalu banyak kode salah. Coba lagi dalam 15 menit.';
    $input = trim($input);
    $step = totp_match((string)$u['totp_secret'], $input, (int)($u['totp_last_step'] ?? 0));
    if ($step !== null) {
        q('UPDATE users SET totp_last_step = ? WHERE id = ?', [$step, $u['id']]);
        throttle_clear('totp_fail', $key);
        return null;
    }
    // Kode cadangan (format XXXXX-XXXXX)
    $norm = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $input));
    if (strlen($norm) === 10) {
        $codes = json_decode((string)($u['totp_recovery'] ?? '[]'), true) ?: [];
        foreach ($codes as $i => $h) {
            if (password_verify(substr($norm, 0, 5) . '-' . substr($norm, 5), $h)) {
                unset($codes[$i]);
                q('UPDATE users SET totp_recovery = ? WHERE id = ?', [json_encode(array_values($codes)), $u['id']]);
                log_activity('kode_cadangan_dipakai', count($codes) . ' tersisa');
                throttle_clear('totp_fail', $key);
                return null;
            }
        }
    }
    throttle_hit('totp_fail', $key);
    return 'Kode salah atau sudah kedaluwarsa.';
}
