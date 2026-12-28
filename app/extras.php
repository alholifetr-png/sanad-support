<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : extras.php
 *  Description : الأقسام، الردود الجاهزة، Telegram، فحص الفيروسات، والخصوصية
 *  Version     : 3.0.7
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);

const SLA_HOURS = ['urgent' => 2, 'high' => 8, 'normal' => 24, 'low' => 48];

function categories(?int $tid = null): array
{
    $id = $tid ?? tenant_id();
    return array_column(rows('SELECT id, name FROM categories WHERE tenant_id = ? ORDER BY name', [$id]), 'name', 'id');
}

function options(array $list, $selected, string $empty = ''): string
{
    $h = $empty !== '' ? '<option value="0">' . e($empty) . '</option>' : '';
    foreach ($list as $k => $v) $h .= '<option value="' . e($k) . '"' . ((string)$k === (string)$selected ? ' selected' : '') . '>' . e($v) . '</option>';
    return $h;
}

function is_late(array $t): bool
{
    return $t['status'] === 'escalated' && strtotime($t['updated_at'] . ' UTC') < time() - 3600 * (SLA_HOURS[$t['priority']] ?? 24);
}

function telegram_notify(string $text, ?int $tid = null): void
{
    $id = $tid ?? tenant_id();
    if (tsetting('tg_token', $id) !== '' && tsetting('tg_chat', $id) !== '') {
        dispatch('tg', ['text' => $text], $id);
    }
}

function telegram_send(string $text, ?int $tid = null): void
{
    $id = $tid ?? tenant_id();
    $ch = curl_init('https://api.telegram.org/bot' . decrypt(tsetting('tg_token', $id)) . '/sendMessage');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_POSTFIELDS     => ['chat_id' => tsetting('tg_chat', $id), 'text' => $text],
    ]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($code !== 200) throw new RuntimeException("Telegram HTTP $code");
}

