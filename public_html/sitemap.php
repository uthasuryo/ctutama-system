<?php
/** Peta situs untuk mesin pencari — dibuka lewat /sitemap.xml */
require __DIR__ . '/_boot.php';
header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: public, max-age=3600');

$lastProject = null;
try {
    $lastProject = q_one('SELECT MAX(COALESCE(updated_at, created_at)) AS t FROM projects WHERE is_public = 1 AND status NOT IN (\'peluang\', \'batal\')')['t'] ?? null;
} catch (Throwable $e) {
}
$mtime = fn(string $file) => date('Y-m-d', @filemtime(__DIR__ . '/' . $file) ?: time());
$pages = [
    ['', $mtime('index.php'), '1.0'],
    ['portofolio.php', $lastProject ? substr($lastProject, 0, 10) : $mtime('portofolio.php'), '0.8'],
];
foreach (array_keys(divisions()) as $slug) {
    $pages[] = ['divisi.php?d=' . $slug, $mtime('divisi.php'), '0.9'];
}
$pages[] = ['kontak.php', $mtime('kontak.php'), '0.7'];

echo '<?xml version="1.0" encoding="UTF-8"?>', "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">', "\n";
foreach ($pages as [$path, $mod, $prio]) {
    echo '  <url><loc>', htmlspecialchars(site_url($path), ENT_XML1), '</loc><lastmod>', $mod, '</lastmod><priority>', $prio, '</priority></url>', "\n";
}
echo '</urlset>', "\n";
