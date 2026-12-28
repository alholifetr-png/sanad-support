<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : scanner.php
 *  Description : فحص المرفقات من الفيروسات واستخراج محتوى المستندات للذكاء
 *  Version     : 3.0.5
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);

function scanner_config(?int $tid = null): array
{
    $def = config('scanner') ?: [];
    $mode = tsetting('scan_mode', $tid) ?: (string)($def['mode'] ?? 'builtin');
    if (!in_array($mode, ['builtin', 'clamav', 'virustotal', 'clamav_vt', 'off'], true)) {
        $mode = 'builtin';
    }
    $vtEnc = tsetting('scan_vt_key', $tid);
    return [
        'mode'          => $mode,
        'clamav_socket' => tsetting('scan_clamav_socket', $tid) ?: (string)($def['clamav_socket'] ?? '/var/run/clamav/clamd.ctl'),
        'clamav_bin'    => tsetting('scan_clamav_bin', $tid) ?: (string)($def['clamav_bin'] ?? ''),
        'vt_key'        => $vtEnc !== '' ? decrypt($vtEnc) : (string)($def['vt_key'] ?? ''),
        'fail_closed'   => tsetting('scan_fail_closed', $tid) === '1',
    ];
}

/**
 * فحص أمني شامل للملفات المرفوعة:
 * 1) التحقق من Magic Bytes وبنية الملف ومنع ملفات Polyglot و PHP/Script
 * 2) بصمة EICAR القياسية وكائنات PDF الخطرة (/JavaScript, /Launch, /OpenAction)
 * 3) ClamAV (عبر socket clamd INSTREAM أو أداة clamscan)
 * 4) VirusTotal API v3 (فحص بصمة SHA-256)
 *
 * @return array{clean:bool, status:string, reason:string, detail:string}
 */
