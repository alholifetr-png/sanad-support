<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : core.php
 *  Description : النواة الأساسية، قاعدة البيانات، الجلسات، والأمان
 *  Version     : 3.0.8
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);

function config(?string $key = null): mixed
{
    static $c;
    if ($c === null) {
        $c = require (getenv('SUPPORT_CONFIG') ?: __DIR__ . '/../config/config.php');
        $c += [
            'app_name'    => 'مركز الدعم | سَنَد',
            'site_name'   => '',
            'site_url'    => '',
            'app_url'     => '',
            'app_key'     => '',
            'db_user'     => null,
            'db_pass'     => null,
            'force_https' => true,
            'queue'       => 'inline',
            'backup_dir'  => null,
            'catalog'     => '',
            'mail'        => [],
            'uploads'     => [],
            'scanner'     => [],
            'privacy'     => [],
            'widget'      => [],
            'mobile'      => [],
            'ai'          => [],
        ];
        $c['mail'] += [
            'driver'     => 'log',
            'from'       => 'support@example.com',
            'log_file'   => null,
            'host'       => '',
            'port'       => 587,
            'encryption' => 'starttls',
            'username'   => '',
            'password'   => '',
            'brevo_key'  => '',
        ];
        $c['uploads'] += [
            'dir'         => null,
            'max_bytes'   => 5 * 1024 * 1024,
            'max_files'   => 3,
            'user_quota'  => 100 * 1024 * 1024,
            'total_quota' => 2 * 1024 * 1024 * 1024,
        ];
        $c['scanner'] += [
            'mode'          => 'builtin',
            'clamav_socket' => '/var/run/clamav/clamd.ctl',
            'clamav_bin'    => '',
            'vt_key'        => '',
            'fail_closed'   => false,
        ];
        $c['privacy'] += [
            'redact_pii'     => true,
            'retention_days' => 0,
        ];
        $c['widget'] += ['origins' => [], 'allow_guests' => false];
        $c['ai'] += [
            'api_key'                => '',
            'model'                  => 'claude-sonnet-4-6',
            'endpoint'               => 'https://api.anthropic.com/v1/messages',
            'max_replies_per_ticket' => 15,
            'daily_calls_limit'      => 2000,
            'per_user_daily_limit'   => 60,
        ];
    }
    return $key === null ? $c : ($c[$key] ?? null);
}

