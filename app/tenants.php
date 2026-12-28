<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : tenants.php
 *  Description : إدارة تعدد الشركات والمستأجرين (Multi-Tenancy) وعزل البيانات
 *  Version     : 3.0.7
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);

function set_tenant_context(?int $tid): void
{
    $GLOBALS['_forced_tenant_id'] = ($tid !== null && $tid > 0) ? $tid : null;
}

function is_super_admin(?array $u = null): bool
{
    $u ??= (function_exists('user') && isset($_SESSION) ? user() : null);
    return is_array($u) && $u['role'] === 'admin' && !empty($u['is_super']);
}

/** الإعدادات العامة للمنصة (تحديثات، نسخ، ترخيص...) تمس كل الشركات */
function require_super(): array
{
    $u = require_role('admin');
    if (!is_super_admin($u)) abort(403, 'هذه الصفحة مخصصة للمدير الأعلى للمنصة فقط.');
    return $u;
}

/** تحديد الشركة الحالية من السياق القسري أو المستخدم أو النطاق أو المعامل ?t= */
function tenant_id(): int
{
    if (!empty($GLOBALS['_forced_tenant_id'])) {
        return (int)$GLOBALS['_forced_tenant_id'];
    }

    static $resolved = null;
    if (isset($_SESSION['uid']) && function_exists('user')) {
        $u = user();
        if ($u) {
            if (!empty($u['is_super']) && !empty($_SESSION['view_tenant_id'])) {
                $vt = row('SELECT id FROM tenants WHERE id = ? AND active = 1', [(int)$_SESSION['view_tenant_id']]);
                if ($vt) return (int)$vt['id'];
            }
            return max(1, (int)($u['tenant_id'] ?? 1));
        }
    }

    if ($resolved !== null) {
        return $resolved;
    }

    $tid = 1;
    try {
        $slug = is_string($_GET['t'] ?? null) ? preg_replace('/[^a-z0-9_-]/i', '', $_GET['t']) : '';
        if ($slug !== '') {
            $t = row('SELECT id FROM tenants WHERE slug = ? AND active = 1', [strtolower($slug)]);
            if ($t) {
                $tid = (int)$t['id'];
                if (isset($_SESSION)) $_SESSION['tenant_id'] = $tid;
                return $resolved = $tid;
            }
        }

        $host = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
        $host = (string)preg_replace('/:\d+$/', '', $host);
        if ($host !== '') {
            $t = row('SELECT id FROM tenants WHERE LOWER(domain) = ? AND active = 1', [$host]);
            if ($t) {
                $tid = (int)$t['id'];
                if (isset($_SESSION)) $_SESSION['tenant_id'] = $tid;
                return $resolved = $tid;
            }
        }

        if (!empty($_SESSION['tenant_id'])) {
            $t = row('SELECT id FROM tenants WHERE id = ? AND active = 1', [(int)$_SESSION['tenant_id']]);
            if ($t) $tid = (int)$t['id'];
        }
    } catch (Throwable) {
        $tid = 1;
    }
    return $resolved = $tid;
}

function current_tenant(?int $tid = null): array
{
    $id = $tid ?? tenant_id();
    try {
        $t = row('SELECT * FROM tenants WHERE id = ?', [$id]);
        if ($t) return $t;
    } catch (Throwable) {
    }
    return ['id' => 1, 'slug' => 'default', 'name' => (string)(config('app_name') ?: 'مركز الدعم | سَنَد'), 'domain' => '', 'active' => 1];
}

function tenants_list(bool $onlyActive = false): array
{
    try {
        return rows('SELECT * FROM tenants' . ($onlyActive ? ' WHERE active = 1' : '') . ' ORDER BY id ASC');
    } catch (Throwable) {
        return [current_tenant(1)];
    }
}

/** قراءة إعداد خاص بالشركة الحالية مع تراجع تلقائي لإعدادات التثبيت الأساسي لشركة #1 */
function tsetting(string $name, ?int $tid = null): string
{
    $id = $tid ?? tenant_id();
    try {
        $r = row('SELECT value FROM tenant_settings WHERE tenant_id = ? AND name = ?', [$id, $name]);
        if ($r !== null) return (string)$r['value'];
        if ($id === 1) return setting($name);
    } catch (Throwable) {
        if ($id === 1) return setting($name);
    }
    return '';
}

