<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : probe_action.php
 *  Description : فحص أمان نقطة استقبال الإجراءات
 *  Version     : 3.0.5
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
[$url, $action, $email, $params] = [$argv[1] ?? '', $argv[2] ?? '', $argv[3] ?? '', json_decode($argv[4] ?? '{}', true)];
$secret = (string)getenv('ACTION_SECRET');
if (!$url || !$action || !$email || !is_array($params) || !$secret) {
    exit("الاستخدام: ACTION_SECRET=... php tools/probe_action.php URL ACTION EMAIL '{\"order_id\":\"123\"}'\n");
}

$send = function (string $email, int $time, string $rid, ?string $sig = null) use ($url, $action, $params, $secret): int {
    $body = json_encode([
        'action'     => $action,
        'request_id' => $rid,
        'params'     => (object)$params,
        'ticket_id'  => 0,
        'customer'   => ['id' => 0, 'email' => $email],
        'timestamp'  => $time,
    ], JSON_UNESCAPED_UNICODE);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'X-Signature: ' . ($sig ?? hash_hmac('sha256', $body, $secret))],
    ]);
    curl_exec($ch);
    return (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
};

$fail  = 0;
$check = function (string $name, int $code, bool $ok) use (&$fail) {
    echo ($ok ? 'PASS' : 'FAIL') . " $name (HTTP $code)\n";
    $fail |= $ok ? 0 : 1;
};
$rid = bin2hex(random_bytes(16));
$c = $send($email, time(), $rid);                                             $check('طلب صحيح يُقبل', $c, $c >= 200 && $c < 300);
$c = $send($email, time(), $rid);                                             $check('تكرار نفس الطلب يُرفض', $c, $c >= 400);
$c = $send($email, time(), bin2hex(random_bytes(16)), str_repeat('0', 64));   $check('توقيع خاطئ يُرفض', $c, $c >= 400);
$c = $send($email, time() - 3600, bin2hex(random_bytes(16)));                 $check('طلب قديم يُرفض', $c, $c >= 400);
$c = $send('probe-other@example.invalid', time(), bin2hex(random_bytes(16))); $check('عميل لا يملك العنصر يُرفض', $c, $c >= 400);
exit($fail);