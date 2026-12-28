<?php
/*
 *  Sanad | سَنَد
 *  --------------------------------------------------------------
 *  File        : build_release.php
 *  Description : بناء وتوقيع حزمة التحديث والإصدار للرفع على GitHub Releases
 *  Version     : 2.2.0
 *  Author      : خضر الحليفي — https://alrase.site
 *  Copyright   : © alrase.site — جميع الحقوق محفوظة
 *  ==============================================================
 */
// 1) توليد مفاتيح توقيع التحديثات (مرة واحدة):
//      php tools/build_release.php --keygen
// 2) بناء الحزمة وتوقيعها لإصدار GitHub Release:
//      RELEASE_SK=... php tools/build_release.php [output.zip]
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if (in_array('--keygen', $argv, true)) {
    $kp = sodium_crypto_sign_keypair();
    echo "Public Key (ضعه في app/update_config.php):\n" . base64_encode(sodium_crypto_sign_publickey($kp)) . "\n\n";
    echo "Secret Key (احفظه سراً لتوقيع ملفات ZIP فقط):\n" . base64_encode(sodium_crypto_sign_secretkey($kp)) . "\n";
    exit;
}

$root   = dirname(__DIR__);
$licCfg = require $root . '/app/license_config.php';
$updCfg = require $root . '/app/update_config.php';
require_once $root . '/app/version.php';

$out = 'sanad-support-v' . APP_VERSION . '.zip';
$skB64 = (string)getenv('RELEASE_SK');
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--sign-key=')) $skB64 = substr($arg, 11);
    elseif (!str_starts_with($arg, '--')) $out = $arg;
}

$zip = new ZipArchive();
if ($zip->open($out, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    exit("تعذر إنشاء الحزمة: $out\n");
}
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
    if ($f->isDir()) continue;
    $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
    if (preg_match('#^(storage/|tests/|config/config\.php$|tools/build_release\.php$|\.git/)|(\.zip|\.sig)$#', $rel)) {
        continue;
    }
    $zip->addFile($f->getPathname(), "support/$rel");
}
$zip->close();
echo "تم بناء الحزمة: $out\n";

if ($skB64 !== '') {
    $sk = base64_decode(trim($skB64), true);
    if ($sk === false || strlen($sk) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
        exit("تحذير: مفتاح التوقيع RELEASE_SK غير صالح، لم يُنشأ ملف .sig.\n");
    }
    $sig = sodium_crypto_sign_detached((string)file_get_contents($out), $sk);
    file_put_contents($out . '.sig', $sig);
    echo "تم توقيع الحزمة: $out.sig\n";
} else {
    echo "ملاحظة: مرّر RELEASE_SK=... لتوليد ملف التوقيع (.sig) تلقائياً.\n";
}