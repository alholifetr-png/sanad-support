<?php
/*
 *  Sanad | سَنَد
 *  --------------------------------------------------------------
 *  File        : install.php
 *  Description : التثبيت والترقية
 *  Version     : 2.1.0
 *  Author      : خضر الحليفي — https://alrase.site
 *  Copyright   : © alrase.site — جميع الحقوق محفوظة
 *  ==============================================================
 */
// التثبيت أو الترقية:  php install.php admin@example.com
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if (version_compare(PHP_VERSION, '8.1.0', '<')) {
    exit("يتطلب PHP 8.1 أو أحدث (الحالي: " . PHP_VERSION . ").\n");
}
foreach (['pdo', 'curl', 'mbstring', 'openssl', 'sodium', 'fileinfo', 'json'] as $ext) {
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
if (!is_dir(__DIR__ . '/storage')) mkdir(__DIR__ . '/storage', 0750, true);
if (!is_dir(__DIR__ . '/storage/uploads')) mkdir(__DIR__ . '/storage/uploads', 0750, true);

require __DIR__ . '/app/bootstrap.php';
require __DIR__ . '/app/schema.php';
migrate();

if (row('SELECT id FROM users WHERE email = ?', [$email])) {
    exit("تمت ترقية قاعدة البيانات بنجاح. حساب المدير موجود مسبقاً.\n");
}
$password = bin2hex(random_bytes(9));
q(
    "INSERT INTO users (name, email, password_hash, role, verified, created_at) VALUES ('المدير',?,?,'admin',1,?)",
    [$email, hash_password($password), now()]
);
echo "تم التثبيت بنجاح.\nالبريد: $email\nكلمة المرور (تظهر مرة واحدة): $password\n";