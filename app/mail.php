<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : mail.php
 *  Description : محرك البريد والإشعارات (Brevo API / SMTP / Mail / Log)
 *  Version     : 3.0.0
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);

/** يدمج إعدادات config.php مع الإعدادات المحفوظة من لوحة التحكم */
function mail_config(): array
{
    $m = config('mail');
    if (setting('mail_driver') !== '') {
        $m['driver']     = setting('mail_driver');
        $m['from']       = setting('mail_from') ?: $m['from'];
        $m['host']       = setting('mail_host');
        $m['port']       = (int)(setting('mail_port') ?: 587);
        $m['encryption'] = setting('mail_encryption') ?: 'starttls';
        $m['username']   = setting('mail_username');
        if (($pw = setting('mail_password')) !== '') {
            $m['password'] = decrypt($pw);
        }
    }
    $m['brevo_key'] = ($bk = setting('mail_brevo_key')) !== ''
        ? decrypt($bk)
        : (string)($m['brevo_key'] ?? (getenv('BREVO_API_KEY') ?: ''));
    return $m;
}

/** يضع الرسالة في الطابور. المحتوى مشفّر لأنه قد يحمل روابط استعادة. */
function send_mail(string $to, string $subject, string $body): void
{
    dispatch('mail', ['enc' => encrypt(json_encode([$to, $subject, $body], JSON_UNESCAPED_UNICODE))]);
}

/** إرسال فوري لتجربة الإعدادات من لوحة التحكم */
function send_test_mail(string $to): void
{
    deliver_mail(
        $to,
        'رسالة اختبار من ' . brand_name(),
        "مرحباً،\n\nهذه رسالة تجريبية من «" . brand_name() . "» للتأكد من عمل إعدادات البريد الإلكتروني بنجاح.\nالوقت (UTC): " . now()
    );
}

/** الإرسال الفعلي (يستدعيه الطابور). يرمي استثناءً عند الفشل ليُعاد المحاولة. */
function deliver_mail(string $to, string $subject, string $body): void
{
    $m    = mail_config();
    $from = (string)$m['from'];
    foreach ([$to, $from] as $addr) {
        if (preg_match('/[\r\n<>]/', $addr) || !filter_var($addr, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('عنوان البريد غير صالح: ' . $addr);
        }
    }

    if ($m['driver'] === 'log') {
        $file = $m['log_file'] ?: __DIR__ . '/../storage/mail.log';
        file_put_contents($file, '[' . now() . "] TO: $to\nSUBJECT: $subject\n$body\n-----\n", FILE_APPEND | LOCK_EX);
        @chmod($file, 0600);
        return;
    }

    $m = brevo_route($m);
    if ($m['driver'] === 'brevo') {
        brevo_send($m, $from, $to, $subject, $body);
        return;
    }

    $enc = fn(string $s) => '=?UTF-8?B?' . base64_encode(str_replace(["\r", "\n"], ' ', $s)) . '?=';
    $headers = [
        'From: ' . $enc(brand_name()) . " <$from>",
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
        'Auto-Submitted: auto-generated',
    ];
    $content = rtrim(chunk_split(base64_encode($body), 76, "\r\n"));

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

/**
 * مفتاح Brevo نوعان: xkeysib- لواجهة API و xsmtpsib- لخادم SMTP.
 * إن وُضع مفتاح SMTP في أي من الحقلين نرسل عبر smtp-relay بدلاً من الفشل.
 */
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

function brevo_send(array $m, string $from, string $to, string $subject, string $body): void
{
    $key = (string)($m['brevo_key'] ?? '');
    if ($key === '') {
        throw new RuntimeException('مفتاح Brevo API غير مضبوط.');
    }
    $payload = json_encode([
        'sender'      => ['name' => brand_name(), 'email' => $from],
        'to'          => [['email' => $to]],
        'subject'     => str_replace(["\r", "\n"], ' ', $subject),
        'textContent' => $body,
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

function app_link(string $query): string
{
    return rtrim((string)config('app_url'), '/') . '/index.php?' . $query;
}

function notify_customer(int $ticketId): void
{
    $u = row('SELECT u.email, u.is_guest, u.active FROM tickets t JOIN users u ON u.id = t.user_id WHERE t.id = ?', [$ticketId]);
    if (!$u || $u['is_guest'] || !$u['active']) return;
    send_mail(
        $u['email'],
        '[' . brand_name() . "] رد جديد على تذكرتك #$ticketId",
        "وصل رد جديد على تذكرتك #$ticketId في " . brand_name() . ".\n\n" . app_link("p=ticket&id=$ticketId")
    );
}

function notify_staff(int $ticketId, string $what): void
{
    if (!rate_limit("notify-staff:$ticketId", 1, 600)) return;
    telegram_notify("[" . brand_name() . "] $what: تذكرة #$ticketId\n" . app_link("p=ticket&id=$ticketId"));
    foreach (rows("SELECT email FROM users WHERE role IN ('agent','admin') AND active = 1") as $u) {
        send_mail(
            $u['email'],
            '[' . brand_name() . "] $what: تذكرة #$ticketId",
            "$what في التذكرة #$ticketId.\n\n" . app_link("p=ticket&id=$ticketId")
        );
    }
}