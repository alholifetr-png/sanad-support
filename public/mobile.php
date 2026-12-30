<?php
/*
 *  Sanad | سَنَد — public/mobile.php
 *  واجهة تطبيق الموظفين. الطلب: mobile.php?r=<route>  والترويسة Authorization: Bearer sd_...
 *  © 2026 alrase.site — رخصة تجارية خاصة.
 */
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

// أصول WebView الخاصة بالتطبيق فقط. المصادقة برمز في الترويسة وليست بالكوكيز.
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
if ($origin !== '' && in_array($origin, ['https://localhost', 'capacitor://localhost', ...(array)(config('mobile')['origins'] ?? [])], true)) {
    header("Access-Control-Allow-Origin: $origin");
    header('Vary: Origin');
    header('Access-Control-Allow-Headers: Authorization, Content-Type, X-Device-Token');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

function out(int $code, array $data): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
function fail(int $code, string $msg, array $more = []): never { out($code, ['error' => $msg] + $more); }

set_exception_handler(function (Throwable $ex) { error_log('mobile: ' . $ex); fail(500, 'حدث خطأ في السيرفر.'); });
if (config('force_https') && (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off')) fail(403, 'HTTPS مطلوب.');
register_shutdown_function('flush_inline');

$route  = is_string($_GET['r'] ?? null) ? $_GET['r'] : '';
$id     = (int)($_GET['id'] ?? 0);
$post   = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 20 * 1024 * 1024) fail(413, 'الحجم كبير.');
$isJson = str_starts_with((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json');
$in     = $isJson ? (json_decode((string)file_get_contents('php://input', false, null, 0, 100000), true) ?: []) : $_POST;
$str    = fn(string $k, int $max = 8000): string => is_string($in[$k] ?? null) ? mb_substr(trim(str_replace("\0", '', $in[$k])), 0, $max) : (is_int($in[$k] ?? null) ? (string)$in[$k] : '');

if (!mobile_licensed()) fail(402, 'تطبيق الموظفين غير مفعّل لهذا المركز.');

/* ---------- بلا مصادقة: الربط والدخول ---------- */
$issue = function (array $u) use ($str): never {
    if (!mobile_enabled((int)$u['tenant_id'])) fail(403, 'تطبيق الموظفين غير مفعّل في شركتك.');
    out(200, ['token' => mobile_create_device($u, $str('device', 100), $str('platform', 10)), 'api' => MOBILE_API]);
};

if ($route === 'pair' && $post) {
    if (!rate_limit('mpair:' . client_ip(), 10, 900)) fail(429, 'محاولات كثيرة. انتظر 15 دقيقة.');
    $t = find_token($str('code', 100), 'pair');
    $u = $t ? mobile_staff((int)$t['id']) : null;
    if (!$u || !consume_token((int)$t['token_id'])) fail(401, 'رمز الربط غير صالح أو انتهت مدته.');
    $issue($u);
}

if ($route === 'login' && $post) {
    $email = mb_strtolower($str('email', 190));
    $found = rows("SELECT * FROM users WHERE LOWER(email) = ? AND active = 1 AND verified = 1 AND role IN ('agent','admin') AND tenant_id NOT IN (SELECT id FROM tenants WHERE active = 0)" . ($str('tenant', 40) !== '' ? ' AND tenant_id IN (SELECT id FROM tenants WHERE slug = ?)' : ''),
        $str('tenant', 40) !== '' ? [$email, strtolower($str('tenant', 40))] : [$email]);
    if (!rate_limit('login-ip:' . client_ip(), 20, 900) || !rate_limit('mlogin:' . $email . client_ip(), 5, 900)) fail(429, 'محاولات كثيرة. انتظر 15 دقيقة.');
    if (count($found) > 1) fail(409, 'بريدك مسجل في أكثر من شركة، اكتب معرّف الشركة.', ['need_tenant' => true]);
    $u     = $found[0] ?? null;
    $dummy = setting('dummy_hash');
    if ($dummy === '') set_setting('dummy_hash', $dummy = hash_password(bin2hex(random_bytes(16))));
    $ok = password_verify(is_string($in['password'] ?? null) ? $in['password'] : '', $u['password_hash'] ?? $dummy) && $u;
    if ($ok && $u['totp_enc']) {
        $step = rate_limit('totp:' . $u['id'], 10, 900) ? totp_match(decrypt($u['totp_enc']), $str('code', 6), (int)$u['totp_last']) : null;
        if ($step === null || q('UPDATE users SET totp_last = ? WHERE id = ? AND totp_last < ?', [$step, $u['id'], $step])->rowCount() !== 1) $ok = false;
    }
    if (!$ok) { audit('login.fail', "mobile $email", null, $u ? (int)$u['tenant_id'] : 1); fail(401, 'بيانات الدخول أو رمز التحقق غير صحيحة.'); }
    $issue($u);
}

/* ---------- كل ما بعده يتطلب رمز الجهاز ---------- */
$auth  = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
$token = preg_match('/^Bearer\s+(\S+)$/i', $auth, $m) ? $m[1] : (string)($_SERVER['HTTP_X_DEVICE_TOKEN'] ?? '');
$pair  = mobile_auth($token);
if (!$pair) {
    if (!rate_limit('mapi-fail:' . client_ip(), 30, 900)) fail(429, 'محاولات كثيرة.');
    fail(401, 'انتهى الربط، سجّل الدخول من جديد.');
}
[$u, $dev] = $pair;
$uid = (int)$u['id'];
$tid = max(1, (int)$u['tenant_id']);
set_tenant_context($tid);
$_SESSION = ['uid' => $uid]; // لسجل التدقيق؛ لا توجد جلسة كوكيز
if (!mobile_enabled($tid)) fail(403, 'تطبيق الموظفين غير مفعّل في شركتك.');
if (!rate_limit("mapi:$uid", 600, 300)) fail(429, 'طلبات كثيرة.');
q('UPDATE devices SET last_seen = ? WHERE id = ?', [now(), $dev['id']]);

$ticket = function (int $tidNum) use ($tid): array {
    $t = row('SELECT t.*, c.name AS customer_name, a.name AS agent_name FROM tickets t JOIN users c ON c.id = t.user_id LEFT JOIN users a ON a.id = t.assigned_to WHERE t.id = ? AND t.tenant_id = ?', [$tidNum, $tid]);
    if (!$t) fail(404, 'التذكرة غير موجودة.');
    return $t;
};
$brief = fn(array $t): array => [
    'id' => (int)$t['id'], 'subject' => $t['subject'], 'status' => $t['status'], 'status_label' => STATUS[$t['status']] ?? $t['status'],
    'priority' => $t['priority'], 'priority_label' => PRIORITY[$t['priority']] ?? $t['priority'], 'late' => is_late($t),
    'customer' => $t['customer_name'] ?? '', 'agent' => $t['agent_name'] ?? null, 'ai_off' => ticket_ai_opted_out($t), 'updated_at' => $t['updated_at'],
];
$aiGuard = function (array $t) use ($uid): void {
    if (ticket_ai_opted_out($t)) fail(409, 'العميل رفض معالجة هذه التذكرة بالذكاء الاصطناعي.');
    if (!rate_limit('draft:' . $uid, 20, 600)) fail(429, 'تمهّل قليلاً.');
    set_time_limit(180);
};
$open = fn(array $t) => $t['status'] !== 'closed' ?: fail(409, 'التذكرة مغلقة.');
$listSql = 'SELECT t.*, c.name AS customer_name, a.name AS agent_name FROM tickets t JOIN users c ON c.id = t.user_id LEFT JOIN users a ON a.id = t.assigned_to WHERE t.tenant_id = ?';

switch ("$route " . ($post ? 'POST' : 'GET')) {

case 'me GET':
    out(200, [
        'api' => MOBILE_API, 'version' => APP_VERSION,
        'user' => ['id' => $uid, 'name' => $u['name'], 'role' => $u['role'], 'totp' => (bool)$u['totp_enc']],
        'brand' => ['name' => brand_name($tid), 'theme' => brand('theme', '', $tid)],
        'models' => ai_enabled(), 'model' => ai_choice($u['ai_model']),
        'statuses' => STATUS, 'priorities' => PRIORITY, 'gate' => ai_gate_mode(),
        'agents' => rows("SELECT id, name FROM users WHERE tenant_id = ? AND role IN ('agent','admin') AND active = 1 ORDER BY name", [$tid]),
        'privacy_url' => rtrim((string)config('app_url'), '/') . '/?p=privacy' . tenant_query_suffix($tid),
    ]);

case 'briefing GET':
    $active = rows($listSql . " AND t.status IN ('open','escalated')", [$tid]);
    $late   = array_values(array_filter($active, 'is_late'));
    $rank   = ['urgent' => 0, 'high' => 1, 'normal' => 2, 'low' => 3];
    $mine   = array_values(array_filter($active, fn($t) => (int)$t['assigned_to'] === $uid));
    $focus  = array_values(array_filter($active, fn($t) => $t['status'] === 'escalated' && (!$t['assigned_to'] || (int)$t['assigned_to'] === $uid || is_late($t))));
    usort($focus, fn($a, $b) => [!is_late($a), $rank[$a['priority']] ?? 9, $a['updated_at']] <=> [!is_late($b), $rank[$b['priority']] ?? 9, $b['updated_at']]);
    out(200, [
        'late' => count($late),
        'unassigned' => count(array_filter($active, fn($t) => !$t['assigned_to'])),
        'mine' => count($mine),
        'focus' => array_map($brief, array_slice($focus, 0, 5)),
        'team' => rows("SELECT u.name, COUNT(t.id) AS active FROM users u LEFT JOIN tickets t ON t.assigned_to = u.id AND t.status IN ('open','escalated') WHERE u.tenant_id = ? AND u.role IN ('admin','agent') AND u.active = 1 GROUP BY u.id, u.name ORDER BY active DESC", [$tid]),
    ]);

case 'tickets GET':
    $where = ''; $args = [$tid];
    $f = (string)($_GET['filter'] ?? 'all');
    if ($f === 'escalated') $where .= " AND t.status = 'escalated'";
    elseif ($f === 'unassigned') $where .= " AND t.assigned_to IS NULL AND t.status IN ('open','escalated')";
    elseif ($f === 'mine') { $where .= ' AND t.assigned_to = ?'; $args[] = $uid; }
    $s = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
    if ($s !== '') { $where .= ' AND (t.subject LIKE ? OR c.name LIKE ? OR c.email LIKE ?)'; array_push($args, "%$s%", "%$s%", "%$s%"); }
    $page = min(10000, max(1, (int)($_GET['page'] ?? 1)));
    $list = rows($listSql . $where . " ORDER BY CASE t.status WHEN 'escalated' THEN 0 WHEN 'open' THEN 1 WHEN 'resolved' THEN 2 ELSE 3 END, CASE t.priority WHEN 'urgent' THEN 0 WHEN 'high' THEN 1 WHEN 'normal' THEN 2 ELSE 3 END, t.updated_at DESC LIMIT 26 OFFSET " . (($page - 1) * 25), $args);
    out(200, ['tickets' => array_map($brief, array_slice($list, 0, 25)), 'more' => count($list) > 25]);

case 'ticket GET':
    $t = $ticket($id);
    $files = ticket_files($id);
    $cats = categories($tid);
    out(200, ['ticket' => $brief($t) + ['product' => $t['product'], 'category' => $cats[$t['category_id']] ?? '', 'assigned_to' => (int)$t['assigned_to']],
        'messages' => array_map(fn($x) => ['id' => (int)$x['id'], 'kind' => $x['kind'], 'body' => $x['body'], 'at' => $x['created_at'],
            'files' => array_map(fn($a) => ['id' => (int)$a['id'], 'name' => $a['name'], 'size' => (int)$a['size']], $files[(int)$x['id']] ?? [])],
            rows('SELECT * FROM messages WHERE ticket_id = ? ORDER BY id', [$id])),
        'canned' => rows('SELECT id, title, body FROM canned WHERE tenant_id = ? ORDER BY title', [$tid]),
    ]);

case 'attachment GET':
    if (!send_attachment($id, null, true, $tid)) fail(404, 'الملف غير موجود.');
    exit;

case 'claim POST':
    $t = $ticket($id);
    q('UPDATE tickets SET assigned_to = ?, updated_at = ? WHERE id = ?', [$uid, now(), $id]);
    audit('ticket.claim', "#$id");
    out(200, ['ok' => true]);

case 'meta POST':
    $t  = $ticket($id);
    $s  = isset(STATUS[$str('status', 20)]) ? $str('status', 20) : $t['status'];
    $pr = isset(PRIORITY[$str('priority', 20)]) ? $str('priority', 20) : $t['priority'];
    $ag = array_key_exists('assigned_to', $in) ? (int)$in['assigned_to'] : (int)$t['assigned_to'];
    $ag = $ag > 0 && row("SELECT id FROM users WHERE id = ? AND tenant_id = ? AND role IN ('agent','admin') AND active = 1", [$ag, $tid]) ? $ag : null;
    q('UPDATE tickets SET status = ?, priority = ?, assigned_to = ?, updated_at = ? WHERE id = ?', [$s, $pr, $ag, now(), $id]);
    if ($s !== 'open') cancel_confirmations($id);
    audit('ticket.update', "#$id status=$s prio=$pr assign=" . ($ag ?? 'none'));
    if ($ag && $ag !== (int)$t['assigned_to'] && $ag !== $uid) mobile_push_ticket($id, 'عُيّنت لك', $ag);
    out(200, ['ok' => true]);

case 'plan POST':
    $t = $ticket($id); $open($t); $aiGuard($t);
    out(200, ['text' => ai_lead_plan($t)]);

case 'draft POST':
    $t = $ticket($id); $open($t); $aiGuard($t);
    out(200, ['text' => ai_draft($t)]);

case 'review POST':
    $t = $ticket($id); $open($t);
    if (($body = $str('body')) === '') fail(422, 'اكتب مسودة ردك أولاً.');
    $aiGuard($t);
    out(200, ['review' => ai_review_reply($t, $body, !empty($in['note']))]);

case 'reply POST':
    $t = $ticket($id); $open($t);
    if (($body = $str('body')) === '') fail(422, 'الرد فارغ.');
    $note = !empty($in['note']);
    set_time_limit(180);
    $key = "mob_ok_{$dev['id']}_$id";
    $_SESSION['ai_ok'][$id] = setting($key);
    if (!$note && !ai_gate($t, $u, $body, !empty($in['force']))) {
        set_setting($key, (string)($_SESSION['ai_ok'][$id] ?? ''));
        fail(409, 'لم يُرسل الرد: لقائد الفريق ملاحظات عليه.', ['held' => true, 'review' => $_SESSION['ai_review'][$id],
            'can_force' => ai_gate_mode() === 'advise' || $u['role'] === 'admin']);
    }
    [$files, $err] = read_uploads((int)$t['user_id']);
    if ($err) fail(422, $err);
    staff_reply($t, $uid, $body, $note, $files);
    q('DELETE FROM settings WHERE name = ?', [$key]);
    out(200, ['ok' => true, 'warning' => $_SESSION['flash']['msg'] ?? null]);

case 'chat GET':
    out(200, ['messages' => chat_load($uid)]);

case 'chat_clear POST':
    set_setting("chat_$uid", '[]');
    out(200, ['ok' => true]);

case 'chat POST':
    $msg = $str('message', 1000);
    if ($msg === '') fail(422, 'اكتب رسالتك.');
    if (!rate_limit("chat:$uid", 15, 300)) fail(429, 'تمهّل قليلاً ثم أعد المحاولة.');
    ignore_user_abort(true);
    set_time_limit(180);
    $history = array_slice([...chat_load($uid), ['role' => 'user', 'content' => $msg]], -16);
    try {
        $reply = assistant_reply($u, $history);
    } catch (Throwable $ex) {
        error_log('assistant: ' . $ex->getMessage());
        fail(502, 'تعذر إكمال رد المساعد. راجع إعدادات نماذج الذكاء.');
    }
    chat_add($uid, 'user', $msg);
    chat_add($uid, 'assistant', $reply);
    out(200, ['reply' => $reply]);

case 'kb GET':
    $s = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
    out(200, ['articles' => $s !== '' ? search_kb($s, true, $tid) : rows('SELECT id, title, body, published, staff_only FROM articles WHERE tenant_id = ? ORDER BY id DESC', [$tid])]);

case 'kb POST':
    $title = $str('title', 190); $body = $str('body', 10000);
    if ($title === '' || $body === '') fail(422, 'العنوان والمحتوى مطلوبان.');
    $pub = empty($in['published']) ? 0 : 1; $only = empty($in['staff_only']) ? 0 : 1;
    if ($id) {
        if (!row('SELECT id FROM articles WHERE id = ? AND tenant_id = ?', [$id, $tid])) fail(404, 'المقال غير موجود.');
        q('UPDATE articles SET title = ?, body = ?, published = ?, staff_only = ? WHERE id = ? AND tenant_id = ?', [$title, $body, $pub, $only, $id, $tid]);
    } else {
        q('INSERT INTO articles (tenant_id, title, body, published, staff_only) VALUES (?,?,?,?,?)', [$tid, $title, $body, $pub, $only]);
        $id = (int)db()->lastInsertId();
    }
    if ($pub) kb_index_article($id, $title, $body);
    audit('kb.save', $title);
    out(200, ['id' => $id]);

case 'model POST':
    if (!in_array($str('model', 150), ai_enabled(), true)) fail(422, 'نموذج غير مفعّل.');
    q('UPDATE users SET ai_model = ? WHERE id = ?', [$str('model', 150), $uid]);
    out(200, ['ok' => true]);

case 'push_token POST':
    $pt = $str('token', 500);
    if ($pt !== '') q("UPDATE devices SET push_token = '' WHERE push_token = ?", [$pt]);
    q('UPDATE devices SET push_token = ? WHERE id = ?', [$pt, $dev['id']]);
    out(200, ['ok' => true]);

case 'logout POST':
    mobile_revoke((int)$dev['id']);
    out(200, ['ok' => true]);

default:
    fail(404, 'غير موجود.');
}