function db(): PDO
{
    static $pdo;
    if (!$pdo) {
        $pdo = new PDO((string)config('db_dsn'), config('db_user'), config('db_pass'), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        if (str_starts_with((string)config('db_dsn'), 'sqlite:')) {
            $pdo->exec('PRAGMA foreign_keys=ON; PRAGMA busy_timeout=5000; PRAGMA journal_mode=WAL');
        }
    }
    return $pdo;
}

function q(string $sql, array $p = []): PDOStatement { $s = db()->prepare($sql); $s->execute($p); return $s; }
function row(string $sql, array $p = []): ?array { return q($sql, $p)->fetch() ?: null; }
function rows(string $sql, array $p = []): array { return q($sql, $p)->fetchAll(); }
function now(): string { return gmdate('Y-m-d H:i:s'); }
function e(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

/** تنسيق آمن لنصوص الرسائل والمقالات (يُهرّب HTML بالكامل قبل التنسيق لمنع XSS) */
function format_body(string $text): string
{
    $blocks = [];
    $text = preg_replace_callback('/```(?:\w+)?\R?([\s\S]*?)```/u', function ($m) use (&$blocks) {
        $idx = count($blocks);
        $blocks[$idx] = '<pre><code>' . e(trim($m[1], "\r\n")) . '</code></pre>';
        return "\x01CODEBLOCK{$idx}\x01";
    }, $text) ?? $text;

    $safe = e($text);
    $safe = preg_replace('/^###\s+(.+)$/mu', '<h4 class="msg-h">$1</h4>', $safe) ?? $safe;
    $safe = preg_replace('/^##\s+(.+)$/mu', '<h3 class="msg-h">$1</h3>', $safe) ?? $safe;
    $safe = preg_replace('/`([^`\n]+)`/u', '<code class="inline-code">$1</code>', $safe) ?? $safe;
    $safe = preg_replace('/\*\*([^*\n]+)\*\*/u', '<strong>$1</strong>', $safe) ?? $safe;
    $safe = preg_replace_callback('#\bhttps?://[^\s<>"\']+#iu', function ($m) {
        $url  = rtrim($m[0], '.,;:!?)');
        $tail = substr($m[0], strlen($url));
        return '<a href="' . $url . '" target="_blank" rel="noopener noreferrer">' . $url . '</a>' . $tail;
    }, $safe) ?? $safe;
    $safe = nl2br($safe);

    foreach ($blocks as $idx => $html) {
        $safe = str_replace("\x01CODEBLOCK{$idx}\x01", $html, $safe);
    }
    return $safe;
}

/* ---------- مدخلات ---------- */
function input(string $k, int $max = 5000, ?array $source = null): string
{
    $src = $source ?? $_POST;
    $v   = $src[$k] ?? '';
    if (!is_string($v)) return '';
    return mb_substr(trim(str_replace("\0", '', $v)), 0, $max);
}

/* ---------- جلسات و CSRF ---------- */
function start_session(): void
{
    ini_set('session.use_strict_mode', '1');
    session_name('SUPPORTSID');
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => (bool)config('force_https'),
        'path'     => '/',
    ]);
    session_start();
    if (isset($_SESSION['seen']) && time() - $_SESSION['seen'] > 3600) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['seen'] = time();
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">'; }
function check_csrf(): void
{
    if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) {
        abort(419, 'انتهت صلاحية النموذج، حدّث الصفحة وحاول مجدداً.');
    }
}

function abort(int $code, string $msg): never
{
    http_response_code($code);
    render('خطأ', '<div class="card error-box">' . e($msg) . '</div>');
    exit;
}

function redirect(string $to): never { header('Location: ' . $to, true, 303); exit; }
function flash(string $m, string $type = 'info'): void { $_SESSION['flash'] = ['msg' => $m, 'type' => $type]; }

/* ---------- تحديد المعدل ---------- */
function client_ip(): string { return $_SERVER['REMOTE_ADDR'] ?? 'cli'; }
function rate_limit(string $bucket, int $max, int $seconds): bool
{
    $k = hash('sha256', $bucket);
    q('DELETE FROM rate_hits WHERE expires_at < ?', [time()]);
    $n = (int)row('SELECT COUNT(*) n FROM rate_hits WHERE bucket = ?', [$k])['n'];
    if ($n >= $max) return false;
    q('INSERT INTO rate_hits (bucket, expires_at) VALUES (?, ?)', [$k, time() + $seconds]);
    return (int)row('SELECT COUNT(*) n FROM rate_hits WHERE bucket = ?', [$k])['n'] <= $max;
}

function audit(string $action, string $detail = '', ?int $userId = null, ?int $tid = null): void
{
    $tenantId = $tid ?? (function_exists('tenant_id') ? tenant_id() : 1);
    q('INSERT INTO audit_log (tenant_id, user_id, action, detail, ip, created_at) VALUES (?,?,?,?,?,?)',
      [$tenantId, $userId ?? ($_SESSION['uid'] ?? null), $action, mb_substr($detail, 0, 1000), client_ip(), now()]);
}

/* ---------- إعدادات محفوظة ---------- */
function setting(string $name): string { return (string)(row('SELECT value FROM settings WHERE name = ?', [$name])['value'] ?? ''); }
function set_setting(string $name, string $value): void
{
    if (row('SELECT name FROM settings WHERE name = ?', [$name])) {
        q('UPDATE settings SET value = ? WHERE name = ?', [$value, $name]);
        return;
    }
    try { q('INSERT INTO settings (name, value) VALUES (?,?)', [$name, $value]); }
    catch (PDOException) { q('UPDATE settings SET value = ? WHERE name = ?', [$value, $name]); }
}

