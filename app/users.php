<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : users.php
 *  Description : إدارة وفصل المدراء وموظفي الدعم والعملاء وتعديل الحسابات
 *  Version     : 3.0.8
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);

function users_page(bool $post): void
{
    $me  = require_role('admin');
    $tid = tenant_id();
    $tab = input('tab', 20, $_GET);
    if (!in_array($tab, ['admins', 'agents', 'customers'], true)) $tab = 'all';
    $tabSuffix = $tab !== 'all' ? '&tab=' . $tab : '';

    if ($post) {
        $do       = input('do', 20);
        $targetId = (int)($_GET['id'] ?? input('uid', 10));

        if ($do === 'delete') {
            if (input('sure', 1) === '1' && delete_customer($targetId)) {
                audit('user.delete', (string)$targetId);
                flash('تم حذف العميل وكل تذاكره نهائياً.');
            } else {
                flash('تعذر الحذف: الحذف النهائي متاح لحسابات العملاء فقط مع تأكيد الاختيار.', 'error');
            }
        } elseif ($do === 'toggle') {
            if ($targetId === (int)$me['id']) {
                flash('لا يمكنك تعطيل حسابك الحالي.', 'error');
            } else {
                $target = row('SELECT id, name, active, is_super FROM users WHERE id = ? AND tenant_id = ? AND is_guest = 0', [$targetId, $tid]);
                if (!$target) {
                    flash('المستخدم غير موجود.', 'error');
                } elseif (!empty($target['is_super']) && !is_super_admin($me)) {
                    flash('لا يمكن تعديل حالة حساب المدير الأعلى.', 'error');
                } else {
                    q('UPDATE users SET active = 1 - active WHERE id = ? AND tenant_id = ?', [$targetId, $tid]);
                    audit('user.toggle', "$targetId " . ($target['active'] ? 'off' : 'on'));
                    flash($target['active'] ? "تم تعطيل حساب «{$target['name']}»." : "تم تفعيل حساب «{$target['name']}».");
                }
            }
        } elseif ($do === 'resend_verify') {
            $target = row('SELECT * FROM users WHERE id = ? AND tenant_id = ? AND is_guest = 0 AND active = 1', [$targetId, $tid]);
            if ($target && !$target['verified']) {
                send_verification($target);
                flash("تم إرسال رابط تأكيد البريد إلى {$target['email']}.");
            }
        } else {
            $email = mb_strtolower(input('email', 190));
            $pw    = (string)($_POST['password'] ?? '');
            $role  = input('role', 10);
            $name  = input('name', 100);
            $send  = input('send', 1) === '1';
            if ($pw === '' && $send) $pw = bin2hex(random_bytes(24));

            $err = null;
            if ($name === '') $err = 'أدخل اسم المستخدم.';
            elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) $err = 'البريد الإلكتروني غير صالح.';
            elseif (!in_array($role, ['customer', 'agent', 'admin'], true)) $err = 'الدور المحدد غير صالح.';
            elseif ($pwErr = password_problem($pw)) $err = $pwErr;
            elseif (row('SELECT id FROM users WHERE tenant_id = ? AND LOWER(email) = ?', [$tid, $email])) $err = 'البريد الإلكتروني مستخدم مسبقاً في هذه الشركة.';

            if ($err) {
                flash($err, 'error');
            } else {
                $now = now();
                q(
                    "INSERT INTO users (tenant_id, name, email, password_hash, role, verified, privacy_accepted_at, created_at) VALUES (?,?,?,?,?,1,?,?)",
                    [$tid, $name, $email, hash_password($pw), $role, $now, $now]
                );
                audit('user.create', "$email $role");
                if ($send) send_invite(row('SELECT * FROM users WHERE tenant_id = ? AND LOWER(email) = ?', [$tid, $email]));
                flash($send ? 'تمت إضافة المستخدم وأُرسلت رسالة تفعيل الحساب إلى بريده.' : 'تمت إضافة المستخدم بنجاح.');
            }
        }
        redirect('?p=users' . $tabSuffix);
    }

    $qSearch = input('q', 100, $_GET);
    $state   = input('state', 20, $_GET);
    $tfa     = input('tfa', 20, $_GET);
    $pageNo  = min(100000, max(1, (int)($_GET['page'] ?? 1)));
    $perPage = 25;
    $offset  = ($pageNo - 1) * $perPage;

    // إحصائيات سريعة لفصل الفئات
    $cntAdmins = 0;
    $cntAgents = 0;
    $cntCustomers = 0;
    $cntInactive = 0;
    foreach (rows('SELECT role, active, COUNT(*) AS n FROM users WHERE tenant_id = ? AND is_guest = 0 GROUP BY role, active', [$tid]) as $r) {
        $n = (int)$r['n'];
        if ((int)$r['active'] === 0) $cntInactive += $n;
        if ($r['role'] === 'admin') $cntAdmins += $n;
        elseif ($r['role'] === 'agent') $cntAgents += $n;
        elseif ($r['role'] === 'customer') $cntCustomers += $n;
    }
    $cntAll = $cntAdmins + $cntAgents + $cntCustomers;

    $statsHtml = '<div class="grid">'
        . '<a class="card stat stat-link" href="?p=users&amp;tab=admins"><b>' . $cntAdmins . '</b><span>المدراء</span></a>'
        . '<a class="card stat stat-link" href="?p=users&amp;tab=agents"><b>' . $cntAgents . '</b><span>موظفو الدعم</span></a>'
        . '<a class="card stat stat-link" href="?p=users&amp;tab=customers"><b>' . $cntCustomers . '</b><span>العملاء</span></a>'
        . '<a class="card stat stat-link" href="?p=users&amp;state=inactive"><b>' . $cntInactive . '</b><span>حسابات معطّلة</span></a>'
        . '</div>';

    $addBox = '<details class="card new-ticket-box"><summary>＋ إضافة مدير أو موظف دعم أو عميل جديد</summary>'
        . form(
            '?p=users' . $tabSuffix,
            '<div class="row-3">'
            . field('الاسم الكامل', 'name')
            . field('البريد الإلكتروني', 'email', 'email')
            . '<label><span>الدور والصلاحية</span><select name="role">'
            . '<option value="customer"' . ($tab === 'customers' ? ' selected' : '') . '>عميل</option>'
            . '<option value="agent"' . ($tab === 'agents' ? ' selected' : '') . '>موظف دعم</option>'
            . '<option value="admin"' . ($tab === 'admins' ? ' selected' : '') . '>مدير</option>'
            . '</select></label>'
            . '</div>'
            . field('كلمة المرور (اتركها فارغة ليضبطها المستخدم عبر بريده)', 'password', 'password', '', false)
            . '<label class="inline"><input type="checkbox" name="send" value="1" checked> إرسال رابط تعيين كلمة المرور والدخول إلى بريده</label>',
            'إضافة المستخدم',
            'inner-form'
        )
        . '</details>';

    $tabsHtml = '<div class="tabs">'
        . '<a href="?p=users" class="' . ($tab === 'all' ? 'active' : '') . '">الكل — عرض مفصول (' . $cntAll . ')</a>'
        . '<a href="?p=users&amp;tab=admins" class="' . ($tab === 'admins' ? 'active' : '') . '">المدراء (' . $cntAdmins . ')</a>'
        . '<a href="?p=users&amp;tab=agents" class="' . ($tab === 'agents' ? 'active' : '') . '">موظفو الدعم (' . $cntAgents . ')</a>'
        . '<a href="?p=users&amp;tab=customers" class="' . ($tab === 'customers' ? 'active' : '') . '">العملاء (' . $cntCustomers . ')</a>'
        . '</div>';

    $filterHtml = '<form method="get" action="index.php" class="card filter-bar">'
        . '<input type="hidden" name="p" value="users">'
        . ($tab !== 'all' ? '<input type="hidden" name="tab" value="' . e($tab) . '">' : '')
        . '<input type="search" name="q" value="' . e($qSearch) . '" placeholder="ابحث بالاسم أو البريد الإلكتروني…">'
        . '<select name="state">'
        . '<option value="">كل الحالات</option>'
        . '<option value="active"' . ($state === 'active' ? ' selected' : '') . '>نشط فقط</option>'
        . '<option value="inactive"' . ($state === 'inactive' ? ' selected' : '') . '>معطّل فقط</option>'
        . '</select>'
        . '<select name="tfa">'
        . '<option value="">كل حالات 2FA</option>'
        . '<option value="on"' . ($tfa === 'on' ? ' selected' : '') . '>2FA مفعّلة</option>'
        . '<option value="off"' . ($tfa === 'off' ? ' selected' : '') . '>بدون 2FA</option>'
        . '</select>'
        . '<button type="submit">تصفية</button>'
        . ($qSearch !== '' || $state !== '' || $tfa !== '' ? '<a class="btn-outline" href="?p=users' . $tabSuffix . '">مسح</a>' : '')
        . '</form>';

    $buildWhere = function (string $roleFilter) use ($tid, $qSearch, $state, $tfa): array {
        $where  = ['users.tenant_id = ?', 'users.is_guest = 0', 'users.role = ?'];
        $params = [$tid, $roleFilter];
        if ($state === 'active') $where[] = 'users.active = 1';
        elseif ($state === 'inactive') $where[] = 'users.active = 0';
        if ($tfa === 'on') $where[] = 'users.totp_enc IS NOT NULL';
        elseif ($tfa === 'off') $where[] = 'users.totp_enc IS NULL';
        if ($qSearch !== '') {
            $like = '%' . $qSearch . '%';
            $where[] = '(users.name LIKE ? OR users.email LIKE ?)';
            array_push($params, $like, $like);
        }
        return ['WHERE ' . implode(' AND ', $where), $params];
    };

    $fetchRole = function (string $roleFilter, ?int $limit = null, int $off = 0) use ($buildWhere): array {
        [$sqlWhere, $params] = $buildWhere($roleFilter);
        $limitSql = $limit !== null ? " LIMIT $limit OFFSET $off" : '';
        return rows(
            "SELECT users.*,
                    (SELECT COUNT(*) FROM tickets tk WHERE tk.user_id = users.id AND tk.tenant_id = users.tenant_id) AS tickets_cnt,
                    (SELECT COUNT(*) FROM tickets tk WHERE tk.assigned_to = users.id AND tk.tenant_id = users.tenant_id AND tk.status IN ('open','escalated')) AS assigned_cnt
             FROM users
             $sqlWhere
             ORDER BY users.is_super DESC, users.id DESC$limitSql",
            $params
        );
    };

    $countRole = function (string $roleFilter) use ($buildWhere): int {
        [$sqlWhere, $params] = $buildWhere($roleFilter);
        return (int)row("SELECT COUNT(*) n FROM users $sqlWhere", $params)['n'];
    };

    $formatRows = function (array $list, bool $isCustomer) use ($me, $tabSuffix): array {
        return array_map(function ($x) use ($me, $isCustomer, $tabSuffix) {
            $uid     = (int)$x['id'];
            $isSelf  = $uid === (int)$me['id'];
            $isSuper = !empty($x['is_super']);
            $canTouch = !$isSelf && (!$isSuper || is_super_admin($me));

            $nameHtml = '<div class="user-cell">'
                . '<strong>' . e($x['name']) . '</strong>'
                . ($isSuper ? ' ' . role_badge($x) : '')
                . ($isSelf ? ' <span class="badge">أنت</span>' : '')
                . (!$x['verified'] ? ' <span class="badge badge-status-escalated">غير مؤكّد</span>' : '')
                . '<div class="muted" dir="ltr">' . e($x['email']) . '</div>'
                . '</div>';

            $tfaBadge = $x['totp_enc']
                ? '<span class="badge badge-ok">مفعّلة ✔</span>'
                : '<span class="muted">—</span>';

            $loadText = $isCustomer
                ? ((int)$x['tickets_cnt'] . ' تذكرة')
                : ((int)$x['assigned_cnt'] . ' نشطة');

            $statusBadge = $x['active']
                ? '<span class="badge badge-ok">نشط</span>'
                : '<span class="badge badge-err">معطّل</span>';

            $actions = [];
            if (!$isSuper || is_super_admin($me)) {
                $actions[] = '<a class="btn-outline btn-sm" href="?p=user&amp;id=' . $uid . '">✎ تعديل</a>';
            } else {
                $actions[] = '<span class="muted">حساب محمي</span>';
            }

            if (!$x['verified'] && $x['active']) {
                $actions[] = '<form method="post" action="?p=users&amp;id=' . $uid . $tabSuffix . '">' . csrf_field()
                    . '<input type="hidden" name="do" value="resend_verify">'
                    . '<button type="submit" class="btn-outline btn-sm">✉ إرسال التأكيد</button></form>';
            }

            if ($canTouch) {
                $btnCls = $x['active'] ? 'btn-warn-outline' : 'btn-ok-outline';
                $btnTxt = $x['active'] ? '⏸ تعطيل' : '▶ تفعيل';
                $actions[] = '<form method="post" action="?p=users&amp;id=' . $uid . $tabSuffix . '">' . csrf_field()
                    . '<input type="hidden" name="do" value="toggle">'
                    . '<button type="submit" class="btn-sm ' . $btnCls . '">' . $btnTxt . '</button></form>';
            }

            if ($isCustomer) {
                $actions[] = delete_box(
                    '?p=users&id=' . $uid . $tabSuffix,
                    'delete',
                    '🗑 حذف',
                    'أحذف العميل وكل تذاكره نهائياً',
                    true
                );
            }

            return [
                $nameHtml,
                role_badge($x),
                $tfaBadge,
                e($loadText),
                $statusBadge,
                '<small class="muted">' . e(substr((string)$x['created_at'], 0, 10)) . '</small>',
                '<div class="inline-actions actions-cell">' . implode('', $actions) . '</div>',
            ];
        }, $list);
    };

    $headersFor = fn(bool $isCustomer): array => [
        'الاسم والبريد',
        'الدور',
        '2FA',
        $isCustomer ? 'التذاكر' : 'المهام المُسندة',
        'الحالة',
        'تاريخ التسجيل',
        'إجراءات',
    ];

    $baseQ = '?p=users'
        . ($tab !== 'all' ? '&tab=' . rawurlencode($tab) : '')
        . ($qSearch !== '' ? '&q=' . rawurlencode($qSearch) : '')
        . ($state !== '' ? '&state=' . rawurlencode($state) : '')
        . ($tfa !== '' ? '&tfa=' . rawurlencode($tfa) : '');

    $content = '';
    if ($tab === 'all') {
        // 1) قسم المدراء
        $adminsList = $fetchRole('admin');
        $content .= '<div class="section-head"><h2>المدراء <span class="badge">' . count($adminsList) . '</span></h2>'
            . '<a class="btn-outline btn-sm" href="?p=users&amp;tab=admins">عرض قسم المدراء ←</a></div>'
            . table($headersFor(false), $formatRows($adminsList, false), 'لا يوجد مدراء مطابقون للتصفية.');

        // 2) قسم موظفي الدعم
        $agentsList = $fetchRole('agent');
        $content .= '<div class="section-head"><h2>موظفو الدعم <span class="badge">' . count($agentsList) . '</span></h2>'
            . '<a class="btn-outline btn-sm" href="?p=users&amp;tab=agents">عرض قسم الموظفين ←</a></div>'
            . table($headersFor(false), $formatRows($agentsList, false), 'لا يوجد موظفو دعم مطابقون للتصفية.');

        // 3) قسم العملاء (مع ترقيم صفحات)
        $custTotal = $countRole('customer');
        $custPages = max(1, (int)ceil($custTotal / $perPage));
        $custList  = $fetchRole('customer', $perPage, $offset);
        $content .= '<div class="section-head"><h2>العملاء <span class="badge">' . $custTotal . '</span></h2>'
            . '<a class="btn-outline btn-sm" href="?p=users&amp;tab=customers">عرض قسم العملاء ←</a></div>'
            . table($headersFor(true), $formatRows($custList, true), 'لا يوجد عملاء مطابقون للتصفية.')
            . pager($pageNo, $custPages, $baseQ);
    } else {
        $roleMap = ['admins' => 'admin', 'agents' => 'agent', 'customers' => 'customer'];
        $roleKey = $roleMap[$tab];
        $isCust  = $roleKey === 'customer';
        $total   = $countRole($roleKey);
        $pages   = max(1, (int)ceil($total / $perPage));
        $list    = $fetchRole($roleKey, $perPage, $offset);
        $content .= table($headersFor($isCust), $formatRows($list, $isCust), 'لا يوجد مستخدمون مطابقون في هذا القسم.')
            . pager($pageNo, $pages, $baseQ);
    }

    render(
        'الموظفون والعملاء',
        $statsHtml . $addBox . $tabsHtml . $filterHtml . $content,
        'إدارة مستقلة لحسابات المدراء وموظفي الدعم الفني والعملاء.'
    );
}