function set_tsetting(string $name, string $value, ?int $tid = null): void
{
    $id = $tid ?? tenant_id();
    if (row('SELECT name FROM tenant_settings WHERE tenant_id = ? AND name = ?', [$id, $name])) {
        q('UPDATE tenant_settings SET value = ? WHERE tenant_id = ? AND name = ?', [$value, $id, $name]);
        return;
    }
    try {
        q('INSERT INTO tenant_settings (tenant_id, name, value) VALUES (?,?,?)', [$id, $name, $value]);
    } catch (PDOException) {
        q('UPDATE tenant_settings SET value = ? WHERE tenant_id = ? AND name = ?', [$value, $id, $name]);
    }
}

/** معرّف الشركة في رابط البوابة إن لم تكن الافتراضية */
function tenant_query_suffix(?int $tid = null): string
{
    $t = current_tenant($tid);
    return ((int)$t['id'] > 1 && !empty($t['slug'])) ? '&t=' . rawurlencode((string)$t['slug']) : '';
}

/** صفحة إدارة الشركات (للمدير الأعلى فقط) */
function tenants_page(bool $post): void
{
    $me = require_role('admin');
    if (!is_super_admin($me)) {
        abort(403, 'إدارة تعدد الشركات مخصصة للمدير الأعلى للمنصة فقط.');
    }

    if ($post) {
        $do = input('do', 20);
        try {
            if ($do === 'switch') {
                $target = (int)input('tid', 10);
                $t = row('SELECT * FROM tenants WHERE id = ? AND active = 1', [$target]);
                if (!$t) throw new RuntimeException('الشركة غير موجودة أو معطّلة.');
                $_SESSION['view_tenant_id'] = (int)$t['id'];
                audit('tenant.switch', "to #{$t['id']} ({$t['slug']})");
                flash('تم التبديل إلى بيئة الشركة: ' . $t['name']);
                redirect('?p=dashboard');
            } elseif ($do === 'toggle') {
                $target = (int)input('tid', 10);
                if ($target <= 1) throw new RuntimeException('لا يمكن تعطيل الشركة الافتراضية الرئيسية.');
                q('UPDATE tenants SET active = 1 - active WHERE id = ?', [$target]);
                if ((int)($_SESSION['view_tenant_id'] ?? 1) === $target) {
                    unset($_SESSION['view_tenant_id']);
                }
                audit('tenant.toggle', "#$target");
                flash('تم تحديث حالة الشركة.');
            } elseif ($do === 'create') {
                $name   = input('name', 100);
                $slug   = strtolower(input('slug', 40));
                $domain = strtolower(input('domain', 190));
                $aName  = input('admin_name', 100);
                $aEmail = mb_strtolower(input('admin_email', 190));
                $aPass  = (string)($_POST['admin_password'] ?? '');

                if ($name === '' || !preg_match('/^[a-z0-9][a-z0-9_-]{1,38}$/', $slug)) {
                    throw new RuntimeException('أدخل اسم الشركة ومعرفاً إنجليزياً صالحاً (أحرف صغيرة وأرقام وشرطة).');
                }
                if ($domain !== '' && !preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/i', $domain)) {
                    throw new RuntimeException('صيغة النطاق الاختياري غير صالحة.');
                }
                if (row('SELECT id FROM tenants WHERE slug = ?', [$slug])) {
                    throw new RuntimeException('المعرّف (Slug) مستخدم لشركة أخرى.');
                }
                if ($aName === '' || !filter_var($aEmail, FILTER_VALIDATE_EMAIL) || ($err = password_problem($aPass))) {
                    throw new RuntimeException($err ?? 'تحقق من بيانات مدير الشركة الجديد.');
                }
                if (row('SELECT id FROM users WHERE LOWER(email) = ?', [$aEmail])) {
                    throw new RuntimeException('البريد الإلكتروني لمدير الشركة مستخدم مسبقاً.');
                }

                db()->beginTransaction();
                try {
                    q('INSERT INTO tenants (slug, name, domain, active, created_at) VALUES (?,?,?,1,?)', [$slug, $name, $domain, now()]);
                    $newTid = (int)db()->lastInsertId();
                    q(
                        "INSERT INTO users (tenant_id, name, email, password_hash, role, active, verified, is_super, created_at) VALUES (?,?,?,?,'admin',1,1,0,?)",
                        [$newTid, $aName, $aEmail, hash_password($aPass), now()]
                    );
                    set_tsetting('brand_name', $name, $newTid);
                    set_tsetting('brand_site_name', $name, $newTid);
                    db()->commit();
                } catch (Throwable $ex) {
                    db()->rollBack();
                    throw $ex;
                }
                audit('tenant.create', "$slug (#$newTid)");
                flash("تم إنشاء الشركة «{$name}» ومديرها بنجاح. رابط بوابتها: ?t=$slug");
            }
        } catch (Throwable $ex) {
            flash($ex->getMessage(), 'error');
        }
        redirect('?p=tenants');
    }

    $curTid = tenant_id();
    $rowsHtml = array_map(function ($t) use ($curTid) {
        $tid    = (int)$t['id'];
        $tUrl   = rtrim((string)config('app_url'), '/') . '/index.php?p=login&t=' . rawurlencode((string)$t['slug']);
        $usersN = (int)row('SELECT COUNT(*) n FROM users WHERE tenant_id = ? AND is_guest = 0', [$tid])['n'];
        $tixN   = (int)row('SELECT COUNT(*) n FROM tickets WHERE tenant_id = ?', [$tid])['n'];
        $btns   = '<div class="inline-actions">'
            . ($tid === $curTid
                ? '<span class="badge badge-ok">نشطة حالياً</span>'
                : '<form method="post" action="?p=tenants" class="inline-actions">' . csrf_field() . '<input type="hidden" name="do" value="switch"><input type="hidden" name="tid" value="' . $tid . '"><button type="submit" class="btn-outline">دخول لإدارتها</button></form>')
            . ($tid > 1
                ? '<form method="post" action="?p=tenants" class="inline-actions">' . csrf_field() . '<input type="hidden" name="do" value="toggle"><input type="hidden" name="tid" value="' . $tid . '"><button type="submit" class="' . ($t['active'] ? 'btn-danger' : 'btn-outline') . '">' . ($t['active'] ? 'تعطيل' : 'تفعيل') . '</button></form>'
                : '')
            . '</div>';

        return [
            $tid,
            '<strong>' . e($t['name']) . '</strong><br><small class="muted">' . e($t['slug']) . ($t['domain'] !== '' ? ' · ' . e($t['domain']) : '') . '</small>',
            '<code class="inline-code" dir="ltr">' . e($tUrl) . '</code>',
            "$usersN مستخدم · $tixN تذكرة",
            $t['active'] ? '<span class="badge badge-ok">مفعّلة</span>' : '<span class="badge badge-err">معطّلة</span>',
            $btns,
        ];
    }, tenants_list());

    $createForm = form(
        '?p=tenants',
        '<input type="hidden" name="do" value="create">'
        . '<fieldset><legend>بيانات الشركة / المستأجر الجديد</legend>'
        . '<div class="row-3">'
        . field('اسم الشركة / المركز', 'name', 'text', '', true, 'مثال: دعم متجر النخبة')
        . field('المعرّف في الرابط (Slug إنجليزي)', 'slug', 'text', '', true, 'elite-store')
        . field('النطاق المخصص (اختياري)', 'domain', 'text', '', false, 'support.elite.com')
        . '</div></fieldset>'
        . '<fieldset><legend>حساب مدير الشركة</legend>'
        . '<div class="row-3">'
        . field('اسم المدير', 'admin_name')
        . field('بريد المدير', 'admin_email', 'email')
        . field('كلمة المرور (10+ خانات)', 'admin_password', 'password')
        . '</div></fieldset>',
        'إنشاء الشركة وعزل بياناتها'
    );

    render(
        'إدارة الشركات (Multi-Tenancy)',
        '<div class="card"><p>تدير هذه اللوحة عدة شركات مستقلة داخل تثبيت واحد. لكل شركة مستخدموها وتذاكرها وقاعدة معرفتها وهويتها ومفاتيح API الخاصة بها بعزل تام في قاعدة البيانات.</p></div>'
        . $createForm
        . table(['#', 'الشركة', 'رابط البوابة', 'الإحصاءات', 'الحالة', 'إجراءات'], $rowsHtml, 'لا توجد شركات.')
    );
}