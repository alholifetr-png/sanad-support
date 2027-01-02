<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : views.php
 *  Description : القوالب والعناصر المرئية وتخطيط اللوحة والواجهة
 *  Version     : 3.1.1
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);

const STATUS   = ['open' => 'مفتوحة', 'escalated' => 'لدى المختصين', 'resolved' => 'محلولة', 'closed' => 'مغلقة'];
const PRIORITY = ['low' => 'منخفضة', 'normal' => 'متوسطة', 'high' => 'عالية', 'urgent' => 'عاجلة'];

function badge(string $group, string $code, string $label): string
{
    $c = preg_replace('/[^a-z0-9_-]/i', '', $code);
    return "<span class=\"badge badge-$group-$c\">" . e($label) . '</span>';
}

function role_label(string $role, bool $isSuper = false): string
{
    if ($role === 'admin') {
        return $isSuper ? 'المدير الأعلى' : 'مدير';
    }
    return match ($role) {
        'agent'    => 'موظف دعم',
        'customer' => 'عميل',
        default    => $role,
    };
}

function role_badge(array $u): string
{
    $role    = (string)($u['role'] ?? 'customer');
    $isSuper = !empty($u['is_super']);
    $code    = ($role === 'admin' && $isSuper) ? 'super' : $role;
    return badge('role', $code, role_label($role, $isSuper));
}

