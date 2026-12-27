<?php
/*
 *  Sanad | سَنَد
 *  --------------------------------------------------------------
 *  File        : mock_ai.php
 *  Description : أداة مساعدة: mock_ai
 *  Version     : 2.0.0
 *  Author      : خضر الحليفي — https://alrase.site
 *  Copyright   : © alrase.site — جميع الحقوق محفوظة
 *  ==============================================================
 */
// خادم وهمي يحاكي واجهة الذكاء الاصطناعي للاختبار فقط
$in = json_decode(file_get_contents('php://input'), true);
$last = end($in['messages']);
header('content-type: application/json');
$say = fn(array $c) => print json_encode(['content' => $c], JSON_UNESCAPED_UNICODE);
if (is_array($last['content'])) {
    $say([['type' => 'text', 'text' => 'الحل من قاعدة المعرفة: ' . mb_substr($last['content'][0]['content'], 0, 300)]]);
} elseif (str_contains($last['content'], 'عطل-الخادم')) {
    http_response_code(500);
} elseif (preg_match('/(حالة-الطلب|ارجع-الطلب) (\d+)/u', $last['content'], $m)) {
    $name = $m[1] === 'حالة-الطلب' ? 'action_order_status' : 'action_refund_order';
    if (!in_array($name, array_column($in['tools'], 'name'), true)) $say([['type' => 'text', 'text' => 'لا-إجراءات-متاحة']]);
    else $say([['type' => 'tool_use', 'id' => 't3', 'name' => $name, 'input' => ['order_id' => $m[2], 'extra' => 'injected']]]);
} elseif (str_contains($last['content'], 'استرجاع')) {
    $say([['type' => 'tool_use', 'id' => 't2', 'name' => 'escalate_to_human', 'input' => ['reason' => 'يحتاج صلاحية مالية', 'summary' => 'طلب استرجاع', 'priority' => 'high']]]);
} else {
    $say([['type' => 'tool_use', 'id' => 't1', 'name' => 'search_knowledge', 'input' => ['query' => 'كلمة المرور']]]);
}
