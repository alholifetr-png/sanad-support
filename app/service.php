<?php
/*
 *  Sanad | سَنَد
 *  --------------------------------------------------------------
 *  File        : service.php
 *  Description : خدمات التذاكر
 *  Version     : 2.2.0
 *  Author      : خضر الحليفي — https://alrase.site
 *  Copyright   : © alrase.site — جميع الحقوق محفوظة
 *  ==============================================================
 */
declare(strict_types=1);

function request_answer(int $ticketId): void
{
    if (queued()) {
        dispatch('ai', ['ticket' => $ticketId]);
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

function create_ticket(int $userId, string $subject, string $body, array $files = [], int $cat = 0, string $prio = 'normal', string $product = ''): int
{
    q(
        "INSERT INTO tickets (user_id, subject, status, priority, category_id, created_at, updated_at) VALUES (?,?,'open',?,?,?,?)",
        [$userId, $subject, $prio, $cat, now(), now()]
    );
    $tid = (int)db()->lastInsertId();
    if ($product !== '') q('UPDATE tickets SET product = ? WHERE id = ?', [$product, $tid]);
    save_uploads($files, $tid, add_message($tid, $userId, 'customer', $body));
    request_answer($tid);
    return $tid;
}

function customer_reply(array $t, int $userId, string $body, array $files = []): void
{
    $id = (int)$t['id'];
    if ($t['status'] === 'resolved') q("UPDATE tickets SET status = 'open' WHERE id = ?", [$id]);
    save_uploads($files, $id, add_message($id, $userId, 'customer', $body));
    if ($t['status'] === 'escalated') notify_staff($id, 'رد من العميل');
    request_answer($id);
}

function staff_reply(array $t, int $userId, string $body, bool $note, array $files = []): void
{
    $id = (int)$t['id'];
    save_uploads($files, $id, add_message($id, $userId, $note ? 'note' : 'agent', $body));
    if ($note) return;
    q("UPDATE tickets SET status = 'escalated', assigned_to = COALESCE(assigned_to, ?) WHERE id = ?", [$userId, $id]);
    cancel_confirmations($id);
    notify_customer($id);
}