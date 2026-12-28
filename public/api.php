<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : api.php
 *  Description : واجهة REST API مع عزل الشركات وفحص المرفقات والخصوصية
 *  Version     : 3.0.7
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function out(int $code, array $data): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
set_exception_handler(function (Throwable $ex) { error_log((string)$ex); out(500, ['error' => 'server error']); });
if (config('force_https') && (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off')) out(403, ['error' => 'https required']);
register_shutdown_function('flush_inline');

function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function b64u_decode(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/')); }

function read_signed(string $token, string $key): ?array
{
    $parts = explode('.', $token);
    if (count($parts) !== 2 || $key === '' || !hash_equals(hash_hmac('sha256', $parts[0], $key), $parts[1])) return null;
    $p = json_decode(b64u_decode($parts[0]), true);
    return is_array($p) && is_int($p['exp'] ?? null) && $p['exp'] >= time() ? $p : null;
}
function fingerprint(array $u): string { return substr(hash('sha256', $u['password_hash']), 0, 16); }
function session_key(): string { return hash_hmac('sha256', 'widget-session', (string)config('app_key')); }

$route  = is_string($_GET['r'] ?? null) ? $_GET['r'] : '';
$id     = (int)($_GET['id'] ?? 0);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$isJson = str_starts_with((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json');
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 20 * 1024 * 1024) out(413, ['error' => 'too large']);
$in  = $isJson ? (json_decode((string)file_get_contents('php://input', false, null, 0, 100000), true) ?: []) : $_POST;
$str = fn(string $k, int $max, ?array $from = null): string => is_string(($from ?? $in)[$k] ?? null) ? mb_substr(trim(str_replace("\0", '', ($from ?? $in)[$k])), 0, $max) : '';

if (!license_valid()) out(503, ['error' => 'service unavailable']);

if ($route === 'session' && $method === 'POST') {
    if (!config('widget')['origins']) out(403, ['error' => 'widget disabled']);
    if (!rate_limit('wsession:' . client_ip(), 30, 900)) out(429, ['error' => 'too many requests']);

    $tSlug = strtolower(preg_replace('/[^a-z0-9_-]/i', '', $str('tenant', 40) ?: (string)($_GET['t'] ?? '')) ?? '');
    $tRow  = $tSlug !== '' ? row('SELECT id FROM tenants WHERE slug = ? AND active = 1', [$tSlug]) : null;
    $tid   = $tRow ? (int)$tRow['id'] : 1;
    set_tenant_context($tid);

    $identity = $str('identity', 2000);
    if ($identity !== '') {
        $secret = tsetting('widget_secret', $tid);
        $p = read_signed($identity, $secret ? decrypt($secret) : '');
        if (!$p || $p['exp'] > time() + 3600) out(401, ['error' => 'invalid identity']);
        $u = trusted_customer((string)($p['email'] ?? ''), (string)($p['name'] ?? ''), $tid);
        if (!$u) out(403, ['error' => 'account not allowed']);
    } else {
        if (!config('widget')['allow_guests']) out(401, ['error' => 'identity required']);
        if (!rate_limit('guest:' . client_ip(), 5, 3600)) out(429, ['error' => 'too many requests']);
        $email = 'guest-' . bin2hex(random_bytes(12)) . '@guest.invalid';
        $now   = now();
        q("INSERT INTO users (tenant_id, name, email, password_hash, role, verified, is_guest, privacy_accepted_at, created_at) VALUES (?,?,?,'!','customer',1,1,?,?)", [$tid, $str('name', 100) ?: 'زائر', $email, $now, $now]);
        $u = row('SELECT * FROM users WHERE tenant_id = ? AND email = ?', [$tid, $email]);
    }
    $ttl = $u['is_guest'] ? 86400 : 7200;
    $p   = b64u(json_encode(['u' => (int)$u['id'], 'tid' => $tid, 'h' => fingerprint($u), 'exp' => time() + $ttl]));
    out(200, ['token' => "$p." . hash_hmac('sha256', $p, session_key()), 'expires_in' => $ttl, 'is_guest' => (bool)$u['is_guest']]);
}

$auth   = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
$token  = preg_match('/^Bearer\s+(\S+)$/i', $auth, $m) ? $m[1] : (string)($_SERVER['HTTP_X_API_KEY'] ?? '');
$server = false;
$me     = null;
$key    = null;
$tid    = 1;

if (str_starts_with($token, 'sk_')) {
    $key = row('SELECT id, tenant_id FROM api_keys WHERE hash = ? AND active = 1 AND tenant_id NOT IN (SELECT id FROM tenants WHERE active = 0)', [hash('sha256', $token)]);
    if ($key) {
        $server = true;
        $tid    = max(1, (int)($key['tenant_id'] ?? 1));
    }
} elseif ($p = read_signed($token, session_key())) {
    $me = row("SELECT * FROM users WHERE id = ? AND active = 1 AND role = 'customer' AND tenant_id NOT IN (SELECT id FROM tenants WHERE active = 0)", [(int)$p['u']]);
    if ($me && !hash_equals(fingerprint($me), (string)($p['h'] ?? ''))) $me = null;
    if ($me) {
        $tid = max(1, (int)($me['tenant_id'] ?? 1));
        if (isset($p['tid']) && (int)$p['tid'] !== $tid) $me = null;
    }
}
if (!$server && !$me) {
    if (!rate_limit('api-fail:' . client_ip(), 30, 900)) out(429, ['error' => 'too many requests']);
    out(401, ['error' => 'unauthorized']);
}
set_tenant_context($tid);

$who = $server ? 'key:' . $key['id'] : 'user:' . $me['id'];
if (!rate_limit("api:$who", $server ? 600 : 240, 300)) out(429, ['error' => 'too many requests']);

function load_ticket(int $id, ?array $me, int $tid): array
{
    $t = row("SELECT t.* FROM tickets t JOIN users u ON u.id = t.user_id WHERE t.id = ? AND t.tenant_id = ? AND u.role = 'customer'", [$id, $tid]);
    if (!$t || ($me && (int)$t['user_id'] !== (int)$me['id'])) out(404, ['error' => 'not found']);
    return $t;
}

function ticket_json(int $id): array
{
    $t     = row('SELECT id, subject, status, priority, ai_opt_out, created_at, updated_at FROM tickets WHERE id = ?', [$id]);
    $files = ticket_files($id);
    $t['ai_opt_out'] = !empty($t['ai_opt_out']);
    $t['messages'] = array_map(
        fn($m) => [
            'id'          => (int)$m['id'],
            'from'        => $m['kind'],
            'body'        => $m['body'],
            'created_at'  => $m['created_at'],
            'attachments' => array_map(fn($a) => ['id' => (int)$a['id'], 'name' => $a['name'], 'size' => (int)$a['size'], 'scan_status' => $a['scan_status'] ?? 'clean'], $files[(int)$m['id']] ?? []),
        ],
        rows("SELECT * FROM messages WHERE ticket_id = ? AND kind <> 'note' ORDER BY id", [$id])
    );
    $t['confirmations'] = $t['status'] === 'closed' ? [] : array_map(
        fn($c) => [
            'id'          => (int)$c['id'],
            'description' => $c['description'],
            'args'        => json_decode($c['args'], true) ?: new stdClass(),
            'created_at'  => $c['created_at'],
        ],
        rows("SELECT c.id, c.args, c.created_at, a.description FROM confirmations c JOIN actions a ON a.id = c.action_id WHERE c.ticket_id = ? AND c.status = 'pending' ORDER BY c.id", [$id])
    );
    $t['pending'] = answer_pending($id);
    return $t;
}

function guard_messages(?array $me, string $who): void
{
    if (!$me) return;
    if (!rate_limit("msg:$who", 20, 600) || ($me['is_guest'] && !rate_limit('guest-msg:' . client_ip(), 30, 86400))) {
        out(429, ['error' => 'too many messages']);
    }
}
function uploads_or_fail(int $userId): array { [$f, $e] = read_uploads($userId); if ($e) out(422, ['error' => $e]); return $f; }

if ($route === 'tickets' && $method === 'GET') {
    $uid = $me ? (int)$me['id'] : (int)(row("SELECT id FROM users WHERE tenant_id = ? AND LOWER(email) = ? AND role = 'customer'", [$tid, mb_strtolower($str('email', 190, $_GET))])['id'] ?? 0);
    out(200, ['tickets' => rows('SELECT id, subject, status, priority, updated_at FROM tickets WHERE tenant_id = ? AND user_id = ? ORDER BY id DESC LIMIT 50', [$tid, $uid])]);
}
if ($route === 'tickets' && $method === 'POST') {
    $subject = $str('subject', 190);
    $body    = $str('body', 8000);
    if ($subject === '' || $body === '') out(422, ['error' => 'subject and body required']);
    $u = $me;
    if ($server) {
        $c = is_array($in['customer'] ?? null) ? $in['customer'] : [];
        $u = trusted_customer($str('email', 190, $c), $str('name', 100, $c), $tid);
        if (!$u) out(422, ['error' => 'invalid customer']);
    }
    if (!rate_limit('ticket:' . $u['id'], $server ? 30 : 10, 3600)) out(429, ['error' => 'too many tickets']);
    guard_messages($me, $who);
    $optOut = !empty($in['ai_opt_out']);
    $newTid = create_ticket((int)$u['id'], $subject, $body, uploads_or_fail((int)$u['id']), 0, 'normal', $str('product', 100), $optOut, $tid);
    out(201, ticket_json($newTid));
}
if ($route === 'ticket' && $method === 'GET') {
    load_ticket($id, $me, $tid);
    out(200, ticket_json($id));
}
if ($route === 'reply' && $method === 'POST') {
    $t    = load_ticket($id, $me, $tid);
    $body = $str('body', 8000);
    if ($body === '') out(422, ['error' => 'body required']);
    if ($t['status'] === 'closed') out(409, ['error' => 'ticket closed']);
    guard_messages($me, $who);
    customer_reply($t, (int)$t['user_id'], $body, uploads_or_fail((int)$t['user_id']));
    out(200, ticket_json($id));
}
if ($route === 'confirm' && $method === 'POST') {
    $t = load_ticket($id, $me, $tid);
    if ($t['status'] === 'closed') out(409, ['error' => 'ticket closed']);
    $customer = row('SELECT * FROM users WHERE id = ? AND tenant_id = ?', [$t['user_id'], $tid]);
    if (!$customer || $customer['is_guest']) out(403, ['error' => 'guests cannot confirm actions']);
    $cid = (int)($in['cid'] ?? 0);
    $yes = $str('answer', 3) === 'yes';
    $c   = row('SELECT * FROM confirmations WHERE id = ? AND ticket_id = ?', [$cid, $id]);
    if (!$c || $c['status'] !== 'pending') out(404, ['error' => 'confirmation not found']);
    if ($c['created_at'] < gmdate('Y-m-d H:i:s', time() - CONFIRM_TTL)) {
        cancel_confirmations($id);
        out(410, ['error' => 'confirmation expired']);
    }
    if (q("UPDATE confirmations SET status = ? WHERE id = ? AND status = 'pending'", [$yes ? 'done' : 'rejected', $c['id']])->rowCount() === 1) {
        $a = row('SELECT * FROM actions WHERE id = ? AND tenant_id = ? AND enabled = 1', [$c['action_id'], $tid]);
        $result = !$yes
            ? 'رفضت تنفيذ الإجراء.'
            : ($a
                ? 'أكدت التنفيذ. نتيجة النظام: ' . run_action($a, json_decode($c['args'], true) ?: [], $customer, $id, 'confirm-' . $c['id'] . '-' . substr(hash('sha256', config('app_key') . $c['id']), 0, 16))
                : 'الإجراء لم يعد متاحاً.');
        add_message($id, (int)$customer['id'], 'customer', $result);
        if ($yes && $t['status'] === 'escalated') notify_staff($id, 'نفّذ العميل إجراءً');
        request_answer($id);
    }
    out(200, ticket_json($id));
}
if ($route === 'close' && $method === 'POST') {
    load_ticket($id, $me, $tid);
    q("UPDATE tickets SET status = 'closed', updated_at = ? WHERE id = ? AND tenant_id = ?", [now(), $id, $tid]);
    cancel_confirmations($id);
    audit('ticket.status', "$id closed $who", null, $tid);
    out(200, ticket_json($id));
}
if ($route === 'attachment' && $method === 'GET') {
    if (!send_attachment($id, $me ? (int)$me['id'] : null, false, $tid)) out(404, ['error' => 'not found']);
    exit;
}
out(404, ['error' => 'unknown route']);