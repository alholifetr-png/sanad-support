<?php
/*
 *  Sanad | سَنَد
 *  --------------------------------------------------------------
 *  File        : mock_license.php
 *  Description : أداة مساعدة: mock_license
 *  Version     : 2.0.0
 *  Author      : خضر الحليفي — https://alrase.site
 *  Copyright   : © alrase.site — جميع الحقوق محفوظة
 *  ==============================================================
 */
// خادم تراخيص وهمي للاختبار فقط
$in = json_decode(file_get_contents('php://input'), true);
header('content-type: application/json');
if (is_file(getenv('LIC_DOWN') ?: '/nonexistent')) { http_response_code(500); exit('{}'); }
$key = $in['license_key'] ?? '';
if (!in_array($key, ['GOOD-KEY', 'OTHER-DOMAIN', 'EXPIRED'], true) || is_file(getenv('LIC_REVOKE') ?: '/nonexistent')) {
    http_response_code(403); exit(json_encode(['ok' => false, 'revoke' => true, 'error' => 'invalid license']));
}
$p = ['product' => $in['product'], 'domain' => $key === 'OTHER-DOMAIN' ? 'other.example' : $in['domain'], 'exp' => time() + ($key === 'EXPIRED' ? -10 : 86400 * 30)];
$b = fn($s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$body = $b(json_encode($p));
echo json_encode(['ok' => true, 'token' => $body . '.' . $b(sodium_crypto_sign_detached($body, base64_decode(getenv('LIC_SK'))))]);
