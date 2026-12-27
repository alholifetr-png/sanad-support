<?php
/*
 *  Sanad | سَنَد
 *  --------------------------------------------------------------
 *  File        : views.php
 *  Description : القوالب والعناصر المرئية
 *  Version     : 2.2.1
 *  Author      : خضر الحليفي — https://alrase.site
 *  Copyright   : © alrase.site — جميع الحقوق محفوظة
 *  ==============================================================
 */
declare(strict_types=1);

const STATUS   = ['open' => 'مفتوحة', 'escalated' => 'لدى المختصين', 'resolved' => 'محلولة', 'closed' => 'مغلقة'];
const PRIORITY = ['low' => 'منخفضة', 'normal' => 'متوسطة', 'high' => 'عالية', 'urgent' => 'عاجلة'];

function badge(string $group, string $code, string $label): string
{
    $c = preg_replace('/[^a-z0-9_-]/i', '', $code);
    return "<span class=\"badge badge-$group-$c\">" . e($label) . '</span>';
}

function render(string $title, string $body, string $subtitle = ''): void
{
    $u   = function_exists('user') && isset($_SESSION) ? user() : null;
    $cur = is_string($_GET['p'] ?? null) ? $_GET['p'] : 'tickets';
    $nav = '';
    if ($u) {
        $links = ($u['role'] === 'admin' ? ['dashboard' => 'لوحة التحكم'] : [])
            + ['tickets' => 'التذاكر والردود', 'model' => 'نموذج المساعد'];
        if ($u['role'] === 'admin') {
            $links += [
                'kb'      => 'قاعدة المعرفة',
                'actions' => 'إجراءات المساعد',
                'setup'   => 'الأقسام والأدوات',
                'users'   => 'الموظفون والعملاء',
                'ai'      => 'نماذج الذكاء',
                'mail'    => 'إعدادات البريد',
                'api'     => 'API والودجت',
                'jobs'    => 'مهام الخلفية',
                'updates' => 'التحديثات والنسخ',
                'license' => 'الترخيص',
                'audit'   => 'سجل التدقيق',
            ];
        } elseif ($u['role'] === 'agent') {
            $links += ['kb' => 'قاعدة المعرفة'];
        }
        $links += ['account' => 'حسابي'];

        $escCount  = 0;
        $failCount = 0;
        if ($u['role'] !== 'customer') {
            $escCount = (int)row("SELECT COUNT(*) n FROM tickets WHERE status = 'escalated'")['n'];
        }
        if ($u['role'] === 'admin') {
            $failCount = (int)row("SELECT COUNT(*) n FROM jobs WHERE status = 'failed'")['n'];
        }

        foreach ($links as $p => $l) {
            $cls = ($cur === $p || ($cur === 'ticket' && $p === 'tickets')) ? ' class="active"' : '';
            $cnt = '';
            if ($p === 'tickets' && $escCount > 0) $cnt = " <span class=\"nav-count\">$escCount</span>";
            if ($p === 'jobs' && $failCount > 0) $cnt = " <span class=\"nav-count nav-warn\">$failCount</span>";
            $nav .= "<a href=\"?p=$p\"$cls><span>$l</span>$cnt</a>";
        }
        $roleAr = ['admin' => 'مدير', 'agent' => 'موظف دعم', 'customer' => 'عميل'][$u['role']] ?? $u['role'];
        $nav .= '<div class="user-box"><strong>' . e($u['name']) . '</strong><small>' . e($roleAr) . ' · v' . e(APP_VERSION) . '</small></div>';
        $nav .= '<form method="post" action="?p=logout">' . csrf_field() . '<button class="link logout-btn">تسجيل الخروج</button></form>';
    }

    $rawFlash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    $flashHtml = '';
    if ($rawFlash) {
        $msg  = is_array($rawFlash) ? ($rawFlash['msg'] ?? '') : (string)$rawFlash;
        $type = is_array($rawFlash) ? ($rawFlash['type'] ?? 'info') : 'info';
        $flashHtml = '<div class="flash flash-' . e($type) . '">' . e($msg) . '</div>';
    }

    $chat = !$u || !license_valid() ? '' : '<div id="assistant"><section class="as-panel" hidden><div class="as-head">المساعد الذكي</div>'
        . '<div class="as-log" aria-live="polite"><p class="as-msg bot">أهلاً، كيف أساعدك؟</p></div>'
        . '<form>' . csrf_field() . '<input type="text" name="message" maxlength="1000" placeholder="اكتب سؤالك" aria-label="سؤالك" autocomplete="off"><button type="submit">إرسال</button></form></section>'
        . '<button type="button" class="as-btn" aria-expanded="false" aria-label="المساعد الذكي">💬</button></div>'
        . '<script src="assets/assistant.js?v=' . rawurlencode(APP_VERSION) . '" defer></script>';
    $headClass = $u ? 'side' : 'top';
    $toggleBtn = $u ? '<button type="button" class="menu-toggle" id="menuToggle" aria-label="القائمة">☰</button>' : '';
    $subHtml   = $subtitle !== '' ? '<p class="subtitle">' . e($subtitle) . '</p>' : '';
    $qrScript  = $cur === 'account' ? '<script src="assets/qrcode.min.js" defer></script>' : '';

    echo '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . e($title) . ' — ' . e(config('app_name')) . '</title>'
        . '<link rel="stylesheet" href="assets/style.css?v=' . rawurlencode(APP_VERSION) . '">' . $qrScript . '<script src="assets/poll.js" defer></script></head><body>'
        . "<header class=\"$headClass\"><div class=\"brand\"><strong>" . e(config('app_name')) . "</strong>$toggleBtn</div><nav id=\"sideNav\">$nav</nav></header>"
        . "<main><div class=\"page-head\"><h1>" . e($title) . "</h1>$subHtml</div>$flashHtml$body</main>$chat</body></html>";
}