function render(string $title, string $body, string $subtitle = ''): void
{
    $u       = function_exists('user') && isset($_SESSION) ? user() : null;
    $cur     = is_string($_GET['p'] ?? null) ? $_GET['p'] : 'tickets';
    $tid     = tenant_id();
    $bName   = brand_name($tid);
    $siteUrl = brand_site_url($tid);
    $siteNm  = brand('site_name', '', $tid);
    $theme   = brand('theme', '', $tid);

    $nav = '';
    if ($u) {
        $escCount  = 0;
        $failCount = 0;
        if ($u['role'] !== 'customer') {
            $escCount = (int)row("SELECT COUNT(*) n FROM tickets WHERE tenant_id = ? AND status = 'escalated'", [$tid])['n'];
        }
        if ($u['role'] === 'admin') {
            $failCount = (int)row("SELECT COUNT(*) n FROM jobs WHERE tenant_id = ? AND status = 'failed'", [$tid])['n'];
        }

        $renderLink = function (string $p, string $l) use ($cur, $escCount, $failCount): string {
            $isActive = ($cur === $p || ($cur === 'ticket' && $p === 'tickets') || ($cur === 'user' && $p === 'users'));
            $cls = $isActive ? ' class="active"' : '';
            $cnt = '';
            if ($p === 'tickets' && $escCount > 0) $cnt = " <span class=\"nav-count\">$escCount</span>";
            if ($p === 'jobs' && $failCount > 0) $cnt = " <span class=\"nav-count nav-warn\">$failCount</span>";
            return "<a href=\"?p=$p\"$cls><span>$l</span>$cnt</a>";
        };

        if ($u['role'] === 'admin') {
            $groups = [
                'العمليات والدعم' => (is_super_admin($u) ? ['tenants' => 'الشركات (Multi-Tenant)'] : []) + [
                    'dashboard' => 'لوحة التحكم',
                    'reports'   => 'التقارير',
                    'tickets'   => 'التذاكر والردود',
                    'help'      => 'مركز المساعدة',
                ],
                'الفريق والعملاء والهوية' => [
                    'users'    => 'الموظفون والعملاء',
                    'kb'       => 'قاعدة المعرفة',
                    'branding' => 'الهوية والتخصيص',
                    'setup'    => 'الأقسام والأمان',
                ],
                'الذكاء والتكامل' => [
                    'ai'      => 'نماذج الذكاء',
                    'model'   => 'نموذج المساعد',
                    'actions' => 'إجراءات المساعد',
                    'mail'    => 'إعدادات البريد',
                    'api'     => 'API والودجت',
                    'mobile'  => 'تطبيق الموظفين',
                ],
                'النظام والأمان' => [
                    'jobs'     => 'مهام الخلفية',
                    'security' => 'التدقيق الأمني',
                    'audit'    => 'سجل التدقيق',
                ] + (is_super_admin($u) ? [
                    'updates' => 'التحديثات والنسخ',
                    'license' => 'الترخيص',
                ] : []) + [
                    'privacy' => 'سياسة الخصوصية',
                    'account' => 'حسابي',
                ],
            ];
            foreach ($groups as $gTitle => $gLinks) {
                $nav .= '<div class="nav-group">' . e($gTitle) . '</div>';
                foreach ($gLinks as $p => $l) {
                    $nav .= $renderLink($p, $l);
                }
            }
        } else {
            $links = [
                'tickets' => 'التذاكر والردود',
                'help'    => 'مركز المساعدة',
                'privacy' => 'سياسة الخصوصية',
            ];
            if ($u['role'] === 'agent') {
                $links += ['model' => 'نموذج المساعد', 'kb' => 'قاعدة المعرفة'] + (mobile_enabled($tid) ? ['mobile' => 'تطبيق الجوال'] : []);
            }
            $links += ['account' => 'حسابي'];
            foreach ($links as $p => $l) {
                $nav .= $renderLink($p, $l);
            }
        }

        if ($siteUrl !== '') {
            $nav .= '<a class="nav-ext" href="' . e($siteUrl) . '" target="_blank" rel="noopener noreferrer"><span>' . e($siteNm !== '' ? $siteNm : 'الموقع الرئيسي') . ' ↗</span></a>';
        }
        $roleAr  = ['admin' => (is_super_admin($u) ? 'المدير الأعلى' : 'مدير الشركة'), 'agent' => 'موظف دعم', 'customer' => 'عميل'][$u['role']] ?? $u['role'];
        $initial = mb_substr(trim((string)$u['name']), 0, 1) ?: 'م';
        $nav .= '<div class="user-box">'
            . '<div class="user-avatar" aria-hidden="true">' . e($initial) . '</div>'
            . '<div class="user-meta"><strong>' . e($u['name']) . '</strong><small>' . e($roleAr) . ' · v' . e(APP_VERSION) . '</small></div>'
            . '</div>';
        $nav .= '<form method="post" action="?p=logout">' . csrf_field() . '<button class="link logout-btn">تسجيل الخروج</button></form>';
    } else {
        $topLinks = [];
        if (brand('help_public', '', $tid) === '1') {
            $topLinks[] = '<a href="?p=help"' . ($cur === 'help' ? ' class="active"' : '') . '>مركز المساعدة</a>';
        }
        $topLinks[] = '<a href="?p=privacy"' . ($cur === 'privacy' ? ' class="active"' : '') . '>الخصوصية</a>';
        $topLinks[] = '<a href="?p=login"' . ($cur === 'login' ? ' class="active"' : '') . '>تسجيل الدخول</a>';
        if (brand('allow_register', '', $tid) === '1') {
            $topLinks[] = '<a href="?p=register"' . ($cur === 'register' ? ' class="active"' : '') . '>حساب جديد</a>';
        }
        if ($siteUrl !== '') {
            $topLinks[] = '<a href="' . e($siteUrl) . '" target="_blank" rel="noopener noreferrer">' . e($siteNm !== '' ? $siteNm : 'الموقع الرئيسي') . ' ↗</a>';
        }
        $nav = '<div class="top-links">' . implode('', $topLinks) . '</div>';
    }

    $rawFlash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    $flashHtml = '';
    if ($rawFlash) {
        $msg  = is_array($rawFlash) ? ($rawFlash['msg'] ?? '') : (string)$rawFlash;
        $type = is_array($rawFlash) ? ($rawFlash['type'] ?? 'info') : 'info';
        $flashHtml = '<div class="flash flash-' . e($type) . '">' . e($msg) . '</div>';
    }

    $tenantBanner = '';
    if ($u && is_super_admin($u) && !empty($_SESSION['view_tenant_id']) && (int)$_SESSION['view_tenant_id'] !== (int)$u['tenant_id']) {
        $tenantBanner = '<div class="alert-note">أنت تدير حالياً بيئة الشركة: <strong>' . e($bName) . '</strong> (#'.$tid.') · <a href="?p=tenants">تبديل الشركة</a></div>';
    }

    $saved = '';
    if ($u) {
        foreach (json_decode(setting('chat_' . (int)$u['id']) ?: '[]', true) ?: [] as $m) {
            $saved .= '<p class="as-msg ' . ($m['role'] === 'user' ? 'me' : 'bot') . '">' . e($m['content']) . '</p>';
        }
    }
    $chat = !$u || !license_valid() ? '' : '<div id="assistant"><section class="as-panel" hidden><div class="as-head">المساعد الذكي — ' . e($bName) . ' <button type="button" class="as-new">محادثة جديدة</button></div>'
        . '<div class="as-privacy">تُعالج الرسائل بالذكاء الاصطناعي مع تنقيح البيانات الحساسة · <a href="?p=privacy">الخصوصية</a></div>'
        . '<div class="as-log" aria-live="polite"><p class="as-msg bot">أهلاً بك في ' . e($bName) . '، كيف أساعدك؟</p>' . $saved . '</div>'
        . '<form>' . csrf_field() . '<input type="text" name="message" maxlength="1000" placeholder="اكتب سؤالك" aria-label="سؤالك" autocomplete="off"><button type="submit">إرسال</button></form></section>'
        . '<button type="button" class="as-btn" aria-expanded="false" aria-label="المساعد الذكي">💬</button></div>'
        . '<script src="assets/assistant.js?v=' . filemtime(__DIR__ . '/../public/assets/assistant.js') . '" defer></script>';

    $headClass = $u ? 'side' : 'top';
    $bodyClass = ($u ? 'is-app' : 'is-auth') . (in_array($cur, ['login', 'register', 'forgot', 'reset', 'verify'], true) ? ' is-auth-form' : '');
    $toggleBtn = $u ? '<button type="button" class="menu-toggle" id="menuToggle" aria-label="القائمة">☰</button>' : '';
    $subHtml   = $subtitle !== '' ? '<p class="subtitle">' . e($subtitle) . '</p>' : '';
    $qrScript  = in_array($cur, ['account', 'mobile'], true) ? '<script src="assets/qrcode.min.js" defer></script>' : '';
    $brandSub  = $siteNm !== '' ? '<small class="brand-sub">' . e($siteNm) . '</small>' : '';

    $brandHtml = '<div class="brand-wrap">'
        . brand_mark_html('brand-mark-sm')
        . '<div class="brand-text"><strong>' . e($bName) . '</strong>' . $brandSub . '</div>'
        . '</div>';

    $authIntro = !$u && in_array($cur, ['login', 'register', 'forgot', 'reset', 'verify'], true)
        ? '<p class="auth-tagline">' . e(brand('tagline', '', $tid)) . '</p>'
        : '';

    echo '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . e($title) . ' — ' . e($bName) . '</title>'
        . '<link rel="stylesheet" href="assets/style.css?v=' . filemtime(__DIR__ . '/../public/assets/style.css') . '">' . $qrScript . '<script src="assets/poll.js" defer></script></head>'
        . '<body data-theme="' . e($theme) . '" class="' . e($bodyClass) . '">'
        . "<header class=\"$headClass\"><div class=\"brand\">$brandHtml$toggleBtn</div><nav id=\"sideNav\">$nav</nav></header>"
        . "<main><div class=\"page-head\"><h1>" . e($title) . "</h1>$subHtml$authIntro</div>$tenantBanner$flashHtml$body" . ip_copyright_notice() . "</main>$chat</body></html>";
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
    if (preg_match('/^(brevo_key|smtp_password|github_token|vt_key|secret|key(_[a-z]+)?)$/', $name)) {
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
    return '<label><span>مرفقات مفحوصة تلقائياً (صور، PDF، نص — يُقرأ محتوى PDF والنص للتحليل)</span><input type="file" name="files[]" multiple accept=".png,.jpg,.jpeg,.gif,.webp,.pdf,.txt"></label>';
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

function delete_box(string $action, string $do, string $label, string $warning, bool $inline = false): string
{
    $cls     = $inline ? 'delete-box delete-inline' : 'delete-box';
    $sumCls  = $inline ? 'btn-sm btn-danger-outline' : 'btn-sm btn-danger-outline';
    return '<details class="' . $cls . '"><summary class="' . $sumCls . '">' . e($label) . '</summary>'
        . '<div class="delete-confirm"><form method="post" action="' . e($action) . '">' . csrf_field()
        . '<input type="hidden" name="do" value="' . e($do) . '">'
        . '<label class="inline"><input type="checkbox" name="sure" value="1" required> ' . e($warning) . '</label>'
        . '<button type="submit" class="btn-danger btn-sm">تأكيد الحذف</button></form></div></details>';
}