<?php
/*
 *  Sanad | سَنَد
 *  --------------------------------------------------------------
 *  File        : auth.php
 *  Description : الدخول والصلاحيات
 *  Version     : 2.1.0
 *  Author      : خضر الحليفي — https://alrase.site
 *  Copyright   : © alrase.site — جميع الحقوق محفوظة
 *  ==============================================================
 */
declare(strict_types=1);

/* رموز تأكيد البريد والاستعادة: عشوائية، مخزنة مُجزّأة، تُستخدم مرة، ولها مدة */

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
    if (!rate_limit('verify-mail:' . $u['id'], 3, 3600)) return;
    send_mail(
        $u['email'],
        'أكّد بريدك الإلكتروني',
        "لتأكيد حسابك افتح الرابط وأدخل كلمة مرورك (صالح 24 ساعة):\n\n"
        . app_link('p=verify&t=' . issue_token((int)$u['id'], 'verify', 86400))
        . "\n\nإن لم تنشئ الحساب فتجاهل الرسالة."
    );
}

function send_reset(string $email): void
{
    $u = row('SELECT * FROM users WHERE email = ? AND active = 1 AND is_guest = 0', [$email]);
    if (!$u || !rate_limit('reset-mail:' . $u['id'], 3, 3600)) return;
    send_mail(
        $u['email'],
        'استعادة كلمة المرور',
        "لتعيين كلمة مرور جديدة (صالح ساعة واحدة):\n\n"
        . app_link('p=reset&t=' . issue_token((int)$u['id'], 'reset', 3600))
        . "\n\nإن لم تطلب ذلك فتجاهل الرسالة."
    );
}

/**
 * حساب عميل أكد هويته نظام موثوق (مفتاح API أو توقيع الودجت).
 * لا يمنح أبداً وصولاً لحساب موظف أو مدير.
 */
function trusted_customer(string $email, string $name): ?array
{
    $email = mb_strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) return null;
    $unusable = fn() => hash_password(bin2hex(random_bytes(32)));
    $u = row('SELECT * FROM users WHERE email = ?', [$email]);
    if (!$u) {
        q(
            "INSERT INTO users (name, email, password_hash, role, verified, created_at) VALUES (?,?,?,'customer',1,?)",
            [mb_substr(trim($name) ?: $email, 0, 100), $email, $unusable(), now()]
        );
        return row('SELECT * FROM users WHERE email = ?', [$email]);
    }
    if ($u['role'] !== 'customer' || !$u['active'] || $u['is_guest']) return null;
    if (!$u['verified']) {
        q('UPDATE users SET password_hash = ?, verified = 1 WHERE id = ?', [$unusable(), $u['id']]);
        q('DELETE FROM tokens WHERE user_id = ?', [$u['id']]);
        $u = row('SELECT * FROM users WHERE id = ?', [$u['id']]);
    }
    return $u;
}