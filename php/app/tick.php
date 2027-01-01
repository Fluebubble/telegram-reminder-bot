<?php
// Запускается cron'ом раз в минуту.
if (PHP_SAPI !== 'cli' && isset($_SERVER['REQUEST_METHOD'])) exit;
require __DIR__ . '/lib.php';
umask(0077);
if (cfg()['BOT_TOKEN'] === '' || cfg()['NOTION_TOKEN'] === '') exit;
$lock = fopen(__DIR__ . '/tick.lock', 'c');
if (!flock($lock, LOCK_EX | LOCK_NB)) exit; // предыдущий запуск ещё идёт
foreach (['ensureWebhook', 'tick', 'trackTick'] as $job) {
    try {
        $job(time());
    } catch (Throwable $e) {
        logErr($e);
    }
}
