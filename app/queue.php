<?php
/*
 *  Sanad | سَنَد
 *  --------------------------------------------------------------
 *  File        : queue.php
 *  Description : طابور المهام
 *  Version     : 2.1.0
 *  Author      : خضر الحليفي — https://alrase.site
 *  Copyright   : © alrase.site — جميع الحقوق محفوظة
 *  ==============================================================
 */
declare(strict_types=1);

/* طابور في قاعدة البيانات. queue=worker: يعالجه worker.php. queue=inline: يعالج داخل الطلب. */

function queued(): bool { return config('queue') === 'worker'; }

function dispatch(string $type, array $payload): void
{
    q("INSERT INTO jobs (type, payload, status, available_at) VALUES (?,?,'pending',?)", [$type, json_encode($payload), time()]);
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
    $p = json_decode($job['payload'], true) ?: [];
    try {
        if ($job['type'] === 'mail') {
            [$to, $subject, $body] = json_decode(decrypt((string)$p['enc']), true);
            deliver_mail($to, $subject, $body);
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
    }
}

/** ينفذ مهمة واحدة. مهام الذكاء تنتظر ترخيصاً سارياً، والبريد يعمل دائماً. */
function work_one(array $types = ['mail', 'ai']): bool
{
    if (in_array('ai', $types, true) && !license_valid()) {
        $types = array_values(array_diff($types, ['ai']));
    }
    if (!$types || !($job = claim_job($types))) return false;
    run_job($job);
    return true;
}

/** وضع inline: يرسل البريد بعد إنهاء الاستجابة حتى لا يكشف التوقيت وجود الحساب */
function flush_inline(): void
{
    if (queued()) return;
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
    try { for ($i = 0; $i < 10 && work_one(['mail']); $i++); }
    catch (Throwable $ex) { error_log('queue: ' . $ex->getMessage()); }
}