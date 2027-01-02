<?php
/*
 *  Sanad | سَنَد — reports.php
 *  تقارير الأداء بفترة مخصصة وتصدير CSV (معزولة للشركة)
 */
declare(strict_types=1);

/** الفترة المطلوبة (UTC): آخر 30 يوماً افتراضياً، وبحد أقصى 366 يوماً. */
function report_range(mixed $from, mixed $to): array
{
    $parse = function (mixed $v, string $def): string {
        if (!is_string($v)) return $def;
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v, new DateTimeZone('UTC'));
        return $d && $d->format('Y-m-d') === $v ? $v : $def;
    };
    $to   = $parse($to, gmdate('Y-m-d'));
    $from = $parse($from, gmdate('Y-m-d', strtotime("$to UTC") - 29 * 86400));
    if ($from > $to) [$from, $to] = [$to, $from];
    $min = gmdate('Y-m-d', strtotime("$to UTC") - 365 * 86400);
    return [max($from, $min), $to];
}

/** تذاكر الفترة مع وقت أول رد وحالة الالتزام بمهلة أول رد. */
function report_rows(int $tid, string $from, string $to): array
{
    $list = rows(
        "SELECT t.id, t.subject, t.status, t.priority, t.rating, t.created_at,
                c.name AS category, a.name AS agent,
                (SELECT MIN(m.created_at) FROM messages m WHERE m.ticket_id = t.id AND m.kind IN ('ai','agent')) AS first_reply
         FROM tickets t
         LEFT JOIN categories c ON c.id = t.category_id AND c.tenant_id = t.tenant_id
         LEFT JOIN users a ON a.id = t.assigned_to AND a.tenant_id = t.tenant_id
         WHERE t.tenant_id = ? AND t.created_at >= ? AND t.created_at <= ?
         ORDER BY t.id",
        [$tid, "$from 00:00:00", "$to 23:59:59"]
    );
    $now = time();
    foreach ($list as &$r) {
        $start = strtotime($r['created_at'] . ' UTC');
        $limit = (SLA_HOURS[$r['priority']] ?? 24) * 3600;
        $r['wait'] = $r['first_reply'] ? max(0, strtotime($r['first_reply'] . ' UTC') - $start) : null;
        // null = لم يُحسم بعد (بلا رد والمهلة لم تنته، أو أُغلقت دون رد)
        $r['sla'] = $r['wait'] !== null ? $r['wait'] <= $limit
            : (!in_array($r['status'], ['resolved', 'closed'], true) && $now - $start > $limit ? false : null);
    }
    unset($r);
    return $list;
}

function report_stats(array $list): array
{
    $waits = array_values(array_filter(array_column($list, 'wait'), fn($w) => $w !== null));
    sort($waits);
    $n = count($waits);
    $median  = $n ? ($waits[intdiv($n - 1, 2)] + $waits[intdiv($n, 2)]) / 2 : null;
    $judged  = array_filter($list, fn($r) => $r['sla'] !== null);
    $met     = count(array_filter($judged, fn($r) => $r['sla']));
    $done    = count(array_filter($list, fn($r) => in_array($r['status'], ['resolved', 'closed'], true)));
    $ratings = array_filter(array_map('intval', array_column($list, 'rating')));
    return [
        'total'    => count($list),
        'resolved' => $list ? round($done / count($list) * 100) : null,
        'median'   => $median,
        'sla'      => $judged ? round($met / count($judged) * 100) : null,
        'rating'   => $ratings ? round(array_sum($ratings) / count($ratings), 1) : null,
        'rated'    => count($ratings),
    ];
}

function report_duration(int|float|null $s): string
{
    if ($s === null) return '—';
    if ($s < 60) return round($s) . ' ثانية';
    return $s < 3600 ? round($s / 60) . ' دقيقة' : round($s / 3600, 1) . ' ساعة';
}

