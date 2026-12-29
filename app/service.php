<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : service.php
 *  Description : خدمات التذاكر مع عزل الشركات والخصوصية
 *  Version     : 3.0.8
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);

function request_answer(int $ticketId): void
{
    if (queued()) {
        $t = row('SELECT tenant_id FROM tickets WHERE id = ?', [$ticketId]);
        dispatch('ai', ['ticket' => $ticketId], (int)($t['tenant_id'] ?? tenant_id()));
        return;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
        $resume = true;
    }
    set_time_limit(600);
    ignore_user_abort(true);
    ai_reply($ticketId);
    if (!empty($resume)) session_start();
}

function answer_pending(int $ticketId): bool
{
    if (!queued()) return false;
    $t = row('SELECT status, ai_lock FROM tickets WHERE id = ?', [$ticketId]);
    if (!$t || !in_array($t['status'], ['open', 'resolved'], true)) return false;
    $last = row("SELECT kind FROM messages WHERE ticket_id = ? AND kind <> 'note' ORDER BY id DESC LIMIT 1", [$ticketId]);
    return ($last['kind'] ?? '') === 'customer';
}

function create_ticket(int $userId, string $subject, string $body, array $files = [], int $cat = 0, string $prio = 'normal', string $product = '', bool $aiOptOut = false, ?int $tid = null): int
{
    $tenantId = $tid ?? tenant_id();
    $optOut   = ($aiOptOut || user_ai_opted_out($userId)) ? 1 : 0;
    q(
        "INSERT INTO tickets (tenant_id, user_id, subject, status, priority, category_id, ai_opt_out, created_at, updated_at) VALUES (?,?,?,'open',?,?,?,?,?)",
        [$tenantId, $userId, $subject, $prio, $cat, $optOut, now(), now()]
    );
    $tidNew = (int)db()->lastInsertId();
    if ($product !== '') q('UPDATE tickets SET product = ? WHERE id = ?', [$product, $tidNew]);
    save_uploads($files, $tidNew, add_message($tidNew, $userId, 'customer', $body), $tenantId);
    request_answer($tidNew);
    return $tidNew;
}

function customer_reply(array $t, int $userId, string $body, array $files = []): void
{
    $id  = (int)$t['id'];
    $tid = max(1, (int)($t['tenant_id'] ?? tenant_id()));
    if ($t['status'] === 'resolved') q("UPDATE tickets SET status = 'open' WHERE id = ?", [$id]);
    save_uploads($files, $id, add_message($id, $userId, 'customer', $body), $tid);
    if ($t['status'] === 'escalated') {
        notify_staff($id, 'رد من العميل');
        return;
    }
    request_answer($id);
}

function staff_reply(array $t, int $userId, string $body, bool $note, array $files = []): void
{
    $id  = (int)$t['id'];
    $tid = max(1, (int)($t['tenant_id'] ?? tenant_id()));
    save_uploads($files, $id, add_message($id, $userId, $note ? 'note' : 'agent', $body), $tid);
    if ($note) return;
    q("UPDATE tickets SET status = 'escalated', assigned_to = COALESCE(assigned_to, ?) WHERE id = ?", [$userId, $id]);
    cancel_confirmations($id);
    notify_customer($id);
}

/** حذف تذكرة نهائياً مع رسائلها ومرفقاتها */
function delete_ticket(int $id): void
{
    $files = rows('SELECT stored FROM attachments WHERE ticket_id = ?', [$id]);
    db()->beginTransaction();
    try {
        foreach (['attachments', 'confirmations', 'messages'] as $table) q("DELETE FROM $table WHERE ticket_id = ?", [$id]);
        q("DELETE FROM jobs WHERE type = 'ai' AND payload = ?", [json_encode(['ticket' => $id])]);
        q('DELETE FROM tickets WHERE id = ?', [$id]);
        db()->commit();
    } catch (Throwable $ex) {
        db()->rollBack();
        throw $ex;
    }
    foreach ($files as $f) {
        $path = upload_dir() . '/' . $f['stored'];
        if (is_file($path) && !unlink($path)) error_log("cannot delete attachment {$f['stored']}");
    }
}

/** حذف حساب عميل وكل تذاكره */
function delete_customer(int $userId): bool
{
    $tid = tenant_id();
    if (!row("SELECT id FROM users WHERE id = ? AND tenant_id = ? AND role = 'customer'", [$userId, $tid])) return false;
    foreach (rows('SELECT id FROM tickets WHERE user_id = ? AND tenant_id = ?', [$userId, $tid]) as $t) delete_ticket((int)$t['id']);
    q('DELETE FROM tokens WHERE user_id = ?', [$userId]);
    q('DELETE FROM settings WHERE name = ?', ["chat_$userId"]); // محادثة المساعد العائم
    q('DELETE FROM users WHERE id = ?', [$userId]);
    return true;
}