function scan_uploaded_file(string $tmpPath, string $mime, string $origName): array
{
    $cfg = scanner_config();
    if ($cfg['mode'] === 'off') {
        return ['clean' => true, 'status' => 'skipped', 'reason' => '', 'detail' => 'scanner disabled'];
    }

    $bytes = @file_get_contents($tmpPath, false, null, 0, 5 * 1024 * 1024 + 64);
    if (!is_string($bytes) || $bytes === '') {
        return ['clean' => false, 'status' => 'rejected', 'reason' => 'تعذر قراءة الملف المرفوع.', 'detail' => 'empty/unreadable'];
    }

    // 1. اختبار بصمة EICAR القياسية للفيروسات
    if (str_contains($bytes, 'EICAR-STANDARD-ANTIVIRUS-TEST-FILE')) {
        audit('upload.malware', "EICAR detected in $origName");
        return ['clean' => false, 'status' => 'infected', 'reason' => 'تم رفض الملف: تم رصد توقيع اختبار فيروس (EICAR).', 'detail' => 'EICAR'];
    }

    // 2. التحقق الصارم من التطابق الفعلي للبصمة السحرية (Magic Bytes) + كشف Polyglot
    if ($mime === 'image/png') {
        if (!str_starts_with($bytes, "\x89PNG\r\n\x1a\n") || !@getimagesize($tmpPath)) {
            return ['clean' => false, 'status' => 'rejected', 'reason' => 'ملف PNG غير صالح أو تالف.', 'detail' => 'invalid png'];
        }
    } elseif ($mime === 'image/jpeg') {
        if (!str_starts_with($bytes, "\xFF\xD8\xFF") || !@getimagesize($tmpPath)) {
            return ['clean' => false, 'status' => 'rejected', 'reason' => 'ملف JPEG غير صالح أو تالف.', 'detail' => 'invalid jpeg'];
        }
    } elseif ($mime === 'image/gif') {
        if ((!str_starts_with($bytes, 'GIF87a') && !str_starts_with($bytes, 'GIF89a')) || !@getimagesize($tmpPath)) {
            return ['clean' => false, 'status' => 'rejected', 'reason' => 'ملف GIF غير صالح أو تالف.', 'detail' => 'invalid gif'];
        }
    } elseif ($mime === 'image/webp') {
        if (!str_starts_with($bytes, 'RIFF') || substr($bytes, 8, 4) !== 'WEBP' || !@getimagesize($tmpPath)) {
            return ['clean' => false, 'status' => 'rejected', 'reason' => 'ملف WEBP غير صالح أو تالف.', 'detail' => 'invalid webp'];
        }
    } elseif ($mime === 'application/pdf') {
        if (!str_starts_with(ltrim($bytes), '%PDF-')) {
            return ['clean' => false, 'status' => 'rejected', 'reason' => 'ملف PDF غير صالح.', 'detail' => 'invalid pdf header'];
        }
        // فحص كائنات PDF النشطة والخطرة
        if (preg_match('/\/(JavaScript|JS|Launch|SubmitForm|ImportData|RichMedia|EmbeddedFile)\b/i', $bytes, $m)) {
            audit('upload.malware', "Dangerous PDF object {$m[0]} in $origName");
            return ['clean' => false, 'status' => 'rejected', 'reason' => 'تم رفض ملف PDF لاحتوائه على محتوى نشط أو برمجي غير مسموح (' . $m[1] . ').', 'detail' => 'pdf active object: ' . $m[1]];
        }
    } elseif ($mime === 'text/plain') {
        if (str_contains($bytes, "\0")) {
            return ['clean' => false, 'status' => 'rejected', 'reason' => 'الملف النصي يحتوي بيانات ثنائية غير مسموحة.', 'detail' => 'binary in text'];
        }
    }

    // منع شيفرات PHP/WebShell المحقونة داخل الصور أو المستندات (Polyglot)
    if ($mime !== 'text/plain' && preg_match('/<\?(?:php|=)|\b__HALT_COMPILER\s*\(/i', $bytes)) {
        audit('upload.malware', "PHP polyglot payload in $origName");
        return ['clean' => false, 'status' => 'infected', 'reason' => 'تم رفض الملف لاحتوائه على شيفرة برمجية مدمجة مريبة.', 'detail' => 'php tag inside binary'];
    }
    if (str_starts_with($mime, 'image/') && preg_match('/<script\b|<iframe\b|onload\s*=|onerror\s*=/i', $bytes)) {
        audit('upload.malware', "HTML/JS payload inside image $origName");
        return ['clean' => false, 'status' => 'infected', 'reason' => 'تم رفض الصورة لاحتوائها على وسوم HTML/JS مريبة.', 'detail' => 'script inside image'];
    }

    $details = ['builtin:ok'];

    // 3. فحص ClamAV إن كان مفعلاً
    if (in_array($cfg['mode'], ['clamav', 'clamav_vt'], true)) {
        $clam = scan_with_clamav($tmpPath, $cfg);
        if ($clam['status'] === 'infected') {
            audit('upload.malware', "ClamAV {$clam['detail']} in $origName");
            return ['clean' => false, 'status' => 'infected', 'reason' => 'تم حظر الملف: اكتشف محرك الفحص الفيروسي تهديداً (' . $clam['detail'] . ').', 'detail' => 'clamav:' . $clam['detail']];
        }
        if ($clam['status'] === 'error') {
            if ($cfg['fail_closed']) {
                return ['clean' => false, 'status' => 'error', 'reason' => 'تعذر الاتصال بمحرك فحص الفيروسات حالياً؛ رُفض الرفع احترازياً.', 'detail' => $clam['detail']];
            }
            $details[] = 'clamav:unavailable';
        } else {
            $details[] = 'clamav:ok';
        }
    }

    // 4. فحص VirusTotal SHA-256 إن كان مفعلاً
    if (in_array($cfg['mode'], ['virustotal', 'clamav_vt'], true) && $cfg['vt_key'] !== '') {
        $vt = scan_with_virustotal($tmpPath, $cfg['vt_key']);
        if ($vt['status'] === 'infected') {
            audit('upload.malware', "VirusTotal {$vt['detail']} in $origName");
            return ['clean' => false, 'status' => 'infected', 'reason' => 'تم حظر الملف بناءً على سمعة الفحص السحابي (' . $vt['detail'] . ').', 'detail' => 'vt:' . $vt['detail']];
        }
        if ($vt['status'] === 'error' && $cfg['fail_closed']) {
            return ['clean' => false, 'status' => 'error', 'reason' => 'تعذر إتمام الفحص الأمني السحابي للملف.', 'detail' => $vt['detail']];
        }
        $details[] = $vt['detail'];
    }

    return ['clean' => true, 'status' => 'clean', 'reason' => '', 'detail' => implode(';', $details)];
}

