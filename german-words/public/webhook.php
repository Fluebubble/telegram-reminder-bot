<?php
// Лежит в ~/bot.trots.stream/words/. Код и токены находятся вне папки сайта.
require dirname(__DIR__, 2) . '/german-words/bot.php';
umask(0077);
$secret = (string) (state()['secret'] ?? '');
if ($secret === '' || !hash_equals($secret, (string) ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? ''))) {
    http_response_code(403);
    exit;
}
$u = json_decode((string) file_get_contents('php://input'), true);
echo 'ok';
// Отвечаем Telegram сразу: проверка предложения может занять до минуты
ignore_user_abort(true);
set_time_limit(120);
if (function_exists('litespeed_finish_request')) litespeed_finish_request();
elseif (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
try {
    if (is_array($u)) handleUpdate($u, time());
} catch (Throwable $e) {
    logErr($e);
}
