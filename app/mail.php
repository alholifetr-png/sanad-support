<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : mail.php
 *  Description : محرك البريد الإلكتروني، القوالب الاحترافية HTML، والإشعارات
 *  Version     : 3.0.8
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);

/** يدمج إعدادات config.php مع الإعدادات المحفوظة للشركة */
function mail_config(?int $tid = null): array
{
    $id = $tid ?? tenant_id();
    $m  = config('mail');
    if (tsetting('mail_driver', $id) !== '') {
        $m['driver']     = tsetting('mail_driver', $id);
        $m['from']       = tsetting('mail_from', $id) ?: $m['from'];
        $m['host']       = tsetting('mail_host', $id);
        // شركة فرعية لا ترث كلمة مرور الخادم العامة (وإلا أُرسلت إلى خادم تختاره هي)
        if ($id > 1) $m['password'] = '';
        $m['port']       = (int)(tsetting('mail_port', $id) ?: 587);
        $m['encryption'] = tsetting('mail_encryption', $id) ?: 'starttls';
        $m['username']   = tsetting('mail_username', $id);
        if (($pw = tsetting('mail_password', $id)) !== '') {
            $m['password'] = decrypt($pw);
        }
    }
    $bk = tsetting('mail_brevo_key', $id);
    $m['brevo_key'] = $bk !== ''
        ? decrypt($bk)
        : (string)($m['brevo_key'] ?? (getenv('BREVO_API_KEY') ?: ''));
    return $m;
}

/** لون الثيم المناسب لرسائل البريد المتجاوبة */
function email_accent_color(?int $tid = null): string
{
    return match (brand('theme', '', $tid)) {
        'royal'   => '#2347c5',
        'indigo'  => '#4f46e5',
        'slate'   => '#334155',
        'amber'   => '#b45309',
        'crimson' => '#9f1239',
        default   => '#0f6e68',
    };
}

/**
 * قالب بريد إلكتروني مؤسسي متجاوب (RTL) متوافق مع Gmail و Outlook و Apple Mail
 */
