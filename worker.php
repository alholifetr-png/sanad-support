<?php
/*
 *  Sanad | سَنَد
 *  --------------------------------------------------------------
 *  File        : worker.php
 *  Description : معالج طابور المهام في الخلفية
 *  Version     : 2.1.0
 *  Author      : خضر الحليفي — https://alrase.site
 *  Copyright   : © alrase.site — جميع الحقوق محفوظة
 *  ==============================================================
 */
// عامل الخلفية:  php worker.php          (خدمة دائمة، يخرج كل ساعة ليعيده systemd)
//                 php worker.php --once   (من cron: يفرغ الطابور ثم يخرج)
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/app/bootstrap.php';

$once  = in_array('--once', $argv, true);
$until = time() + ($once ? 55 : 3600);
$stop  = false;
if (function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, function () use (&$stop) { $stop = true; });
}
while (!$stop && time() < $until) {
    if (work_one()) continue;
    if ($once) break;
    sleep(1);
}