<?php
/*
 *  Sanad | سَنَد
 *  --------------------------------------------------------------
 *  File        : dashboard.php
 *  Description : رسوم ومؤشرات لوحة التحكم
 *  Version     : 2.4.0
 *  Author      : خضر الحليفي — https://alrase.site
 *  Copyright   : © alrase.site — جميع الحقوق محفوظة
 *  ==============================================================
 */
declare(strict_types=1);

/* الرسوم SVG لأن سياسة CSP تمنع أنماط style داخل الصفحة */
function dashboard_charts(): string
{
    $since = gmdate('Y-m-d 00:00:00', time() - 13 * 86400);

    $days = [];
    for ($i = 0; $i < 14; $i++) $days[gmdate('Y-m-d', time() - $i * 86400)] = 0;
    foreach (rows('SELECT SUBSTR(created_at, 1, 10) d, COUNT(*) n FROM tickets WHERE created_at >= ? GROUP BY SUBSTR(created_at, 1, 10)', [$since]) as $r) {
        if (isset($days[$r['d']])) $days[$r['d']] = (int)$r['n'];
    }
    $max  = max(1, ...array_values($days));
    $bars = '';
    $x    = 8;
    foreach ($days as $d => $n) { // اليوم في أقصى اليسار (اتجاه عربي)
        $h = (int)round($n / $max * 110);
        $bars .= '<rect class="bar" x="' . $x . '" y="' . (130 - max(2, $h)) . '" width="26" height="' . max(2, $h) . '" rx="4"><title>' . $d . ': ' . $n . '</title></rect>'
            . '<text x="' . ($x + 13) . '" y="' . (124 - $h) . '">' . ($n ?: '') . '</text>'
            . '<text x="' . ($x + 13) . '" y="147">' . substr($d, 8) . '</text>';
        $x += 36;
    }

    $counts = [];
    foreach (rows('SELECT status, COUNT(*) n FROM tickets GROUP BY status') as $r) $counts[$r['status']] = (int)$r['n'];
    $total = max(1, array_sum($counts));
    $dist  = '';
    foreach (STATUS as $k => $label) {
        $n = $counts[$k] ?? 0;
        $dist .= '<div class="dist-row"><span>' . e($label) . '</span><progress max="' . $total . '" value="' . $n . '"></progress><b>' . $n . '</b></div>';
    }

    $waits = [];
    foreach (rows("SELECT t.created_at c, MIN(m.created_at) f FROM tickets t JOIN messages m ON m.ticket_id = t.id AND m.kind IN ('ai','agent') WHERE t.created_at >= ? GROUP BY t.id, t.created_at", [$since]) as $r) {
        $waits[] = max(0, strtotime($r['f']) - strtotime($r['c']));
    }
    sort($waits);
    $median = '—';
    if ($waits) {
        $s = $waits[intdiv(count($waits) - 1, 2)];
        $median = $s < 60 ? "$s ثانية" : ($s < 3600 ? round($s / 60) . ' دقيقة' : round($s / 3600, 1) . ' ساعة');
    }

    return '<div class="charts"><section class="card"><h3>التذاكر الجديدة خلال 14 يوماً</h3>'
        . '<svg class="chart" viewBox="0 0 512 155" role="img" aria-label="التذاكر الجديدة يومياً">' . $bars . '</svg></section>'
        . '<section class="card"><h3>توزيع الحالات</h3>' . $dist
        . '<p class="muted">وسيط زمن أول رد (آخر 14 يوماً): <strong>' . e($median) . '</strong></p></section></div>';
}
