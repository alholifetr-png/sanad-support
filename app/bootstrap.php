<?php
/*
 *  Sanad | سَنَد
 *  --------------------------------------------------------------
 *  File        : bootstrap.php
 *  Description : تحميل النظام
 *  Version     : 2.2.1
 *  Author      : خضر الحليفي — https://alrase.site
 *  Copyright   : © alrase.site — جميع الحقوق محفوظة
 *  ==============================================================
 */
declare(strict_types=1);

foreach ([
    'version',
    'core',
    'views',
    'mail',
    'queue',
    'auth',
    'files',
    'providers',
    'ai',
    'service',
    'LicenseClient',
    'license',
    'updater',
    'dashboard',
    'assistant',
    'extras',
] as $f) {
    require_once __DIR__ . "/$f.php";
}

// حماية المجلدات الداخلية إن كان جذر الموقع هو مجلد المشروع بدلاً من public/ (Apache / LiteSpeed)
foreach (['app', 'config', 'storage', 'examples', 'tests', 'tools'] as $d) {
    $dir = dirname(__DIR__) . "/$d";
    if (is_dir($dir) && !is_file("$dir/.htaccess")) {
        @file_put_contents("$dir/.htaccess", "Require all denied\n");
    }
}