function user_edit_page(int $id, bool $post): void
{
    $me  = require_role('admin');
    $tid = tenant_id();
    $x   = row('SELECT * FROM users WHERE id = ? AND tenant_id = ? AND is_guest = 0', [$id, $tid]);
    if (!$x) abort(404, 'المستخدم غير موجود.');
    if (!empty($x['is_super']) && !is_super_admin($me)) abort(403, 'لا يمكن تعديل حساب المدير الأعلى.');

    $self  = (int)$x['id'] === (int)$me['id'];
    $staff = $x['role'] !== 'customer';

    if ($post) {
        $do = input('do', 20);
        if ($do === 'delete_customer') {
            if (input('sure', 1) === '1' && delete_customer($id)) {
                audit('user.delete', (string)$id);
                flash('تم حذف العميل وكل تذاكره نهائياً.');
                redirect('?p=users&tab=customers');
            }
            redirect("?p=user&id=$id");
        }
        if ($do === 'send_invite') {
            send_invite($x);
            flash("تم إرسال رابط تعيين كلمة المرور إلى {$x['email']}.");
            redirect("?p=user&id=$id");
        }

        $name  = input('name', 100);
        $email = mb_strtolower(input('email', 190));
        $pw    = (string)($_POST['password'] ?? '');
        $role  = $staff && !$self && in_array(input('role', 10), ['agent', 'admin'], true) ? input('role', 10) : $x['role'];
        $activeVal = (!$self && in_array(input('active', 1), ['0', '1'], true)) ? (int)input('active', 1) : (int)$x['active'];

        $err = null;
        if (!rate_limit('user-edit:' . $me['id'], 20, 900) || !password_verify((string)($_POST['current'] ?? ''), $me['password_hash'])) {
            $err = 'كلمة مرورك الحالية غير صحيحة.';
        } elseif ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $err = 'أدخل اسماً وبريداً صالحين.';
        } elseif (row('SELECT id FROM users WHERE tenant_id = ? AND LOWER(email) = ? AND id <> ?', [$tid, $email, $id])) {
            $err = 'البريد مستخدم لحساب آخر.';
        } elseif ($pw !== '') {
            $err = password_problem($pw);
        }

        if ($err) {
            flash($err, 'error');
            redirect("?p=user&id=$id");
        }

        q('UPDATE users SET name = ?, email = ?, role = ?, active = ? WHERE id = ? AND tenant_id = ?', [$name, $email, $role, $activeVal, $id, $tid]);
        if ($pw !== '') q('UPDATE users SET password_hash = ?, verified = 1 WHERE id = ? AND tenant_id = ?', [hash_password($pw), $id, $tid]);
        if (!$x['verified'] && input('mark_verified', 1) === '1') q('UPDATE users SET verified = 1 WHERE id = ? AND tenant_id = ?', [$id, $tid]);
        if (!$self && input('reset_2fa', 1) === '1') q('UPDATE users SET totp_enc = NULL, totp_last = 0 WHERE id = ? AND tenant_id = ?', [$id, $tid]);
        if ($pw !== '' || $email !== $x['email']) q('DELETE FROM tokens WHERE user_id = ?', [$id]);
        if ($self && $pw !== '') login_session(row('SELECT * FROM users WHERE id = ?', [$id]));
        audit('user.edit', "$id $email $role active=$activeVal" . ($pw !== '' ? ' password' : ''));
        flash('تم حفظ بيانات المستخدم بنجاح.');

        $backTab = match ($role) {
            'admin' => '&tab=admins',
            'agent' => '&tab=agents',
            default => '&tab=customers',
        };
        redirect('?p=users' . $backTab);
    }

    $ticketsCnt  = (int)row('SELECT COUNT(*) n FROM tickets WHERE user_id = ? AND tenant_id = ?', [$id, $tid])['n'];
    $assignedCnt = (int)row('SELECT COUNT(*) n FROM tickets WHERE assigned_to = ? AND tenant_id = ?', [$id, $tid])['n'];
    $backTab     = match ($x['role']) {
        'admin' => '&tab=admins',
        'agent' => '&tab=agents',
        default => '&tab=customers',
    };

    $summaryCard = '<div class="card ticket-meta">'
        . '<div><span>الدور:</span> ' . role_badge($x) . '</div>'
        . '<div><span>الحالة:</span> ' . ($x['active'] ? '<span class="badge badge-ok">نشط</span>' : '<span class="badge badge-err">معطّل</span>') . '</div>'
        . '<div><span>تأكيد البريد:</span> ' . ($x['verified'] ? '<span class="badge badge-ok">مؤكّد ✔</span>' : '<span class="badge badge-status-escalated">غير مؤكّد</span>') . '</div>'
        . '<div><span>2FA:</span> ' . ($x['totp_enc'] ? '<span class="badge badge-ok">مفعّلة</span>' : '<span class="badge">غير مفعّلة</span>') . '</div>'
        . ($staff ? '<div><span>التذاكر المُسندة:</span> <strong>' . $assignedCnt . '</strong></div>' : '<div><span>التذاكر:</span> <strong>' . $ticketsCnt . '</strong></div>')
        . '<div><span>تاريخ الإنشاء:</span> <small>' . e((string)$x['created_at']) . ' UTC</small></div>'
        . '<a class="btn-outline btn-sm" href="?p=users' . $backTab . '">← العودة للقائمة</a>'
        . '</div>';

    $editForm = form(
        "?p=user&id=$id",
        '<div class="row-3">'
        . field('الاسم الكامل', 'name', 'text', (string)$x['name'])
        . field('البريد الإلكتروني', 'email', 'email', (string)$x['email'])
        . '</div>'
        . '<div class="row-3">'
        . ($staff && !$self ? '<label><span>الدور الوظيفي</span><select name="role">' . options(['agent' => 'موظف دعم', 'admin' => 'مدير'], $x['role']) . '</select></label>' : '')
        . (!$self ? '<label><span>حالة الحساب</span><select name="active">' . options(['1' => 'نشط (مسموح له بالدخول)', '0' => 'معطّل (موقوف مؤقتاً)'], (string)$x['active']) . '</select></label>' : '')
        . '</div>'
        . field('كلمة مرور جديدة (اتركها فارغة للإبقاء على الحالية)', 'password', 'password', '', false)
        . (!$x['verified'] ? '<label class="inline"><input type="checkbox" name="mark_verified" value="1"> تفعيل البريد الإلكتروني يدوياً (توثيق الحساب)</label>' : '')
        . (!$self && $x['totp_enc'] ? '<label class="inline"><input type="checkbox" name="reset_2fa" value="1"> إلغاء المصادقة الثنائية (عند فقد الجوال)</label>' : '')
        . field('كلمة مرورك أنت (للتأكيد الأمني)', 'current', 'password'),
        'حفظ التعديلات'
    );

    $extraCard = '';
    if (!$self) {
        $extraInner = '<div class="inline-actions">'
            . '<form method="post" action="?p=user&amp;id=' . $id . '" class="inline-actions">' . csrf_field()
            . '<input type="hidden" name="do" value="send_invite">'
            . '<button type="submit" class="btn-outline">✉ إرسال رابط تعيين كلمة المرور لبريده</button></form>'
            . '</div>';
        if ($x['role'] === 'customer') {
            $extraInner .= '<div class="mt-md">'
                . delete_box("?p=user&id=$id", 'delete_customer', '🗑 حذف هذا العميل وكل تذاكره', 'أؤكد حذف حساب العميل وجميع تذاكره ومرفقاته نهائياً')
                . '</div>';
        }
        $extraCard = '<div class="card"><h3>إجراءات إضافية على الحساب</h3>' . $extraInner . '</div>';
    }

    render('تعديل الحساب: ' . $x['name'], $summaryCard . $editForm . $extraCard);
}