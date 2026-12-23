<?php
declare(strict_types=1);

/* =============================================================
   Sesi & perangkat
   - Tiap login dicatat (perangkat, IP, waktu) di user_sessions.
   - Jumlah perangkat yang boleh masuk bersamaan dibatasi per peran;
     login baru mengeluarkan perangkat terlama.
   - Admin bisa melihat & mengeluarkan perangkat; pengguna bisa
     mengeluarkan perangkat lain miliknya.
   - Tanda "dipakai bersama": banyak perangkat/IP berbeda atau
     dua perangkat aktif bersamaan dari jaringan berbeda.
   ============================================================= */

const SESSION_LIMITS = ['investor' => 2, 'staf' => 3, 'admin' => 5];
const SESSION_TOUCH_SECONDS = 300;

function usess_limit(string $role): int
{
    $custom = (int)setting('batas_perangkat_' . $role, 0);
    return $custom > 0 ? min(10, $custom) : (SESSION_LIMITS[$role] ?? 2);
}

/** Nama perangkat singkat dari user agent, mis. "Chrome · Android". */
function device_label(string $ua): string
{
    $os = match (true) {
        (bool)preg_match('/iPhone/i', $ua) => 'iPhone',
        (bool)preg_match('/iPad/i', $ua) => 'iPad',
        (bool)preg_match('/Android/i', $ua) => 'Android',
        (bool)preg_match('/Windows/i', $ua) => 'Windows',
        (bool)preg_match('/Macintosh|Mac OS X/i', $ua) => 'Mac',
        (bool)preg_match('/CrOS/i', $ua) => 'ChromeOS',
        (bool)preg_match('/Linux/i', $ua) => 'Linux',
        default => 'Perangkat lain',
    };
    $br = match (true) {
        (bool)preg_match('/Edg\//i', $ua) => 'Edge',
        (bool)preg_match('/OPR\/|Opera/i', $ua) => 'Opera',
        (bool)preg_match('/SamsungBrowser/i', $ua) => 'Samsung Internet',
        (bool)preg_match('/Firefox|FxiOS/i', $ua) => 'Firefox',
        (bool)preg_match('/Chrome|CriOS/i', $ua) => 'Chrome',
        (bool)preg_match('/Safari/i', $ua) => 'Safari',
        default => 'Browser',
    };
    return $br . ' · ' . $os;
}

/** Catat sesi baru setelah login; keluarkan perangkat terlama bila melebihi batas. */
function usess_record(int $uid, string $role): void
{
    try {
        $token = bin2hex(random_bytes(32));
        $ua = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
        $ip = client_ip();
        q('INSERT INTO user_sessions (user_id, token_hash, ip, last_ip, user_agent, device) VALUES (?,?,?,?,?,?)',
            [$uid, hash('sha256', $token), $ip, $ip, $ua, device_label($ua)]);
        $_SESSION['_st'] = $token;
        $_SESSION['_seen'] = time();
        $active = q_all('SELECT id FROM user_sessions WHERE user_id = ? AND ended_at IS NULL AND last_seen_at > (NOW() - INTERVAL ' . SESSION_IDLE_SECONDS . ' SECOND) ORDER BY last_seen_at DESC, id DESC', [$uid]);
        $extra = array_slice(array_column($active, 'id'), usess_limit($role));
        if ($extra) {
            q("UPDATE user_sessions SET ended_at = NOW(), end_reason = 'batas' WHERE id IN (" . implode(',', array_map('intval', $extra)) . ')');
            q('INSERT INTO activity_log (user_id, action, detail, ip_address) VALUES (?,?,?,?)', [$uid, 'sesi_dibatasi', count($extra) . ' perangkat lama dikeluarkan', $ip]);
        }
    } catch (Throwable) { /* tabel belum ada saat instalasi awal */ }
}

/**
 * Periksa sesi saat ini masih berlaku. Mengembalikan alasan bila sudah diakhiri dari tempat lain.
 * Sesi lama (sebelum fitur ini) otomatis dicatat.
 */
function usess_validate(array $user): ?string
{
    try {
        $token = (string)($_SESSION['_st'] ?? '');
        if ($token === '') { usess_record((int)$user['id'], $user['role']); return null; }
        $row = q_one('SELECT id, ended_at, end_reason FROM user_sessions WHERE token_hash = ? AND user_id = ?', [hash('sha256', $token), $user['id']]);
        if (!$row) { usess_record((int)$user['id'], $user['role']); return null; }
        if ($row['ended_at']) return (string)$row['end_reason'];
        if (time() - (int)($_SESSION['_seen'] ?? 0) > SESSION_TOUCH_SECONDS) {
            q('UPDATE user_sessions SET last_seen_at = NOW(), last_ip = ? WHERE id = ?', [client_ip(), $row['id']]);
            $_SESSION['_seen'] = time();
        }
    } catch (Throwable) { /* abaikan */ }
    return null;
}

