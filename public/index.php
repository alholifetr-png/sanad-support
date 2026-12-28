<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : index.php
 *  Description : الموجه الرئيسي ولوحة التحكم وبوابة العملاء ومركز المساعدة
 *  Version     : 3.0.7
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

ini_set('display_errors', '0');
header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'self'; script-src 'self'; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
if (config('force_https')) {
    if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
        http_response_code(403);
        exit('HTTPS مطلوب');
    }
    header('Strict-Transport-Security: max-age=31536000');
}
set_exception_handler(function (Throwable $ex) {
    error_log((string)$ex);
    http_response_code(500);
    echo 'حدث خطأ غير متوقع.';
});
if (!filter_var(config('app_url'), FILTER_VALIDATE_URL)) {
    http_response_code(500);
    exit('اضبط app_url في config.php');
}
register_shutdown_function('flush_inline');
start_session();

// ترقية تلقائية لقاعدة البيانات عند رفع ملفات التحديث يدوياً دون تشغيل install.php
try {
    if (setting('db_schema_ver') !== APP_VERSION) {
        require_once __DIR__ . '/../app/schema.php';
        migrate();
    }
} catch (Throwable $ex) {
    error_log('auto-migrate: ' . $ex->getMessage());
}

$page = is_string($_GET['p'] ?? null) ? $_GET['p'] : 'tickets';
$id   = (int)($_GET['id'] ?? 0);
$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
if ($post) check_csrf();

if ($page === 'logo') {
    serve_brand_logo();
}

$tid = tenant_id();

// بدون ترخيص سارٍ تبقى صفحات الدخول والحساب وإدخال المفتاح والخصوصية فقط
$open = ['login', 'logout', 'register', 'verify', 'forgot', 'reset', 'account', 'license', 'privacy'];
if (!in_array($page, $open, true) && !license_valid()) {
    $u = require_role();
    if (is_super_admin($u)) redirect('?p=license');
    abort(503, 'الخدمة غير متاحة حالياً. راجع إدارة الموقع.');
}

