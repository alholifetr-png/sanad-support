<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : action-receiver.php
 *  Description : مثال نقطة استقبال إجراءات المساعد
 *  Version     : 3.0.6
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);

function reply(int $code, string $msg): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['message' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

$raw    = (string)file_get_contents('php://input', false, null, 0, 65536);
$secret = (string)getenv('ACTION_SECRET');
if (strlen($secret) < 24) reply(500, 'not configured');
if (!hash_equals(hash_hmac('sha256', $raw, $secret), (string)($_SERVER['HTTP_X_SIGNATURE'] ?? ''))) reply(401, 'bad signature');

$r = json_decode($raw, true);
if (!is_array($r) || abs(time() - (int)($r['timestamp'] ?? 0)) > 300) reply(401, 'stale request');

$db = new PDO('sqlite:' . getenv('ORDERS_DB'), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE IF NOT EXISTS seen_requests (id TEXT PRIMARY KEY)');
$db->beginTransaction();
try {
    $db->prepare('INSERT INTO seen_requests (id) VALUES (?)')->execute([(string)($r['request_id'] ?? '')]);
} catch (PDOException) {
    reply(409, 'duplicate request');
}

$s = $db->prepare('SELECT * FROM orders WHERE id = ? AND customer_email = ?');
$s->execute([(string)($r['params']['order_id'] ?? ''), (string)($r['customer']['email'] ?? '')]);
$order = $s->fetch(PDO::FETCH_ASSOC);
if (!$order) reply(404, 'order not found for this customer');

if ($r['action'] === 'order_status') {
    $db->commit();
    reply(200, "حالة الطلب {$order['id']}: {$order['status']}");
}
if ($r['action'] === 'refund_order') {
    if ($order['status'] === 'refunded') reply(409, 'already refunded');
    $db->prepare("UPDATE orders SET status = 'refunded' WHERE id = ?")->execute([$order['id']]);
    $db->commit();
    reply(200, "تم استرجاع الطلب {$order['id']}");
}
reply(400, 'unknown action');