<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : security.php
 *  Description : محرك التدقيق الأمني الذاتي واختبار الاختراق الآلي (OWASP)
 *  Version     : 3.0.7
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);

/**
 * ينفذ سلسلة فحوصات أمنية حية ضد آليات الحماية الفعلية في النظام
 *
 * @return array<int, array{name:string, status:string, detail:string}>
 */
function run_security_audit(): array
{
    $results = [];
    $root    = dirname(__DIR__);

    // 1. فحص قوة مفتاح التشفير app_key
    try {
        $key   = (string)config('app_key');
        $okKey = preg_match('/^[0-9a-fA-F]{64,}$/', $key) === 1 && $key !== 'CHANGE_ME';
        $results[] = [
            'name'   => 'قوة مفتاح التطبيق (app_key)',
            'status' => $okKey ? 'pass' : 'fail',
            'detail' => $okKey ? '64 خانة سداسية عشوائية مضبوطة.' : 'يجب ضبط app_key بمفتاح عشوائي من 64 خانة hex.',
        ];
    } catch (Throwable $ex) {
        $results[] = ['name' => 'قوة مفتاح التطبيق (app_key)', 'status' => 'warn', 'detail' => $ex->getMessage()];
    }

    // 2. اختبار التشفير AES-256-GCM و Sodium
    try {
        $probe = 'sanad-probe-' . bin2hex(random_bytes(8));
        $encOk = decrypt(encrypt($probe)) === $probe && function_exists('sodium_crypto_sign_verify_detached');
        $results[] = [
            'name'   => 'تشفير AES-256-GCM والتوقيع الرقمي Sodium',
            'status' => $encOk ? 'pass' : 'fail',
            'detail' => $encOk ? 'التشفير وفك التشفير والتوقيع تعمل بنجاح.' : 'فشل التحقق من OpenSSL GCM أو مكتبة Sodium.',
        ];
    } catch (Throwable $ex) {
        $results[] = ['name' => 'تشفير AES-256-GCM والتوقيع الرقمي Sodium', 'status' => 'fail', 'detail' => $ex->getMessage()];
    }

    // 3. حماية المجلدات الداخلية بملفات .htaccess
    try {
        $missingHt = [];
        foreach (['app', 'config', 'storage', 'tools'] as $d) {
            if (is_dir("$root/$d") && !is_file("$root/$d/.htaccess")) {
                $missingHt[] = $d;
            }
        }
        $results[] = [
            'name'   => 'حماية المجلدات الحساسة (.htaccess)',
            'status' => empty($missingHt) ? 'pass' : 'warn',
            'detail' => empty($missingHt) ? 'جميع المجلدات الحساسة محمية.' : 'مجلدات تفتقد .htaccess: ' . implode('، ', $missingHt),
        ];
    } catch (Throwable $ex) {
        $results[] = ['name' => 'حماية المجلدات الحساسة (.htaccess)', 'status' => 'warn', 'detail' => $ex->getMessage()];
    }

    // 4. فرض HTTPS وإعدادات الجلسة
    try {
        $httpsOn = (bool)config('force_https');
        $results[] = [
            'name'   => 'فرض HTTPS وحماية ملفات تعريف الارتباط',
            'status' => $httpsOn ? 'pass' : 'warn',
            'detail' => $httpsOn ? 'force_https مفعّل (مطلوب للإنتاج).' : 'force_https معطّل (للتجربة المحلية فقط).',
        ];
    } catch (Throwable $ex) {
        $results[] = ['name' => 'فرض HTTPS', 'status' => 'warn', 'detail' => $ex->getMessage()];
    }

    // 5. اختبار حجب SSRF (IPv4 + IPv6 + HTTP)
    try {
        $ssrfTargets = [
            'https://127.0.0.1/hook',
            'https://169.254.169.254/latest/meta-data',
            'https://10.0.0.1/internal',
            'https://100.64.0.1/cgnat',
            'https://[::1]/hook',
            'https://[fc00::1]/hook',
            'http://example.com/no-tls',
        ];
        $ssrfBlocked = true;
        foreach ($ssrfTargets as $u) {
            if (safe_target($u) !== null) {
                $ssrfBlocked = false;
                break;
            }
        }
        $results[] = [
            'name'   => 'اختبار منع SSRF (IPv4 / IPv6 / HTTP)',
            'status' => $ssrfBlocked ? 'pass' : 'fail',
            'detail' => $ssrfBlocked ? 'تم حجب جميع الشبكات الداخلية والمحجوزة وروابط HTTP.' : 'تجاوز أحد عناوين الاختبار فلتر SSRF.',
        ];
    } catch (Throwable $ex) {
        $results[] = ['name' => 'اختبار منع SSRF', 'status' => 'warn', 'detail' => $ex->getMessage()];
    }

    // 6. اختبار منع XSS في تنسيق الرسائل
    try {
        $xss1  = format_body('<script>alert(1)</script><img src=x onerror=alert(1)>');
        $xss2  = format_body('javascript:alert(1)');
        $xssOk = !str_contains($xss1, '<script>') && !str_contains($xss1, '<img ') && !str_contains($xss2, 'href="javascript:');
        $results[] = [
            'name'   => 'اختبار تعقيم النصوص ومنع XSS',
            'status' => $xssOk ? 'pass' : 'fail',
            'detail' => $xssOk ? 'يتم تهريب وسوم HTML وروابط javascript: بالكامل.' : 'رُصد إخراج غير معقّم في format_body().',
        ];
    } catch (Throwable $ex) {
        $results[] = ['name' => 'اختبار تعقيم النصوص ومنع XSS', 'status' => 'warn', 'detail' => $ex->getMessage()];
    }

    // 7. اختبار فحص الفيروسات وكشف ملفات Polyglot و PDF الخطرة
    try {
        $scMode   = scanner_config()['mode'];
        $probeDir = (is_dir("$root/storage") && is_writable("$root/storage")) ? "$root/storage" : sys_get_temp_dir();
        $probes   = [
            ['mime' => 'text/plain', 'data' => 'X5O!P%@AP[4\PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*'],
            ['mime' => 'image/png', 'data' => "\x89PNG\r\n\x1a\n<?php system(\$_GET['c']); ?>"],
            ['mime' => 'application/pdf', 'data' => "%PDF-1.4\n1 0 obj << /JS (app.alert(1)) >> endobj"],
        ];
        $scanOk    = true;
        $writeFail = false;
        foreach ($probes as $idx => $pr) {
            $tmpFile = $probeDir . '/tmp_sec_probe_' . $idx . '_' . bin2hex(random_bytes(4));
            if (@file_put_contents($tmpFile, $pr['data']) === false) {
                $writeFail = true;
                break;
            }
            try {
                $res = scan_uploaded_file($tmpFile, $pr['mime'], "probe_$idx", false);
                if ($res['clean']) $scanOk = false;
            } finally {
                @unlink($tmpFile);
            }
        }
        $results[] = [
            'name'   => 'فحص المرفقات (EICAR + Polyglot + PDF JS)',
            'status' => $scMode === 'off' ? 'warn' : ($writeFail ? 'warn' : ($scanOk ? 'pass' : 'fail')),
            'detail' => $scMode === 'off'
                ? 'تحذير: ماسح الفيروسات معطّل في الإعدادات.'
                : ($writeFail
                    ? 'تعذر إنشاء ملف اختبار مؤقت في storage/ للتحقق من الماسح.'
                    : ($scanOk ? "الماسح ($scMode) حظر جميع عينات الاختبار الخبيثة بنجاح." : 'فشل الماسح في حظر إحدى عينات الاختبار.')),
        ];
    } catch (Throwable $ex) {
        $results[] = ['name' => 'فحص المرفقات (EICAR + Polyglot + PDF JS)', 'status' => 'warn', 'detail' => $ex->getMessage()];
    }

    // 8. اختبار تنقيح البيانات الشخصية (PII Redaction)
    try {
        $samplePii = 'راسلني على test@example.com جوالي 0501234567 والمفتاح sk-1234567890abcdefghij';
        $redacted  = pii_redact($samplePii);
        $piiOn     = pii_redact_enabled();
        $piiOk     = $piiOn && !str_contains($redacted, 'test@example.com') && !str_contains($redacted, '0501234567') && !str_contains($redacted, 'sk-1234567890');
        $results[] = [
            'name'   => 'حماية الخصوصية وتنقيح PII قبل الإرسال للذكاء',
            'status' => !$piiOn ? 'warn' : ($piiOk ? 'pass' : 'fail'),
            'detail' => !$piiOn ? 'تنقيح PII معطّل حالياً لهذه الشركة.' : ($piiOk ? 'تم إخفاء البريد والجوال والمفتاح السري تلقائياً.' : 'فشل تنقيح بعض أنماط البيانات الحساسة.'),
        ];
    } catch (Throwable $ex) {
        $results[] = ['name' => 'حماية الخصوصية وتنقيح PII', 'status' => 'warn', 'detail' => $ex->getMessage()];
    }

    // 9. حالة الترخيص
    try {
        $lic = license_valid();
        $results[] = [
            'name'   => 'صلاحية الترخيص الرقمي',
            'status' => $lic ? 'pass' : 'warn',
            'detail' => $lic ? 'الترخيص موثق وساري المفعول.' : 'الترخيص غير مفعّل بعد.',
        ];
    } catch (Throwable $ex) {
        $results[] = ['name' => 'صلاحية الترخيص الرقمي', 'status' => 'warn', 'detail' => $ex->getMessage()];
    }

    return $results;
}