function email_template(string $title, string $message, array $opts = [], ?int $tid = null): string
{
    $id      = $tid ?? tenant_id();
    $bName   = brand_name($id);
    $siteNm  = brand('site_name', '', $id);
    $siteUrl = brand_site_url($id);
    $hours   = brand('hours', '', $id);
    $accent  = email_accent_color($id);
    $footer  = brand('footer', '', $id) ?: ('© ' . gmdate('Y') . ' ' . ($siteNm !== '' ? $siteNm : $bName) . ' — جميع الحقوق محفوظة.');

    $greetingHtml = !empty($opts['greeting'])
        ? '<p style="margin:0 0 12px;font-size:15px;font-weight:700;color:#132229;">' . e($opts['greeting']) . '</p>'
        : '';

    $badgeHtml = !empty($opts['badge'])
        ? '<div style="display:inline-block;margin:0 0 14px;padding:4px 12px;border-radius:999px;background:#eef6f5;color:' . $accent . ';font-size:12px;font-weight:700;">' . e($opts['badge']) . '</div>'
        : '';

    $bodyHtml = '<p style="margin:0 0 16px;font-size:15px;line-height:1.8;color:#2c3e47;">'
        . nl2br(e(trim($message)))
        . '</p>';

    $metaHtml = '';
    if (!empty($opts['meta']) && is_array($opts['meta'])) {
        $rows = '';
        foreach ($opts['meta'] as $k => $v) {
            $rows .= '<tr>'
                . '<td style="padding:8px 12px;border-bottom:1px solid #e6edf0;font-size:13px;color:#5a6c75;font-weight:700;width:34%;">' . e((string)$k) . '</td>'
                . '<td style="padding:8px 12px;border-bottom:1px solid #e6edf0;font-size:13px;color:#132229;">' . e((string)$v) . '</td>'
                . '</tr>';
        }
        $metaHtml = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:16px 0;background:#f8fafb;border:1px solid #e2eaee;border-radius:10px;border-collapse:collapse;">'
            . $rows . '</table>';
    }

    $btnHtml = '';
    if (!empty($opts['btn_text']) && !empty($opts['btn_url'])) {
        $url = (string)$opts['btn_url'];
        $btnHtml = '<div style="margin:22px 0 16px;text-align:center;">'
            . '<a href="' . e($url) . '" target="_blank" rel="noopener noreferrer" style="display:inline-block;background:' . $accent . ';color:#ffffff;text-decoration:none;font-weight:700;font-size:15px;padding:12px 28px;border-radius:8px;">'
            . e((string)$opts['btn_text'])
            . '</a></div>'
            . '<div style="margin:0 0 16px;padding:10px 12px;background:#f8fafb;border:1px dashed #cfdbe0;border-radius:8px;font-size:12px;color:#5a6c75;word-break:break-all;direction:ltr;text-align:left;">'
            . '<div style="direction:rtl;text-align:right;margin-bottom:4px;font-weight:600;">أو انسخ الرابط التالي في متصفحك:</div>'
            . '<a href="' . e($url) . '" style="color:' . $accent . ';text-decoration:underline;">' . e($url) . '</a>'
            . '</div>';
    }

    $noteHtml = !empty($opts['note'])
        ? '<div style="margin:16px 0 0;padding:12px 14px;background:#fff8eb;border-right:4px solid #d99b26;border-radius:6px;font-size:13px;line-height:1.7;color:#7a4b00;">'
          . e((string)$opts['note']) . '</div>'
        : '';

    $siteLinkHtml = $siteUrl !== ''
        ? ' · <a href="' . e($siteUrl) . '" style="color:' . $accent . ';text-decoration:none;">' . e($siteNm !== '' ? $siteNm : 'الموقع الرئيسي') . '</a>'
        : '';

    return '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . e($title) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#f1f5f7;font-family:Tahoma,Arial,sans-serif;color:#132229;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f1f5f7;padding:24px 12px;">'
        . '<tr><td align="center">'
        . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border:1px solid #dde5ea;border-radius:14px;overflow:hidden;">'
        . '<tr><td style="background:' . $accent . ';padding:20px 24px;color:#ffffff;">'
        . '<div style="font-size:19px;font-weight:800;line-height:1.3;">' . e($bName) . '</div>'
        . ($siteNm !== '' ? '<div style="font-size:12px;opacity:.88;margin-top:3px;">' . e($siteNm) . '</div>' : '')
        . '</td></tr>'
        . '<tr><td style="padding:26px 24px;">'
        . $badgeHtml
        . '<h1 style="margin:0 0 14px;font-size:19px;line-height:1.4;color:#132229;">' . e($title) . '</h1>'
        . $greetingHtml
        . $bodyHtml
        . $metaHtml
        . $btnHtml
        . $noteHtml
        . '</td></tr>'
        . '<tr><td style="background:#f8fafb;padding:16px 24px;border-top:1px solid #e6edf0;font-size:12px;line-height:1.7;color:#5a6c75;text-align:center;">'
        . '<div>' . e($hours) . '</div>'
        . '<div style="margin-top:4px;font-weight:600;color:#2c3e47;">' . e($footer) . $siteLinkHtml . '</div>'
        . '<div style="margin-top:4px;font-size:11px;color:#82949d;">مدعوم بنظام ' . e(APP_PRODUCT) . ' · ' . e(APP_VENDOR) . '</div>'
        . '</td></tr>'
        . '</table>'
        . '</td></tr></table></body></html>';
}

function send_mail(string $to, string $subject, string $body, ?string $html = null, ?int $tid = null): void
{
    $id = $tid ?? tenant_id();
    $payload = $html !== null ? [$to, $subject, $body, $html] : [$to, $subject, $body];
    dispatch('mail', ['enc' => encrypt(json_encode($payload, JSON_UNESCAPED_UNICODE))], $id);
}

function send_mail_now(string $to, string $subject, string $body, ?string $html = null, ?int $tid = null): bool
{
    $id = $tid ?? tenant_id();
    if (queued()) {
        send_mail($to, $subject, $body, $html, $id);
        return true;
    }
    try {
        deliver_mail($to, $subject, $body, $html, $id);
        return true;
    } catch (Throwable $ex) {
        error_log("mail_now ($to): " . $ex->getMessage());
        audit('mail.fail', mb_substr($to . ' — ' . $ex->getMessage(), 0, 500), null, $id);
        return false;
    }
}

