<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : queue.php
 *  Description : معالجة طابور المهام في الخلفية وإرسال البريد الآمن
 *  Version     : 3.0.8
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);

function queued(): bool { return config('queue') === 'worker'; }

function dispatch(string $type, array $payload, ?int $tid = null): void
{
    $tenantId = $tid ?? tenant_id();
    q("INSERT INTO jobs (tenant_id, type, payload, status, available_at) VALUES (?,?,?,'pending',?)", [$tenantId, $type, json_encode($payload), time()]);
}

function claim_job(array $types): ?array
{
    $now = time();
    q("UPDATE jobs SET status = 'pending' WHERE status = 'running' AND locked_until < ?", [$now]);
    $in = implode(',', array_fill(0, count($types), '?'));
    foreach (rows("SELECT id FROM jobs WHERE status = 'pending' AND available_at <= ? AND type IN ($in) ORDER BY id LIMIT 10", [$now, ...$types]) as $c) {
        if (q("UPDATE jobs SET status = 'running', locked_until = ?, attempts = attempts + 1 WHERE id = ? AND status = 'pending'", [$now + 1200, $c['id']])->rowCount() === 1) {
            return row('SELECT * FROM jobs WHERE id = ?', [$c['id']]);
        }
    }
    return null;
}

function run_job(array $job): void
{
    $p   = json_decode($job['payload'], true) ?: [];
    $tid = max(1, (int)($job['tenant_id'] ?? 1));
    set_tenant_context($tid);
    try {
        if ($job['type'] === 'mail') {
            $decoded = json_decode(decrypt((string)($p['enc'] ?? '')), true);
            if (!is_array($decoded) || count($decoded) < 3) {
                throw new RuntimeException('بيانات مهمة البريد غير صالحة أو تعذر فك تشفيرها.');
            }
            deliver_mail(
                (string)$decoded[0],
                (string)$decoded[1],
                (string)$decoded[2],
                isset($decoded[3]) ? (string)$decoded[3] : null,
                $tid
            );
        } elseif ($job['type'] === 'push') {
            mobile_push_send($p, $tid);
        } elseif ($job['type'] === 'tg') {
            telegram_send((string)$p['text'], $tid);
        } elseif ($job['type'] === 'ai') {
            $ticket = (int)$p['ticket'];
            if ((int)$job['attempts'] > 1) {
                q('UPDATE tickets SET ai_lock = 0 WHERE id = ?', [$ticket]);
                if ($t = row("SELECT * FROM tickets WHERE id = ? AND status = 'open'", [$ticket])) {
                    escalate($t, 'انقطعت المعالجة الآلية', $t['subject']);
                }
            } elseif (!ai_reply($ticket)) {
                q("UPDATE jobs SET status = 'pending', attempts = 0, available_at = ? WHERE id = ?", [time() + 5, $job['id']]);
                return;
            }
        }
        q('DELETE FROM jobs WHERE id = ?', [$job['id']]);
    } catch (Throwable $ex) {
        error_log("job {$job['id']}: " . $ex->getMessage());
        $final = (int)$job['attempts'] >= 4;
        q(
            'UPDATE jobs SET status = ?, available_at = ?, error = ? WHERE id = ?',
            [$final ? 'failed' : 'pending', time() + 60 * ((int)$job['attempts'] ** 2), mb_substr($ex->getMessage(), 0, 500), $job['id']]
        );
    } finally {
        set_tenant_context(null);
    }
}

function work_one(array $types = ['mail', 'tg', 'ai', 'push']): bool
{
    if (in_array('ai', $types, true) && !license_valid()) {
        $types = array_values(array_diff($types, ['ai']));
    }
    if (!$types || !($job = claim_job($types))) return false;
    run_job($job);
    return true;
}

function flush_inline(): void
{
    if (queued()) return;
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
    ignore_user_abort(true);
    @set_time_limit(60);
    try { mobile_sla_scan(); } catch (Throwable $ex) { error_log('sla: ' . $ex->getMessage()); }
    try { for ($i = 0; $i < 10 && work_one(['mail', 'tg', 'push']); $i++); }
    catch (Throwable $ex) { error_log('queue: ' . $ex->getMessage()); }
}