<?php
declare(strict_types=1);

/**
 * Penawaran investasi per proyek dan minat investor.
 * Semua angka untuk investor dihitung dari perhitungan margin proyek yang tersimpan,
 * lalu diterjemahkan ke bahasa sederhana: modal, imbal hasil, durasi, risiko.
 */

function offer_statuses(): array
{
    return [
        'draft'     => ['Draf', 'Belum terlihat investor'],
        'dibuka'    => ['Dibuka', 'Sedang mencari investor'],
        'terpenuhi' => ['Modal terpenuhi', 'Kebutuhan modal sudah tercukupi'],
        'ditutup'   => ['Ditutup', 'Penawaran sudah tidak berlaku'],
    ];
}

function offer_confidence(): array
{
    return [
        'kasar'    => ['Estimasi kasar', 'Harga dari principal/vendor belum keluar dan penawaran ke klien belum dikirim. Angka bisa berubah, karena itu ditampilkan sebagai rentang.'],
        'estimasi' => ['Estimasi', 'Harga vendor sudah ada, tetapi nilai kontrak dengan klien belum final. Angka masih bisa sedikit berubah.'],
        'pasti'    => ['Berdasarkan kontrak', 'Nilai proyek sudah disepakati dalam kontrak/PO. Perhitungan sudah final; risiko utama tinggal pelaksanaan dan pembayaran klien.'],
    ];
}

function interest_statuses(): array
{
    return [
        'baru'      => 'Baru',
        'dihubungi' => 'Sudah dihubungi',
        'komitmen'  => 'Komitmen',
        'batal'     => 'Batal',
    ];
}

function offer_get(int $projectId): ?array
{
    return q_one('SELECT * FROM project_offers WHERE project_id = ?', [$projectId]);
}

/** Investor hanya melihat penawaran proyek yang dibagikan kepadanya dan sudah tidak berstatus draf. */
function can_view_offer(int $projectId, ?array $offer = null): bool
{
    $u = current_user();
    if (!$u) return false;
    if ($u['role'] === 'admin') return true;
    $offer ??= offer_get($projectId);
    return $offer && $offer['status'] !== 'draft' && can_view_project($projectId);
}

/** Hasil perhitungan margin lengkap (dihitung ulang dari isian tersimpan) atau null. */
function offer_calc(int $projectId): ?array
{
    $row = project_margin($projectId);
    if (!$row) return null;
    $in = margin_normalize(json_decode((string)$row['inputs'], true) ?: []);
    return ['in' => $in, 'c' => margin_calc($in), 'row' => $row];
}

/**
 * Angka utama untuk investor.
 * roiLow/roiMid/roiHigh = imbal hasil untuk seluruh durasi, sebagai pecahan dari modal (0,12 = 12%).
 */
function offer_numbers(array $o, ?array $calc): array
{
    $cap = (float)$o['capital_needed'];
    $months = max(1, (int)$o['duration_months']);
    $np = $calc ? (float)$calc['c']['np'] : null;
    $n = ['cap' => $cap, 'months' => $months, 'np' => $np, 'ready' => true, 'pool' => null, 'cover' => null,
          'roiLow' => null, 'roiMid' => null, 'roiHigh' => null, 'ranged' => $o['confidence'] !== 'pasti'];

    if ($o['scheme'] === 'tetap') {
        $r = (float)$o['fixed_return_pct'] / 100;
        $n['roiLow'] = $n['roiMid'] = $n['roiHigh'] = $r;
        $n['ranged'] = false;
        $n['pool'] = $cap * $r;
        // Berapa kali laba proyek menutup kewajiban imbal hasil (ukuran keamanan)
        if ($np !== null && $n['pool'] > 0) $n['cover'] = $np / $n['pool'];
        $n['ready'] = $cap > 0 && $r > 0;
    } else {
        $share = (float)$o['investor_share_pct'] / 100;
        if ($np === null || $cap <= 0 || $share <= 0) {
            $n['ready'] = false;
        } else {
            $n['pool'] = $np * $share;
            $n['roiMid'] = $n['pool'] / $cap;
            if ($n['ranged']) {
                $a = $np * (1 - (int)$o['range_down_pct'] / 100) * $share / $cap;
                $b = $np * (1 + (int)$o['range_up_pct'] / 100) * $share / $cap;
                $n['roiLow'] = min($a, $b);
                $n['roiHigh'] = max($a, $b);
            } else {
                $n['roiLow'] = $n['roiHigh'] = $n['roiMid'];
            }
        }
    }
    $n['yearLow'] = $n['roiLow'] !== null ? $n['roiLow'] * 12 / $months : null;
    $n['yearHigh'] = $n['roiHigh'] !== null ? $n['roiHigh'] * 12 / $months : null;
    return $n;
}

