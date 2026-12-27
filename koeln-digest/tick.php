<?php
// Запускается cron'ом каждые 2 минуты.  php tick.php --preview  печатает подборку, ничего не отправляя.
if (PHP_SAPI !== 'cli' && isset($_SERVER['REQUEST_METHOD'])) exit;
require __DIR__ . '/bot.php';
umask(0077);
date_default_timezone_set('Europe/Berlin');
$now = new DateTimeImmutable('now');
if ((($argv ?? [])[1] ?? '') === '--preview') {
    $w = opt()['POLL'] && (int) $now->format('N') === opt()['POLL_DAY'];
    [$l, $p, $pr, $er] = build(opt(), state(), $now, $w);
    echo html_entity_decode(strip_tags(render($l, $w, $p, $pr, $now->format('Y-m-d'))), ENT_QUOTES), "\n", implode("\n", $er), "\n";
    exit;
}
if (cfg()['BOT_TOKEN'] === '') exit;
$lock = fopen(__DIR__ . '/tick.lock', 'c');
if (!flock($lock, LOCK_EX | LOCK_NB)) exit;
try { tick($now); } catch (Throwable $e) { logErr($e); }
