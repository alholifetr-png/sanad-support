<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : dashboard.php
 *  Description : رسوم ومؤشرات الأداء المتقدمة للوحة التحكم (معزولة للشركة)
 *  Version     : 3.0.6
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);

function dashboard_charts(?int $tid = null): string
{
    $id    = $tid ?? tenant_id();
    $since = gmdate('Y-m-d 00:00:00', time() - 13 * 86400);

    $days = [];
    for ($i = 0; $i < 14; $i++) $days[gmdate('Y-m-d', time() - $i * 86400)] = 0;
    foreach (rows('SELECT SUBSTR(created_at, 1, 10) d, COUNT(*) n FROM tickets WHERE tenant_id = ? AND created_at >= ? GROUP BY SUBSTR(created_at, 1, 10)', [$id, $since]) as $r) {
        if (isset($days[$r['d']])) $days[$r['d']] = (int)$r['n'];
    }
    $max  = max(1, ...array_values($days));
    $bars = '';
    $x    = 8;
    foreach ($days as $d => $n) {
        $h = (int)round($n / $max * 110);
        $bars .= '<rect class="bar" x="' . $x . '" y="' . (130 - max(2, $h)) . '" width="26" height="' . max(2, $h) . '" rx="4"><title>' . $d . ': ' . $n . '</title></rect>'
            . '<text x="' . ($x + 13) . '" y="' . (124 - $h) . '">' . ($n ?: '') . '</text>'
            . '<text x="' . ($x + 13) . '" y="147">' . substr($d, 8) . '</text>';
        $x += 36;
    }

    $counts = [];
    foreach (rows('SELECT status, COUNT(*) n FROM tickets WHERE tenant_id = ? GROUP BY status', [$id]) as $r) $counts[$r['status']] = (int)$r['n'];
    $total = max(1, array_sum($counts));
    $dist  = '';
    foreach (STATUS as $k => $label) {
        $n = $counts[$k] ?? 0;
        $dist .= '<div class="dist-row"><span>' . e($label) . '</span><progress max="' . $total . '" value="' . $n . '"></progress><b>' . $n . '</b></div>';
    }

    $waits = [];
    foreach (rows("SELECT t.created_at c, MIN(m.created_at) f FROM tickets t JOIN messages m ON m.ticket_id = t.id AND m.kind IN ('ai','agent') WHERE t.tenant_id = ? AND t.created_at >= ? GROUP BY t.id, t.created_at", [$id, $since]) as $r) {
        $waits[] = max(0, strtotime($r['f']) - strtotime($r['c']));
    }
    sort($waits);
    $median = '—';
    if ($waits) {
        $s = $waits[intdiv(count($waits) - 1, 2)];
        $median = $s < 60 ? "$s ثانية" : ($s < 3600 ? round($s / 60) . ' دقيقة' : round($s / 3600, 1) . ' ساعة');
    }

    $lateCount = 0;
    foreach (rows("SELECT status, priority, updated_at FROM tickets WHERE tenant_id = ? AND status = 'escalated'", [$id]) as $et) {
        if (is_late($et)) $lateCount++;
    }

    $catRows = rows("SELECT COALESCE(c.name, 'غير مصنّف') AS cat_name, COUNT(*) AS n FROM tickets t LEFT JOIN categories c ON c.id = t.category_id WHERE t.tenant_id = ? GROUP BY t.category_id, c.name ORDER BY n DESC LIMIT 6", [$id]);
    $catMax  = max(1, ...array_map(fn($r) => (int)$r['n'], $catRows ?: [['n' => 1]]));
    $catHtml = '';
    foreach ($catRows as $cr) {
        $catHtml .= '<div class="dist-row"><span>' . e($cr['cat_name']) . '</span><progress max="' . $catMax . '" value="' . (int)$cr['n'] . '"></progress><b>' . (int)$cr['n'] . '</b></div>';
    }
    if ($catHtml === '') $catHtml = '<p class="muted">لا توجد تذاكر بعد.</p>';

    $agentRows = rows(
        "SELECT u.name,
                COUNT(t.id) AS total_assigned,
                SUM(CASE WHEN t.status IN ('resolved','closed') THEN 1 ELSE 0 END) AS done_cnt,
                AVG(CASE WHEN t.rating > 0 THEN t.rating ELSE NULL END) AS avg_rating
         FROM users u
         LEFT JOIN tickets t ON t.assigned_to = u.id
         WHERE u.tenant_id = ? AND u.role IN ('admin','agent') AND u.active = 1
         GROUP BY u.id, u.name
         ORDER BY total_assigned DESC, u.name ASC",
        [$id]
    );
    $agentTable = table(
        ['الموظف', 'المُسندة له', 'المحلولة والمغلقة', 'متوسط التقييم'],
        array_map(fn($a) => [
            e($a['name']),
            (int)$a['total_assigned'],
            (int)$a['done_cnt'],
            $a['avg_rating'] ? round((float)$a['avg_rating'], 1) . ' / 5 ★' : '—',
        ], $agentRows),
        'لا يوجد موظفون مسجلون.'
    );

    return '<div class="charts">'
        . '<section class="card"><h3>التذاكر الجديدة خلال 14 يوماً</h3>'
        . '<svg class="chart" viewBox="0 0 512 155" role="img" aria-label="التذاكر الجديدة يومياً">' . $bars . '</svg></section>'
        . '<section class="card"><h3>توزيع الحالات ومؤشر الاستجابة</h3>' . $dist
        . '<p class="muted">وسيط زمن أول رد (آخر 14 يوماً): <strong>' . e($median) . '</strong>'
        . ($lateCount > 0 ? ' · <span class="badge badge-err">تذاكر متأخرة (SLA): ' . $lateCount . '</span>' : ' · <span class="badge badge-ok">الالتزام بـ SLA ممتاز ✔</span>')
        . '</p></section>'
        . '<section class="card"><h3>توزيع التذاكر حسب الأقسام</h3>' . $catHtml . '</section>'
        . '</div>'
        . '<h2>أداء فريق الدعم</h2>' . $agentTable;
}