switch ($page) {
case 'privacy':
    privacy_page();
    break;

case 'tenants':
    tenants_page($post);
    break;

case 'login':
    $tenants = tenants_list(true);
    if ($post) {
        $loginTid = count($tenants) > 1 && input('tenant', 10) !== ''
            ? (int)(row('SELECT id FROM tenants WHERE id = ? AND active = 1', [(int)input('tenant', 10)])['id'] ?? $tid)
            : $tid;
        $email = mb_strtolower(input('email', 190));
        if (!rate_limit('login-ip:' . client_ip(), 20, 900) || !rate_limit('login:' . $loginTid . ':' . $email . client_ip(), 5, 900)) {
            abort(429, 'محاولات كثيرة. انتظر 15 دقيقة.');
        }
        $u = row('SELECT * FROM users WHERE tenant_id = ? AND LOWER(email) = ? AND active = 1', [$loginTid, $email]);
        $dummy = setting('dummy_hash');
        if ($dummy === '') set_setting('dummy_hash', $dummy = hash_password(bin2hex(random_bytes(16))));
        $ok = password_verify((string)($_POST['password'] ?? ''), $u['password_hash'] ?? $dummy);
        if ($ok && $u && $u['totp_enc']) {
            $step = rate_limit('totp:' . $u['id'], 10, 900)
                ? totp_match(decrypt($u['totp_enc']), input('code', 6), (int)$u['totp_last'])
                : null;
            if ($step === null) $ok = false;
            elseif (q('UPDATE users SET totp_last = ? WHERE id = ? AND totp_last < ?', [$step, $u['id'], $step])->rowCount() !== 1) $ok = false;
        }
        if ($ok && $u && !$u['verified']) {
            send_verification($u);
            flash('أكّد بريدك أولاً: أرسلنا لك رابط التأكيد.');
            redirect('?p=login' . tenant_query_suffix($loginTid));
        }
        if ($ok && $u) {
            login_session($u);
            audit('login.ok', '', (int)$u['id'], $loginTid);
            redirect($u['role'] === 'admin' ? '?p=dashboard' : '?p=tickets');
        }
        audit('login.fail', $email, null, $loginTid);
        flash('بيانات الدخول غير صحيحة.', 'error');
        redirect('?p=login' . tenant_query_suffix($loginTid));
    }
    $authLinks = [];
    if (brand('allow_register', '', $tid) === '1') $authLinks[] = '<a href="?p=register' . tenant_query_suffix($tid) . '">إنشاء حساب جديد</a>';
    $authLinks[] = '<a href="?p=forgot' . tenant_query_suffix($tid) . '">نسيت كلمة المرور؟</a>';
    if (brand('help_public', '', $tid) === '1' && license_valid()) $authLinks[] = '<a href="?p=help' . tenant_query_suffix($tid) . '">تصفح مركز المساعدة</a>';
    $authLinks[] = '<a href="?p=privacy' . tenant_query_suffix($tid) . '">سياسة الخصوصية</a>';

    $tenantField = '';
    if (count($tenants) > 1) {
        $tOpts = '';
        foreach ($tenants as $tn) {
            $tOpts .= '<option value="' . (int)$tn['id'] . '"' . ((int)$tn['id'] === $tid ? ' selected' : '') . '>' . e($tn['name']) . '</option>';
        }
        $tenantField = '<label><span>الشركة / البوابة</span><select name="tenant">' . $tOpts . '</select></label>';
    }

    render(
        'تسجيل الدخول',
        form(
            '?p=login' . tenant_query_suffix($tid),
            $tenantField
            . field('البريد الإلكتروني', 'email', 'email')
            . field('كلمة المرور', 'password', 'password')
            . field('رمز المصادقة الثنائية (إن كان مفعلاً)', 'code', 'text', '', false),
            'دخول',
            'auth-card'
        ) . '<p class="auth-links">' . implode(' · ', $authLinks) . '</p>'
    );
    break;

case 'register':
    if (brand('allow_register', '', $tid) !== '1') {
        abort(403, 'التسجيل الذاتي مغلق حالياً. تواصل مع إدارة ' . brand_name($tid) . '.');
    }
    if ($post) {
        if (!rate_limit('register:' . client_ip(), 5, 3600)) abort(429, 'حاول لاحقاً.');
        if (empty($_POST['agree_privacy'])) {
            flash('يجب الموافقة على سياسة الخصوصية ومعالجة البيانات للمتابعة.', 'error');
            redirect('?p=register' . tenant_query_suffix($tid));
        }
        $name  = input('name', 100);
        $email = mb_strtolower(input('email', 190));
        $pw    = (string)($_POST['password'] ?? '');
        $err   = password_problem($pw) ?? (!$name || !filter_var($email, FILTER_VALIDATE_EMAIL) ? 'تحقق من الاسم والبريد الإلكتروني.' : null);
        if ($err) { flash($err, 'error'); redirect('?p=register' . tenant_query_suffix($tid)); }
        $hash = hash_password($pw);
        $old  = row('SELECT * FROM users WHERE tenant_id = ? AND LOWER(email) = ?', [$tid, $email]);
        $now  = now();
        if (!$old) {
            q("INSERT INTO users (tenant_id, name, email, password_hash, role, privacy_accepted_at, created_at) VALUES (?,?,?,?,'customer',?,?)", [$tid, $name, $email, $hash, $now, $now]);
            send_verification(row('SELECT * FROM users WHERE tenant_id = ? AND LOWER(email) = ?', [$tid, $email]));
        } elseif (!$old['verified'] && $old['active']) {
            send_verification($old);
        }
        flash('تحقق من بريدك لإكمال التسجيل. إن كان لديك حساب فاستخدم «نسيت كلمة المرور».');
        redirect('?p=login' . tenant_query_suffix($tid));
    }
    render(
        'إنشاء حساب جديد',
        form(
            '?p=register' . tenant_query_suffix($tid),
            field('الاسم الكامل', 'name')
            . field('البريد الإلكتروني', 'email', 'email')
            . field('كلمة المرور (10 خانات على الأقل مع أرقام وحروف)', 'password', 'password')
            . '<label class="inline"><input type="checkbox" name="agree_privacy" value="1" required> أوافق على <a href="?p=privacy' . tenant_query_suffix($tid) . '" target="_blank">سياسة الخصوصية ومعالجة البيانات</a></label>',
            'إنشاء الحساب',
            'auth-card'
        ) . '<p class="auth-links"><a href="?p=login' . tenant_query_suffix($tid) . '">لديك حساب؟ تسجيل الدخول</a></p>'
    );
    break;

case 'verify':
    $token = is_string($_GET['t'] ?? null) ? $_GET['t'] : '';
    $u = find_token($token, 'verify');
    if (!$u) abort(400, 'الرابط غير صالح أو انتهت مدته. سجّل الدخول لإرسال رابط جديد.');
    $uTid = max(1, (int)($u['tenant_id'] ?? 1));
    if ($post) {
        if (!rate_limit('verify:' . $u['id'], 5, 900)) abort(429, 'محاولات كثيرة.');
        if (password_verify((string)($_POST['password'] ?? ''), $u['password_hash']) && consume_token((int)$u['token_id'])) {
            q('UPDATE users SET verified = 1 WHERE id = ?', [$u['id']]);
            audit('email.verified', '', (int)$u['id'], $uTid);
            flash('تم تأكيد البريد بنجاح. يمكنك تسجيل الدخول الآن.');
            redirect('?p=login' . tenant_query_suffix($uTid));
        }
        flash('كلمة المرور غير صحيحة. إن لم تكن أنت من سجّل فاستخدم «نسيت كلمة المرور».', 'error');
        redirect('?p=verify&t=' . rawurlencode($token));
    }
    render(
        'تأكيد البريد الإلكتروني',
        form('?p=verify&t=' . rawurlencode($token), field('كلمة المرور', 'password', 'password'), 'تأكيد', 'auth-card')
        . '<p class="auth-links"><a href="?p=forgot">نسيت كلمة المرور؟</a></p>'
    );
    break;

case 'forgot':
    if ($post) {
        if (!rate_limit('forgot:' . client_ip(), 15, 3600)) abort(429, 'محاولات كثيرة. حاول لاحقاً.');
        send_reset(mb_strtolower(input('email', 190)), $tid);
        flash('إن كان البريد مسجلاً فستصلك رسالة الاستعادة خلال دقائق. تفقد البريد الوارد أو الرسائل غير المرغوب فيها.');
        redirect('?p=login' . tenant_query_suffix($tid));
    }
    render(
        'استعادة كلمة المرور',
        form(
            '?p=forgot' . tenant_query_suffix($tid),
            '<p class="muted">أدخل بريدك الإلكتروني المسجل وسنرسل لك رابط تعيين كلمة مرور جديدة صالحاً لمدة ساعة.</p>'
            . field('البريد الإلكتروني', 'email', 'email'),
            'إرسال رابط الاستعادة',
            'auth-card'
        ) . '<p class="auth-links"><a href="?p=login' . tenant_query_suffix($tid) . '">العودة لتسجيل الدخول</a></p>'
    );
    break;

case 'reset':
    $token = is_string($_GET['t'] ?? null) ? $_GET['t'] : '';
    $u = find_token($token, 'reset');
    if (!$u) abort(400, 'الرابط غير صالح أو انتهت مدته.');
    $uTid = max(1, (int)($u['tenant_id'] ?? 1));
    if ($post) {
        $pw = (string)($_POST['password'] ?? '');
        if ($err = password_problem($pw)) { flash($err, 'error'); redirect('?p=reset&t=' . rawurlencode($token)); }
        if (consume_token((int)$u['token_id'])) {
            q('UPDATE users SET password_hash = ?, verified = 1 WHERE id = ?', [hash_password($pw), $u['id']]);
            q('DELETE FROM tokens WHERE user_id = ?', [$u['id']]);
            audit('password.reset', '', (int)$u['id'], $uTid);
            flash('تم تعيين كلمة المرور الجديدة. سجّل الدخول.');
        }
        redirect('?p=login' . tenant_query_suffix($uTid));
    }
    render('تعيين كلمة مرور جديدة', form('?p=reset&t=' . rawurlencode($token), field('كلمة المرور الجديدة', 'password', 'password'), 'حفظ', 'auth-card'));
    break;

case 'logout':
    if ($post) {
        $_SESSION = [];
        session_destroy();
    }
    redirect('?p=login');

case 'help':
    $viewer = user();
    if (!$viewer && brand('help_public', '', $tid) !== '1') {
        require_role();
    }
    $qHelp = input('q', 100, $_GET);
    // البحث قد يستدعي مزود المتجهات: حدّ للزوار منعاً لاستنزاف الرصيد
    if ($qHelp !== '' && !$viewer && !rate_limit('help-search:' . client_ip(), 30, 600)) abort(429, 'محاولات بحث كثيرة. انتظر قليلاً.');
    if ($id > 0) {
        $art = row('SELECT * FROM articles WHERE id = ? AND tenant_id = ? AND published = 1 AND staff_only = 0', [$id, $tid]);
        if (!$art) abort(404, 'المقال غير موجود.');
        $ctaHref = $viewer ? '?p=tickets' : '?p=login' . tenant_query_suffix($tid);
        $html = '<article class="card article-view">'
            . '<div class="article-body">' . format_body($art['body']) . '</div>'
            . '<div class="article-foot"><a class="btn-outline" href="?p=help' . tenant_query_suffix($tid) . '">← العودة لمركز المساعدة</a></div>'
            . '</article>'
            . '<div class="card card-head-row">'
            . '<div><strong>هل ما زلت بحاجة إلى مساعدة؟</strong><p class="muted">' . e(brand('hours', '', $tid)) . '</p></div>'
            . '<a class="btn-outline" href="' . $ctaHref . '">' . ($viewer ? 'فتح تذكرة دعم جديدة' : 'تسجيل الدخول لفتح تذكرة') . '</a>'
            . '</div>';
        render($art['title'], $html, 'مركز المعرفة — ' . brand_name($tid));
        break;
    }

    if ($qHelp !== '') {
        $arts = search_kb($qHelp, false, $tid);
    } else {
        $arts = rows('SELECT id, title, body FROM articles WHERE tenant_id = ? AND published = 1 AND staff_only = 0 ORDER BY id DESC', [$tid]);
    }

    $hero = '<div class="card help-hero">'
        . '<p class="muted">' . e(brand('tagline', '', $tid)) . ' · ' . e(brand('hours', '', $tid)) . '</p>'
        . '<form method="get" action="index.php" class="filter-bar mt-sm"><input type="hidden" name="p" value="help">'
        . ($tid > 1 ? '<input type="hidden" name="t" value="' . e((string)current_tenant($tid)['slug']) . '">' : '')
        . '<input type="search" name="q" value="' . e($qHelp) . '" placeholder="ابحث بحثاً دلالياً وبالكلمات في الأسئلة الشائعة والإرشادات…">'
        . '<button type="submit">بحث ذكي</button>'
        . ($qHelp !== '' ? '<a class="btn-outline" href="?p=help' . tenant_query_suffix($tid) . '">الكل</a>' : '')
        . '</form></div>';

    if (!$arts) {
        $listHtml = '<div class="card empty-state">لا توجد مقالات مطابقة لبحثك حالياً. يمكنك فتح تذكرة وسيساعدك فريقنا مباشرة.</div>';
    } else {
        $cards = '';
        foreach ($arts as $a) {
            $excerpt = mb_substr(trim((string)preg_replace('/\s+/u', ' ', strip_tags($a['body']))), 0, 140);
            $cards .= '<a class="card kb-card" href="?p=help&amp;id=' . (int)$a['id'] . tenant_query_suffix($tid) . '">'
                . '<h3>' . e($a['title']) . '</h3>'
                . '<p class="muted">' . e($excerpt) . (mb_strlen($a['body']) > 140 ? '…' : '') . '</p>'
                . '<span class="kb-read">قراءة الدليل ←</span>'
                . '</a>';
        }
        $listHtml = '<div class="kb-grid">' . $cards . '</div>';
    }

    $ctaHref = $viewer ? '?p=tickets' : '?p=login' . tenant_query_suffix($tid);
    $ctaBox  = '<div class="card card-head-row mt-md">'
        . '<div><strong>لم تجد الإجابة المناسبة؟</strong><p class="muted">تواصل مع فريق ' . e(brand_name($tid)) . ' وسيرد عليك المساعد الذكي أو المختص.</p></div>'
        . '<a class="btn-outline" href="' . $ctaHref . '">' . ($viewer ? 'الانتقال إلى التذاكر' : 'تسجيل الدخول للدعم') . '</a>'
        . '</div>';

    render('مركز المساعدة', $hero . $listHtml . $ctaBox, 'أدلة الاستخدام والأسئلة الشائعة لـ ' . brand_name($tid));
    break;

case 'tickets':
    $u = require_role();
    if ($post) {
        if ($u['role'] !== 'customer') abort(403, 'إنشاء التذاكر من اللوحة للعملاء فقط.');
        $subject = input('subject', 190);
        $body    = input('body', 8000);
        if (!$subject || !$body) { flash('أدخل الموضوع وشرح المشكلة.', 'error'); redirect('?p=tickets'); }
        if (!rate_limit('ticket:' . $u['id'], 10, 3600)) abort(429, 'أنشأت تذاكر كثيرة. حاول لاحقاً.');
        [$files, $err] = read_uploads((int)$u['id']);
        if ($err) { flash($err, 'error'); redirect('?p=tickets'); }
        $cat = (int)input('category', 10);
        $prio = input('priority', 10);
        $newTid = create_ticket(
            (int)$u['id'],
            $subject,
            $body,
            $files,
            isset(categories($tid)[$cat]) ? $cat : 0,
            in_array($prio, ['low', 'normal', 'high'], true) ? $prio : 'normal',
            input('product', 100),
            !empty($_POST['ai_opt_out']),
            $tid
        );
        redirect("?p=ticket&id=$newTid");
    }

    $staff   = $u['role'] !== 'customer';
    $status  = input('status', 20, $_GET);
    $filter  = input('filter', 20, $_GET);
    $search  = input('q', 100, $_GET);
    $prio    = input('priority', 20, $_GET);
    $pageNo  = min(100000, max(1, (int)($_GET['page'] ?? 1)));
    $perPage = 25;
    $offset  = ($pageNo - 1) * $perPage;

    $where  = ['t.tenant_id = ?'];
    $params = [$tid];
    if (!$staff) {
        $where[]  = 't.user_id = ?';
        $params[] = (int)$u['id'];
    }
    if (isset(STATUS[$status])) {
        $where[]  = 't.status = ?';
        $params[] = $status;
    }
    if ($staff && $filter === 'unassigned') {
        $where[] = "t.assigned_to IS NULL AND t.status IN ('open','escalated')";
    } elseif ($staff && $filter === 'mine') {
        $where[]  = 't.assigned_to = ?';
        $params[] = (int)$u['id'];
    }
    if ($staff && isset(PRIORITY[$prio])) {
        $where[]  = 't.priority = ?';
        $params[] = $prio;
    }
    if ($search !== '') {
        $like = '%' . $search . '%';
        if ($staff) {
            $where[]  = '(t.subject LIKE ? OR u.name LIKE ? OR u.email LIKE ?)';
            array_push($params, $like, $like, $like);
        } else {
            $where[]  = 't.subject LIKE ?';
            $params[] = $like;
        }
    }
    $sqlWhere = 'WHERE ' . implode(' AND ', $where);

    $totalRows  = (int)row("SELECT COUNT(*) n FROM tickets t JOIN users u ON u.id = t.user_id $sqlWhere", $params)['n'];
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $orderSql   = $staff
        ? "CASE t.status WHEN 'escalated' THEN 0 WHEN 'open' THEN 1 WHEN 'resolved' THEN 2 ELSE 3 END, CASE t.priority WHEN 'urgent' THEN 0 WHEN 'high' THEN 1 WHEN 'normal' THEN 2 ELSE 3 END, t.updated_at DESC"
        : 't.updated_at DESC';
    $list = rows(
        "SELECT t.*, u.name AS customer_name, a.name AS agent_name
         FROM tickets t
         JOIN users u ON u.id = t.user_id
         LEFT JOIN users a ON a.id = t.assigned_to
         $sqlWhere
         ORDER BY $orderSql
         LIMIT $perPage OFFSET $offset",
        $params
    );

    $body = '';
    if ($staff) {
        $counts = [];
        foreach (rows('SELECT status, COUNT(*) n FROM tickets WHERE tenant_id = ? GROUP BY status', [$tid]) as $r) {
            $counts[$r['status']] = (int)$r['n'];
        }
        $totalAll   = array_sum($counts);
        $unassigned = (int)row("SELECT COUNT(*) n FROM tickets WHERE tenant_id = ? AND assigned_to IS NULL AND status IN ('open','escalated')", [$tid])['n'];
        $mineCnt    = (int)row('SELECT COUNT(*) n FROM tickets WHERE tenant_id = ? AND assigned_to = ?', [$tid, $u['id']])['n'];
        $tabs = '<div class="tabs"><a href="?p=tickets" class="' . ($status === '' && $filter === '' ? 'active' : '') . '">الكل (' . $totalAll . ')</a>';
        foreach (STATUS as $sk => $sl) {
            $cnt = $counts[$sk] ?? 0;
            $tabs .= '<a href="?p=tickets&amp;status=' . $sk . '" class="' . ($status === $sk ? 'active' : '') . '">' . e($sl) . " ($cnt)</a>";
        }
        $tabs .= '<a href="?p=tickets&amp;filter=unassigned" class="' . ($filter === 'unassigned' ? 'active' : '') . '">غير معيّنة (' . $unassigned . ')</a>';
        $tabs .= '<a href="?p=tickets&amp;filter=mine" class="' . ($filter === 'mine' ? 'active' : '') . '">المُسندة لي (' . $mineCnt . ')</a>';
        $tabs .= '</div>';
        $body .= $tabs;
    } else {
        $myCounts = [];
        foreach (rows('SELECT status, COUNT(*) n FROM tickets WHERE tenant_id = ? AND user_id = ? GROUP BY status', [$tid, $u['id']]) as $r) {
            $myCounts[$r['status']] = (int)$r['n'];
        }
        $myTotal = array_sum($myCounts);
        $optDef  = user_ai_opted_out((int)$u['id']) ? ' checked' : '';
        $body .= '<div class="grid customer-stats">'
            . '<div class="card stat"><b>' . $myTotal . '</b><span>إجمالي تذاكرك</span></div>'
            . '<div class="card stat"><b>' . ($myCounts['open'] ?? 0) . '</b><span>قيد المعالجة</span></div>'
            . '<div class="card stat"><b>' . ($myCounts['escalated'] ?? 0) . '</b><span>لدى المختصين</span></div>'
            . '<div class="card stat"><b>' . (($myCounts['resolved'] ?? 0) + ($myCounts['closed'] ?? 0)) . '</b><span>محلولة ومغلقة</span></div>'
            . '</div>'
            . '<div class="card card-head-row">'
            . '<div><strong>ساعات الدعم:</strong> <span class="muted">' . e(brand('hours', '', $tid)) . '</span></div>'
            . '<a class="btn-outline" href="?p=help">تصفح مركز المساعدة أولاً ←</a>'
            . '</div>'
            . '<details class="card new-ticket-box"' . ($myTotal === 0 ? ' open' : '') . '><summary>＋ فتح تذكرة دعم جديدة</summary>'
            . form(
                '?p=tickets',
                field('الموضوع', 'subject')
                . field('المنتج والإصدار', 'product', 'text', '', false, 'مثال: باقة الأعمال 2.0')
                . '<div class="row-3"><label><span>القسم</span><select name="category">' . options(categories($tid), 0, 'غير متأكد، يحدده المساعد') . '</select></label><label><span>الأهمية</span><select name="priority">' . options(array_diff_key(PRIORITY, ['urgent' => 1]), 'normal') . '</select></label></div>'
                . field('اشرح المشكلة بالتفصيل', 'body', 'textarea')
                . files_field()
                . '<label class="inline"><input type="checkbox" name="ai_opt_out" value="1"' . $optDef . '> عدم إرسال هذه التذكرة لمزود الذكاء الاصطناعي (توجيه مباشر للفريق البشري فقط)</label>'
                . '<p class="muted">بإرسال التذكرة فإنك تقر بعلمك بـ <a href="?p=privacy" target="_blank">سياسة الخصوصية ومعالجة البيانات</a>.</p>',
                'إرسال التذكرة',
                'inner-form'
            )
            . '</details>';
    }

    $prioOpts = '<option value="">كل الأولويات</option>';
    foreach (PRIORITY as $pk => $pl) {
        $prioOpts .= "<option value=\"$pk\"" . ($prio === $pk ? ' selected' : '') . '>' . e($pl) . '</option>';
    }
    $body .= '<form method="get" action="index.php" class="card filter-bar"><input type="hidden" name="p" value="tickets">'
        . ($status !== '' ? '<input type="hidden" name="status" value="' . e($status) . '">' : '')
        . ($filter !== '' ? '<input type="hidden" name="filter" value="' . e($filter) . '">' : '')
        . '<input type="search" name="q" value="' . e($search) . '" placeholder="ابحث في العناوين' . ($staff ? ' أو اسم العميل/بريده' : '') . '…">'
        . ($staff ? "<select name=\"priority\">$prioOpts</select>" : '')
        . '<button type="submit">بحث</button>'
        . ($search !== '' || $prio !== '' || $filter !== '' ? '<a class="btn-outline" href="?p=tickets">مسح</a>' : '')
        . '</form>';

    $head = $staff
        ? ['#', 'الموضوع', 'العميل', 'الحالة', 'الأولوية', 'المكلّف', 'آخر تحديث (UTC)']
        : ['#', 'الموضوع', 'الحالة', 'الأولوية', 'آخر تحديث (UTC)'];
    $cats = categories($tid);
    $rowsHtml = array_map(function ($t) use ($staff, $cats) {
        $link = '<a href="?p=ticket&amp;id=' . (int)$t['id'] . '">' . e($t['subject']) . '</a>'
            . (isset($cats[$t['category_id']]) ? ' <span class="badge">' . e($cats[$t['category_id']]) . '</span>' : '')
            . (!empty($t['ai_opt_out']) ? ' <span class="badge">بشري فقط</span>' : '')
            . ($staff && is_late($t) ? ' <span class="badge badge-err">متأخرة SLA</span>' : '');
        $st   = badge('status', $t['status'], STATUS[$t['status']] ?? $t['status']);
        $pr   = badge('prio', $t['priority'], PRIORITY[$t['priority']] ?? $t['priority']);
        return $staff
            ? [(int)$t['id'], $link, e($t['customer_name']), $st, $pr, e($t['agent_name'] ?: '—'), e($t['updated_at'])]
            : [(int)$t['id'], $link, $st, $pr, e($t['updated_at'])];
    }, $list);

    $baseQ = '?p=tickets'
        . ($status !== '' ? '&status=' . rawurlencode($status) : '')
        . ($filter !== '' ? '&filter=' . rawurlencode($filter) : '')
        . ($prio !== '' ? '&priority=' . rawurlencode($prio) : '')
        . ($search !== '' ? '&q=' . rawurlencode($search) : '');
    $body .= table($head, $rowsHtml, 'لا توجد تذاكر مطابقة.') . pager($pageNo, $totalPages, $baseQ);
    render('التذاكر والردود', $body);
    break;

case 'ticket':
    $u     = require_role();
    $staff = $u['role'] !== 'customer';
    $t     = row(
        'SELECT t.*, u.name AS customer_name, u.email AS customer_email, a.name AS agent_name
         FROM tickets t
         JOIN users u ON u.id = t.user_id
         LEFT JOIN users a ON a.id = t.assigned_to
         WHERE t.id = ? AND t.tenant_id = ?',
        [$id, $tid]
    );
    if (!$t || (!$staff && (int)$t['user_id'] !== (int)$u['id'])) abort(404, 'التذكرة غير موجودة.');

    if ($post) {
        $do = input('do', 20);
        if ($staff && in_array($do, ['draft', 'lead_plan', 'review_reply', 'article'], true) && ticket_ai_opted_out($t)) {
            flash('العميل رفض معالجة هذه التذكرة بالذكاء الاصطناعي.', 'error');
            redirect("?p=ticket&id=$id");
        }
        if (in_array($do, ['delete_ticket', 'delete_customer'], true)) {
            if ($u['role'] !== 'admin') abort(403, 'الحذف للمدير فقط.');
            if (input('sure', 1) !== '1') redirect("?p=ticket&id=$id");
            if ($do === 'delete_ticket') {
                delete_ticket($id);
                audit('ticket.delete', "#$id");
                flash("تم حذف التذكرة #$id.");
                redirect('?p=tickets');
            }
            if (delete_customer((int)$t['user_id'])) {
                audit('user.delete', (string)$t['user_id']);
                flash('تم حذف العميل وكل تذاكره.');
                redirect('?p=tickets');
            }
            redirect("?p=ticket&id=$id");
        }
        if ($do === 'claim' && $staff) {
            q('UPDATE tickets SET assigned_to = ?, updated_at = ? WHERE id = ?', [(int)$u['id'], now(), $id]);
            audit('ticket.claim', "#$id");
            flash('تم إسناد التذكرة إليك بنجاح.');
        } elseif ($do === 'article' && $staff) {
            if (!license_valid() || !rate_limit('draft:' . $u['id'], 20, 600)) abort(429, 'تمهّل قليلاً.');
            try {
                $artBody  = ai_article($t);
                $artTitle = mb_substr($t['subject'], 0, 190);
                q('INSERT INTO articles (tenant_id, title, body, published, staff_only) VALUES (?,?,?,0,1)', [$tid, $artTitle, $artBody]);
                flash('حُفظت مسودة للموظفين في قاعدة المعرفة. راجعها ثم انشرها.');
            } catch (Throwable $ex) {
                error_log('article: ' . $ex->getMessage());
                flash('تعذر توليد المقال.', 'error');
            }
        } elseif ($do === 'canned' && $staff) {
            $_SESSION['draft'][$id] = (string)(row('SELECT body FROM canned WHERE id = ? AND tenant_id = ?', [(int)input('canned', 10), $tid])['body'] ?? '');
        } elseif ($do === 'rate' && !$staff && in_array($t['status'], ['resolved', 'closed'], true)) {
            q('UPDATE tickets SET rating = ? WHERE id = ?', [max(1, min(5, (int)input('rating', 1))), $id]);
            flash('شكراً على تقييمك.');
        } elseif ($do === 'draft' && $staff && $t['status'] !== 'closed') {
            if (!license_valid() || !rate_limit('draft:' . $u['id'], 20, 600)) abort(429, 'تمهّل قليلاً.');
            try {
                $_SESSION['draft'][$id] = ai_draft($t);
                unset($_SESSION['ai_review'][$id]);
                flash('جهّز قائد الفريق الذكي مسودة الحل في حقل الرد. راجعها قبل الإرسال.');
            } catch (Throwable $ex) {
                error_log('draft: ' . $ex->getMessage());
                flash('تعذر توليد المسودة. راجع إعدادات نماذج الذكاء.', 'error');
            }
        } elseif ($do === 'lead_plan' && $staff && $t['status'] !== 'closed') {
            if (!license_valid() || !rate_limit('draft:' . $u['id'], 20, 600)) abort(429, 'تمهّل قليلاً.');
            try {
                $_SESSION['ai_plan'] = [$id => ai_lead_plan($t)];
                flash('أعدّ قائد الفريق الذكي خطة التشخيص والإصلاح أدناه.');
            } catch (Throwable $ex) {
                error_log('lead_plan: ' . $ex->getMessage());
                flash('تعذر تحليل التذكرة. راجع إعدادات نماذج الذكاء.', 'error');
            }
        } elseif ($do === 'review_reply' && $staff && $t['status'] !== 'closed') {
            if (!license_valid() || !rate_limit('draft:' . $u['id'], 20, 600)) abort(429, 'تمهّل قليلاً.');
            $body = input('body', 8000);
            if ($body === '') {
                flash('اكتب مسودة ردك أولاً ليراجعها قائد الفريق، أو اضغط «اقترح رداً بالذكاء».', 'error');
            } else {
                $isNote = !empty($_POST['note']);
                try {
                    $rev = ai_review_reply($t, $body, $isNote);
                    $rev['is_note'] = $isNote;
                    $_SESSION['ai_review']  = [$id => $rev];
                    $_SESSION['draft'][$id] = $body;
                    flash('راجع قائد الفريق مسودتك. طالع الملاحظات والرد المصحّح أدناه قبل الإرسال.');
                } catch (Throwable $ex) {
                    error_log('review_reply: ' . $ex->getMessage());
                    $_SESSION['draft'][$id] = $body;
                    flash('تعذر إجراء المراجعة الذكية حالياً.', 'error');
                }
            }
        } elseif ($do === 'apply_review' && $staff && $t['status'] !== 'closed') {
            $rev = $_SESSION['ai_review'][$id] ?? null;
            if (is_array($rev) && !empty($rev['improved'])) {
                $_SESSION['draft'][$id] = (string)$rev['improved'];
                if (!empty($rev['is_note'])) $_SESSION['draft_note'][$id] = true;
                unset($_SESSION['ai_review'][$id]);
                flash('تم اعتماد الرد الصحيح المقترح في حقل الرد. راجعه ثم اضغط «إرسال الرد».');
            }
        } elseif ($do === 'dismiss_review' && $staff) {
            unset($_SESSION['ai_review'][$id]);
        } elseif (($do === 'reply' || $do === 'force_reply') && ($body = input('body', 8000)) && $t['status'] !== 'closed') {
            if (!$staff && !rate_limit('reply:' . $u['id'], 20, 600)) abort(429, 'تمهّل قليلاً.');
            $pass = !$staff || !empty($_POST['note']) || ai_gate($t, $u, $body, $do === 'force_reply');
            [$files, $err] = $pass ? read_uploads((int)$t['user_id']) : [[], null];
            if (!$pass) {
                // معلّق
            } elseif ($err) flash($err, 'error');
            elseif ($staff) {
                staff_reply($t, (int)$u['id'], $body, !empty($_POST['note']), $files);
                unset($_SESSION['ai_review'][$id], $_SESSION['ai_plan'][$id], $_SESSION['draft_note'][$id]);
            } else {
                customer_reply($t, (int)$u['id'], $body, $files);
            }
        } elseif ($do === 'update_meta' && $staff) {
            $s    = input('status', 20);
            $pr   = input('priority', 20);
            $asgn = (int)input('assigned_to', 10);
            if (!isset(STATUS[$s])) $s = $t['status'];
            if (!isset(PRIORITY[$pr])) $pr = $t['priority'];
            $validAgent = $asgn > 0 && row("SELECT id FROM users WHERE id = ? AND tenant_id = ? AND role IN ('agent','admin') AND active = 1", [$asgn, $tid]) ? $asgn : null;
            q('UPDATE tickets SET status = ?, priority = ?, assigned_to = ?, updated_at = ? WHERE id = ?', [$s, $pr, $validAgent, now(), $id]);
            if ($s !== 'open') cancel_confirmations($id);
            $cat = (int)input('category', 10);
            q('UPDATE tickets SET category_id = ? WHERE id = ?', [isset(categories($tid)[$cat]) ? $cat : 0, $id]);
            audit('ticket.update', "#$id status=$s prio=$pr assign=" . ($validAgent ?? 'none'));
            flash('تم تحديث بيانات التذكرة.');
        } elseif ($do === 'close' && !$staff && $t['status'] !== 'closed') {
            q("UPDATE tickets SET status = 'closed', updated_at = ? WHERE id = ?", [now(), $id]);
            cancel_confirmations($id);
            audit('ticket.status', "$id closed");
            flash('تم إغلاق التذكرة.');
        } elseif ($do === 'confirm' && !$staff && $t['status'] !== 'closed') {
            $c   = row('SELECT * FROM confirmations WHERE id = ? AND ticket_id = ?', [(int)input('cid', 12), $id]);
            $yes = input('answer', 3) === 'yes';
            if ($c && $c['created_at'] < gmdate('Y-m-d H:i:s', time() - CONFIRM_TTL)) {
                cancel_confirmations($id);
                flash('انتهت مهلة التأكيد. اطلب الإجراء من جديد.', 'error');
                $c = null;
            }
            if ($c && q("UPDATE confirmations SET status = ? WHERE id = ? AND status = 'pending'", [$yes ? 'done' : 'rejected', $c['id']])->rowCount() === 1) {
                $a = row('SELECT * FROM actions WHERE id = ? AND tenant_id = ? AND enabled = 1', [$c['action_id'], $tid]);
                $result = !$yes
                    ? 'رفضت تنفيذ الإجراء.'
                    : ($a
                        ? 'أكدت التنفيذ. نتيجة النظام: ' . run_action($a, json_decode($c['args'], true) ?: [], $u, $id, 'confirm-' . $c['id'] . '-' . substr(hash('sha256', config('app_key') . $c['id']), 0, 16))
                        : 'الإجراء لم يعد متاحاً.');
                add_message($id, (int)$u['id'], 'customer', $result);
                if ($yes && $t['status'] === 'escalated') notify_staff($id, 'نفّذ العميل إجراءً');
                request_answer($id);
            }
        }
        redirect("?p=ticket&id=$id");
    }

    $cats  = categories($tid);
    $who   = ['customer' => 'العميل', 'ai' => 'المساعد الذكي', 'agent' => 'الدعم الفني', 'note' => 'ملاحظة داخلية'];
    $claimBtn = $staff && !$t['assigned_to']
        ? '<form method="post" action="?p=ticket&amp;id=' . $id . '" class="inline-actions">' . csrf_field() . '<input type="hidden" name="do" value="claim"><button type="submit" class="btn-outline">✓ استلام التذكرة</button></form>'
        : '';

    $html = '<div class="card ticket-meta">'
        . '<div><span>الحالة:</span> ' . badge('status', $t['status'], STATUS[$t['status']] ?? $t['status']) . '</div>'
        . '<div><span>الأولوية:</span> ' . badge('prio', $t['priority'], PRIORITY[$t['priority']] ?? $t['priority']) . '</div>'
        . (isset($cats[$t['category_id']]) ? '<div><span>القسم:</span> <span class="badge">' . e($cats[$t['category_id']]) . '</span></div>' : '')
        . ($t['product'] !== '' ? '<div><span>المنتج:</span> ' . e($t['product']) . '</div>' : '')
        . (ticket_ai_opted_out($t) ? '<div><span class="badge">معالجة بشرية فقط (خصوصية)</span></div>' : '')
        . ($staff && is_late($t) ? '<div><span class="badge badge-err">متجاوزة مهلة SLA</span></div>' : '')
        . ($t['rating'] > 0 ? '<div><span>التقييم:</span> <span class="badge badge-ok">' . (int)$t['rating'] . ' / 5 ★</span></div>' : '')
        . ($staff ? '<div><span>العميل:</span> <strong>' . e($t['customer_name']) . '</strong> <small>(' . e($t['customer_email']) . ')</small></div>' : '')
        . ($staff ? '<div><span>الموظف المكلّف:</span> ' . e($t['agent_name'] ?: 'غير معيّن') . '</div>' : '')
        . '<div><span>آخر تحديث:</span> <small>' . e($t['updated_at']) . ' UTC</small></div>'
        . '<div class="inline-actions">' . $claimBtn . '<a class="btn-outline" href="?p=ticket&amp;id=' . $id . '">↻ تحديث</a></div>'
        . '</div>';

    $files = ticket_files($id);
    $html .= '<div class="thread">';
    foreach (rows('SELECT * FROM messages WHERE ticket_id = ? ORDER BY id', [$id]) as $m) {
        if ($m['kind'] === 'note' && !$staff) continue;
        $html .= '<article class="msg ' . e($m['kind']) . '"><div class="msg-head"><strong>' . e($who[$m['kind']]) . '</strong><small>' . e($m['created_at']) . ' UTC</small></div>'
            . '<div class="msg-body">' . format_body($m['body']) . '</div>';
        foreach ($files[(int)$m['id']] ?? [] as $f) {
            $scanBadge = ($f['scan_status'] ?? 'clean') === 'clean' ? ' <span class="badge badge-ok">مفحوص ✔</span>' : '';
            $html .= '<p class="att-item"><a href="?p=file&amp;id=' . (int)$f['id'] . '">📎 ' . e($f['name']) . '</a> <small>' . (int)ceil($f['size'] / 1024) . ' KB</small>' . $scanBadge . '</p>';
            if ($staff && !empty($f['extracted_text'])) {
                $html .= '<details class="att-extract"><summary>النص المستخرج من المرفق</summary><pre><code>' . e(mb_substr((string)$f['extracted_text'], 0, 1500)) . '</code></pre></details>';
            }
        }
        $html .= '</article>';
    }
    $html .= '</div>';

    if (answer_pending($id) && !ticket_ai_opted_out($t)) {
        $last = (int)row("SELECT MAX(id) id FROM messages WHERE ticket_id = ? AND kind <> 'note'", [$id])['id'];
        $html .= '<div class="card typing-box" data-poll="?p=poll&amp;id=' . $id . '" data-last="' . $last . '">⏳ المساعد الذكي يكتب الرد الآن…</div>';
    }

    if (!$staff && $t['status'] !== 'closed') {
        foreach (rows("SELECT c.*, a.description FROM confirmations c JOIN actions a ON a.id = c.action_id WHERE c.ticket_id = ? AND c.status = 'pending'", [$id]) as $c) {
            $details = '';
            foreach (json_decode($c['args'], true) ?: [] as $k => $v) {
                $details .= '<li><strong>' . e($k) . ':</strong> ' . e(is_scalar($v) ? $v : '') . '</li>';
            }
            $html .= form(
                "?p=ticket&id=$id",
                '<input type="hidden" name="do" value="confirm"><input type="hidden" name="cid" value="' . (int)$c['id'] . '">'
                . '<div class="confirm-title">تأكيد مطلوب لتنفيذ الإجراء</div><p>' . e($c['description']) . '</p>'
                . ($details ? "<ul>$details</ul>" : '')
                . '<div class="form-actions"><button type="submit" name="answer" value="yes">نعم، نفّذ الإجراء</button> '
                . '<button type="submit" name="answer" value="no" class="btn-danger">رفض</button></div>',
                '',
                'confirm-card'
            );
        }
    }

    if ($t['status'] !== 'closed') {
        $draft   = (string)($_SESSION['draft'][$id] ?? '');
        $noteChk = !empty($_SESSION['draft_note'][$id]) || !empty($_SESSION['ai_review'][$id]['is_note']);
        unset($_SESSION['draft'][$id], $_SESSION['draft_note'][$id]);

        if ($staff && ($list = array_column(rows('SELECT id, title FROM canned WHERE tenant_id = ? ORDER BY title', [$tid]), 'title', 'id'))) {
            $html .= form("?p=ticket&id=$id", '<input type="hidden" name="do" value="canned"><label><span>رد جاهز</span><select name="canned">' . options($list, 0) . '</select></label>', 'إدراج في الرد', 'compact-form');
        }
        if ($staff && !ticket_ai_opted_out($t)) {
            $html .= '<div class="card ai-lead-bar">'
                . '<div class="ai-lead-title"><strong>قيادة الدعم الذكية</strong><small class="muted">اطلب خطة إصلاح، أو مسودة جاهزة، أو راجع ردك قبل الإرسال</small></div>'
                . '<div class="inline-actions">'
                . '<form method="post" action="?p=ticket&amp;id=' . $id . '" class="inline-actions">' . csrf_field() . '<input type="hidden" name="do" value="lead_plan"><button type="submit" class="btn-outline">🧠 خطة قائد الفريق</button></form>'
                . '<form method="post" action="?p=ticket&amp;id=' . $id . '" class="inline-actions">' . csrf_field() . '<input type="hidden" name="do" value="draft"><button type="submit">✨ اقترح رداً بالذكاء</button></form>'
                . '</div></div>';
        }
        if ($staff && !empty($_SESSION['ai_plan'][$id])) {
            $planText = (string)$_SESSION['ai_plan'][$id];
            unset($_SESSION['ai_plan'][$id]);
            $html .= '<section class="card ai-lead-card">'
                . '<div class="card-head-row"><h3>🧠 تحليل وخطة قائد الفريق للتذكرة</h3><span class="badge badge-ok">رؤية داخلية للفريق</span></div>'
                . '<div class="msg-body mt-sm">' . format_body($planText) . '</div>'
                . '</section>';
        }
        if ($staff && !empty($_SESSION['ai_review'][$id]) && is_array($_SESSION['ai_review'][$id])) {
            $rev     = $_SESSION['ai_review'][$id];
            $verdict = preg_replace('/[^a-z_]/', '', (string)($rev['verdict'] ?? 'needs_edit'));
            $html .= '<section class="card ai-review-card verdict-' . e($verdict) . '">'
                . '<div class="card-head-row"><h3>🔍 مراجعة قائد الفريق لمسودتك</h3><span class="badge">' . e((string)$rev['verdict_label']) . '</span></div>'
                . '<div class="ai-review-feedback mt-sm"><strong>توجيهات قائد الفريق:</strong><div class="msg-body mt-xs">' . format_body((string)$rev['feedback']) . '</div></div>'
                . '<div class="ai-review-proposed mt-sm"><strong>الرد الصحيح المقترح:</strong><div class="msg-body mt-xs">' . format_body((string)$rev['improved']) . '</div></div>'
                . '<div class="inline-actions mt-sm">'
                . '<form method="post" action="?p=ticket&amp;id=' . $id . '" class="inline-actions">' . csrf_field() . '<input type="hidden" name="do" value="apply_review"><button type="submit">✓ اعتماد الرد المقترح في حقل الرد</button></form>'
                . '<form method="post" action="?p=ticket&amp;id=' . $id . '" class="inline-actions">' . csrf_field() . '<input type="hidden" name="do" value="dismiss_review"><button type="submit" class="btn-outline">إخفاء</button></form>'
                . '</div></section>';
        }

        if ($staff) {
            $html .= form(
                "?p=ticket&id=$id",
                '<input type="hidden" name="do" value="reply">'
                . field('رد الموظف / ملاحظة', 'body', 'textarea', $draft)
                . files_field()
                . '<label class="inline"><input type="checkbox" name="note" value="1"' . ($noteChk ? ' checked' : '') . '> ملاحظة داخلية (لا يراها العميل)</label>'
                . '<div class="form-actions">'
                . '<button type="submit" name="do" value="reply">إرسال الرد</button>'
                . (ticket_ai_opted_out($t) ? '' : '<button type="submit" name="do" value="review_reply" class="btn-outline">🔍 مراجعة الرد بالذكاء (قائد الفريق)</button>')
                . (!empty($_SESSION['ai_review'][$id]['held']) && (ai_gate_mode() === 'advise' || $u['role'] === 'admin')
                    ? '<button type="submit" name="do" value="force_reply" class="btn-outline">إرسال رغم الملاحظات</button>' : '')
                . '</div>',
                ''
            );
        } else {
            $html .= form(
                "?p=ticket&id=$id",
                '<input type="hidden" name="do" value="reply">'
                . field('ردك على التذكرة', 'body', 'textarea', $draft)
                . files_field(),
                'إرسال الرد'
            );
        }
    }

    if ($staff) {
        $selS = '';
        foreach (STATUS as $k => $l) $selS .= "<option value=\"$k\"" . ($k === $t['status'] ? ' selected' : '') . '>' . e($l) . '</option>';
        $selP = '';
        foreach (PRIORITY as $k => $l) $selP .= "<option value=\"$k\"" . ($k === $t['priority'] ? ' selected' : '') . '>' . e($l) . '</option>';
        $selA = '<option value="0">— غير معيّن —</option>';
        foreach (rows("SELECT id, name FROM users WHERE tenant_id = ? AND role IN ('agent','admin') AND active = 1 ORDER BY name", [$tid]) as $ag) {
            $selA .= '<option value="' . (int)$ag['id'] . '"' . ((int)$t['assigned_to'] === (int)$ag['id'] ? ' selected' : '') . '>' . e($ag['name']) . '</option>';
        }
        $html .= form(
            "?p=ticket&id=$id",
            '<input type="hidden" name="do" value="update_meta"><div class="row-3">'
            . "<label><span>الحالة</span><select name=\"status\">$selS</select></label>"
            . "<label><span>الأولوية</span><select name=\"priority\">$selP</select></label>"
            . '<label><span>القسم</span><select name="category">' . options(categories($tid), $t['category_id'], 'بدون قسم') . '</select></label>'
            . "<label><span>تعيين لموظف</span><select name=\"assigned_to\">$selA</select></label>"
            . '</div>',
            'تحديث التذكرة'
        );
    } elseif ($t['status'] !== 'closed') {
        $html .= form("?p=ticket&id=$id", '<input type="hidden" name="do" value="close"><p class="muted">إذا انتهت حاجتك يمكنك إغلاق التذكرة.</p>', 'إغلاق التذكرة', 'compact-form');
    }

    if ($staff && in_array($t['status'], ['resolved', 'closed'], true) && !ticket_ai_opted_out($t)) {
        $html .= form("?p=ticket&id=$id", '<input type="hidden" name="do" value="article">', 'حوّل الحل إلى مقال', 'compact-form');
    }
    if (!$staff && !$t['rating'] && in_array($t['status'], ['resolved', 'closed'], true)) {
        $html .= form("?p=ticket&id=$id", '<input type="hidden" name="do" value="rate"><label><span>كيف تقيّم الدعم؟</span><select name="rating">' . options([5 => 'ممتاز', 4 => 'جيد جداً', 3 => 'جيد', 2 => 'ضعيف', 1 => 'سيئ'], 5) . '</select></label>', 'إرسال التقييم', 'compact-form');
    }
    if ($u['role'] === 'admin') {
        $html .= '<div class="card">'
            . delete_box("?p=ticket&id=$id", 'delete_ticket', 'حذف هذه التذكرة', 'أحذف التذكرة ورسائلها ومرفقاتها نهائياً')
            . (row("SELECT id FROM users WHERE id = ? AND tenant_id = ? AND role = 'customer'", [$t['user_id'], $tid])
                ? delete_box("?p=ticket&id=$id", 'delete_customer', 'حذف هذا العميل', 'أحذف العميل وكل تذاكره نهائياً')
                : '')
            . '</div>';
    }

    render("#$id — {$t['subject']}", $html);
    break;

case 'assistant':
    $u = require_role();
    header('Content-Type: application/json; charset=utf-8');
    if ($post && input('do', 10) === 'clear') {
        set_setting('chat_' . (int)$u['id'], '[]');
        echo json_encode(['ok' => true]);
        break;
    }
    $msg = input('message', 1000);
    if (!$post || $msg === '' || !rate_limit('chat:' . $u['id'], 15, 300)) {
        echo json_encode(['error' => 'تمهّل قليلاً ثم أعد المحاولة.'], JSON_UNESCAPED_UNICODE);
        break;
    }
    ignore_user_abort(true);
    $history = chat_load((int)$u['id']);
    $history[] = ['role' => 'user', 'content' => $msg];
    $history = array_slice($history, -16);
    session_write_close();
    try {
        $reply = assistant_reply($u, $history);
    } catch (Throwable $ex) {
        error_log('assistant: ' . $ex->getMessage());
        $errMsg = $u['role'] !== 'customer'
            ? 'تعذر إكمال رد المساعد: ' . mb_substr($ex->getMessage(), 0, 220)
            : 'المساعد غير متاح حالياً. افتح تذكرة وسنرد عليك.';
        echo json_encode(['error' => $errMsg], JSON_UNESCAPED_UNICODE);
        break;
    }
    chat_add((int)$u['id'], 'user', $msg);
    chat_add((int)$u['id'], 'assistant', $reply);
    echo json_encode(['reply' => $reply], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    break;

case 'setup':
    setup_page($post);
    break;

case 'branding':
    branding_page($post);
    break;

case 'security':
    require_role('admin');
    $checks = run_security_audit();
    $rowsHtml = array_map(function ($c) {
        $badge = match ($c['status']) {
            'pass' => '<span class="badge badge-ok">ناجح ✔</span>',
            'warn' => '<span class="badge badge-status-escalated">تحذير ⚠</span>',
            default => '<span class="badge badge-err">فشل ✘</span>',
        };
        return [e($c['name']), $badge, e($c['detail'])];
    }, $checks);
    $note = '<div class="alert-note"><strong>ملاحظة الشفافية الأمنية:</strong> تجري هذه الصفحة فحصاً آلياً شاملاً لمؤشرات الأمان الأساسية (SSRF، XSS، التشفير، فحص الفيروسات والـ Polyglot، تنقيح الخصوصية، وحماية المجلدات). لا يغني الفحص الآلي الداخلي عن إجراء اختبار اختراق مستقل من جهة خارجية متخصصة قبل الاعتماد في بيئات شديدة الحساسية.</div>';
    render('التدقيق الأمني الذاتي', $note . table(['نقطة الفحص', 'النتيجة', 'التفاصيل'], $rowsHtml));
    break;

case 'poll':
    $u = require_role();
    $t = row('SELECT user_id FROM tickets WHERE id = ? AND tenant_id = ?', [$id, $tid]);
    if (!$t || ($u['role'] === 'customer' && (int)$t['user_id'] !== (int)$u['id'])) abort(404, 'غير موجود.');
    header('Content-Type: application/json');
    echo json_encode([
        'last'    => (int)row("SELECT MAX(id) id FROM messages WHERE ticket_id = ? AND kind <> 'note'", [$id])['id'],
        'pending' => answer_pending($id),
    ]);
    break;

case 'file':
    $u = require_role();
    if (!send_attachment($id, $u['role'] === 'customer' ? (int)$u['id'] : null, $u['role'] !== 'customer', $tid)) {
        abort(404, 'الملف غير موجود.');
    }
    break;

case 'dashboard':
    require_role('admin');
    $n = fn(string $sql, array $p = []) => (int)row("SELECT COUNT(*) n FROM $sql", $p)['n'];
    $totalTickets = $n('tickets WHERE tenant_id = ?', [$tid]);
    $noHuman = $totalTickets - $n("tickets t WHERE t.tenant_id = ? AND EXISTS (SELECT 1 FROM messages m WHERE m.ticket_id = t.id AND (m.kind = 'agent' OR (m.kind = 'note' AND m.user_id IS NULL)))", [$tid]);
    $aiRate = $totalTickets > 0 ? round(($noHuman / $totalTickets) * 100) . '%' : '—';

    $cards = [
        'إجمالي التذاكر'         => $totalTickets,
        'مفتوحة'                 => $n("tickets WHERE tenant_id = ? AND status = 'open'", [$tid]),
        'بانتظار المختصين'       => $n("tickets WHERE tenant_id = ? AND status = 'escalated'", [$tid]),
        'محلولة ومغلقة'          => $n("tickets WHERE tenant_id = ? AND status IN ('resolved','closed')", [$tid]),
        'نسبة الاكتفاء بالذكاء'  => $aiRate,
        'متوسط تقييم العملاء'     => ($avg = row('SELECT AVG(rating) a FROM tickets WHERE tenant_id = ? AND rating > 0', [$tid])['a']) ? round((float)$avg, 1) . ' / 5' : '—',
        'العملاء المسجلون'       => $n("users WHERE tenant_id = ? AND role = 'customer' AND is_guest = 0", [$tid]),
        'الموظفون'               => $n("users WHERE tenant_id = ? AND role <> 'customer'", [$tid]),
        'ردود الذكاء / الموظفين' => $n("messages m JOIN tickets t ON t.id = m.ticket_id WHERE t.tenant_id = ? AND m.kind = 'ai'", [$tid]) . ' / ' . $n("messages m JOIN tickets t ON t.id = m.ticket_id WHERE t.tenant_id = ? AND m.kind = 'agent'", [$tid]),
    ];
    $h = '';
    foreach ($cards as $l => $v) $h .= "<div class=\"card stat\"><b>" . e((string)$v) . "</b><span>$l</span></div>";

    $escRows = rows(
        "SELECT t.id, t.subject, t.priority, t.updated_at, u.name FROM tickets t JOIN users u ON u.id = t.user_id WHERE t.tenant_id = ? AND t.status = 'escalated' ORDER BY CASE t.priority WHEN 'urgent' THEN 0 WHEN 'high' THEN 1 ELSE 2 END, t.updated_at DESC LIMIT 8",
        [$tid]
    );
    $escHtml = table(
        ['#', 'الموضوع', 'العميل', 'الأولوية', 'آخر تحديث'],
        array_map(fn($r) => [
            (int)$r['id'],
            '<a href="?p=ticket&amp;id=' . (int)$r['id'] . '">' . e($r['subject']) . '</a>',
            e($r['name']),
            badge('prio', $r['priority'], PRIORITY[$r['priority']] ?? $r['priority']),
            e($r['updated_at']),
        ], $escRows),
        'لا توجد تذاكر بانتظار المختصين حالياً.'
    );

    $pendingJobs = $n("jobs WHERE tenant_id = ? AND status IN ('pending','running')", [$tid]);
    $failedJobs  = $n("jobs WHERE tenant_id = ? AND status = 'failed'", [$tid]);
    $mc = mail_config($tid);
    $sc = scanner_config($tid);
    $health = '<div class="card"><h3>حالة النظام والهوية والأمان</h3><ul class="health-list">'
        . '<li>الشركة / المركز المفعّل: <strong>' . e(brand_name($tid)) . '</strong> (#' . $tid . ') (<a href="?p=branding">تخصيص الهوية</a>)</li>'
        . '<li>إصدار السكربت: <strong>v' . e(APP_VERSION) . '</strong> ' . (is_super_admin() ? '(<a href="?p=updates">فحص التحديثات</a>)' : '') . '</li>'
        . '<li>الترخيص: ' . (license_valid() ? '<strong>سارٍ ✔</strong>' : '<strong>غير مفعّل ✘</strong>') . '</li>'
        . '<li>فحص الفيروسات والمرفقات: <strong>' . e($sc['mode']) . '</strong> · تنقيح الخصوصية (PII): <strong>' . (pii_redact_enabled($tid) ? 'مفعّل ✔' : 'معطّل') . '</strong></li>'
        . '<li>البحث في المعرفة: <strong>' . (ai_embed_model() !== '' ? 'هجين دلالي + BM25 (' . e(ai_embed_model()) . ')' : 'محلي ذكي (BM25 + جذور عربية + N-gram)') . '</strong></li>'
        . '<li>وضع الطابور: <strong>' . e((string)config('queue')) . '</strong> (قيد الانتظار: ' . $pendingJobs . ' · فاشلة: ' . $failedJobs . ')</li>'
        . '<li>بريد الإشعارات: <strong>' . e((string)$mc['driver']) . '</strong> (' . e((string)$mc['from']) . ')</li>'
        . '<li>مقالات المعرفة المنشورة: <strong>' . $n('articles WHERE tenant_id = ? AND published = 1', [$tid]) . '</strong></li>'
        . '</ul></div>';

    render('لوحة التحكم', "<div class=\"grid\">$h</div>" . dashboard_charts($tid) . "<h2>تذاكر تنتظر المختصين</h2>$escHtml$health");
    break;

case 'ai':
    require_role('admin');
    if (!is_super_admin()) {
        // مدير الشركة يعدّل إرشادات شركته فقط؛ المفاتيح والنماذج والحدود عامة للمنصة
        if ($post) {
            set_tsetting('ai_prompt_extra', input('prompt_extra', 2000), $tid);
            audit('ai.settings', 'prompt');
            flash('تم حفظ الإرشادات.');
            redirect('?p=ai');
        }
        render('نماذج الذكاء الاصطناعي', form('?p=ai', field('إرشادات إضافية لقائد الدعم الذكي لهذه الشركة', 'prompt_extra', 'textarea', tsetting('ai_prompt_extra', $tid), false)));
        break;
    }
    if ($post) {
        $do = input('do', 20);
        $fetchErrors = [];
        foreach (PROVIDERS as $k => $v) {
            if ($key = input("key_$k", 300)) set_setting("key_$k", encrypt($key));
            if ($do === 'fetch' && ai_key($k) !== '') {
                $err = null;
                $list = ai_fetch_models($k, $err);
                if ($list) set_setting("list_$k", json_encode($list));
                elseif ($err) $fetchErrors[] = $v[0] . ': ' . $err;
            }
        }
        if ($do === 'reindex') {
            $emb = input('embed_model', 100);
            if (isset(EMBED_MODELS[$emb])) set_setting('ai_embed_model', $emb);
            $curEmb = setting('ai_embed_model');
            if ($curEmb === '') {
                flash('البحث يعمل حالياً بالوضع المحلي الذكي (BM25 + جذور عربية + N-gram) ولا يحتاج فهرسة متجهات أو مفتاح API إضافي.');
                redirect('?p=ai');
            }
            [$ep] = explode(':', $curEmb, 2);
            if (ai_key($ep) === '') {
                $pLabel = PROVIDERS[$ep][0] ?? $ep;
                flash("اخترت نموذج Embeddings من {$pLabel}، لكن مفتاح API الخاص به غير محفوظ. أدخل مفتاح {$pLabel} أولاً أو اختر «محلي ذكي».", 'error');
                redirect('?p=ai');
            }
            $okCnt   = 0;
            $failCnt = 0;
            $lastErr = '';
            foreach (rows('SELECT id, title, body FROM articles WHERE tenant_id = ? AND published = 1', [$tid]) as $a) {
                $err = null;
                if (kb_index_article((int)$a['id'], $a['title'], $a['body'], $err)) {
                    $okCnt++;
                } else {
                    $failCnt++;
                    if ($err) $lastErr = $err;
                }
            }
            if ($failCnt > 0 && $okCnt === 0) {
                flash('تعذر توليد المتجهات من المزود: ' . ($lastErr ?: 'تحقق من صحة مفتاح API أو رصيد الحساب.'), 'error');
            } elseif ($failCnt > 0) {
                flash("تمت فهرسة $okCnt مقالاً، وتعذر فهرسة $failCnt مقالاً ($lastErr).", 'error');
            } else {
                flash("تمت فهرسة $okCnt مقالاً دلالياً بنجاح ✔");
            }
            audit('ai.reindex', "ok=$okCnt fail=$failCnt");
            redirect('?p=ai');
        }
        if ($do === 'save') {
            $on = array_values(array_filter((array)($_POST['models'] ?? []), 'is_string'));
            set_setting('ai_models', json_encode($on));
            set_setting('ai_default', input('default', 150));
            $emb = input('embed_model', 100);
            if (isset(EMBED_MODELS[$emb])) set_setting('ai_embed_model', $emb);
            set_setting('ai_mode', input('ai_mode', 20) === 'diagnostic' ? 'diagnostic' : 'full');
            set_tsetting('ai_prompt_extra', input('prompt_extra', 2000), $tid);
            set_setting('ai_gate', in_array(input('ai_gate', 10), ['advise', 'strict', 'off'], true) ? input('ai_gate', 10) : 'advise');
            flash('تم حفظ إعدادات الذكاء الاصطناعي والبحث الدلالي.');
        } elseif ($fetchErrors) {
            flash('حُفظت المفاتيح، وتعذر الجلب من: ' . implode(' | ', $fetchErrors), 'error');
        } else {
            flash('تم حفظ المفاتيح وتحديث قائمة النماذج المتاحة.');
        }
        audit('ai.settings', $do);
        redirect('?p=ai');
    }

    $on = ai_enabled();
    $h  = '';
    $opts = '';
    foreach (PROVIDERS as $k => [$label]) {
        $boxes = '';
        foreach (json_decode(setting("list_$k") ?: '[]', true) as $m) {
            $val = "$k:$m";
            $boxes .= '<label class="inline"><input type="checkbox" name="models[]" value="' . e($val) . '"' . (in_array($val, $on, true) ? ' checked' : '') . '> ' . e($m) . '</label>';
        }
        $h .= '<fieldset><legend>' . e($label) . (ai_key($k) !== '' ? ' <span class="badge badge-ok">متصل ✓</span>' : '') . '</legend>'
            . field('مفتاح API (اتركه فارغاً للإبقاء على الحالي)', "key_$k", 'password', '', false)
            . ($boxes ? "<div class=\"models\">$boxes</div>" : '<p class="muted">احفظ المفتاح ثم اضغط «جلب النماذج» لعرض قائمة النماذج.</p>')
            . '</fieldset>';
    }
    foreach ($on as $m) {
        $opts .= '<option value="' . e($m) . '"' . ($m === setting('ai_default') ? ' selected' : '') . '>' . e($m) . '</option>';
    }
    $curMode  = ai_mode();
    $modeOpts = '<option value="full"' . ($curMode === 'full' ? ' selected' : '') . '>الوضع القيادي الشامل — الرد، التشخيص، إصلاح الأعطال، وخدمة العملاء</option>'
        . '<option value="diagnostic"' . ($curMode === 'diagnostic' ? ' selected' : '') . '>وضع التشخيص فقط — جمع البيانات والتصعيد دون تقديم حلول للعميل</option>';

    $inner = $h
        . '<div class="row-3">'
        . '<label><span>النموذج الافتراضي للمساعد</span><select name="default">' . ($opts ?: '<option value="">— فعّل نموذجاً أولاً —</option>') . '</select></label>'
        . '<label><span>نموذج البحث الدلالي في المعرفة (Embeddings)</span><select name="embed_model">' . options(EMBED_MODELS, setting('ai_embed_model')) . '</select></label>'
        . '<label><span>وضع صلاحية المساعد الذكي</span><select name="ai_mode">' . $modeOpts . '</select></label>'
        . '<label><span>مراجعة ردود الفريق قبل الإرسال</span><select name="ai_gate">' . options(['advise' => 'إلزامية مع إمكانية التجاوز', 'strict' => 'صارمة (التجاوز للمدير فقط)', 'off' => 'معطلة'], ai_gate_mode()) . '</select></label>'
        . '</div>'
        . field('إرشادات إضافية لقائد الدعم الذكي لهذه الشركة', 'prompt_extra', 'textarea', tsetting('ai_prompt_extra', $tid) ?: setting('ai_prompt_extra'), false)
        . '<div class="form-actions">'
        . '<button type="submit" name="do" value="save">حفظ النماذج والإرشادات</button> '
        . '<button type="submit" name="do" value="fetch" class="btn-outline">حفظ المفاتيح وجلب النماذج</button> '
        . '<button type="submit" name="do" value="reindex" class="btn-outline">↻ إعادة فهرسة المقالات دلالياً</button>'
        . '</div>';
    render('نماذج الذكاء الاصطناعي', form('?p=ai', $inner, ''));
    break;

case 'mail':
    require_role('admin');
    if ($post) {
        $do = input('do', 10);
        if ($do === 'test') {
            $to = mb_strtolower(input('test_email', 190));
            if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
                flash('أدخل بريداً إلكترونياً صحيحاً للاختبار.', 'error');
            } else {
                try {
                    send_test_mail($to);
                    audit('mail.test', "ok $to");
                    flash(mail_config($tid)['driver'] === 'log'
                        ? 'طريقة الإرسال «سجل محلي»: كُتبت الرسالة في storage/mail.log ولم تُرسل فعلياً.'
                        : "قبِل خادم البريد رسالة الاختبار بالقالب الاحترافي إلى $to ✔");
                } catch (Throwable $ex) {
                    audit('mail.test', 'fail ' . $ex->getMessage());
                    flash('فشل الإرسال: ' . $ex->getMessage(), 'error');
                }
            }
            redirect('?p=mail');
        }

        $driver = input('driver', 10);
        $from   = mb_strtolower(input('from', 190));
        $enc    = input('encryption', 10);
        $port   = (int)input('port', 5);
        if (!in_array($driver, ['brevo', 'smtp', 'mail', 'log'], true)) $driver = 'log';
        if (!in_array($enc, ['starttls', 'tls', 'none'], true)) $enc = 'starttls';
        if ($port < 1 || $port > 65535) $port = 587;
        if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
            flash('بريد المرسل (From) غير صالح.', 'error');
            redirect('?p=mail');
        }

        $bk = input('brevo_key', 300);
        if ($bk !== '' && !preg_match('/^(xkeysib|xsmtpsib)-[A-Za-z0-9-]+$/', $bk)) {
            flash('مفتاح Brevo غير صالح: يجب أن يبدأ بـ xkeysib- (API) أو xsmtpsib- (SMTP). لم تُحفظ الإعدادات.', 'error');
            redirect('?p=mail');
        }

        $host = strtolower(input('host', 190));
        if (!is_super_admin()) {
            if ($host !== '' && $driver === 'smtp') {
                $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
                if (!$ips || array_filter($ips, fn($ip) => !is_public_ip($ip)) || !in_array($port, [25, 465, 587, 2525], true)) {
                    flash('خادم SMTP يجب أن يكون عنواناً عاماً على منفذ بريد معروف.', 'error');
                    redirect('?p=mail');
                }
            }
            // لا تُنقل كلمة مرور محفوظة إلى خادم جديد
            $cur = mail_config($tid);
            if ($driver === 'smtp' && $cur['password'] !== '' && $host !== strtolower((string)$cur['host']) && input('smtp_password', 300) === '') {
                flash('عند تغيير خادم SMTP أدخل كلمة مروره من جديد.', 'error');
                redirect('?p=mail');
            }
        }

        set_tsetting('mail_driver', $driver, $tid);
        set_tsetting('mail_from', $from, $tid);
        set_tsetting('mail_host', $host, $tid);
        set_tsetting('mail_port', (string)$port, $tid);
        set_tsetting('mail_encryption', $enc, $tid);
        set_tsetting('mail_username', input('username', 190), $tid);
        if ($pw = input('smtp_password', 300)) set_tsetting('mail_password', encrypt($pw), $tid);
        if ($bk !== '') set_tsetting('mail_brevo_key', encrypt($bk), $tid);
        audit('mail.settings', $driver);
        flash('تم حفظ إعدادات البريد لهذه الشركة بنجاح.');
        redirect('?p=mail');
    }

    $mc = mail_config($tid);
    $drivers = [
        'brevo' => 'Brevo API v3 (موصى به — عبر HTTPS بدون منافذ SMTP)',
        'smtp'  => 'خادم SMTP (Brevo SMTP أو أي خادم آخر)',
        'mail'  => 'دالة PHP mail()',
        'log'   => 'سجل محلي للتجربة (storage/mail.log)',
    ];
    $drvOpts = '';
    foreach ($drivers as $dk => $dl) {
        $drvOpts .= "<option value=\"$dk\"" . ($mc['driver'] === $dk ? ' selected' : '') . '>' . e($dl) . '</option>';
    }
    $encOpts = '';
    foreach (['starttls' => 'STARTTLS (منفذ 587 / 2525)', 'tls' => 'SSL/TLS (منفذ 465)', 'none' => 'بدون تشفير (محلي فقط)'] as $ek => $el) {
        $encOpts .= "<option value=\"$ek\"" . ($mc['encryption'] === $ek ? ' selected' : '') . '>' . e($el) . '</option>';
    }

    $mailFails = rows("SELECT detail, created_at FROM audit_log WHERE tenant_id = ? AND action = 'mail.fail' ORDER BY id DESC LIMIT 5", [$tid]);
    $mailJobs  = (int)row("SELECT COUNT(*) n FROM jobs WHERE tenant_id = ? AND type = 'mail' AND status = 'failed'", [$tid])['n'];
    $diagHtml  = '';
    if ($mailFails || $mailJobs > 0) {
        $items = '';
        foreach ($mailFails as $mf) {
            $items .= '<li><small>' . e($mf['created_at']) . ' UTC:</small> ' . e($mf['detail']) . '</li>';
        }
        $diagHtml = '<div class="alert-warn"><strong>تنبيه أعطال البريد المسجلة:</strong>'
            . ($mailJobs > 0 ? '<p>يوجد ' . $mailJobs . ' مهمة بريد فاشلة في <a href="?p=jobs">مهام الخلفية</a>.</p>' : '')
            . ($items ? '<ul class="health-list">' . $items . '</ul>' : '')
            . '</div>';
    }

    $guide = '<div class="card"><h3>الربط السريع مع Brevo وقالب البريد الاحترافي</h3><ul class="health-list">'
        . '<li>تأكد أولاً من توثيق بريد المرسل أو النطاق داخل حسابك في Brevo (قسم <strong>Senders &amp; Domains</strong>).</li>'
        . '<li><strong>عند اختيار Brevo API:</strong> أنشئ مفتاح API من <code>SMTP &amp; API → API Keys</code> وضعه في حقل مفتاح Brevo API أدناه.</li>'
        . '<li><strong>عند اختيار SMTP:</strong> الخادم <code>smtp-relay.brevo.com</code>، المنفذ <code>587</code> (STARTTLS)، واسم المستخدم هو <code>Login</code>.</li>'
        . '</ul></div>';

    $formInner = '<label><span>طريقة الإرسال</span><select name="driver">' . $drvOpts . '</select></label>'
        . field('بريد المرسل الموثّق (From Email)', 'from', 'email', (string)$mc['from'], true, 'support@yourdomain.com')
        . '<fieldset><legend>إعدادات Brevo API ' . ($mc['brevo_key'] !== '' ? '<span class="badge badge-ok">مضبوط ✓</span>' : '') . '</legend>'
        . field('مفتاح Brevo API (اتركه فارغاً للإبقاء على الحالي)', 'brevo_key', 'password', '', false, 'xkeysib-...')
        . '</fieldset>'
        . '<fieldset><legend>إعدادات SMTP ' . ($mc['password'] !== '' ? '<span class="badge badge-ok">كلمة المرور محفوظة ✓</span>' : '') . '</legend>'
        . '<div class="row-3">'
        . field('خادم SMTP (Host)', 'host', 'text', (string)($mc['host'] ?: 'smtp-relay.brevo.com'), false)
        . field('المنفذ (Port)', 'port', 'number', (string)($mc['port'] ?: 587), false)
        . "<label><span>التشفير</span><select name=\"encryption\">$encOpts</select></label>"
        . '</div>'
        . field('اسم المستخدم (SMTP Login)', 'username', 'text', (string)$mc['username'], false, 'xxxx@smtp-brevo.com')
        . field('كلمة مرور SMTP (SMTP Key — اتركها فارغة للإبقاء)', 'smtp_password', 'password', '', false)
        . '</fieldset>';

    $me = user();
    $testForm = form(
        '?p=mail',
        '<input type="hidden" name="do" value="test">'
        . field('أرسل رسالة اختبار فورية للتأكد من عمل الإعدادات الحالية ومعاينة القالب', 'test_email', 'email', (string)($me['email'] ?? ''), true),
        'إرسال رسالة تجريبية'
    );

    render('إعدادات البريد الإلكتروني', $diagHtml . $guide . form('?p=mail', $formInner, 'حفظ إعدادات البريد') . $testForm);
    break;