function send_test_mail(string $to): void
{
    $id      = tenant_id();
    $bName   = brand_name($id);
    $subject = 'رسالة اختبار احترافية من ' . $bName;
    $text    = "مرحباً،\n\nهذه رسالة تجريبية للتأكد من عمل إعدادات البريد الإلكتروني في «{$bName}» بنجاح.\nالوقت (UTC): " . now();
    $html    = email_template(
        'تم التحقق من إعدادات البريد بنجاح',
        "هذه رسالة تجريبية للتأكد من سلامة الربط البريدي وقالب الإشعارات المخصص لهوية «{$bName}».",
        [
            'greeting' => 'مرحباً،',
            'badge'    => 'اختبار اتصال البريد',
            'meta'     => [
                'مركز الدعم'     => $bName,
                'مزود الإرسال'   => (string)mail_config($id)['driver'],
                'وقت الاختبار'   => now() . ' UTC',
            ],
            'note'     => 'إذا وصلتك هذه الرسالة بالتنسيق الكامل فهذا يعني أن خادم البريد جاهز لإرسال التذاكر ورسائل استعادة الحساب.',
        ],
        $id
    );
    deliver_mail($to, $subject, $text, $html, $id);
}

function deliver_mail(string $to, string $subject, string $body, ?string $html = null, ?int $tid = null): void
{
    $id   = $tid ?? tenant_id();
    $m    = mail_config($id);
    $from = (string)$m['from'];
    foreach ([$to, $from] as $addr) {
        if (preg_match('/[\r\n<>]/', $addr) || !filter_var($addr, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('عنوان البريد غير صالح: ' . $addr);
        }
    }

    if ($html === null || trim($html) === '') {
        $html = email_template($subject, $body, [], $id);
    }

    if ($m['driver'] === 'log') {
        $file = $m['log_file'] ?: __DIR__ . '/../storage/mail.log';
        file_put_contents($file, '[' . now() . "][T:$id] TO: $to\nSUBJECT: $subject\n$body\n-----\n", FILE_APPEND | LOCK_EX);
        @chmod($file, 0600);
        return;
    }

    $m = brevo_route($m);
    if ($m['driver'] === 'brevo') {
        brevo_send($m, $from, $to, $subject, $body, $html, $id);
        return;
    }

    $enc      = fn(string $s) => '=?UTF-8?B?' . base64_encode(str_replace(["\r", "\n"], ' ', $s)) . '?=';
    $boundary = 'sanad_' . bin2hex(random_bytes(12));
    $headers  = [
        'From: ' . $enc(brand_name($id)) . " <$from>",
        "Reply-To: <$from>",
        'MIME-Version: 1.0',
        'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        'Auto-Submitted: auto-generated',
    ];
    $content = "--$boundary\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: base64\r\n\r\n"
        . rtrim(chunk_split(base64_encode($body), 76, "\r\n")) . "\r\n"
        . "--$boundary\r\n"
        . "Content-Type: text/html; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: base64\r\n\r\n"
        . rtrim(chunk_split(base64_encode($html), 76, "\r\n")) . "\r\n"
        . "--$boundary--\r\n";

    if ($m['driver'] === 'mail') {
        if (!mail($to, $enc($subject), $content, implode("\r\n", $headers), '-f' . escapeshellarg($from))) {
            throw new RuntimeException('فشل الإرسال عبر دالة mail()');
        }
    } elseif ($m['driver'] === 'smtp') {
        $domain = substr((string)strrchr($from, '@'), 1);
        array_push(
            $headers,
            "To: <$to>",
            'Subject: ' . $enc($subject),
            'Date: ' . gmdate('r'),
            'Message-ID: <' . bin2hex(random_bytes(16)) . "@$domain>"
        );
        smtp_send($m, $from, $to, implode("\r\n", $headers) . "\r\n\r\n" . $content);
    } else {
        throw new RuntimeException('مشغّل البريد غير معروف: ' . $m['driver']);
    }
}

function brevo_route(array $m): array
{
    $key    = trim((string)($m['brevo_key'] ?? ''));
    $isSmtp = str_starts_with($key, 'xsmtpsib-');
    $relay  = strtolower(trim((string)($m['host'] ?? ''))) === 'smtp-relay.brevo.com';

    if ($m['driver'] === 'brevo' && $isSmtp) {
        if (trim((string)$m['username']) === '') {
            throw new RuntimeException('هذا مفتاح SMTP: أدخل أيضاً SMTP Login (مثل xxxx@smtp-brevo.com) أو ضع مفتاح API يبدأ بـ xkeysib-.');
        }
        return ['driver' => 'smtp', 'host' => 'smtp-relay.brevo.com', 'port' => 587,
                'encryption' => 'starttls', 'password' => $key] + $m;
    }
    if ($m['driver'] === 'smtp' && $relay && $isSmtp && !str_starts_with((string)$m['password'], 'xsmtpsib-')) {
        $m['password'] = $key;
    }
    return $m;
}

function brevo_send(array $m, string $from, string $to, string $subject, string $body, string $html, ?int $tid = null): void
{
    $key = (string)($m['brevo_key'] ?? '');
    if ($key === '') {
        throw new RuntimeException('مفتاح Brevo API غير مضبوط.');
    }
    $bName = brand_name($tid);
    $payload = json_encode([
        'sender'      => ['name' => $bName, 'email' => $from],
        'replyTo'     => ['email' => $from, 'name' => $bName],
        'to'          => [['email' => $to]],
        'subject'     => str_replace(["\r", "\n"], ' ', $subject),
        'textContent' => $body,
        'htmlContent' => $html,
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER     => [
            'accept: application/json',
            'content-type: application/json',
            'api-key: ' . $key,
        ],
    ]);
    $res  = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err  = curl_error($ch);

    if ($code >= 200 && $code < 300) return;
    $j   = is_string($res) ? json_decode($res, true) : null;
    $msg = is_array($j) ? ($j['message'] ?? '') : '';
    $hint = $code === 401
        ? ' — تأكد أن المفتاح من تبويب API Keys (يبدأ بـ xkeysib-) وأنه فعّال، وأن IP الخادم غير محظور في Security ← Authorised IPs.'
        : '';
    throw new RuntimeException('Brevo API: ' . ($msg ?: ($err ?: "HTTP $code")) . $hint);
}

function smtp_send(array $m, string $from, string $to, string $data): void
{
    $implicit = $m['encryption'] === 'tls';
    foreach ([$m['host'], $m['username']] as $v) {
        if (preg_match('/[\s]/', (string)$v)) throw new RuntimeException('SMTP: الخادم أو اسم المستخدم يحتوي مسافات.');
    }
    $sock = @stream_socket_client(($implicit ? 'tls://' : 'tcp://') . $m['host'] . ':' . (int)$m['port'], $errno, $err, 10);
    if (!$sock) throw new RuntimeException("SMTP connect: $err");
    stream_set_timeout($sock, 15);
    $expect = function (string $code) use ($sock): void {
        do {
            $line = fgets($sock, 1024);
            if ($line === false) throw new RuntimeException('SMTP: connection lost');
        } while (isset($line[3]) && $line[3] === '-');
        if (!str_starts_with($line, $code)) throw new RuntimeException('SMTP: ' . trim($line));
    };
    $cmd = function (string $c, string $code) use ($sock, $expect): void {
        fwrite($sock, "$c\r\n");
        $expect($code);
    };
    try {
        $host = parse_url((string)config('app_url'), PHP_URL_HOST) ?: 'localhost';
        $expect('220');
        $cmd("EHLO $host", '250');
        if ($m['encryption'] === 'starttls') {
            $cmd('STARTTLS', '220');
            if (stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                throw new RuntimeException('SMTP: TLS failed');
            }
            $cmd("EHLO $host", '250');
        }
        if ($m['username'] !== '') {
            if ($m['encryption'] === 'none' && !in_array($m['host'], ['127.0.0.1', 'localhost'], true)) {
                throw new RuntimeException('SMTP: refusing auth without TLS');
            }
            $cmd('AUTH LOGIN', '334');
            $cmd(base64_encode((string)$m['username']), '334');
            $cmd(base64_encode((string)$m['password']), '235');
        }
        $cmd("MAIL FROM:<$from>", '250');
        $cmd("RCPT TO:<$to>", '25');
        $cmd('DATA', '354');
        $cmd((preg_replace('/^\./m', '..', $data) ?? $data) . "\r\n.", '250');
        fwrite($sock, "QUIT\r\n");
    } finally {
        fclose($sock);
    }
}

function app_link(string $query, ?int $tid = null): string
{
    return rtrim((string)config('app_url'), '/') . '/index.php?' . $query . tenant_query_suffix($tid);
}

function notify_customer(int $ticketId): void
{
    $row = row(
        'SELECT u.name, u.email, u.is_guest, u.active, t.tenant_id, t.subject, t.status
         FROM tickets t JOIN users u ON u.id = t.user_id WHERE t.id = ?',
        [$ticketId]
    );
    if (!$row || $row['is_guest'] || !$row['active']) return;

    $tid     = max(1, (int)$row['tenant_id']);
    $link    = app_link("p=ticket&id=$ticketId", $tid);
    $status  = STATUS[$row['status']] ?? $row['status'];
    $subject = '[' . brand_name($tid) . "] تحديث على تذكرتك #$ticketId";
    $text    = "مرحباً {$row['name']}،\n\nوصل رد جديد على تذكرتك #$ticketId ({$row['subject']}).\n\nلمتابعة التذكرة والرد:\n$link";
    $html    = email_template(
        "تحديث جديد على التذكرة #$ticketId",
        'وصل رد جديد على تذكرتك من فريق الدعم. يمكنك الاطلاع على التفاصيل والرد مباشرة عبر الزر أدناه.',
        [
            'greeting' => 'مرحباً ' . $row['name'] . '،',
            'badge'    => 'تحديث تذكرة',
            'meta'     => [
                'رقم التذكرة' => "#$ticketId",
                'الموضوع'     => (string)$row['subject'],
                'الحالة'      => (string)$status,
            ],
            'btn_text' => 'عرض التذكرة والرد',
            'btn_url'  => $link,
        ],
        $tid
    );
    send_mail($row['email'], $subject, $text, $html, $tid);
}

function notify_staff(int $ticketId, string $what): void
{
    if (rate_limit("push-staff:$ticketId", 1, 120)) mobile_push_ticket($ticketId, $what);
    if (!rate_limit("notify-staff:$ticketId", 1, 600)) return;
    $t = row('SELECT tenant_id, subject, priority FROM tickets WHERE id = ?', [$ticketId]);
    if (!$t) return;
    $tid  = max(1, (int)$t['tenant_id']);
    $link = app_link("p=ticket&id=$ticketId", $tid);
    telegram_notify("[" . brand_name($tid) . "] $what: تذكرة #$ticketId\n$link", $tid);

    $prioLabel = PRIORITY[$t['priority']] ?? $t['priority'];
    $subjText  = $t['subject'] ?? "#$ticketId";

    $subject = '[' . brand_name($tid) . "] $what: تذكرة #$ticketId";
    $text    = "$what في التذكرة #$ticketId ($subjText).\n\n$link";
    $html    = email_template(
        "$what — تذكرة #$ticketId",
        'يرجى مراجعة التذكرة في لوحة التحكم واتخاذ الإجراء المناسب.',
        [
            'badge'    => 'تنبيه فريق الدعم',
            'meta'     => [
                'رقم التذكرة' => "#$ticketId",
                'الموضوع'     => (string)$subjText,
                'الأولوية'    => (string)$prioLabel,
            ],
            'btn_text' => 'فتح التذكرة في اللوحة',
            'btn_url'  => $link,
        ],
        $tid
    );

    foreach (rows("SELECT email FROM users WHERE tenant_id = ? AND role IN ('agent','admin') AND active = 1", [$tid]) as $u) {
        send_mail($u['email'], $subject, $text, $html, $tid);
    }
}