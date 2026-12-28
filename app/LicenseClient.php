<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : LicenseClient.php
 *  Description : عميل الترخيص
 *  Version     : 3.0.5
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);

/**
 * عميل ترخيص قياسي يمكن دمجه في أي سكربت PHP 8.1+ للربط مع خادم alrase.site
 */
final class LicenseClient
{
    private string $product;
    private string $apiUrl;
    private string $pubKey;

    public function __construct(array $cfg)
    {
        $this->product = strtolower(trim((string)($cfg['product'] ?? '')));
        $this->apiUrl  = (string)($cfg['api_url'] ?? 'https://api.alrase.site/license/verify');
        $this->pubKey  = trim((string)($cfg['public_key'] ?? ''));
    }

    public static function normalizeDomain(string $host): string
    {
        $host = strtolower(trim($host));
        if (str_contains($host, '://')) {
            $host = (string)(parse_url($host, PHP_URL_HOST) ?: '');
        }
        $host = rtrim((string)preg_replace('/:\d+$/', '', $host), '.');
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    public function currentDomain(): string
    {
        return self::normalizeDomain((string)($_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? '')));
    }

    public function verifyTokenLocally(string $token): ?array
    {
        if (!function_exists('sodium_crypto_sign_verify_detached') || substr_count($token, '.') !== 1) {
            return null;
        }
        $pub = base64_decode($this->pubKey, true);
        if ($pub === false || strlen($pub) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return null;
        }
        [$payloadB64, $sigB64] = explode('.', $token, 2);
        $b64d = static function (string $s): ?string {
            $pad = (4 - (strlen($s) % 4)) % 4;
            $d = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', $pad), true);
            return $d === false ? null : $d;
        };
        $sig = $b64d($sigB64);
        $raw = $b64d($payloadB64);
        if ($sig === null || $raw === null || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return null;
        }
        if (!sodium_crypto_sign_verify_detached($sig, $payloadB64, $pub)) {
            return null;
        }
        $p = json_decode($raw, true);
        if (!is_array($p) || ($p['product'] ?? '') !== $this->product) {
            return null;
        }
        return $p;
    }

    public function domainAllowed(array $payload, string $curDomain): bool
    {
        $cur = self::normalizeDomain($curDomain);
        if ($cur === '') {
            return false;
        }
        if (hash_equals(self::normalizeDomain((string)($payload['domain'] ?? '')), $cur)) {
            return true;
        }
        if (!empty($payload['allow_subdomains']) && !empty($payload['registered_domain'])) {
            $reg = self::normalizeDomain((string)$payload['registered_domain']);
            return $reg !== '' && substr_count($reg, '.') >= 1 && (hash_equals($reg, $cur) || str_ends_with($cur, '.' . $reg));
        }
        return false;
    }

    public function requestServer(string $licenseKey, int $timeout = 8): array
    {
        if (!function_exists('curl_init')) {
            return ['ok' => false, 'error' => 'cURL required'];
        }
        $domain = $this->currentDomain();
        $ch = curl_init($this->apiUrl);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode([
                'product'     => $this->product,
                'license_key' => trim($licenseKey),
                'domain'      => $domain,
                'server_ip'   => (string)($_SERVER['SERVER_ADDR'] ?? ''),
            ]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json'],
        ]);
        $res = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        $j = is_string($res) ? json_decode($res, true) : null;
        if (!is_array($j) || empty($j['ok']) || empty($j['token'])) {
            return ['ok' => false, 'revoke' => !empty($j['revoke']) || in_array($code, [401, 403, 404, 422], true), 'error' => $j['error'] ?? ($err ?: "HTTP {$code}")];
        }
        $payload = $this->verifyTokenLocally((string)$j['token']);
        if (!$payload || !$this->domainAllowed($payload, $domain)) {
            return ['ok' => false, 'revoke' => true, 'error' => 'Invalid signed license token'];
        }
        return ['ok' => true, 'token' => (string)$j['token'], 'payload' => $payload];
    }
}