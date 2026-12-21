<?php
// Сюда Telegram присылает сообщения. Код и токены лежат вне папки сайта.
require dirname(__DIR__) . '/reminder-bot/lib.php';
umask(0077);
$secret = (string) (state()['secret'] ?? '');
if ($secret === '' || !hash_equals($secret, (string) ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? ''))) {
    http_response_code(403);
    exit;
}
$u = json_decode((string) file_get_contents('php://input'), true);
try {
    if (is_array($u)) handleUpdate($u, time());
} catch (Throwable $e) {
    logErr($e);
}
echo 'ok';