function form(string $action, string $inner, string $button = 'حفظ', string $extraClass = ''): string
{
    $enc = str_contains($inner, 'type="file"') ? ' enctype="multipart/form-data"' : '';
    $cls = trim('card ' . $extraClass);
    return '<form method="post" action="' . e($action) . "\" class=\"$cls\"$enc>" . csrf_field() . $inner
        . ($button !== '' ? '<div class="form-actions"><button type="submit">' . e($button) . '</button></div>' : '')
        . '</form>';
}

function field(string $label, string $name, string $type = 'text', string $value = '', bool $req = true, string $placeholder = ''): string
{
    $r = $req ? ' required' : '';
    $ph = $placeholder !== '' ? ' placeholder="' . e($placeholder) . '"' : '';
    // يمنع المتصفح من تعبئة كلمة مرور المدير داخل حقول المفاتيح
    if (preg_match('/^(brevo_key|smtp_password|github_token|secret|key(_[a-z]+)?)$/', $name)) {
        $ph .= ' autocomplete="new-password"';
    } elseif ($name === 'username') {
        $ph .= ' autocomplete="off"';
    }
    $input = $type === 'textarea'
        ? "<textarea name=\"$name\" rows=\"5\" maxlength=\"10000\"$ph$r>" . e($value) . '</textarea>'
        : "<input type=\"$type\" name=\"$name\" value=\"" . e($value) . "\"$ph$r>";
    return "<label><span>$label</span>$input</label>";
}

function files_field(): string
{
    return '<label><span>مرفقات (صور، PDF، نص)</span><input type="file" name="files[]" multiple accept=".png,.jpg,.jpeg,.gif,.webp,.pdf,.txt"></label>';
}

function table(array $head, array $lines, string $emptyText = 'لا توجد بيانات لعرضها.'): string
{
    if (!$lines) {
        return '<div class="card empty-state">' . e($emptyText) . '</div>';
    }
    $h = '<thead><tr><th>' . implode('</th><th>', $head) . '</th></tr></thead><tbody>';
    foreach ($lines as $l) $h .= '<tr><td>' . implode('</td><td>', $l) . '</td></tr>';
    return "<div class=\"card scroll\"><table>$h</tbody></table></div>";
}

function pager(int $page, int $totalPages, string $baseQuery): string
{
    if ($totalPages <= 1) return '';
    $links = [];
    if ($page > 1) $links[] = '<a class="btn-outline" href="' . e($baseQuery . '&page=' . ($page - 1)) . '">السابق</a>';
    $links[] = '<span class="pager-info">صفحة ' . $page . ' من ' . $totalPages . '</span>';
    if ($page < $totalPages) $links[] = '<a class="btn-outline" href="' . e($baseQuery . '&page=' . ($page + 1)) . '">التالي</a>';
    return '<div class="pager">' . implode('', $links) . '</div>';
}

/** زر حذف يطلب تأكيداً صريحاً (سياسة CSP تمنع confirm() المضمنة) */
function delete_box(string $action, string $do, string $label, string $warning): string
{
    return '<details class="delete-box"><summary>' . e($label) . '</summary>'
        . '<form method="post" action="' . e($action) . '">' . csrf_field() . '<input type="hidden" name="do" value="' . e($do) . '">'
        . '<label class="inline"><input type="checkbox" name="sure" value="1" required> ' . e($warning) . '</label>'
        . '<button type="submit" class="btn-danger">تأكيد الحذف</button></form></details>';
}