function usess_current_id(): ?int
{
    $token = (string)($_SESSION['_st'] ?? '');
    if ($token === '') return null;
    try { return (int)q_val('SELECT id FROM user_sessions WHERE token_hash = ?', [hash('sha256', $token)]) ?: null; } catch (Throwable) { return null; }
}

/** Akhiri sesi: satu, semua kecuali satu, atau semua milik pengguna. */
function usess_end(int $uid, string $reason, ?int $onlyId = null, ?int $exceptId = null): int
{
    $sql = 'UPDATE user_sessions SET ended_at = NOW(), end_reason = ? WHERE user_id = ? AND ended_at IS NULL';
    $p = [$reason, $uid];
    if ($onlyId) { $sql .= ' AND id = ?'; $p[] = $onlyId; }
    if ($exceptId) { $sql .= ' AND id <> ?'; $p[] = $exceptId; }
    return q($sql, $p)->rowCount();
}

function usess_reason_text(?string $r): string
{
    return match ($r) {
        'batas' => 'Akun ini masuk di perangkat lain, jadi perangkat ini dikeluarkan otomatis.',
        'admin' => 'Sesi ini diakhiri oleh admin.',
        'pengguna' => 'Sesi ini diakhiri dari perangkat lain milik akun ini.',
        'sandi' => 'Kata sandi akun ini diganti. Silakan masuk dengan kata sandi baru.',
        default => 'Sesi berakhir. Silakan masuk kembali.',
    };
}

/** Sesi aktif & riwayat seorang pengguna. */
function user_sessions_active(int $uid): array
{
    return q_all('SELECT * FROM user_sessions WHERE user_id = ? AND ended_at IS NULL AND last_seen_at > (NOW() - INTERVAL ' . SESSION_IDLE_SECONDS . ' SECOND) ORDER BY last_seen_at DESC', [$uid]);
}

function user_sessions_history(int $uid, int $days = 30): array
{
    return q_all('SELECT * FROM user_sessions WHERE user_id = ? AND created_at > (NOW() - INTERVAL ? DAY) ORDER BY created_at DESC LIMIT 60', [$uid, $days]);
}

/**
 * Tanda akun dipakai bersama dalam N hari: jumlah perangkat & jaringan berbeda,
 * dan berapa kali dua perangkat berbeda aktif bersamaan dari jaringan berbeda.
 * @return array{devices:int, networks:int, overlaps:int, suspect:bool}
 */
function user_share_signals(int $uid, int $days = 14): array
{
    $rows = q_all('SELECT device, ip, last_ip, created_at, COALESCE(ended_at, last_seen_at) until_at FROM user_sessions WHERE user_id = ? AND created_at > (NOW() - INTERVAL ? DAY) ORDER BY created_at', [$uid, $days]);
    $net = fn($ip) => preg_match('/^(\d+\.\d+\.\d+)\./', (string)$ip, $m) ? $m[1] : substr((string)$ip, 0, 19); // /24 untuk IPv4, awalan untuk IPv6
    $devices = count(array_unique(array_column($rows, 'device')));
    $networks = count(array_unique(array_map($net, array_merge(array_column($rows, 'ip'), array_column($rows, 'last_ip')))));
    $overlaps = 0;
    for ($i = 0; $i < count($rows); $i++) {
        for ($j = $i + 1; $j < count($rows); $j++) {
            $a = $rows[$i]; $b = $rows[$j];
            if ($a['device'] !== $b['device'] && $net($a['ip']) !== $net($b['ip']) && $b['created_at'] <= $a['until_at']) $overlaps++;
        }
    }
    return ['devices' => $devices, 'networks' => $networks, 'overlaps' => $overlaps, 'suspect' => $overlaps > 0 || $devices >= 4 || $networks >= 5];
}

/** Bersihkan riwayat sesi lebih dari 90 hari (sesekali). */
function usess_gc(): void
{
    if (random_int(1, 50) !== 1) return;
    try { q('DELETE FROM user_sessions WHERE COALESCE(ended_at, last_seen_at) < (NOW() - INTERVAL 90 DAY)'); } catch (Throwable) {}
}
