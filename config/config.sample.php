<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : config.sample.php
 *  Description : نموذج الإعدادات
 *  Version     : 3.0.8
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
// انسخ الملف إلى config.php (install.php يفعل ذلك تلقائياً). لا ترفعه إلى Git.
return [
    'app_name'    => 'مركز الدعم | سَنَد',
    'app_url'     => 'https://support.example.com', // مطلوب: للروابط في البريد وللترخيص
    'app_key'     => 'CHANGE_ME',                   // 64 خانة hex، يولدها install.php
    'db_dsn'      => 'sqlite:' . __DIR__ . '/../storage/support.sqlite',
    // 'db_dsn'   => 'mysql:host=127.0.0.1;dbname=support;charset=utf8mb4',
    'db_user'     => null,
    'db_pass'     => null,
    'force_https' => true,                          // false للتجربة المحلية فقط
    'queue'       => 'inline',                      // 'worker' للأحمال العالية (شغّل worker.php)
    'backup_dir'  => null,                          // مسار اختياري خارج مجلد الويب للنسخ الاحتياطي
    'catalog'     => '',                            // رابط https أو مسار ملف للأسعار والمنتجات
    'mail' => [
        'driver'     => 'log',                      // 'brevo' أو 'smtp' أو 'mail' أو 'log'
        'from'       => 'support@example.com',
        'host'       => '',
        'port'       => 587,
        'encryption' => 'starttls',                 // أو 'tls' (منفذ 465)
        'username'   => '',
        'password'   => getenv('SMTP_PASSWORD') ?: '',
        'brevo_key'  => getenv('BREVO_API_KEY') ?: '',
    ],
    'uploads' => [
        'max_bytes'   => 5 * 1024 * 1024,
        'max_files'   => 3,
        'user_quota'  => 100 * 1024 * 1024,
        'total_quota' => 2 * 1024 * 1024 * 1024,
    ],
    'scanner' => [
        'mode'          => 'builtin',               // 'builtin' | 'clamav' | 'virustotal' | 'clamav_vt' | 'off'
        'clamav_socket' => '/var/run/clamav/clamd.ctl', // أو '127.0.0.1:3310'
        'clamav_bin'    => '',                      // مسار clamscan إن لم يتوفر clamd
        'vt_key'        => getenv('VIRUSTOTAL_API_KEY') ?: '',
        'fail_closed'   => false,                   // true لرفض الرفع إذا تعذر الاتصال بالماسح الخارجي
    ],
    'privacy' => [
        'redact_pii'     => true,                   // تنقيح البيانات الشخصية قبل الإرسال لمزود الذكاء
        'retention_days' => 0,                      // 0 = دون حذف تلقائي؛ أو عدد الأيام لحذف التذاكر المغلقة
    ],
    'widget' => [
        'origins'      => [],                       // مثل ['https://www.example.com']
        'allow_guests' => false,                    // زوار بلا حساب: معرفة وتحويل فقط، بلا إجراءات
    ],
    'mobile' => [
        'relay_url' => 'https://api.alrase.site/push/send', // خدمة إشعارات تطبيق الموظفين
    ],
    'ai' => [
        'api_key'                => getenv('ANTHROPIC_API_KEY') ?: '',
        'model'                  => 'claude-sonnet-4-6',
        'endpoint'               => 'https://api.anthropic.com/v1/messages',
        'max_replies_per_ticket' => 15,
        'daily_calls_limit'      => 2000,           // سقف للتكلفة
        'per_user_daily_limit'   => 60,
    ],
];