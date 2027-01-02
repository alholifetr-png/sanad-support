<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : bootstrap.php
 *  Description : نقطة تحميل وحدات النظام وحماية المجلدات الداخلية
 *  Version     : 3.1.1
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);

foreach ([
    'version',
    'core',
    'tenants',
    'privacy',
    'scanner',
    'security',
    'branding',
    'views',
    'mail',
    'queue',
    'auth',
    'users',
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
    'mobile',
    'reports',
] as $f) {
    require_once __DIR__ . "/$f.php";
}

// حماية المجلدات الداخلية إن كان جذر الموقع هو مجلد المشروع بدلاً من public/ (Apache / LiteSpeed)
foreach (['app', 'config', 'storage', 'examples', 'tests', 'tools'] as $d) {
    $dir = dirname(__DIR__) . "/$d";
    if (is_dir($dir) && !is_file("$dir/.htaccess")) {
        @file_put_contents("$dir/.htaccess", "Require all denied\nDeny from all\n");
    }
}