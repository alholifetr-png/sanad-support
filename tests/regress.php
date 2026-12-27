<?php
/*
 *  Sanad | سَنَد
 *  --------------------------------------------------------------
 *  File        : regress.php
 *  Description : أداة مساعدة: regress
 *  Version     : 2.0.0
 *  Author      : خضر الحليفي — https://alrase.site
 *  Copyright   : © alrase.site — جميع الحقوق محفوظة
 *  ==============================================================
 */
// فحوص مباشرة للمنطق: تُشغّل من run.sh داخل النسخة المؤقتة
require 'app/bootstrap.php';
$say = fn(string $n, bool $ok) => print(($ok ? 'PASS' : 'FAIL') . " $n\n");
q("INSERT INTO actions (name, description, url, params, secret_enc, needs_confirm, enabled) VALUES ('reg','d','https://x.invalid','order_id',?,1,0)", [encrypt(str_repeat('s', 32))]);
$a = row("SELECT * FROM actions WHERE name = 'reg'");
q("INSERT INTO tickets (user_id, subject, status, priority, created_at, updated_at) VALUES (1,'r','open','normal',?,?)", [now(), now()]);
$id = (int)db()->lastInsertId();
for ($i = 0; $i < 3; $i++) request_confirmation($id, $a, ['order_id' => '7']);
$say('تأكيد معلق واحد للطلب المكرر', (int)row('SELECT COUNT(*) n FROM confirmations WHERE ticket_id = ?', [$id])['n'] === 1);
q("UPDATE confirmations SET status = 'done' WHERE ticket_id = ?", [$id]);
request_confirmation($id, $a, ['order_id' => '7']);
$say('ما نُفذ لا يُعاد تأكيده', (int)row("SELECT COUNT(*) n FROM confirmations WHERE ticket_id = ? AND status = 'pending'", [$id])['n'] === 0);
request_confirmation($id, $a, ['order_id' => '8']);
staff_reply(row('SELECT * FROM tickets WHERE id = ?', [$id]), 1, 'x', false);
$say('استلام الموظف يلغي المعلق', (int)row("SELECT COUNT(*) n FROM confirmations WHERE ticket_id = ? AND status = 'pending'", [$id])['n'] === 0);
q("UPDATE tickets SET status = 'closed' WHERE id = ?", [$id]);
$before = (int)row('SELECT COUNT(*) n FROM messages WHERE ticket_id = ?', [$id])['n'];
escalate(row('SELECT * FROM tickets WHERE id = ?', [$id]), 'r', 's');
$say('لا تصعيد لتذكرة مغلقة', (int)row('SELECT COUNT(*) n FROM messages WHERE ticket_id = ?', [$id])['n'] === $before);
