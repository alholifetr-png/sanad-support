<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : privacy.php
 *  Description : الخصوصية، تنقيح البيانات الشخصية (PII Redaction)، والاحتفاظ
 *  Version     : 3.0.7
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);

function pii_redact_enabled(?int $tid = null): bool
{
    return tsetting('privacy_redact', $tid) !== '0';
}

function luhn_valid(string $digits): bool
{
    $len = strlen($digits);
    if ($len < 13 || $len > 19 || !ctype_digit($digits)) return false;
    $sum = 0;
    $alt = false;
    for ($i = $len - 1; $i >= 0; $i--) {
        $n = (int)$digits[$i];
        if ($alt) {
            $n *= 2;
            if ($n > 9) $n -= 9;
        }
        $sum += $n;
        $alt = !$alt;
    }
    return $sum % 10 === 0;
}

/**
 * تنقيح وإخفاء البيانات الحساسة والشخصية (PII) قبل إرسال النصوص لمزودي الذكاء الخارجيين
 */
function pii_redact(string $text, ?int $tid = null): string
{
    if ($text === '' || !pii_redact_enabled($tid)) {
        return $text;
    }

    // 1. مفاتيح API والتوكنات وكلمات المرور المذكورة نصاً
    $text = preg_replace('/\b(?:sk-[A-Za-z0-9\-_]{16,}|sk_[A-Za-z0-9]{16,}|xkeysib-[A-Za-z0-9\-]{16,}|xsmtpsib-[A-Za-z0-9\-]{16,}|ghp_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,}|AIza[0-9A-Za-z\-_]{25,}|AKIA[0-9A-Z]{16})\b/', '[مفتاح_سري_محمي]', $text) ?? $text;
    $text = preg_replace('/\b(password|passwd|pwd|secret|api_?key|token|كلمة\s+المرور|الرمز\s+السري)\s*[:=]\s*[^\s\n]{4,}/iu', '$1: [قيمة_سرية_محمية]', $text) ?? $text;

    // 2. أرقام البطاقات البنكية (تحقق Luhn لتفادي حجب أرقام الطلبات والتذاكر)
    $text = preg_replace_callback('/(?<!\d)(?:\d[ \-]?){13,19}(?!\d)/', function ($m) {
        $digits = preg_replace('/\D/', '', $m[0]) ?? '';
        return luhn_valid($digits) ? '[بطاقة_بنكية_محمية]' : $m[0];
    }, $text) ?? $text;

    // 3. أرقام الآيبان (IBAN)
    $text = preg_replace('/\b[A-Z]{2}\d{2}[A-Z0-9]{10,28}\b/', '[آيبان_محمي]', $text) ?? $text;

    // 4. عناوين البريد الإلكتروني
    $text = preg_replace('/[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}/i', '[بريد_محمي]', $text) ?? $text;

    // 5. أرقام الهواتف الدولية والمحلية
    $text = preg_replace('/(?<!\d)(?:\+|00)\d[\d\s\-]{7,15}\d(?!\d)/', '[هاتف_محمي]', $text) ?? $text;
    $text = preg_replace('/(?<!\d)05\d{8}(?!\d)/', '[جوال_محمي]', $text) ?? $text;

    // 6. عناوين IPv4
    $text = preg_replace('/\b(?:(?:25[0-5]|2[0-4]\d|[01]?\d\d?)\.){3}(?:25[0-5]|2[0-4]\d|[01]?\d\d?)\b/', '[عنوان_IP_محمي]', $text) ?? $text;

    return $text;
}

function user_ai_opted_out(int $userId): bool
{
    $r = row('SELECT ai_opt_out FROM users WHERE id = ?', [$userId]);
    return !empty($r['ai_opt_out']);
}

function ticket_ai_opted_out(array $t): bool
{
    if (!empty($t['ai_opt_out'])) return true;
    return user_ai_opted_out((int)$t['user_id']);
}

function ticket_id_ai_blocked(int $id): bool
{
    $t = row('SELECT user_id, ai_opt_out FROM tickets WHERE id = ?', [$id]);
    return $t !== null && ticket_ai_opted_out($t);
}

/** يحجب عناوين التذاكر المرفوضة من المعالجة الآلية وينقّح البقية قبل إرسالها للمزود */
function ai_safe_subjects(array $list, int $tid): array
{
    foreach ($list as &$r) {
        $r['subject'] = ticket_id_ai_blocked((int)$r['id']) ? '[محجوب بطلب العميل]' : pii_redact((string)$r['subject'], $tid);
    }
    return $list;
}

function ai_require_consent(array $t): void
{
    if (ticket_ai_opted_out($t)) throw new RuntimeException('ticket opted out of AI processing');
}