function scan_with_clamav(string $filePath, array $cfg): array
{
    $sockAddr = trim((string)$cfg['clamav_socket']);
    if ($sockAddr !== '') {
        $target = str_contains($sockAddr, ':') ? "tcp://$sockAddr" : "unix://$sockAddr";
        $sock = @stream_socket_client($target, $errno, $errstr, 3);
        if ($sock) {
            try {
                stream_set_timeout($sock, 15);
                fwrite($sock, "zINSTREAM\0");
                $fp = fopen($filePath, 'rb');
                if (!$fp) return ['status' => 'error', 'detail' => 'cannot open tmp'];
                while (!feof($fp)) {
                    $chunk = fread($fp, 8192);
                    if ($chunk === false || $chunk === '') break;
                    fwrite($sock, pack('N', strlen($chunk)) . $chunk);
                }
                fclose($fp);
                fwrite($sock, pack('N', 0));
                $resp = trim((string)fread($sock, 1024));
                if (str_contains($resp, 'FOUND')) {
                    $sig = trim((string)preg_replace('/^stream:\s*|\s*FOUND\0?$/i', '', $resp));
                    return ['status' => 'infected', 'detail' => $sig ?: 'Malware'];
                }
                if (str_contains($resp, 'OK')) {
                    return ['status' => 'clean', 'detail' => 'ok'];
                }
                return ['status' => 'error', 'detail' => $resp ?: 'unexpected clamav response'];
            } finally {
                fclose($sock);
            }
        }
    }

    $bin = trim((string)$cfg['clamav_bin']);
    if ($bin !== '' && is_executable($bin) && function_exists('proc_open')) {
        $proc = @proc_open([$bin, '--no-summary', '--stdout', $filePath], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (is_resource($proc)) {
            $out = (string)stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($proc);
            if ($code === 0) return ['status' => 'clean', 'detail' => 'ok'];
            if ($code === 1) return ['status' => 'infected', 'detail' => trim($out) ?: 'Malware'];
            return ['status' => 'error', 'detail' => "clamscan exit $code"];
        }
    }

    return ['status' => 'error', 'detail' => 'clamav not reachable'];
}

function scan_with_virustotal(string $filePath, string $apiKey): array
{
    $sha = hash_file('sha256', $filePath);
    if (!$sha) return ['status' => 'error', 'detail' => 'hash failed'];

    $ch = curl_init('https://www.virustotal.com/api/v3/files/' . $sha);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER     => ['x-apikey: ' . $apiKey, 'accept: application/json'],
    ]);
    $res  = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($code === 404) return ['status' => 'clean', 'detail' => 'vt:unknown_hash'];
    if ($code !== 200 || !is_string($res)) return ['status' => 'error', 'detail' => "vt:http_$code"];

    $j = json_decode($res, true);
    $stats = $j['data']['attributes']['last_analysis_stats'] ?? [];
    $mal = (int)($stats['malicious'] ?? 0);
    $sus = (int)($stats['suspicious'] ?? 0);
    if ($mal > 0 || $sus > 1) {
        return ['status' => 'infected', 'detail' => "malicious=$mal,suspicious=$sus"];
    }
    return ['status' => 'clean', 'detail' => 'vt:clean'];
}

/**
 * استخراج المحتوى النصي من المرفقات (.txt و .pdf) ليتمكن المساعد الذكي من تحليله
 */
