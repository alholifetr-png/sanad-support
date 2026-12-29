<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : auth.php
 *  Description : إدارة التوثيق، استعادة كلمة المرور، ودعوات الحسابات
 *  Version     : 3.0.8
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);

function issue_token(int $userId, string $purpose, int $ttl): string
{
    $token = bin2hex(random_bytes(32));
    q('DELETE FROM tokens WHERE (user_id = ? AND purpose = ?) OR expires_at < ?', [$userId, $purpose, time()]);
    q('INSERT INTO tokens (user_id, purpose, hash, expires_at) VALUES (?,?,?,?)', [$userId, $purpose, hash('sha256', $token), time() + $ttl]);
    return $token;
}

function find_token(string $token, string $purpose): ?array
{
    return row(
        'SELECT t.id AS token_id, u.* FROM tokens t JOIN users u ON u.id = t.user_id WHERE t.hash = ? AND t.purpose = ? AND t.expires_at >= ? AND u.active = 1',
        [hash('sha256', $token), $purpose, time()]
    );
}

function consume_token(int $tokenId): bool
{
    return q('DELETE FROM tokens WHERE id = ?', [$tokenId])->rowCount() === 1;
}

function send_verification(array $u): void
{
    $tid = max(1, (int)($u['tenant_id'] ?? 1));
    if (!rate_limit('verify-mail:' . $u['id'], 5, 3600)) {
        audit('verify.ratelimit', (string)$u['email'], (int)$u['id'], $tid);
        return;
    }
    $bName = brand_name($tid);
    $link  = app_link('p=verify&t=' . issue_token((int)$u['id'], 'verify', 86400), $tid);
    $text  = "مرحباً {$u['name']}،\n\nلتأكيد حسابك في {$bName} افتح الرابط وأدخل كلمة مرورك (صالح 24 ساعة):\n\n$link\n\nإن لم تنشئ الحساب فتجاهل الرسالة.";
    $html  = email_template(
        'تأكيد بريدك الإلكتروني',
        "شكراً لتسجيلك في {$bName}. لإتمام تفعيل حسابك والبدء في استخدام مركز الدعم، اضغط على الزر أدناه وأدخل كلمة مرورك.",
        [
            'greeting' => 'مرحباً ' . $u['name'] . '،',
            'badge'    => 'تفعيل الحساب',
            'meta'     => [
                'البريد المسجل' => (string)$u['email'],
                'صلاحية الرابط' => '24 ساعة',
            ],
            'btn_text' => 'تأكيد البريد الإلكتروني',
            'btn_url'  => $link,
            'note'     => 'إذا لم تقم بإنشاء هذا الحساب بنفسك، يمكنك تجاهل هذه الرسالة بأمان.',
        ],
        $tid
    );
    if (send_mail_now($u['email'], "أكّد بريدك الإلكتروني — $bName", $text, $html, $tid)) {
        audit('verify.sent', (string)$u['email'], (int)$u['id'], $tid);
    }
}

function send_reset(string $email, ?int $tid = null): void
{
    $email = mb_strtolower(trim($email));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) return;
    $tid ??= tenant_id();

    $u = row('SELECT * FROM users WHERE tenant_id = ? AND LOWER(email) = ? AND active = 1 AND is_guest = 0', [$tid, $email]);
    if (!$u) {
        audit('reset.notfound', $email, null, $tid);
        return;
    }
    if (!rate_limit('reset-mail:' . $u['id'], 6, 3600)) {
        audit('reset.ratelimit', $email, (int)$u['id'], $tid);
        return;
    }

    $bName = brand_name($tid);
    $link  = app_link('p=reset&t=' . issue_token((int)$u['id'], 'reset', 3600), $tid);
    $text  = "مرحباً {$u['name']}،\n\nتلقينا طلباً لاستعادة كلمة المرور الخاصة بحسابك في {$bName}.\nلتعيين كلمة مرور جديدة (الرابط صالح لمدة ساعة واحدة):\n\n$link\n\nإن لم تطلب ذلك فتجاهل الرسالة.";
    $html  = email_template(
        'استعادة كلمة المرور',
        "تلقينا طلباً لإعادة تعيين كلمة المرور لحسابك في «{$bName}». اضغط على الزر أدناه لاختيار كلمة مرور جديدة.",
        [
            'greeting' => 'مرحباً ' . $u['name'] . '،',
            'badge'    => 'أمان الحساب',
            'meta'     => [
                'الحساب'        => (string)$u['email'],
                'صلاحية الرابط' => 'ساعة واحدة (60 دقيقة)',
            ],
            'btn_text' => 'تعيين كلمة مرور جديدة',
            'btn_url'  => $link,
            'note'     => 'تنبيه أمني: إذا لم تطلب تغيير كلمة المرور، فلا تضغط على الرابط وتجاهل هذه الرسالة؛ سيظل حسابك محمياً.',
        ],
        $tid
    );
    if (send_mail_now($u['email'], "استعادة كلمة المرور — $bName", $text, $html, $tid)) {
        audit('reset.sent', (string)$u['email'], (int)$u['id'], $tid);
    }
}