/** Jumlah minat & komitmen yang masuk untuk sebuah penawaran. */
function offer_funding(int $projectId): array
{
    $r = q_one("SELECT COALESCE(SUM(IF(status = 'komitmen', amount, 0)), 0) komitmen,
                       COALESCE(SUM(IF(status IN ('baru','dihubungi','komitmen'), amount, 0)), 0) minat,
                       SUM(status IN ('baru','dihubungi','komitmen')) jumlah
                FROM project_interests WHERE project_id = ?", [$projectId]);
    return ['komitmen' => (float)$r['komitmen'], 'minat' => (float)$r['minat'], 'jumlah' => (int)$r['jumlah']];
}

/** Persen dengan koma: 0.1234 → "12,3%". */
function pct($fraction, int $dec = 1): string
{
    if ($fraction === null) return '–';
    $v = $fraction * 100;
    $s = number_format($v, $dec, ',', '.');
    $s = preg_replace('/,0+$/', '', $s);
    return $s . '%';
}

/** Rentang persen: "8 – 13%" atau "12%" bila sama. */
function pct_range(?float $lo, ?float $hi, int $dec = 1): string
{
    if ($lo === null) return '–';
    if ($hi === null || abs($hi - $lo) < 0.0005) return pct($lo, $dec);
    return rtrim(pct($lo, $dec), '%') . ' – ' . pct($hi, $dec);
}

function months_h(int $m): string
{
    return $m % 12 === 0 && $m >= 12 ? ($m / 12) . ' tahun' : $m . ' bulan';
}

/** Daftar penawaran: admin melihat semua, investor hanya yang dibagikan & bukan draf (beserta minatnya sendiri). */
function offers_for(array $me): array
{
    $admin = $me['role'] === 'admin';
    $uid = (int)$me['id'];
    $sql = 'SELECT o.*, p.name, p.division, p.client, p.status pstatus,
                   (SELECT COALESCE(SUM(amount),0) FROM project_interests i WHERE i.project_id = o.project_id AND i.status = "komitmen") komitmen,
                   (SELECT COUNT(*) FROM project_interests i WHERE i.project_id = o.project_id AND i.status IN ("baru","dihubungi","komitmen")) peminat,
                   (SELECT COUNT(*) FROM project_interests i WHERE i.project_id = o.project_id AND i.status = "baru") baru' .
           ($admin ? '' : ', mi.amount my_amount, mi.status my_status') . '
            FROM project_offers o JOIN projects p ON p.id = o.project_id' .
           ($admin ? '' : ' JOIN project_investors pi ON pi.project_id = o.project_id AND pi.user_id = ?
            LEFT JOIN project_interests mi ON mi.project_id = o.project_id AND mi.user_id = pi.user_id
            WHERE o.status <> "draft"') . '
            ORDER BY FIELD(o.status, "dibuka", "draft", "terpenuhi", "ditutup"), COALESCE(o.deadline, "9999-12-31"), o.updated_at DESC';
    return q_all($sql, $admin ? [] : [$uid]);
}

/** HTML kartu satu penawaran (daftar investasi & dasbor). */
function offer_card(array $o, bool $admin): string
{
    $d = divisions()[$o['division']];
    $calc = offer_calc((int)$o['project_id']);
    $n = offer_numbers($o, $calc);
    $cap = (float)$o['capital_needed'];
    $fundPct = $cap > 0 ? min(100, (float)$o['komitmen'] / $cap * 100) : 0;
    if ($o['status'] === 'terpenuhi') $fundPct = 100;
    $daysLeft = $o['deadline'] ? (int)floor((strtotime($o['deadline']) - strtotime('today')) / 86400) : null;
    $href = url(($admin ? 'penawaran.php?proyek=' : 'investasi-detail.php?id=') . $o['project_id']);
    ob_start(); ?>
    <li>
      <a class="ocard <?= in_array($o['status'], ['ditutup', 'terpenuhi'], true) ? 'is-past' : '' ?>" href="<?= $href ?>" style="--dc:<?= e($d['color']) ?>">
        <span class="ocard__top">
          <span class="divmark"><?= icon($d['icon'], 17) ?></span>
          <span class="ocard__name"><b><?= e($o['name']) ?></b><small><?= e($o['client'] ?: $d['name']) ?></small></span>
          <?php if ($admin): ?><span class="ostat ostat--<?= e($o['status']) ?>"><?= e(offer_statuses()[$o['status']][0]) ?></span>
          <?php elseif ($o['status'] !== 'dibuka'): ?><span class="ostat ostat--<?= e($o['status']) ?>"><?= e(offer_statuses()[$o['status']][0]) ?></span><?php endif; ?>
        </span>
        <span class="ocard__roi">
          <small>Perkiraan imbal hasil</small>
          <b><?= $n['ready'] ? e(pct_range($n['roiLow'], $n['roiHigh'])) : '–' ?></b>
          <span>dalam ±<?= e(months_h($n['months'])) ?> · <?= $o['scheme'] === 'tetap' ? 'imbal hasil tetap' : 'bagi hasil' ?><?= $o['confidence'] !== 'pasti' ? ' · ' . e(mb_strtolower(offer_confidence()[$o['confidence']][0])) : '' ?></span>
        </span>
        <span class="ocard__facts">
          <span><small>Modal dibutuhkan</small><b><?= rupiah($cap, true) ?></b></span>
          <span><small><?= $o['min_ticket'] ? 'Minimal' : 'Batas waktu' ?></small><b><?= $o['min_ticket'] ? rupiah((float)$o['min_ticket'], true) : ($o['deadline'] ? e(tgl($o['deadline'])) : '–') ?></b></span>
        </span>
        <?php if ($fundPct > 0): ?>
          <span class="ocard__fund"><span class="fundbar__track"><i style="width:<?= round($fundPct, 1) ?>%"></i></span><small><?= number_format($fundPct, 0, ',', '.') ?>% terkumpul</small></span>
        <?php endif; ?>
        <span class="ocard__foot">
          <?php if ($admin): ?>
            <span><?= (int)$o['peminat'] ?> peminat<?= $o['baru'] ? ' · <em class="badge">' . (int)$o['baru'] . ' baru</em>' : '' ?></span>
            <span class="link">Atur →</span>
          <?php else: ?>
            <?php if (!empty($o['my_amount']) && $o['my_status'] !== 'batal'): ?>
              <span class="ocard__mine"><?= icon('check-circle', 15) ?> Minat Anda <?= rupiah((float)$o['my_amount'], true) ?></span>
            <?php elseif ($o['status'] === 'dibuka' && $daysLeft !== null && $daysLeft >= 0): ?>
              <span class="<?= $daysLeft <= 7 ? 'is-soon' : 'muted' ?>"><?= icon('clock', 14) ?> <?= $daysLeft === 0 ? 'Hari terakhir' : $daysLeft . ' hari lagi' ?></span>
            <?php else: ?><span></span><?php endif; ?>
            <span class="link">Lihat ringkasan →</span>
          <?php endif; ?>
        </span>
      </a>
    </li>
    <?php return (string)ob_get_clean();
}