function extract_attachment_text(string $path, string $mime): string
{
    if (!is_file($path)) return '';

    if ($mime === 'text/plain') {
        $raw = (string)@file_get_contents($path, false, null, 0, 65536);
        $raw = mb_scrub($raw, 'UTF-8');
        $raw = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $raw) ?? $raw;
        return mb_substr(trim($raw), 0, 6000);
    }

    if ($mime === 'application/pdf') {
        $text = extract_pdf_with_pdftotext($path);
        if ($text === '') {
            $text = extract_pdf_pure_php($path);
        }
        $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\R{3,}/u', "\n\n", $text) ?? $text;
        return mb_substr(trim($text), 0, 6000);
    }

    return '';
}

function extract_pdf_with_pdftotext(string $path): string
{
    if (!function_exists('proc_open')) return '';
    foreach (['/usr/bin/pdftotext', '/usr/local/bin/pdftotext', 'pdftotext'] as $bin) {
        if ($bin !== 'pdftotext' && !is_executable($bin)) continue;
        $proc = @proc_open(
            [$bin, '-enc', 'UTF-8', '-nopgbrk', $path, '-'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($proc)) continue;
        stream_set_timeout($pipes[1], 10);
        $out = (string)stream_get_contents($pipes[1], 65536);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code === 0 && trim($out) !== '') {
            return mb_scrub($out, 'UTF-8');
        }
    }
    return '';
}

/** مستخرج نصوص PDF بـ PHP خالص يدعم الجداول المضغوطة FlateDecode */
function extract_pdf_pure_php(string $path): string
{
    $raw = @file_get_contents($path, false, null, 0, 5 * 1024 * 1024);
    if (!is_string($raw) || $raw === '') return '';

    $chunks = [];
    if (preg_match_all('/stream\r?\n(.*?)\r?\n?endstream/s', $raw, $streams)) {
        foreach ($streams[1] as $st) {
            $decoded = $st;
            if (strlen($st) > 2 && ($st[0] === "\x78" || str_contains(substr($raw, max(0, strpos($raw, $st) - 120), 120), 'FlateDecode'))) {
                $u = @gzuncompress($st);
                if ($u === false) $u = @gzinflate($st);
                if (is_string($u)) $decoded = $u;
            }
            if (!str_contains($decoded, 'BT') || !str_contains($decoded, 'Tj') && !str_contains($decoded, 'TJ')) {
                continue;
            }
            if (preg_match_all('/BT(.*?)ET/s', $decoded, $btBlocks)) {
                foreach ($btBlocks[1] as $bt) {
                    if (preg_match_all('/\(((?:\\\\.|[^\\\\()])*)\)\s*(?:Tj|\'|")|\[(.*?)\]\s*TJ/s', $bt, $ops, PREG_SET_ORDER)) {
                        $line = '';
                        foreach ($ops as $op) {
                            if (!empty($op[1])) {
                                $line .= decode_pdf_string($op[1]);
                            } elseif (!empty($op[2]) && preg_match_all('/\(((?:\\\\.|[^\\\\()])*)\)/s', $op[2], $parts)) {
                                foreach ($parts[1] as $p) $line .= decode_pdf_string($p);
                            }
                        }
                        if (trim($line) !== '') $chunks[] = trim($line);
                    }
                }
            }
            if (count($chunks) > 400) break;
        }
    }
    return mb_scrub(implode("\n", $chunks), 'UTF-8');
}

function decode_pdf_string(string $s): string
{
    $s = preg_replace_callback('/\\\\([0-7]{1,3})/', fn($m) => chr(octdec($m[1])), $s) ?? $s;
    $s = strtr($s, ['\\n' => "\n", '\\r' => "\r", '\\t' => "\t", '\\(' => '(', '\\)' => ')', '\\\\' => '\\']);
    if (str_starts_with($s, "\xFE\xFF")) {
        $conv = @mb_convert_encoding(substr($s, 2), 'UTF-8', 'UTF-16BE');
        return is_string($conv) ? $conv : '';
    }
    return $s;
}