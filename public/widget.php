<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : widget.php
 *  Description : صفحة الودجت المضمّن للمواقع والمتاجر مع دعم تعدد الشركات
 *  Version     : 3.0.8
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
ini_set('display_errors', '0');

$origins = array_values(array_filter(config('widget')['origins'], fn($o) => preg_match('#^https?://[a-z0-9.\-]+(:\d+)?$#i', (string)$o)));
if (!$origins || !license_valid()) {
    http_response_code(503);
    exit;
}
header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'self'; script-src 'self'; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors " . implode(' ', $origins));
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

$tid   = tenant_id();
$bName = brand_name($tid);
$theme = brand('theme', '', $tid);
$slug  = (string)(current_tenant($tid)['slug'] ?? 'default');
?>
<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= e($bName) ?></title>
<link rel="stylesheet" href="assets/widget.css?v=<?= e(APP_VERSION) ?>">
</head>
<body data-theme="<?= e($theme) ?>" data-tenant="<?= e($slug) ?>" data-origins="<?= e(implode(' ', $origins)) ?>" data-guests="<?= config('widget')['allow_guests'] ? '1' : '0' ?>">
<header>
  <div class="w-brand">
    <?= brand_mark_html('w-logo') ?>
    <div>
      <span class="w-title"><?= e($bName) ?></span>
      <small class="w-sub"><?= e(brand('tagline', '', $tid)) ?></small>
    </div>
  </div>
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
<?= ip_copyright_notice(true) ?>
<script src="assets/widget-app.js?v=<?= filemtime(__DIR__ . "/assets/widget-app.js") ?>" defer></script>
</body>
</html>