case 'updates':
    require_super();
    if ($post) {
        $do = input('do', 20);
        try {
            if ($do === 'gh_save') {
                $repo = input('github_repo', 150);
                if (!preg_match('#^[a-zA-Z0-9._-]+/[a-zA-Z0-9._-]+$#', $repo)) {
                    throw new RuntimeException('اسم المستودع يجب أن يكون بصيغة username/repo');
                }
                set_setting('github_repo', $repo);
                if ($tk = input('github_token', 300)) set_setting('github_token', encrypt($tk));
                elseif (!empty($_POST['clear_token'])) set_setting('github_token', '');
                set_setting('update_cache', '');
                audit('updates.config', $repo);
                flash('تم حفظ إعدادات مستودع GitHub.');
            } elseif ($do === 'gh_check') {
                $r = github_check_update(true);
                if (empty($r['ok'])) flash((string)$r['error'], 'error');
                elseif (!empty($r['has_update'])) flash('يتوفر إصدار جديد: v' . $r['latest']);
                else flash('أنت على أحدث إصدار متوفر (v' . APP_VERSION . ').');
            } elseif ($do === 'gh_install') {
                $newVer = install_github_update();
                audit('updates.github', "to $newVer");
                flash("تم التحديث بنجاح إلى الإصدار v$newVer ✔");
            } elseif ($do === 'manual_upload') {
                $zf = $_FILES['zip'] ?? null;
                if (!$zf || ($zf['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($zf['tmp_name'])) {
                    throw new RuntimeException('اختر ملف تحديث بصيغة .zip أولاً.');
                }
                $sigBytes = null;
                $sf = $_FILES['sig'] ?? null;
                if ($sf && ($sf['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file($sf['tmp_name'])) {
                    $sigBytes = (string)file_get_contents($sf['tmp_name']);
                }
                apply_update_zip($zf['tmp_name'], $sigBytes);
                audit('updates.manual', (string)($zf['name'] ?? 'upload.zip'));
                flash('تم رفع وتثبيت التحديث بنجاح ✔');
            } elseif ($do === 'backup_create') {
                $bName = create_backup('manual');
                audit('backup.create', $bName);
                flash("تم إنشاء النسخة الاحتياطية: $bName");
            } elseif ($do === 'backup_restore') {
                $bName = input('file', 120);
                restore_backup($bName);
                audit('backup.restore', $bName);
                flash("تم استرجاع النسخة الاحتياطية $bName بنجاح.");
            } elseif ($do === 'backup_delete') {
                $path = safe_backup_path(input('file', 120));
                @unlink($path);
                audit('backup.delete', basename($path));
                flash('تم حذف النسخة الاحتياطية.');
            }
        } catch (Throwable $ex) {
            audit('updates.error', $ex->getMessage());
            flash($ex->getMessage(), 'error');
        }
        redirect('?p=updates');
    }

    $uc    = update_config();
    $check = github_check_update(false);
    $sigOn = $uc['public_key'] !== '';

    $warnBox = backup_dir_exposed()
        ? '<div class="alert-warn"><strong>تنبيه أمني:</strong> مجلد النسخ الاحتياطية موجود داخل مجلد الويب (<code>public/</code>). يُنصح بضبط <code>backup_dir</code> في <code>config/config.php</code> إلى مسار خارج مجلد الويب.</div>'
        : '<div class="alert-note"><strong>الأمان والنسخ الاحتياطي:</strong> تُحفظ النسخ الاحتياطية في <code>storage/backups/</code> خارج مجلد الويب (<code>public/</code>) مع ملف <code>.htaccess</code> للحماية الإضافية.</div>';

    $statusHtml = '';
    if (!empty($check['ok'])) {
        if (!empty($check['has_update'])) {
            $statusHtml = '<div class="alert-update"><strong>يتوفر إصدار جديد: v' . e($check['latest']) . '</strong>'
                . ($check['notes'] ? '<p class="release-notes">' . nl2br(e($check['notes'])) . '</p>' : '')
                . '<form method="post" action="?p=updates" class="mt-sm">' . csrf_field()
                . '<input type="hidden" name="do" value="gh_install">'
                . '<button type="submit">⬇ تنزيل وتثبيت v' . e($check['latest']) . '</button></form></div>';
        } else {
            $statusHtml = '<div class="alert-ok">✔ أنت على أحدث إصدار متوفر (v' . e(APP_VERSION) . ').</div>';
        }
    } else {
        $statusHtml = '<div class="alert-warn">' . e((string)($check['error'] ?? 'اضغط فحص التحديثات للاتصال بـ GitHub.')) . '</div>';
    }

    $ghCard = '<section class="card update-card">'
        . '<div class="card-head-row"><h2>' . e(APP_PRODUCT) . ' — التحديث عبر GitHub</h2><span class="badge badge-ok">● v' . e(APP_VERSION) . '</span></div>'
        . '<p class="muted">المستودع: <code class="inline-code">' . e($uc['repo']) . '</code> · التوقيع الرقمي: '
        . ($sigOn ? '<strong class="text-ok">مفعّل (Ed25519)</strong>' : '<strong>غير مضبوط</strong>') . '</p>'
        . $warnBox
        . $statusHtml
        . '<form method="post" action="?p=updates" class="mt-sm">' . csrf_field()
        . '<input type="hidden" name="do" value="gh_check">'
        . '<button type="submit" class="btn-outline">↻ فحص التحديثات الآن</button></form>'
        . '<details class="mt-md"><summary class="muted">▸ خيار للمستودعات الخاصة وتغيير المستودع (GitHub Token)</summary>'
        . form(
            '?p=updates',
            '<input type="hidden" name="do" value="gh_save">'
            . field('اسم مستودع GitHub (owner/repo)', 'github_repo', 'text', $uc['repo'])
            . field('GitHub Token (اختياري للمستودعات الخاصة)', 'github_token', 'password', '', false, $uc['token'] !== '' ? 'محفوظ ✓ — اتركه فارغاً للإبقاء' : 'ghp_...')
            . ($uc['token'] !== '' ? '<label class="inline"><input type="checkbox" name="clear_token" value="1"> مسح التوكن المحفوظ</label>' : ''),
            'حفظ إعدادات GitHub',
            'inner-form'
        )
        . '</details></section>';

    $manualCard = '<section class="card update-card">'
        . '<h2>التحديث اليدوي (رفع ملف ZIP)</h2>'
        . '<p class="muted">ارفع ملف التحديث بصيغة <code>.zip</code> مباشرة. سيتم تلقائياً أخذ نسخة احتياطية كاملة قبل الاستبدال، مع الحفاظ على <code>config/config.php</code> ومجلد <code>storage/</code>.</p>'
        . form(
            '?p=updates',
            '<input type="hidden" name="do" value="manual_upload">'
            . '<label><span>ملف التحديث (ZIP)</span><input type="file" name="zip" accept=".zip" required></label>'
            . '<label><span>ملف التوقيع الرقمي (.sig) ' . ($sigOn ? '<small class="muted">(مطلوب لوجود مفتاح Ed25519)</small>' : '<small class="muted">(اختياري)</small>') . '</span>'
            . '<input type="file" name="sig" accept=".sig"' . ($sigOn ? ' required' : '') . '></label>'
            . '<div class="form-actions"><button type="submit" class="btn-gold">↑ رفع وتثبيت التحديث</button></div>',
            '',
            'inner-form'
        )
        . '</section>';

    $backups = list_backups();
    $bRows = array_map(function ($b) {
        $dl = '<a class="btn-outline" href="?p=backup_dl&amp;file=' . rawurlencode($b['name']) . '">تنزيل</a>';
        $rs = '<form method="post" action="?p=updates" class="inline-actions">' . csrf_field()
            . '<input type="hidden" name="file" value="' . e($b['name']) . '">'
            . '<button name="do" value="backup_restore" class="btn-outline">استرجاع</button>'
            . '<button name="do" value="backup_delete" class="btn-danger">حذف</button></form>';
        return [
            '<code class="inline-code">' . e($b['name']) . '</code>',
            number_format($b['size'] / 1024, 1) . ' KB',
            gmdate('Y-m-d H:i', $b['mtime']) . ' UTC',
            '<div class="inline-actions">' . $dl . $rs . '</div>',
        ];
    }, $backups);

    $backupCard = '<div class="card card-head-row"><div><h3>النسخ الاحتياطي للنظام وقاعدة البيانات</h3><p class="muted">يتم حفظ حتى 15 نسخة احتياطية حديثة تلقائياً.</p></div>'
        . '<form method="post" action="?p=updates">' . csrf_field()
        . '<input type="hidden" name="do" value="backup_create">'
        . '<button type="submit">＋ إنشاء نسخة احتياطية الآن</button></form></div>'
        . table(['ملف النسخة', 'الحجم', 'التاريخ', 'إجراءات'], $bRows, 'لا توجد نسخ احتياطية محفوظة بعد.');

    render('التحديثات والنسخ الاحتياطي', '<div class="updates-grid">' . $ghCard . $manualCard . '</div>' . $backupCard);
    break;

case 'backup_dl':
    require_super();
    try {
        $path = safe_backup_path(input('file', 120, $_GET));
    } catch (Throwable) {
        abort(404, 'النسخة غير موجودة.');
    }
    header('Content-Type: application/zip');
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: attachment; filename="' . basename($path) . '"');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;

case 'model':
    // اختيار النموذج للفريق فقط؛ العملاء يستخدمون النموذج الافتراضي الذي تحدده الإدارة
    $me = require_role('admin', 'agent');
    if ($post) {
        $wanted = input('model', 150);
        if (!in_array($wanted, ai_enabled(), true)) abort(400, 'نموذج غير مفعّل.');
        q('UPDATE users SET ai_model = ? WHERE id = ?', [$wanted, $me['id']]);
        flash('تم حفظ النموذج المفضّل.');
        redirect('?p=model');
    }
    $cur  = ai_choice(row('SELECT ai_model FROM users WHERE id = ?', [$me['id']])['ai_model']);
    $opts = '';
    foreach (ai_enabled() as $m) {
        $opts .= '<option value="' . e($m) . '"' . ($m === $cur ? ' selected' : '') . '>' . e($m) . '</option>';
    }
    render('نموذج المساعد المفضّل', $opts ? form('?p=model', "<label><span>اختر النموذج</span><select name=\"model\">$opts</select></label>", 'حفظ الاختيار') : '<div class="card">لم تُفعّل نماذج ذكاء من قِبل الإدارة بعد.</div>');
    break;

case 'license':
    require_super();
    if ($post) {
        if (!rate_limit('license', 10, 900)) abort(429, 'محاولات كثيرة. حاول لاحقاً.');
        $do  = input('do', 10);
        $key = $do === 'refresh' ? license_key() : input('key', 200);
        if ($key === '') {
            flash('أدخل مفتاح الترخيص أولاً.', 'error');
            redirect('?p=license');
        }
        $r  = license_refresh($key);
        $ok = !empty($r['ok']) && license_valid();
        flash(
            $ok ? 'تم تفعيل الترخيص والتحقق منه بنجاح.' : 'تعذر التفعيل: ' . (is_string($r['error'] ?? null) ? mb_substr($r['error'], 0, 200) : 'الترخيص غير صالح لهذا النطاق.'),
            $ok ? 'info' : 'error'
        );
        audit('license.activate', $ok ? 'ok' : 'fail');
        redirect('?p=license');
    }
    $info = license_info();
    $p    = $info['payload'];
    $exp  = $p['expires_at'] ?? ($p['exp'] ?? null);
    $expText = $exp ? (is_numeric($exp) ? gmdate('Y-m-d H:i', (int)$exp) . ' UTC' : (string)$exp) : 'غير محدد / دائم';

    $statusCard = '<div class="card"><h3>حالة الترخيص</h3><ul class="health-list">'
        . '<li>الحالة: ' . ($info['valid'] ? '<span class="badge badge-ok">ساري ومفعّل ✔</span>' : '<span class="badge badge-err">غير مفعّل ✘</span>') . '</li>'
        . '<li>المنتج المرتبط: <code class="inline-code">' . e($info['product']) . '</code></li>'
        . '<li>النطاق الحالي: <code class="inline-code">' . e($info['domain']) . '</code></li>'
        . ($p ? '<li>النطاق المرخص: <code class="inline-code">' . e((string)($p['domain'] ?? '')) . '</code>'
            . (!empty($p['allow_subdomains']) ? ' (شامل النطاقات الفرعية لـ ' . e((string)($p['registered_domain'] ?? '')) . ')' : '') . '</li>' : '')
        . ($p ? '<li>تاريخ الانتهاء: <strong>' . e($expText) . '</strong></li>' : '')
        . ($info['ok_at'] ? '<li>آخر تحقق ناجح: <small>' . gmdate('Y-m-d H:i', $info['ok_at']) . ' UTC</small></li>' : '')
        . ($info['last_error'] ? '<li>آخر ملاحظة من الخادم: <small class="text-err">' . e($info['last_error']) . '</small></li>' : '')
        . '</ul></div>';

    $warn = $info['pub_missing'] ? '<div class="flash flash-error">نسخة غير مهيأة: المفتاح العام للترخيص غير مضبوط في license_config.php.</div>' : '';
    $refreshForm = $info['has_key']
        ? form('?p=license', '<input type="hidden" name="do" value="refresh"><p class="muted">إعادة الاتصال بخادم التراخيص (alrase.site) لتحديث صلاحية المفتاح المحفوظ.</p>', 'تحديث التحقق الآن')
        : '';

    render(
        'إدارة الترخيص',
        $warn . $statusCard
        . form('?p=license', '<input type="hidden" name="do" value="activate">' . field('مفتاح الترخيص الجديد', 'key', 'password', '', true, 'أدخل مفتاح الترخيص'), 'تفعيل الترخيص')
        . $refreshForm
    );
    break;

case 'api':
    require_role('admin');
    $new = '';
    if ($post) {
        $do = input('do', 10);
        if ($do === 'key' && ($name = input('name', 100))) {
            $key = 'sk_' . bin2hex(random_bytes(24));
            q('INSERT INTO api_keys (tenant_id, name, hash, created_at) VALUES (?,?,?,?)', [$tid, $name, hash('sha256', $key), now()]);
            audit('apikey.create', $name);
            $new = '<div class="flash">انسخ مفتاح API الآن، لن يظهر مجدداً:<code dir="ltr">' . e($key) . '</code></div>';
        } elseif ($do === 'revoke') {
            q('UPDATE api_keys SET active = 0 WHERE id = ? AND tenant_id = ?', [$id, $tid]);
            audit('apikey.revoke', (string)$id);
            redirect('?p=api');
        } elseif ($do === 'secret') {
            $secret = bin2hex(random_bytes(32));
            set_tsetting('widget_secret', encrypt($secret), $tid);
            audit('widget.secret');
            $new = '<div class="flash">مفتاح توقيع هوية الودجت لهذه الشركة (يظهر مرة واحدة):<code dir="ltr">' . e($secret) . '</code></div>';
        }
    }
    $list = array_map(
        fn($k) => [
            e($k['name']),
            e($k['created_at']),
            $k['active']
                ? '<form method="post" action="?p=api&amp;id=' . (int)$k['id'] . '">' . csrf_field() . '<input type="hidden" name="do" value="revoke"><button class="btn-danger">إلغاء</button></form>'
                : '<span class="muted">ملغى</span>',
        ],
        rows('SELECT * FROM api_keys WHERE tenant_id = ? ORDER BY id DESC', [$tid])
    );
    $origins = config('widget')['origins'];
    $base    = rtrim((string)config('app_url'), '/');
    render(
        'API والودجت',
        $new
        . '<div class="card"><h3>تضمين الودجت لشركة: ' . e(brand_name($tid)) . '</h3><p>النطاقات المسموح لها (من <code>config.php</code>): <strong>'
        . ($origins ? e(implode('، ', $origins)) : 'لا يوجد (الودجت معطّل)') . '</strong> · وضع الزوار: <strong>'
        . (config('widget')['allow_guests'] ? 'مسموح' : 'معطل') . '</strong></p>'
        . '<code dir="ltr">' . e('<script src="' . $base . '/assets/widget.js" data-tenant="' . (string)current_tenant($tid)['slug'] . '" data-identity="..." defer></script>') . '</code></div>'
        . form('?p=api', '<input type="hidden" name="do" value="key">' . field('اسم مفتاح API جديد', 'name'), 'إنشاء مفتاح')
        . table(['الاسم', 'تاريخ الإنشاء', 'الإجراء'], $list, 'لا توجد مفاتيح API بعد.')
        . form('?p=api', '<input type="hidden" name="do" value="secret"><p class="muted">توليد مفتاح جديد لتوقيع هوية الودجت يبطل المفتاح السابق لهذه الشركة.</p>', 'توليد مفتاح توقيع الودجت')
    );
    break;

case 'jobs':
    require_role('admin');
    if ($post) {
        $do = input('do', 20);
        if ($do === 'retry') {
            q("UPDATE jobs SET status = 'pending', attempts = 0, available_at = ?, locked_until = 0, error = NULL WHERE id = ? AND tenant_id = ?", [time(), $id, $tid]);
            flash("أُعيدت جدولة المهمة #$id.");
        } elseif ($do === 'delete') {
            q('DELETE FROM jobs WHERE id = ? AND tenant_id = ?', [$id, $tid]);
            flash("حُذفت المهمة #$id.");
        } elseif ($do === 'retry_all') {
            q("UPDATE jobs SET status = 'pending', attempts = 0, available_at = ?, locked_until = 0, error = NULL WHERE tenant_id = ? AND status = 'failed'", [time(), $tid]);
            flash('أُعيدت جدولة كل المهام الفاشلة.');
        } elseif ($do === 'clear_failed') {
            q("DELETE FROM jobs WHERE tenant_id = ? AND status = 'failed'", [$tid]);
            flash('تم مسح المهام الفاشلة.');
        }
        audit('jobs.' . $do, (string)$id);
        redirect('?p=jobs');
    }
    $jobs = rows('SELECT * FROM jobs WHERE tenant_id = ? ORDER BY id DESC LIMIT 100', [$tid]);
    $rowsHtml = array_map(function ($j) {
        $btns = '<form method="post" action="?p=jobs&amp;id=' . (int)$j['id'] . '" class="inline-actions">' . csrf_field()
            . ($j['status'] === 'failed' ? '<button name="do" value="retry">إعادة</button> ' : '')
            . '<button name="do" value="delete" class="btn-danger">حذف</button></form>';
        return [(int)$j['id'], e($j['type']), e($j['status']), (int)$j['attempts'], e((string)($j['error'] ?? '—')), $btns];
    }, $jobs);
    $bulk = '<div class="card inline-actions"><form method="post" action="?p=jobs">' . csrf_field()
        . '<button name="do" value="retry_all">إعادة كل المهام الفاشلة</button> '
        . '<button name="do" value="clear_failed" class="btn-danger">مسح الفاشلة</button></form></div>';
    render('مهام الخلفية', $bulk . table(['#', 'النوع', 'الحالة', 'المحاولات', 'الخطأ', 'إجراء'], $rowsHtml, 'الطابور فارغ حالياً.'));
    break;

case 'kb':
    require_role('admin', 'agent');
    if ($post) {
        $do = input('do', 10);
        if ($do === 'delete' && $id) {
            q('DELETE FROM articles WHERE id = ? AND tenant_id = ?', [$id, $tid]);
            audit('kb.delete', (string)$id);
            flash('حُذف المقال.');
            redirect('?p=kb');
        }
        $title = input('title', 190);
        $body  = input('body', 10000);
        $pub   = empty($_POST['published']) ? 0 : 1;
        $only  = empty($_POST['staff_only']) ? 0 : 1;
        if ($title && $body) {
            if ($id && row('SELECT id FROM articles WHERE id = ? AND tenant_id = ?', [$id, $tid])) {
                q('UPDATE articles SET title = ?, body = ?, published = ?, staff_only = ? WHERE id = ? AND tenant_id = ?', [$title, $body, $pub, $only, $id, $tid]);
                $artId = $id;
            } else {
                q('INSERT INTO articles (tenant_id, title, body, published, staff_only) VALUES (?,?,?,?,?)', [$tid, $title, $body, $pub, $only]);
                $artId = (int)db()->lastInsertId();
            }
            if ($pub) kb_index_article($artId, $title, $body);
            audit('kb.save', $title);
            flash('تم حفظ المقال وفهرسته للبحث.');
        }
        redirect('?p=kb');
    }
    $a   = $id ? row('SELECT * FROM articles WHERE id = ? AND tenant_id = ?', [$id, $tid]) : null;
    $chk = (!$a || $a['published']) ? ' checked' : '';
    $rowsHtml = array_map(
        fn($x) => [
            '<a href="?p=kb&amp;id=' . (int)$x['id'] . '">' . e($x['title']) . '</a>',
            ($x['published'] ? '<span class="badge badge-ok">منشور</span>' : '<span class="badge">مسودة</span>')
                . ($x['staff_only'] ? ' <span class="badge badge-prio-high">للموظفين</span>' : '')
                . (!empty($x['embedding']) ? ' <span class="badge">دلالي</span>' : ''),
            '<form method="post" action="?p=kb&amp;id=' . (int)$x['id'] . '">' . csrf_field() . '<input type="hidden" name="do" value="delete"><button class="btn-danger">حذف</button></form>',
        ],
        rows('SELECT id, title, published, staff_only, embedding FROM articles WHERE tenant_id = ? ORDER BY id DESC', [$tid])
    );
    render(
        'قاعدة المعرفة',
        form(
            '?p=kb' . ($a ? "&id=$id" : ''),
            field('العنوان', 'title', 'text', $a['title'] ?? '')
            . field('المحتوى', 'body', 'textarea', $a['body'] ?? '')
            . "<label class=\"inline\"><input type=\"checkbox\" name=\"published\" value=\"1\"$chk> منشور (يقرؤه المساعد الذكي ويظهر في مركز المساعدة)</label>"
            . '<label class="inline"><input type="checkbox" name="staff_only" value="1"' . (!empty($a['staff_only']) ? ' checked' : '') . '> للموظفين فقط (لا يراه العملاء ولا مساعد العميل)</label>',
            $a ? 'تحديث المقال' : 'إضافة مقال'
        )
        . table(['العنوان', 'الحالة', ''], $rowsHtml, 'لا توجد مقالات في قاعدة المعرفة بعد.')
    );
    break;

case 'actions':
    require_role('admin');
    if ($post) {
        if (input('do', 10) === 'toggle') {
            q('UPDATE actions SET enabled = 1 - enabled WHERE id = ? AND tenant_id = ?', [$id, $tid]);
            audit('action.toggle', (string)$id);
            redirect('?p=actions');
        }
        $name   = input('name', 40);
        $url    = input('url', 500);
        $secret = input('secret', 200);
        $params = input('params', 200);
        if (!preg_match('/^[a-z][a-z0-9_]{1,39}$/', $name)
            || !preg_match('/^([a-zA-Z0-9_]{1,40}(\s*,\s*[a-zA-Z0-9_]{1,40})*)?$/', $params)
            || !safe_target($url)
            || strlen($secret) < 24
            || row('SELECT id FROM actions WHERE tenant_id = ? AND name = ?', [$tid, $name])) {
            flash('تحقق من المدخلات: اسم إنجليزي غير مكرر، رابط HTTPS عام، ومفتاح سري من 24 خانة على الأقل.', 'error');
        } else {
            q(
                'INSERT INTO actions (tenant_id, name, description, url, params, secret_enc, needs_confirm, enabled) VALUES (?,?,?,?,?,?,?,1)',
                [$tid, $name, input('description', 500), $url, $params, encrypt($secret), empty($_POST['needs_confirm']) ? 0 : 1]
            );
            audit('action.create', $name);
            flash('تم إضافة الإجراء.');
        }
        redirect('?p=actions');
    }
    $list = array_map(
        fn($a) => [
            '<code class="inline-code">' . e($a['name']) . '</code>',
            e($a['url']),
            $a['needs_confirm'] ? 'نعم' : 'لا',
            $a['enabled'] ? '<span class="badge badge-ok">مفعّل</span>' : '<span class="badge">معطّل</span>',
            '<form method="post" action="?p=actions&amp;id=' . (int)$a['id'] . '">' . csrf_field() . '<input type="hidden" name="do" value="toggle"><button class="btn-outline">' . ($a['enabled'] ? 'تعطيل' : 'تفعيل') . '</button></form>',
        ],
        rows('SELECT * FROM actions WHERE tenant_id = ? ORDER BY id DESC', [$tid])
    );
    render(
        'إجراءات المساعد الخارجية',
        '<div class="card"><p>اربط المساعد بأنظمتك الخارجية (حالة طلب، استرجاع، تفعيل خدمة...). كل طلب موقّع بـ HMAC-SHA256 ويتضمن هوية العميل من الخادم.</p></div>'
        . form(
            '?p=actions',
            field('الاسم البرمجي (مثل order_status)', 'name')
            . field('وصف متى يستخدمه المساعد', 'description')
            . field('الرابط (HTTPS عام)', 'url', 'url')
            . field('المعاملات مفصولة بفاصلة (مثل order_id)', 'params', 'text', '', false)
            . field('المفتاح السري للتوقيع (24+ خانة)', 'secret', 'password')
            . '<label class="inline"><input type="checkbox" name="needs_confirm" value="1" checked> يتطلب تأكيد العميل قبل التنفيذ (موصى به)</label>',
            'حفظ الإجراء'
        )
        . table(['الاسم', 'الرابط', 'تأكيد العميل', 'الحالة', ''], $list, 'لم تُضف إجراءات بعد.')
    );
    break;

case 'users':
    $me = require_role('admin');
    if ($post) {
        if (input('do', 10) === 'delete') {
            if (input('sure', 1) === '1' && delete_customer($id)) {
                audit('user.delete', (string)$id);
                flash('تم حذف العميل وكل تذاكره.');
            }
        } elseif (input('do', 10) === 'toggle') {
            if ($id !== (int)$me['id']) {
                q('UPDATE users SET active = 1 - active WHERE id = ? AND tenant_id = ?' . (is_super_admin($me) ? '' : ' AND is_super = 0'), [$id, $tid]);
                audit('user.toggle', (string)$id);
            }
        } else {
            $email = mb_strtolower(input('email', 190));
            $pw    = (string)($_POST['password'] ?? '');
            $role  = input('role', 10);
            $name  = input('name', 100);
            $send  = input('send', 1) === '1';
            if ($pw === '' && $send) $pw = bin2hex(random_bytes(24));
            if ($name === '' || password_problem($pw) || !filter_var($email, FILTER_VALIDATE_EMAIL) || !in_array($role, ['customer', 'agent', 'admin'], true) || row('SELECT id FROM users WHERE tenant_id = ? AND LOWER(email) = ?', [$tid, $email])) {
                flash('بيانات غير صالحة أو البريد مستخدم مسبقاً في هذه الشركة.', 'error');
            } else {
                $now = now();
                q("INSERT INTO users (tenant_id, name, email, password_hash, role, verified, privacy_accepted_at, created_at) VALUES (?,?,?,?,?,1,?,?)", [$tid, $name, $email, hash_password($pw), $role, $now, $now]);
                audit('user.create', "$email $role");
                if ($send) send_invite(row('SELECT * FROM users WHERE tenant_id = ? AND LOWER(email) = ?', [$tid, $email]));
                flash($send ? 'تمت إضافة المستخدم وأُرسلت رسالة الحساب إلى بريده.' : 'تمت إضافة المستخدم.');
            }
        }
        redirect('?p=users');
    }
    $list = array_map(
        fn($x) => [
            e($x['name']),
            e($x['email']),
            e($x['role']),
            $x['totp_enc'] ? 'مفعّلة ✔' : '—',
            $x['active'] ? '<span class="badge badge-ok">نشط</span>' : '<span class="badge badge-err">معطّل</span>',
            '<a class="btn-outline" href="?p=user&amp;id=' . (int)$x['id'] . '">تعديل</a> ' . ((int)$x['id'] !== (int)$me['id']
                ? '<form method="post" action="?p=users&amp;id=' . (int)$x['id'] . '">' . csrf_field() . '<input type="hidden" name="do" value="toggle"><button class="btn-outline">' . ($x['active'] ? 'تعطيل' : 'تفعيل') . '</button></form>'
                  . ($x['role'] === 'customer' ? delete_box('?p=users&id=' . (int)$x['id'], 'delete', 'حذف', 'أحذف العميل وكل تذاكره نهائياً') : '')
                : ''),
        ],
        rows('SELECT * FROM users WHERE tenant_id = ? AND is_guest = 0 ORDER BY id DESC LIMIT 500', [$tid])
    );
    render(
        'الموظفون والعملاء',
        form(
            '?p=users',
            field('الاسم', 'name')
            . field('البريد الإلكتروني', 'email', 'email')
            . field('كلمة المرور (اتركها فارغة ليعيّنها بنفسه)', 'password', 'password', '', false)
            . '<label><span>الدور</span><select name="role"><option value="customer">عميل</option><option value="agent">موظف دعم</option><option value="admin">مدير</option></select></label>'
            . '<label class="inline"><input type="checkbox" name="send" value="1" checked> أرسل بيانات الدخول إلى بريده</label>',
            'إضافة مستخدم'
        )
        . table(['الاسم', 'البريد', 'الدور', '2FA', 'الحالة', ''], $list)
    );
    break;

case 'user':
    $me = require_role('admin');
    $x  = row('SELECT * FROM users WHERE id = ? AND tenant_id = ? AND is_guest = 0', [$id, $tid]);
    if (!$x) abort(404, 'المستخدم غير موجود.');
    if (!empty($x['is_super']) && !is_super_admin($me)) abort(403, 'لا يمكن تعديل حساب المدير الأعلى.');
    $self  = (int)$x['id'] === (int)$me['id'];
    $staff = $x['role'] !== 'customer';
    if ($post) {
        $name  = input('name', 100);
        $email = mb_strtolower(input('email', 190));
        $pw    = (string)($_POST['password'] ?? '');
        $role  = $staff && !$self && in_array(input('role', 10), ['agent', 'admin'], true) ? input('role', 10) : $x['role'];
        $err = null;
        if (!rate_limit('user-edit:' . $me['id'], 20, 900) || !password_verify((string)($_POST['current'] ?? ''), $me['password_hash'])) $err = 'كلمة مرورك الحالية غير صحيحة.';
        elseif ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) $err = 'أدخل اسماً وبريداً صالحين.';
        elseif (row('SELECT id FROM users WHERE tenant_id = ? AND LOWER(email) = ? AND id <> ?', [$tid, $email, $id])) $err = 'البريد مستخدم لحساب آخر.';
        elseif ($pw !== '') $err = password_problem($pw);
        if ($err) {
            flash($err, 'error');
            redirect("?p=user&id=$id");
        }
        q('UPDATE users SET name = ?, email = ?, role = ? WHERE id = ? AND tenant_id = ?', [$name, $email, $role, $id, $tid]);
        if ($pw !== '') q('UPDATE users SET password_hash = ?, verified = 1 WHERE id = ? AND tenant_id = ?', [hash_password($pw), $id, $tid]);
        if (!$self && input('reset_2fa', 1) === '1') q('UPDATE users SET totp_enc = NULL, totp_last = 0 WHERE id = ? AND tenant_id = ?', [$id, $tid]);
        if ($pw !== '' || $email !== $x['email']) q('DELETE FROM tokens WHERE user_id = ?', [$id]);
        if ($self && $pw !== '') login_session(row('SELECT * FROM users WHERE id = ?', [$id]));
        audit('user.edit', "$id $email $role" . ($pw !== '' ? ' password' : ''));
        flash('تم حفظ بيانات المستخدم.');
        redirect('?p=users');
    }
    render(
        'تعديل: ' . $x['name'],
        form(
            "?p=user&id=$id",
            field('الاسم', 'name', 'text', (string)$x['name'])
            . field('البريد الإلكتروني', 'email', 'email', (string)$x['email'])
            . field('كلمة مرور جديدة (اتركها فارغة للإبقاء على الحالية)', 'password', 'password', '', false)
            . ($staff && !$self ? '<label><span>الدور</span><select name="role">' . options(['agent' => 'موظف دعم', 'admin' => 'مدير'], $x['role']) . '</select></label>' : '')
            . (!$self && $x['totp_enc'] ? '<label class="inline"><input type="checkbox" name="reset_2fa" value="1"> إلغاء المصادقة الثنائية (عند فقد الجوال)</label>' : '')
            . field('كلمة مرورك أنت (للتأكيد)', 'current', 'password'),
            'حفظ التعديلات'
        ) . '<p><a class="btn-outline" href="?p=users">رجوع</a></p>'
    );
    break;

case 'account':
    $u = require_role();
    if ($post) {
        $do = input('do', 20);
        if ($do === 'export_data') {
            $data = export_customer_data((int)$u['id'], (int)$u['tenant_id']);
            audit('privacy.export');
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="my-support-data-' . (int)$u['id'] . '.json"');
            echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            exit;
        }
        $current = (string)($_POST['current'] ?? '');
        if (!rate_limit('account:' . $u['id'], 10, 900) || !password_verify($current, $u['password_hash'])) {
            flash('كلمة المرور الحالية غير صحيحة.', 'error');
            redirect('?p=account');
        }
        if ($do === 'password') {
            $pw = (string)($_POST['password'] ?? '');
            if ($err = password_problem($pw)) {
                flash($err, 'error');
            } else {
                q('UPDATE users SET password_hash = ? WHERE id = ?', [hash_password($pw), $u['id']]);
                q('DELETE FROM tokens WHERE user_id = ?', [$u['id']]);
                login_session(row('SELECT * FROM users WHERE id = ?', [$u['id']]));
                audit('password.change');
                flash('تم تغيير كلمة المرور.');
            }
        } elseif ($do === 'privacy_pref') {
            $opt = empty($_POST['ai_opt_out']) ? 0 : 1;
            q('UPDATE users SET ai_opt_out = ? WHERE id = ?', [$opt, $u['id']]);
            audit('privacy.opt_out', (string)$opt);
            flash('تم تحديث تفضيل الخصوصية ومعالجة الذكاء الاصطناعي.');
        } elseif ($do === 'erase_account' && $u['role'] === 'customer') {
            if (input('sure', 1) === '1' && anonymize_customer_account((int)$u['id'], (int)$u['tenant_id'])) {
                $_SESSION = [];
                session_destroy();
                redirect('?p=login');
            }
        } elseif ($do === 'totp' && !$u['totp_enc']) {
            $secret = $_SESSION['totp_new'] ?? '';
            if ($secret && totp_match($secret, input('code', 6)) !== null) {
                q('UPDATE users SET totp_enc = ? WHERE id = ?', [encrypt($secret), $u['id']]);
                unset($_SESSION['totp_new']);
                audit('2fa.on');
                flash('تم تفعيل المصادقة الثنائية بنجاح.');
            } else {
                flash('رمز التحقق غير صحيح.', 'error');
            }
        }
        redirect('?p=account');
    }

    $html = form(
        '?p=account',
        '<input type="hidden" name="do" value="password">'
        . field('كلمة المرور الحالية', 'current', 'password')
        . field('كلمة المرور الجديدة', 'password', 'password'),
        'تغيير كلمة المرور'
    );

    if ($u['role'] === 'customer') {
        $html .= form(
            '?p=account',
            '<input type="hidden" name="do" value="privacy_pref">'
            . '<p class="muted">يمكنك منع إرسال تذاكرك ومحادثاتك لمزود الذكاء الاصطناعي الخارجي لتوجيهها للفريق البشري فقط (<a href="?p=privacy">سياسة الخصوصية</a>).</p>'
            . '<label class="inline"><input type="checkbox" name="ai_opt_out" value="1"' . (!empty($u['ai_opt_out']) ? ' checked' : '') . '> عدم معالجة تذاكري بالذكاء الاصطناعي مستقبلاً</label>'
            . field('كلمة المرور الحالية (للتأكيد)', 'current', 'password'),
            'حفظ تفضيل الخصوصية'
        );
    }

    $html .= form(
        '?p=account',
        '<input type="hidden" name="do" value="export_data"><p class="muted">تنزيل نسخة كاملة من بيانات حسابك وتذاكرك ومحادثاتك بصيغة JSON.</p>',
        '⬇ تصدير بياناتي (JSON)',
        'compact-form'
    );

    if (!$u['totp_enc']) {
        $_SESSION['totp_new'] ??= totp_secret();
        $bName  = brand_name($tid);
        $issuer = rawurlencode($bName);
        $label  = rawurlencode($bName . ':' . $u['email']);
        $otpUri = 'otpauth://totp/' . $label . '?secret=' . $_SESSION['totp_new'] . '&issuer=' . $issuer;
        $html .= form(
            '?p=account',
            '<input type="hidden" name="do" value="totp">'
            . '<p>امسح الباركود بتطبيق المصادقة (Google Authenticator / Authy) أو أضف المفتاح يدوياً:</p>'
            . '<div class="qr-wrap"><div id="totpQr" class="qr-box" data-uri="' . e($otpUri) . '"></div></div>'
            . '<code dir="ltr">' . e($_SESSION['totp_new']) . '</code>'
            . field('كلمة المرور الحالية', 'current', 'password')
            . field('الرمز المكوّن من 6 أرقام', 'code'),
            'تفعيل المصادقة الثنائية'
        );
    } else {
        $html .= '<div class="card">المصادقة الثنائية (2FA) مفعّلة على حسابك ✔</div>';
    }

    if ($u['role'] === 'customer') {
        $html .= '<div class="card">'
            . '<details class="delete-box"><summary>حذف حسابي وجميع بياناتي نهائياً (الحق في المحو)</summary>'
            . '<form method="post" action="?p=account">' . csrf_field() . '<input type="hidden" name="do" value="erase_account">'
            . field('كلمة المرور الحالية للتأكيد', 'current', 'password')
            . '<label class="inline"><input type="checkbox" name="sure" value="1" required> أؤكد حذف حسابي وكل تذاكري ومرفقاتي نهائياً</label>'
            . '<button type="submit" class="btn-danger">تأكيد الحذف النهائي</button></form></details></div>';
    }

    render('إعدادات حسابي والخصوصية', $html);
    break;

case 'audit':
    require_role('admin');
    $qAct = input('act', 40, $_GET);
    $sql  = $qAct !== ''
        ? 'SELECT * FROM audit_log WHERE tenant_id = ? AND action LIKE ? ORDER BY id DESC LIMIT 300'
        : 'SELECT * FROM audit_log WHERE tenant_id = ? ORDER BY id DESC LIMIT 300';
    $logs = $qAct !== '' ? rows($sql, [$tid, '%' . $qAct . '%']) : rows($sql, [$tid]);
    $filter = '<form method="get" action="index.php" class="card filter-bar"><input type="hidden" name="p" value="audit">'
        . '<input type="search" name="act" value="' . e($qAct) . '" placeholder="تصفية حسب الحدث (مثل login أو reset أو malware)…">'
        . '<button type="submit">تصفية</button>'
        . ($qAct !== '' ? '<a class="btn-outline" href="?p=audit">الكل</a>' : '')
        . '</form>';
    render(
        'سجل التدقيق الأمني',
        $filter . table(
            ['الوقت (UTC)', 'المستخدم', 'الحدث', 'التفاصيل', 'IP'],
            array_map(fn($a) => [e($a['created_at']), e($a['user_id'] ?? '—'), e($a['action']), e($a['detail']), e($a['ip'])], $logs)
        )
    );
    break;

default:
    abort(404, 'الصفحة غير موجودة.');
}