function privacy_policy_text(?int $tid = null): string
{
    $custom = trim(tsetting('privacy_policy', $tid));
    if ($custom !== '') return $custom;

    $bName = brand_name();
    return "## سياسة الخصوصية ومعالجة البيانات — {$bName}\n\n"
        . "### 1. البيانات التي نجمعها\n"
        . "نجمع بيانات الحساب الأساسية (الاسم، البريد الإلكتروني) ومحتوى التذاكر والمرفقات اللازمة لتقديم الدعم الفني.\n\n"
        . "### 2. المعالجة عبر مزودي الذكاء الاصطناعي\n"
        . "- عند تفعيل المساعد الذكي، تُرسل نصوص التذاكر (أو النصوص المستخرجة من المرفقات) إلى مزود نموذج الذكاء الاصطناعي المعتمد لتشخيص المشكلة واقتراح الحلول.\n"
        . "- يطبّق النظام طبقة **تنقيح تلقائي للبيانات الحساسة (PII Redaction)** لإخفاء البريد الإلكتروني وأرقام الهواتف والبطاقات البنكية والآيبان والمفاتيح السرية قبل الإرسال.\n"
        . "- **حق الرفض (Opt-out):** يمكنك في أي وقت من صفحة «حسابي» أو عند فتح التذكرة اختيار عدم معالجة تذاكرك بالذكاء الاصطناعي لتُحال مباشرة إلى الفريق البشري.\n\n"
        . "### 3. أمان المرفقات\n"
        . "تخضع جميع المرفقات لفحص أمني آلي قبل التخزين، وتُحفظ خارج مجلد الوصول العام مع تشفير الجلسات وربط صلاحية التنزيل بصاحب التذكرة وفريق الدعم فقط.\n\n"
        . "### 4. حقوقك والاحتفاظ بالبيانات\n"
        . "يحق لك تصدير نسخة من بياناتك أو طلب حذف/إخفاء هوية حسابك من صفحة «حسابي».";
}

function privacy_page(): void
{
    $text = privacy_policy_text();
    $u = function_exists('user') && isset($_SESSION) ? user() : null;
    $statusBox = '<div class="card">'
        . '<h3>إعدادات الحماية المفعّلة حالياً</h3>'
        . '<ul class="health-list">'
        . '<li>تنقيح البيانات الحساسة (PII Redaction) قبل إرسالها للذكاء: '
        . (pii_redact_enabled() ? '<span class="badge badge-ok">مفعّل ✔</span>' : '<span class="badge badge-err">معطّل</span>') . '</li>'
        . '<li>إدارة خيار المعالجة بالذكاء وتصدير البيانات: '
        . ($u ? '<a href="?p=account">متاح من صفحة حسابي ←</a>' : '<a href="?p=login">سجّل الدخول لإدارة تفضيلاتك</a>') . '</li>'
        . '</ul></div>';

    render(
        'سياسة الخصوصية ومعالجة البيانات',
        '<article class="card article-view"><div class="article-body">' . format_body($text) . '</div></article>' . $statusBox,
        'الشفافية في معالجة التذاكر والمرفقات عبر ' . brand_name()
    );
}

/** تصدير بيانات العميل بصيغة JSON */
function export_customer_data(int $userId, int $tid): array
{
    $u = row('SELECT id, name, email, role, ai_opt_out, privacy_accepted_at, created_at FROM users WHERE id = ? AND tenant_id = ?', [$userId, $tid]);
    $tickets = rows('SELECT id, subject, product, status, priority, ai_opt_out, rating, created_at, updated_at FROM tickets WHERE user_id = ? AND tenant_id = ? ORDER BY id DESC', [$userId, $tid]);
    foreach ($tickets as &$t) {
        $t['messages'] = rows("SELECT id, kind, body, created_at FROM messages WHERE ticket_id = ? AND kind <> 'note' ORDER BY id", [(int)$t['id']]);
        $t['attachments'] = rows('SELECT id, name, mime, size, created_at FROM attachments WHERE ticket_id = ? ORDER BY id', [(int)$t['id']]);
    }
    unset($t);
    return [
        'exported_at' => now() . ' UTC',
        'tenant'      => current_tenant($tid)['name'],
        'account'     => $u,
        'tickets'     => $tickets,
    ];
}

/** حذف/مسح بيانات العميل بناءً على طلبه (الحق في المحو) */
function anonymize_customer_account(int $userId, int $tid): bool
{
    $u = row("SELECT id FROM users WHERE id = ? AND tenant_id = ? AND role = 'customer'", [$userId, $tid]);
    if (!$u) return false;
    return delete_customer($userId);
}

/** تنظيف التذاكر المغلقة وسجلات التدقيق الأقدم من مدة الاحتفاظ المحددة */
function purge_expired_data(int $tid): array
{
    $days = max(0, (int)tsetting('privacy_retention_days', $tid));
    if ($days < 7) return ['tickets' => 0, 'audits' => 0];

    $cutoff = gmdate('Y-m-d H:i:s', time() - $days * 86400);
    $oldTickets = rows("SELECT id FROM tickets WHERE tenant_id = ? AND status = 'closed' AND updated_at < ?", [$tid, $cutoff]);
    $delT = 0;
    foreach ($oldTickets as $ot) {
        delete_ticket((int)$ot['id']);
        $delT++;
    }
    $delA = q('DELETE FROM audit_log WHERE tenant_id = ? AND created_at < ?', [$tid, $cutoff])->rowCount();
    if ($delT > 0 || $delA > 0) {
        audit('privacy.purge', "tickets=$delT audits=$delA days=$days");
    }
    return ['tickets' => $delT, 'audits' => $delA];
}