function setup_page(bool $post): void
{
    require_role('admin');
    $tid = tenant_id();
    if ($post) {
        $do = input('do', 20);
        if ($do === 'cat' && ($n = input('name', 60))) {
            q('INSERT INTO categories (tenant_id, name) VALUES (?,?)', [$tid, $n]);
        } elseif ($do === 'cat_del') {
            $cid = (int)input('item', 10);
            q('UPDATE tickets SET category_id = 0 WHERE tenant_id = ? AND category_id = ?', [$tid, $cid]);
            q('DELETE FROM categories WHERE id = ? AND tenant_id = ?', [$cid, $tid]);
        } elseif ($do === 'canned' && ($n = input('name', 100)) && ($b = input('body', 4000))) {
            q('INSERT INTO canned (tenant_id, title, body) VALUES (?,?,?)', [$tid, $n, $b]);
        } elseif ($do === 'canned_del') {
            q('DELETE FROM canned WHERE id = ? AND tenant_id = ?', [(int)input('item', 10), $tid]);
        } elseif ($do === 'tg') {
            $token = input('secret', 100);
            if (preg_match('/^\d+:[A-Za-z0-9_-]+$/', $token)) set_tsetting('tg_token', encrypt($token), $tid);
            set_tsetting('tg_chat', input('chat', 40), $tid);
            telegram_notify('تم ربط تنبيهات ' . brand_name($tid), $tid);
        } elseif ($do === 'vision') {
            require_super();
            set_setting('ai_vision', empty($_POST['vision']) ? '0' : '1');
        } elseif ($do === 'scanner') {
            $mode = input('scan_mode', 20);
            if (!in_array($mode, ['builtin', 'clamav', 'virustotal', 'clamav_vt', 'off'], true)) $mode = 'builtin';
            set_tsetting('scan_mode', $mode, $tid);
            // مسار البرنامج وعنوان المقبس يمسّان الخادم نفسه: للمدير الأعلى فقط
            if (is_super_admin()) {
                $bin = input('clamav_bin', 150);
                if ($bin !== '' && !preg_match('#^/(?:[\w.-]+/)*clam(?:d)?scan$#', $bin)) {
                    flash('مسار ClamAV يجب أن يكون المسار الكامل لـ clamscan أو clamdscan.', 'error');
                    redirect('?p=setup');
                }
                set_tsetting('scan_clamav_socket', input('clamav_socket', 150), $tid);
                set_tsetting('scan_clamav_bin', $bin, $tid);
            }
            if ($vt = input('vt_key', 200)) set_tsetting('scan_vt_key', encrypt($vt), $tid);
            set_tsetting('scan_fail_closed', empty($_POST['fail_closed']) ? '0' : '1', $tid);
        } elseif ($do === 'privacy') {
            set_tsetting('privacy_redact', empty($_POST['redact']) ? '0' : '1', $tid);
            $days = max(0, min(3650, (int)input('retention_days', 5)));
            set_tsetting('privacy_retention_days', (string)$days, $tid);
            set_tsetting('privacy_policy', input('privacy_policy', 10000), $tid);
        } elseif ($do === 'purge') {
            $res = purge_expired_data($tid);
            flash("تم تنفيذ التنظيف الدوري: حذف {$res['tickets']} تذكرة مغلقة و{$res['audits']} سجل تدقيق.");
            redirect('?p=setup');
        }
        audit('setup.' . $do);
        flash('تم الحفظ.');
        redirect('?p=setup');
    }

    $del = fn(string $do, $id) => '<form method="post" action="?p=setup">' . csrf_field() . '<input type="hidden" name="do" value="' . $do . '"><input type="hidden" name="item" value="' . (int)$id . '"><button class="btn-danger">حذف</button></form>';
    $cats = [];
    foreach (categories($tid) as $id => $n) $cats[] = [e($n), $del('cat_del', $id)];
    $canned = array_map(fn($c) => [e($c['title']), $del('canned_del', $c['id'])], rows('SELECT id, title FROM canned WHERE tenant_id = ? ORDER BY id', [$tid]));

    $sc = scanner_config($tid);
    $scanModes = [
        'builtin'    => 'الفحص المدمج العميق (Magic Bytes + Polyglot + PDF Active + EICAR)',
        'clamav'     => 'الفحص المدمج + ClamAV المحلي',
        'virustotal' => 'الفحص المدمج + VirusTotal API (فحص SHA-256)',
        'clamav_vt'  => 'الفحص الكامل (المدمج + ClamAV + VirusTotal)',
        'off'        => 'معطل (غير مستحسن)',
    ];

    $brandTip = '<div class="card card-head-row">'
        . '<div><strong>تخصيص اسم المركز والشعار والألوان</strong><p class="muted">لتغيير اسم المركز والشعار ورابط الموقع الرئيسي انتقل لصفحة الهوية والتخصيص.</p></div>'
        . '<a class="btn-outline" href="?p=branding">فتح الهوية والتخصيص ←</a>'
        . '</div>';

    $scannerForm = '<h2>فحص الفيروسات وأمان المرفقات</h2>'
        . form(
            '?p=setup',
            '<input type="hidden" name="do" value="scanner">'
            . '<label><span>محرك فحص المرفقات</span><select name="scan_mode">' . options($scanModes, $sc['mode']) . '</select></label>'
            . (!is_super_admin() ? '<div class="row-3">' : '<div class="row-3">'
            . field('مقبس ClamAV (Socket أو IP:Port)', 'clamav_socket', 'text', $sc['clamav_socket'], false, '/var/run/clamav/clamd.ctl')
            . field('أو مسار أداة clamscan', 'clamav_bin', 'text', $sc['clamav_bin'], false, '/usr/bin/clamscan'))
            . field('مفتاح VirusTotal API' . ($sc['vt_key'] !== '' ? ' (محفوظ ✓)' : ''), 'vt_key', 'password', '', false)
            . '</div>'
            . '<label class="inline"><input type="checkbox" name="fail_closed" value="1"' . ($sc['fail_closed'] ? ' checked' : '') . '> رفض رفع الملف إذا تعذر الاتصال بمحرك الفحص الخارجي (Fail-Closed)</label>',
            'حفظ إعدادات فحص الفيروسات'
        );

    $retDays = (int)tsetting('privacy_retention_days', $tid);
    $privacyForm = '<h2>الخصوصية وحماية البيانات (PII)</h2>'
        . form(
            '?p=setup',
            '<input type="hidden" name="do" value="privacy">'
            . '<label class="inline"><input type="checkbox" name="redact" value="1"' . (pii_redact_enabled($tid) ? ' checked' : '') . '> تنقيح البيانات الشخصية والحساسة تلقائياً (البريد، الجوال، البطاقات، الآيبان، المفاتيح السرية، IPs) قبل الإرسال لمزودي الذكاء</label>'
            . field('مدة الاحتفاظ بالتذاكر المغلقة وسجلات التدقيق بالأيام (0 = دون حذف، الحد الأدنى 7 أيام للتنظيف)', 'retention_days', 'number', (string)$retDays, false)
            . field('نص سياسة الخصوصية المخصص (اتركه فارغاً لاستخدام النص الافتراضي)', 'privacy_policy', 'textarea', tsetting('privacy_policy', $tid), false),
            'حفظ إعدادات الخصوصية'
        )
        . ($retDays >= 7 ? form('?p=setup', '<input type="hidden" name="do" value="purge"><p class="muted">حذف التذاكر المغلقة وسجلات التدقيق الأقدم من ' . $retDays . ' يوماً الآن.</p>', 'تنفيذ التنظيف الدوري الآن', 'compact-form') : '');

    render(
        'الأقسام والأدوات والأمان',
        $brandTip
        . (!is_super_admin() ? '' : form('?p=setup', '<input type="hidden" name="do" value="vision"><label class="inline"><input type="checkbox" name="vision" value="1"' . (setting('ai_vision') === '1' ? ' checked' : '') . '> قراءة لقطات العميل بالذكاء (تُرسل الصور لمزود النموذج، ويلزم نموذج يدعم الصور)</label>', 'حفظ'))
        . $scannerForm
        . $privacyForm
        . '<h2>أقسام التذاكر</h2>' . form('?p=setup', '<input type="hidden" name="do" value="cat">' . field('اسم القسم', 'name'), 'إضافة قسم') . table(['القسم', ''], $cats, 'لم تُضف أقسام بعد.')
        . '<h2>الردود الجاهزة</h2>' . form('?p=setup', '<input type="hidden" name="do" value="canned">' . field('العنوان', 'name') . field('نص الرد', 'body', 'textarea'), 'إضافة رد') . table(['العنوان', ''], $canned, 'لا توجد ردود جاهزة.')
        . '<h2>تنبيه Telegram</h2>' . form('?p=setup', '<input type="hidden" name="do" value="tg">' . field('توكن البوت (من BotFather)', 'secret', 'password', '', false) . field('معرّف المحادثة (Chat ID)', 'chat', 'text', tsetting('tg_chat', $tid), false), 'حفظ وإرسال تجربة')
    );
}