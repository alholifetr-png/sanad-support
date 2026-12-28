<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : update_config.php
 *  Description : إعدادات التحديث عبر GitHub والتوقيع الرقمي
 *  Version     : 3.0.5
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
return [
    // مستودع GitHub بصيغة username/repo
    'github_repo' => 'alholifetr-png/sanad-support',
    // المفتاح العام Ed25519 (base64) للتحقق من حزم التحديث (.zip + .sig)
    'public_key'  => 'YjhxkFGkmbOHZJxWf6ICHWkE/xKiCk/B24peSxp9v9E=',
];