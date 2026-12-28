<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : identity.php
 *  Description : توقيع هوية العميل لتضمين الودجت
 *  Version     : 3.0.4
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
function support_identity(string $email, string $name, string $widgetSecret): string
{
    $p = rtrim(strtr(base64_encode(json_encode(['email' => $email, 'name' => $name, 'exp' => time() + 1800])), '+/', '-_'), '=');
    return $p . '.' . hash_hmac('sha256', $p, $widgetSecret);
}