<?php
/** @var string $pageTitle @var string $active */
$me = current_user();
$active = $active ?? '';
$unread = $me['role'] === 'admin' ? (int)q_val('SELECT COUNT(*) FROM contact_messages WHERE is_read = 0') : 0;
// Lencana menu Investasi: minat baru (admin) / peluang terbuka yang belum ditanggapi (investor)
$invBadge = $me['role'] === 'admin'
    ? (int)q_val("SELECT COUNT(*) FROM project_interests WHERE status = 'baru'")
    : (int)q_val("SELECT COUNT(*) FROM project_offers o JOIN project_investors pi ON pi.project_id = o.project_id AND pi.user_id = ?
                  LEFT JOIN project_interests i ON i.project_id = o.project_id AND i.user_id = pi.user_id
                  WHERE o.status = 'dibuka' AND i.id IS NULL", [$me['id']]);
// Menu dikelompokkan: [judul grup|null, bisa dilipat?, item[]]; item = [href, key, label, icon, adminOnly]
$groups = [
    [null, false, [
        ['index.php', 'dashboard', 'Dasbor', 'home', false],
        ...($me['role'] === 'admin'
            ? [['proyek.php', 'proyek', 'Proyek', 'folder', false], ['investasi.php', 'investasi', 'Investasi', 'trend', false]]
            : [['investasi.php', 'investasi', 'Investasi', 'trend', false], ['proyek.php', 'proyek', 'Proyek', 'folder', false]]),
    ]],
    ['Keuangan', false, [
        ['keuangan.php', 'keuangan', 'Buku Kas', 'book', true],
        ['invoice.php', 'invoice', 'Invoice & Faktur', 'receipt', true],
        ['pengeluaran.php', 'pengeluaran', 'Biaya Kantor', 'wallet', true],
        ['kalkulator.php', 'kalkulator', $me['role'] === 'admin' ? 'Rencana Margin' : 'Rincian Perhitungan', 'calc', false],
        ['pajak.php', 'pajak', 'Pajak Tahunan', 'chart', true],
    ]],
    ['Dokumen', false, [
        ['pengalaman.php', 'pengalaman', 'Daftar Pengalaman', 'award', true],
        ['legal.php', 'legal', 'Dokumen Legal', 'shield', false],
        ['pesan.php', 'pesan', 'Pesan Masuk', 'mail', true],
    ]],
    ['Sistem', true, [
        ['pengguna.php', 'pengguna', 'Pengguna', 'users', true],
        ['penyimpanan.php', 'penyimpanan', 'Penyimpanan', 'disk', true],
        ['sistem.php', 'sistem', 'Info Sistem', 'chip', true],
        ['aktivitas.php', 'aktivitas', 'Log Aktivitas', 'clock', true],
    ]],
];
// Staf keuangan: hanya Buku Kas
if ($me['role'] === 'staf') $groups = [[null, false, [['keuangan.php', 'keuangan', 'Buku Kas', 'book', false], ['invoice.php', 'invoice', 'Invoice & Faktur', 'receipt', false]]]];
// Investor: menunya sedikit, tanpa judul grup
$showGroupTitles = $me['role'] === 'admin';
?><!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($docTitle ?? (($pageTitle ?? 'Portal') . ' · Portal CTU')) ?></title>
<link rel="icon" type="image/png" href="<?= asset('img/favicon.png') ?>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=Space+Grotesk:wght@600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= asset('css/app.css') ?>">
</head>
<body<?php if (in_array($me['role'], ['admin', 'staf'], true)): ?> data-chunk-url="<?= e(url('upload-chunk.php')) ?>" data-chunk-size="<?= chunk_size_bytes() ?>" data-max-upload="<?= max_upload_bytes() ?>" data-csrf="<?= e(csrf_token()) ?>" data-dup-url="<?= e(url('cek-dobel.php')) ?>"<?php endif; ?>>
<div class="shell">
  <aside class="side" id="side">
    <a class="side__brand" href="<?= url($me['role'] === 'staf' ? 'keuangan.php' : 'index.php') ?>">
      <img src="<?= asset('img/logo-mark.svg') ?>" alt="" width="30" height="34">
      <span><b>CTU</b> Portal</span>
    </a>
    <nav class="side__nav">
      <?php foreach ($groups as [$gTitle, $foldable, $items]):
        $items = array_values(array_filter($items, fn($it) => !$it[4] || $me['role'] === 'admin'));
        if (!$items) continue;
        $hasActive = in_array($active, array_column($items, 1), true);
        ob_start();
        foreach ($items as [$href, $key, $label, $ic]): ?>
        <a href="<?= url($href) ?>" class="<?= $active === $key ? 'is-active' : '' ?>"<?= $active === $key ? ' aria-current="page"' : '' ?>>
          <?= icon($ic, 19) ?><span><?= e($label) ?></span>
          <?php if ($key === 'pesan' && $unread): ?><em class="badge"><?= $unread ?></em><?php endif; ?>
          <?php if ($key === 'investasi' && $invBadge): ?><em class="badge"><?= $invBadge ?></em><?php endif; ?>
        </a>
        <?php endforeach;
        $links = ob_get_clean();
        if ($gTitle && $showGroupTitles && $foldable): ?>
          <details class="side__grp side__grp--fold" <?= $hasActive ? 'open' : '' ?>>
            <summary><?= e($gTitle) ?><?= icon('chevron-down', 14) ?></summary>
            <?= $links ?>
          </details>
        <?php elseif ($gTitle && $showGroupTitles): ?>
          <div class="side__grp"><span class="side__label"><?= e($gTitle) ?></span><?= $links ?></div>
        <?php else: ?>
          <div class="side__grp"><?= $links ?></div>
        <?php endif;
      endforeach; ?>
    </nav>
    <div class="side__foot">
      <a href="<?= site_url('') ?>" target="_blank" rel="noopener"><?= icon('globe', 18) ?><span>Lihat Website</span></a>
      <?php if ($me['role'] === 'admin'): ?><span class="side__ver">Versi <?= e(app_version()['commit']) ?><?= app_version()['date'] ? ' · ' . e(tgl(app_version()['date'])) : '' ?></span><?php endif; ?>
    </div>
  </aside>
  <div class="side__scrim" id="sideScrim"></div>

  <div class="main">
    <header class="top">
      <button class="top__menu" id="sideToggle" aria-label="Menu"><?= icon('menu', 22) ?></button>
      <h1 class="top__title"><?= e($pageTitle ?? '') ?></h1>
      <div class="top__user">
        <a href="<?= url('akun.php') ?>" class="avatar" title="Akun saya"><?= e(mb_strtoupper(mb_substr($me['name'], 0, 1))) ?></a>
        <div class="top__who"><b><?= e($me['name']) ?></b><small><?= $me['role'] === 'admin' ? 'Administrator' : 'Investor' ?></small></div>
        <form method="post" action="<?= url('logout.php') ?>"><?= csrf_field() ?><button class="iconbtn" title="Keluar" aria-label="Keluar"><?= icon('logout', 19) ?></button></form>
      </div>
    </header>
    <div class="content">
      <?php foreach (flashes() as $fl): ?>
        <div class="alert alert--<?= e($fl["type"]) ?>"><?= icon($fl["type"] === "success" ? "check" : "alert", 18) ?> <span><?= e($fl["message"]) ?></span></div>
      <?php endforeach; ?>