/* ---------- المستخدمون ---------- */
function hash_password(string $p): string
{
    return password_hash($p, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT);
}
function password_problem(string $p): ?string
{
    if (strlen($p) < 10 || strlen($p) > 72) return 'كلمة المرور يجب أن تكون من 10 إلى 72 خانة.';
    if (!preg_match('/\d/', $p) || !preg_match('/\D/', $p)) return 'استخدم أرقاماً مع حروف لزيادة الأمان.';
    return null;
}
function user(): ?array
{
    if (empty($_SESSION['uid'])) return null;
    $u = row('SELECT * FROM users WHERE id = ? AND active = 1 AND tenant_id NOT IN (SELECT id FROM tenants WHERE active = 0)', [$_SESSION['uid']]);
    if (!$u || !$u['verified'] || !hash_equals($_SESSION['pw'] ?? '', hash('sha256', $u['password_hash']))) return null;
    return $u;
}
function login_session(array $u): void
{
    session_regenerate_id(true);
    $_SESSION['uid']       = (int)$u['id'];
    $_SESSION['pw']        = hash('sha256', $u['password_hash']);
    $_SESSION['csrf']      = bin2hex(random_bytes(32));
    $_SESSION['tenant_id'] = max(1, (int)($u['tenant_id'] ?? 1));
    unset($_SESSION['view_tenant_id']);
}
function require_role(string ...$roles): array
{
    $u = user();
    if (!$u) redirect('?p=login');
    if ($roles && !in_array($u['role'], $roles, true)) abort(403, 'غير مسموح لك بالوصول إلى هذه الصفحة.');
    return $u;
}

/* ---------- تشفير + TOTP (المصادقة الثنائية) ---------- */
function app_key_bin(): string
{
    $k   = (string)config('app_key');
    $bin = ctype_xdigit($k) && strlen($k) === 64 ? hex2bin($k) : false;
    return $bin !== false ? $bin : hash('sha256', $k, true);
}
function encrypt(string $plain): string
{
    $iv = random_bytes(12);
    $c  = openssl_encrypt($plain, 'aes-256-gcm', app_key_bin(), OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($iv . $tag . $c);
}
function decrypt(string $data): string
{
    if ($data === '') return '';
    $r = base64_decode($data, true);
    if ($r === false || strlen($r) < 28) return '';
    $out = openssl_decrypt(substr($r, 28), 'aes-256-gcm', app_key_bin(), OPENSSL_RAW_DATA, substr($r, 0, 12), substr($r, 12, 16));
    return $out === false ? '' : $out;
}
const B32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
function totp_secret(): string { $s = ''; for ($i = 0; $i < 32; $i++) $s .= B32[random_int(0, 31)]; return $s; }
function totp_code(string $secret, int $step): string
{
    $bits = '';
    foreach (str_split($secret) as $ch) $bits .= str_pad(decbin((int)strpos(B32, $ch)), 5, '0', STR_PAD_LEFT);
    $key = '';
    foreach (str_split($bits, 8) as $b) if (strlen($b) === 8) $key .= chr(bindec($b));
    $h = hash_hmac('sha1', pack('J', $step), $key, true);
    $o = ord($h[19]) & 0xf;
    return str_pad((string)((unpack('N', substr($h, $o, 4))[1] & 0x7fffffff) % 1000000), 6, '0', STR_PAD_LEFT);
}
function totp_match(string $secret, string $code, int $after = 0): ?int
{
    $t = intdiv(time(), 30);
    foreach ([$t - 1, $t, $t + 1] as $s) if ($s > $after && hash_equals(totp_code($secret, $s), $code)) return $s;
    return null;
}