/** يمنع تنفيذ الصيغ عند فتح الملف في Excel. */
function csv_safe(mixed $v): string
{
    $v = (string)$v;
    return preg_match('/^\s*[=+\-@]|^[\t\r\n]/', $v) ? "'" . $v : $v;
}

function report_csv(array $list, string $from, string $to): never
{
    header('Content-Type: text/csv; charset=utf-8');
    header("Content-Disposition: attachment; filename=\"report_{$from}_{$to}.csv\"");
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // BOM ليظهر العربي صحيحاً في Excel
    $put = fn(array $line) => fputcsv($out, array_map('csv_safe', $line), ',', '"', '');
    $put(['رقم', 'الموضوع', 'الحالة', 'الأولوية', 'القسم', 'الموظف', 'التقييم', 'الإنشاء (UTC)', 'أول رد (دقيقة)', 'SLA']);
    foreach ($list as $r) {
        $put([
            $r['id'], $r['subject'], STATUS[$r['status']] ?? $r['status'], PRIORITY[$r['priority']] ?? $r['priority'],
            $r['category'] ?? '', $r['agent'] ?? '', $r['rating'] ?: '', $r['created_at'],
            $r['wait'] === null ? '' : round($r['wait'] / 60, 1),
            $r['sla'] === null ? '' : ($r['sla'] ? 'ملتزم' : 'متجاوز'),
        ]);
    }
    exit;
}

function reports_page(int $tid): void
{
    [$from, $to] = report_range($_GET['from'] ?? null, $_GET['to'] ?? null);
    $list = report_rows($tid, $from, $to);
    if (($_GET['export'] ?? '') === 'csv') {
        audit('report_export', "$from..$to (" . count($list) . ')');
        report_csv($list, $from, $to);
    }

    $s = report_stats($list);
    $pct = fn($v) => $v === null ? '—' : $v . '%';
    $cards = '';
    foreach ([
        'تذاكر الفترة'          => $s['total'],
        'نسبة الحل'             => $pct($s['resolved']),
        'وسيط أول رد'           => report_duration($s['median']),
        'الالتزام بمهلة أول رد' => $pct($s['sla']),
        "رضا العملاء ({$s['rated']} تقييم)" => $s['rating'] === null ? '—' : $s['rating'] . ' / 5',
    ] as $label => $value) {
        $cards .= '<div class="card stat"><b>' . e((string)$value) . '</b><span>' . e($label) . '</span></div>';
    }

    $group = function (string $key, string $empty, string $title) use ($list): string {
        $groups = [];
        foreach ($list as $r) $groups[$r[$key] ?? $empty][] = $r;
        uasort($groups, fn($a, $b) => count($b) <=> count($a));
        $lines = [];
        foreach ($groups as $name => $items) {
            $g = report_stats($items);
            $lines[] = [e((string)$name), $g['total'], $g['resolved'] . '%', e(report_duration($g['median'])),
                $g['sla'] === null ? '—' : $g['sla'] . '%', $g['rating'] ?? '—'];
        }
        return '<h2>' . e($title) . '</h2>'
            . table(['الاسم', 'التذاكر', 'نسبة الحل', 'وسيط أول رد', 'SLA', 'التقييم'], $lines, 'لا توجد تذاكر في هذه الفترة.');
    };

    $filter = '<form method="get" class="card"><input type="hidden" name="p" value="reports">'
        . '<label>من <input type="date" name="from" value="' . e($from) . '" required></label> '
        . '<label>إلى <input type="date" name="to" value="' . e($to) . '" required></label> '
        . '<button type="submit">عرض</button> <button type="submit" name="export" value="csv">تصدير CSV</button></form>';

    render('التقارير', $filter . '<div class="grid">' . $cards . '</div>'
        . $group('category', 'غير مصنّف', 'حسب القسم')
        . $group('agent', 'غير مُسندة', 'حسب الموظف'), 'التواريخ بتوقيت UTC');
}
