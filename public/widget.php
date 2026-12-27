<?php
/*
 *  Sanad | سَنَد
 *  --------------------------------------------------------------
 *  File        : widget.php
 *  Description : صفحة الودجت
 *  Version     : 2.1.0
 *  Author      : خضر الحليفي — https://alrase.site
 *  Copyright   : © alrase.site — جميع الحقوق محفوظة
 *  ==============================================================
 */
// صفحة الودجت داخل iframe. تعتمد على REST API ولا تستخدم Cookies.
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
ini_set('display_errors', '0');

$origins = array_values(array_filter(config('widget')['origins'], fn($o) => preg_match('#^https?://[a-z0-9.\-]+(:\d+)?$#i', (string)$o)));
if (!$origins || !license_valid()) {
    http_response_code(503);
    exit;
}
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors " . implode(' ', $origins));
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
?>
<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= e(config('app_name')) ?></title>
<link rel="stylesheet" href="assets/widget.css">
</head>
<body data-origins="<?= e(implode(' ', $origins)) ?>" data-guests="<?= config('widget')['allow_guests'] ? '1' : '0' ?>">
<header>
  <span><?= e(config('app_name')) ?></span>
  <div class="w-actions">
    <button type="button" id="newBtn" hidden>محادثة جديدة</button>
    <button type="button" id="listBtn" hidden>تذاكري</button>
  </div>
</header>
<main id="log" aria-live="polite"><p class="note">جارٍ الاتصال…</p></main>
<div id="confirmBox" class="confirm-box" hidden></div>
<form id="form" hidden>
  <input type="text" id="subject" maxlength="190" placeholder="موضوع التذكرة" hidden>
  <textarea id="text" rows="2" maxlength="8000" placeholder="اكتب رسالتك هنا…" required></textarea>
  <div>
    <input type="file" id="file" multiple accept=".png,.jpg,.jpeg,.gif,.webp,.pdf,.txt">
    <button type="submit" id="sendBtn">إرسال</button>
  </div>
</form>
<script src="assets/widget-app.js" defer></script>
</body>
</html>