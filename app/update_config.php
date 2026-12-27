<?php
/*
 *  Sanad | سَنَد
 *  --------------------------------------------------------------
 *  File        : update_config.php
 *  Description : إعدادات التحديث عبر GitHub والتوقيع الرقمي
 *  Version     : 2.2.0
 *  Author      : خضر الحليفي — https://alrase.site
 *  Copyright   : © alrase.site — جميع الحقوق محفوظة
 *  ==============================================================
 */
return [
    // مستودع GitHub بصيغة username/repo
    'github_repo' => 'alholifetr-png/sanad-support',
    // المفتاح العام Ed25519 (base64) للتحقق من حزم التحديث (.zip + .sig)
    'public_key'  => 'YjhxkFGkmbOHZJxWf6ICHWkE/xKiCk/B24peSxp9v9E=',
];