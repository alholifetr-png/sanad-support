<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : extras.php
 *  Description : الأقسام، الردود الجاهزة، تنبيهات Telegram، ومهلة SLA
 *  Version     : 3.0.4
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);

const SLA_HOURS = ['urgent' => 2, 'high' => 8, 'normal' => 24, 'low' => 48];

function categories(): array { return array_column(rows('SELECT id, name FROM categories ORDER BY name'), 'name', 'id'); }

function options(array $list, $selected, string $empty = ''): string
{
    $h = $empty !== '' ? '<option value="0">' . e($empty) . '</option>' : '';
    foreach ($list as $k => $v) $h .= '<option value="' . e($k) . '"' . ((string)$k === (string)$selected ? ' selected' : '') . '>' . e($v) . '</option>';
    return $h;
}

/** متأخرة: تنتظر الموظفين أطول من مهلة أولويتها */
function is_late(array $t): bool
{
    return $t['status'] === 'escalated' && strtotime($t['updated_at'] . ' UTC') < time() - 3600 * (SLA_HOURS[$t['priority']] ?? 24);
}

function telegram_notify(string $text): void
{
    if (setting('tg_token') !== '' && setting('tg_chat') !== '') dispatch('tg', ['text' => $text]);
}

function telegram_send(string $text): void
{
    $ch = curl_init('https://api.telegram.org/bot' . decrypt(setting('tg_token')) . '/sendMessage');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
        CURLOPT_POSTFIELDS => ['chat_id' => setting('tg_chat'), 'text' => $text]]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($code !== 200) throw new RuntimeException("Telegram HTTP $code");
}

function setup_page(bool $post): void
{
    require_role('admin');
    if ($post) {
        $do = input('do', 20);
        if ($do === 'cat' && ($n = input('name', 60))) q('INSERT INTO categories (name) VALUES (?)', [$n]);
        elseif ($do === 'cat_del') {
            q('UPDATE tickets SET category_id = 0 WHERE category_id = ?', [(int)input('item', 10)]);
            q('DELETE FROM categories WHERE id = ?', [(int)input('item', 10)]);
        } elseif ($do === 'canned' && ($n = input('name', 100)) && ($b = input('body', 4000))) q('INSERT INTO canned (title, body) VALUES (?,?)', [$n, $b]);
        elseif ($do === 'canned_del') q('DELETE FROM canned WHERE id = ?', [(int)input('item', 10)]);
        elseif ($do === 'tg') {
            $token = input('secret', 100);
            if (preg_match('/^\d+:[A-Za-z0-9_-]+$/', $token)) set_setting('tg_token', encrypt($token));
            set_setting('tg_chat', input('chat', 40));
            telegram_notify('تم ربط تنبيهات ' . brand_name());
        }
        elseif ($do === 'vision') set_setting('ai_vision', empty($_POST['vision']) ? '0' : '1');
        audit('setup.' . $do);
        flash('تم الحفظ.');
        redirect('?p=setup');
    }
    $del = fn(string $do, $id) => '<form method="post" action="?p=setup">' . csrf_field() . '<input type="hidden" name="do" value="' . $do . '"><input type="hidden" name="item" value="' . (int)$id . '"><button class="btn-danger">حذف</button></form>';
    $cats = [];
    foreach (categories() as $id => $n) $cats[] = [e($n), $del('cat_del', $id)];
    $canned = array_map(fn($c) => [e($c['title']), $del('canned_del', $c['id'])], rows('SELECT id, title FROM canned ORDER BY id'));

    $brandTip = '<div class="card card-head-row">'
        . '<div><strong>تخصيص اسم المركز والشعار والألوان</strong><p class="muted">لتغيير اسم المركز (مثل: دعم الراسي) والشعار ورابط الموقع الرئيسي انتقل لصفحة الهوية والتخصيص.</p></div>'
        . '<a class="btn-outline" href="?p=branding">فتح الهوية والتخصيص ←</a>'
        . '</div>';

    render('الأقسام والأدوات',
        $brandTip
        . form('?p=setup', '<input type="hidden" name="do" value="vision"><label class="inline"><input type="checkbox" name="vision" value="1"' . (setting('ai_vision') === '1' ? ' checked' : '') . '> قراءة لقطات العميل بالذكاء (تُرسل الصور لمزود النموذج، ويلزم نموذج يدعم الصور)</label>', 'حفظ')
        . '<h2>أقسام التذاكر</h2>' . form('?p=setup', '<input type="hidden" name="do" value="cat">' . field('اسم القسم', 'name'), 'إضافة قسم') . table(['القسم', ''], $cats, 'لم تُضف أقسام بعد.')
        . '<h2>الردود الجاهزة</h2>' . form('?p=setup', '<input type="hidden" name="do" value="canned">' . field('العنوان', 'name') . field('نص الرد', 'body', 'textarea'), 'إضافة رد') . table(['العنوان', ''], $canned, 'لا توجد ردود جاهزة.')
        . '<h2>تنبيه Telegram</h2>' . form('?p=setup', '<input type="hidden" name="do" value="tg">' . field('توكن البوت (من BotFather)', 'secret', 'password', '', false) . field('معرّف المحادثة (Chat ID)', 'chat', 'text', setting('tg_chat'), false), 'حفظ وإرسال تجربة'));
}