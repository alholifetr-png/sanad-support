<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : install.php
 *  Description : أداة التثبيت والترقية الآمنة عبر سطر الأوامر (CLI)
 *  Version     : 3.0.6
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

if (version_compare(PHP_VERSION, '8.1.0', '<')) {
    exit("يتطلب PHP 8.1 أو أحدث (الحالي: " . PHP_VERSION . ").\n");
}
foreach (['pdo', 'curl', 'mbstring', 'openssl', 'sodium', 'fileinfo', 'json', 'zip'] as $ext) {
    if (!extension_loaded($ext)) exit("الإضافة المطلوبة غير مفعّلة في PHP: $ext\n");
}

$email = strtolower($argv[1] ?? '');
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    exit("الاستخدام: php install.php admin@example.com\n");
}

$cfg = getenv('SUPPORT_CONFIG') ?: __DIR__ . '/config/config.php';
if (!is_file($cfg)) {
    $sample = file_get_contents(__DIR__ . '/config/config.sample.php');
    file_put_contents($cfg, str_replace('CHANGE_ME', bin2hex(random_bytes(32)), (string)$sample));
    chmod($cfg, 0640);
    echo "تم إنشاء ملف الإعدادات: $cfg\n";
}
foreach (['storage', 'storage/uploads', 'storage/backups', 'storage/brand', 'storage/quarantine'] as $dir) {
    if (!is_dir(__DIR__ . '/' . $dir)) mkdir(__DIR__ . '/' . $dir, 0750, true);
}

require __DIR__ . '/app/bootstrap.php';
require __DIR__ . '/app/schema.php';
migrate();

if (row('SELECT id FROM users WHERE LOWER(email) = ? AND tenant_id = 1', [$email])) {
    exit("تمت ترقية قاعدة البيانات بنجاح. حساب المدير موجود مسبقاً.\n");
}
$password = bin2hex(random_bytes(9));
$now = now();
q(
    "INSERT INTO users (tenant_id, name, email, password_hash, role, verified, is_super, privacy_accepted_at, created_at) VALUES (1,'المدير',?,?,'admin',1,1,?,?)",
    [$email, hash_password($password), $now, $now]
);
echo "تم التثبيت بنجاح.\nالبريد: $email\nكلمة المرور (تظهر مرة واحدة): $password\n";