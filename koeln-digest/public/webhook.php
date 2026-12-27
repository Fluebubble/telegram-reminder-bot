<?php
// Лежит в ~/bot.trots.stream/koeln/. Код и токен находятся вне папки сайта.
require dirname(__DIR__, 2) . '/koeln-digest/bot.php';
umask(0077);
date_default_timezone_set('Europe/Berlin');
$secret = (string) (state()['secret'] ?? '');
if ($secret === '' || !hash_equals($secret, (string) ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? ''))) { http_response_code(403); exit; }
$u = json_decode((string) file_get_contents('php://input'), true);
try { if (is_array($u)) handleUpdate($u, new DateTimeImmutable('now')); } catch (Throwable $e) { logErr($e); }
echo 'ok';
