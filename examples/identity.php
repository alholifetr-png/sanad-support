<?php
/*
 *  Sanad | سَنَد
 *  --------------------------------------------------------------
 *  File        : identity.php
 *  Description : توقيع هوية العميل لتضمين الودجت
 *  Version     : 2.1.0
 *  Author      : خضر الحليفي — https://alrase.site
 *  Copyright   : © alrase.site — جميع الحقوق محفوظة
 *  ==============================================================
 */
// يُنفذ في الخادم الخاص بموقعك لتمرير هوية المستخدم المسجّل للودجت بأمان
function support_identity(string $email, string $name, string $widgetSecret): string
{
    $p = rtrim(strtr(base64_encode(json_encode(['email' => $email, 'name' => $name, 'exp' => time() + 1800])), '+/', '-_'), '=');
    return $p . '.' . hash_hmac('sha256', $p, $widgetSecret);
}