<?php
/*
 *  Sanad | سَنَد
 *  --------------------------------------------------------------
 *  File        : bootstrap.php
 *  Description : تحميل النظام
 *  Version     : 2.1.0
 *  Author      : خضر الحليفي — https://alrase.site
 *  Copyright   : © alrase.site — جميع الحقوق محفوظة
 *  ==============================================================
 */
declare(strict_types=1);

foreach ([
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
] as $f) {
    require_once __DIR__ . "/$f.php";
}