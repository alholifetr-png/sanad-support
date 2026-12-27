<?php
/*
 *  Sanad | سَنَد
 *  --------------------------------------------------------------
 *  File        : build_release.php
 *  Description : بناء حزمة التسليم للعملاء
 *  Version     : 2.1.0
 *  Author      : خضر الحليفي — https://alrase.site
 *  Copyright   : © alrase.site — جميع الحقوق محفوظة
 *  ==============================================================
 */
// الاستخدام: php tools/build_release.php [PUBLIC_KEY_BASE64] [product] [output.zip]
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$curCfg = require $root . '/app/license_config.php';
$key = trim($argv[1] ?? (string)$curCfg['public_key']);
$raw = base64_decode($key, true);
if ($raw === false || strlen($raw) !== 32) {
    exit("مفتاح Ed25519 العام غير صالح (32 بايت بصيغة base64).\n");
}
$product = $argv[2] ?? (string)$curCfg['product'];
$out     = $argv[3] ?? 'sanad-support-release.zip';

$zip = new ZipArchive();
if ($zip->open($out, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    exit("تعذر إنشاء الحزمة.\n");
}
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
    $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
    if (preg_match('#^(storage/|tests/|config/config\.php$|tools/build_release\.php$|\.git)|\.zip$#', $rel)) continue;
    if ($rel === 'app/license_config.php') {
        $zip->addFromString(
            "support/$rel",
            "<?php\nreturn " . var_export([
                'product'    => strtolower($product),
                'api_url'    => $curCfg['api_url'],
                'public_key' => $key,
            ], true) . ";\n"
        );
    } else {
        $zip->addFile($f->getPathname(), "support/$rel");
    }
}
$zip->close();
echo "تم بناء الحزمة بنجاح: $out\n";