/** رسالة الحساب الجديد: رابط لتعيين كلمة المرور بدل إرسالها نصاً في البريد */
function send_invite(array $u): void
{
    $tid   = max(1, (int)($u['tenant_id'] ?? 1));
    $bName = brand_name($tid);
    $link  = app_link('p=reset&t=' . issue_token((int)$u['id'], 'reset', 172800), $tid);
    $text  = "مرحباً {$u['name']}،\n\nأُنشئ لك حساب في {$bName}.\n\nبريد الدخول: {$u['email']}\n\nعيّن كلمة مرورك من هذا الرابط (صالح 48 ساعة):\n$link\n\nصفحة الدخول:\n" . app_link('p=login', $tid);
    $html  = email_template(
        "مرحباً بك في $bName",
        "تم إنشاء حساب جديد لك في مركز الدعم «{$bName}». لتأمين حسابك، يرجى تعيين كلمة المرور الخاصة بك عبر الزر أدناه.",
        [
            'greeting' => 'مرحباً ' . $u['name'] . '،',
            'badge'    => 'دعوة حساب جديد',
            'meta'     => [
                'بريد الدخول'   => (string)$u['email'],
                'صلاحية الرابط' => '48 ساعة',
            ],
            'btn_text' => 'تعيين كلمة المرور والدخول',
            'btn_url'  => $link,
            'note'     => 'في حال انتهاء صلاحية الرابط بعد 48 ساعة، يمكنك دائماً طلب رابط جديد عبر خيار «نسيت كلمة المرور؟» من صفحة تسجيل الدخول.',
        ],
        $tid
    );
    if (send_mail_now($u['email'], "بيانات حسابك في $bName", $text, $html, $tid)) {
        audit('invite.sent', (string)$u['email'], (int)$u['id'], $tid);
    }
}

function trusted_customer(string $email, string $name, ?int $tid = null): ?array
{
    $tid ??= tenant_id();
    $email = mb_strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) return null;
    $unusable = fn() => hash_password(bin2hex(random_bytes(32)));
    $u = row('SELECT * FROM users WHERE tenant_id = ? AND LOWER(email) = ?', [$tid, $email]);
    if (!$u) {
        $now = now();
        q(
            "INSERT INTO users (tenant_id, name, email, password_hash, role, verified, privacy_accepted_at, created_at) VALUES (?,?,?,?,'customer',1,?,?)",
            [$tid, mb_substr(trim($name) ?: $email, 0, 100), $email, $unusable(), $now, $now]
        );
        return row('SELECT * FROM users WHERE tenant_id = ? AND LOWER(email) = ?', [$tid, $email]);
    }
    if ($u['role'] !== 'customer' || !$u['active'] || $u['is_guest']) return null;
    if (!$u['verified']) {
        q('UPDATE users SET password_hash = ?, verified = 1 WHERE id = ?', [$unusable(), $u['id']]);
        q('DELETE FROM tokens WHERE user_id = ?', [$u['id']]);
        $u = row('SELECT * FROM users WHERE id = ?', [$u['id']]);
    }
    return $u;
}