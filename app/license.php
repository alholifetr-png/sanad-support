<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : license.php
 *  Description : التحقق من الترخيص
 *  Version     : 3.0.4
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);

/* توكن موقّع يُتحقق منه محلياً في كل طلب، ويُجدد من الخادم يومياً، مع مهلة 7 أيام عند تعذر الوصول. */

const LICENSE_RECHECK = 86400;
const LICENSE_GRACE   = 7 * 86400;

function license_client(): LicenseClient
{
    static $c;
    return $c ??= new LicenseClient(require __DIR__ . '/license_config.php');
}

function license_domain(): string
{
    return LicenseClient::normalizeDomain((string)parse_url((string)config('app_url'), PHP_URL_HOST));
}

function license_payload(string $token): ?array
{
    $p = license_client()->verifyTokenLocally($token);
    if (!$p || !license_client()->domainAllowed($p, license_domain())) {
        return null;
    }
    foreach (['exp', 'expires_at'] as $k) {
        if (empty($p[$k])) continue;
        $at = is_numeric($p[$k]) ? (int)$p[$k] : strtotime((string)$p[$k]);
        if ($at === false || $at < time()) return null;
    }
    return $p;
}

/** يتصل بخادم الترخيص ويحفظ النتيجة */
function license_refresh(string $key): array
{
    $key = trim($key);
    $old = $_SERVER['HTTP_HOST'] ?? null;
    $_SERVER['HTTP_HOST'] = license_domain();
    $r = license_client()->requestServer($key);
    if ($old === null) unset($_SERVER['HTTP_HOST']);
    else $_SERVER['HTTP_HOST'] = $old;

    set_setting('license_checked', (string)time());
    if ($r['ok'] && license_payload($r['token'])) {
        set_setting('license_key', encrypt($key));
        set_setting('license_token', $r['token']);
        set_setting('license_ok_at', (string)time());
        set_setting('license_error', '');
    } else {
        set_setting('license_error', mb_substr((string)($r['error'] ?? 'تعذر التحقق'), 0, 250));
        if (!empty($r['revoke']) && ($key === license_key() || license_key() === '')) {
            set_setting('license_token', '');
        }
    }
    return $r;
}

function license_key(): string
{
    $k = setting('license_key');
    return $k !== '' ? decrypt($k) : '';
}

function license_valid(): bool
{
    if (setting('license_token') === '' && setting('license_key') === '') {
        return false;
    }
    if (isset($_SERVER['HTTP_HOST']) && LicenseClient::normalizeDomain((string)$_SERVER['HTTP_HOST']) !== license_domain()) {
        return false;
    }
    $checked = setting('license_checked');
    $every = setting('license_token') === '' ? 900 : LICENSE_RECHECK;
    if ((int)$checked < time() - $every && setting('license_key') !== ''
        && q("UPDATE settings SET value = ? WHERE name = 'license_checked' AND value = ?", [(string)time(), $checked])->rowCount() === 1) {
        license_refresh(license_key());
    }
    $token = setting('license_token');
    return $token !== '' && (int)setting('license_ok_at') > time() - LICENSE_GRACE && license_payload($token) !== null;
}

/** تفاصيل الترخيص للعرض في لوحة المدير */
function license_info(): array
{
    $token = setting('license_token');
    $payload = $token !== '' ? license_payload($token) : null;
    $cfg = require __DIR__ . '/license_config.php';
    return [
        'valid'       => license_valid(),
        'has_key'     => setting('license_key') !== '',
        'product'     => $cfg['product'] ?? '',
        'domain'      => license_domain(),
        'payload'     => $payload,
        'checked_at'  => (int)setting('license_checked'),
        'ok_at'       => (int)setting('license_ok_at'),
        'last_error'  => setting('license_error'),
        'pub_missing' => empty($cfg['public_key']),
    ];
}