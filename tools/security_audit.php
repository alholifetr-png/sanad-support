<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : security_audit.php
 *  Description : أداة سطر الأوامر للتدقيق الأمني الذاتي (CLI)
 *  Version     : 3.0.8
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

require __DIR__ . '/../app/bootstrap.php';

$checks = run_security_audit();
$failed = 0;
foreach ($checks as $c) {
    $tag = strtoupper($c['status']);
    echo "[$tag] {$c['name']}: {$c['detail']}\n";
    if ($c['status'] === 'fail') $failed = 1;
}
exit($failed);