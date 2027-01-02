<?php
// php php/test/run.php — тесты без сети
require __DIR__ . '/../app/lib.php';
$sf = tempnam(sys_get_temp_dir(), 'st');
cfg(['BOT_TOKEN' => '1:TESTTOKEN', 'NOTION_TOKEN' => 'ntn_test', 'NOTION_DATA_SOURCE_ID' => 'ds', 'WEBHOOK_URL' => 'https://x/webhook.php',
    'TIMEZONE' => 'Europe/Berlin', 'STATE_FILE' => $sf, 'LOG_FILE' => $sf . '.log']);
$n = 0; $bad = 0;
function ok($c, $name) { global $n, $bad; $n++; if (!$c) { $bad++; echo "FAIL: $name\n"; } }
function throws(callable $f, $name) { try { $f(); ok(false, $name); } catch (SpecError $e) { ok(true, $name); } }
$now = at('2026-12-04', 20 * 60 + 30); // пятница

// Время
ok(gmdate('c', at('2026-12-04', 540)) === '2026-12-04T08:00:00+00:00', 'зима');
ok(gmdate('c', at('2026-07-04', 540)) === '2026-07-04T07:00:00+00:00', 'лето');
ok(gmdate('H', at('2026-03-29', 720)) === '10' && gmdate('H', at('2026-10-25', 720)) === '11', 'переходы');
ok(notionDate(['start' => '2026-12-05T12:00:00.000+01:00']) === at('2026-12-05', 720), 'дата Notion');
ok(notionDate(['start' => '2026-12-05']) === at('2026-12-05', 540), 'дата без времени');

// Разбор
$p = fn($s, $new = true) => parseSpec($s, $GLOBALS['now'], $new);
$x = $p('пн-пт 09:00, 14:00 Проверить почту');
ok($x['times'] === [540, 840] && $x['days'] === [0, 1, 2, 3, 4] && $x['text'] === 'Проверить почту', 'будни');
ok($p('09:00,13:30 X')['times'] === [540, 810], 'времена без пробела');
ok($p('Пн, Ср 19:00 Спорт')['days'] !== null, 'дни с запятой');
ok($p('пн,ср,пт 19:00 Спорт')['days'] === [0, 2, 4] && $p('сб-пн 10:00 X')['days'] === [0, 5, 6], 'дни');
ok($p('завтра 10:30 Позвонить')['date'] === at('2026-12-05', 630), 'завтра');
ok($p('05.01 14:00 Док')['date'] === at('2027-01-05', 840), 'след. год');
ok($p('через 20м Бельё')['date'] === $now + 1200 && $p('через 2ч Бельё')['date'] === $now + 7200, 'через');
$x = $p('4x 10:00-21:00 60м Выпить воды');
ok([$x['count'], $x['from'], $x['to'], $x['gap'], $x['text']] === [4, 600, 1260, 60, 'Выпить воды'], 'случайно');
ok($p('3х 10:00 - 18:00 Встать')['gap'] === 30, 'кириллическая х');
ok($p('09:00 Выпить 2 таблетки')['text'] === 'Выпить 2 таблетки', 'число в тексте');
ok($p('09:00 на работу')['text'] === 'на работу', 'двухбуквенное слово');
foreach (['Просто текст', '09:00', '4x Вода', '4x 21:00-10:00 Вода', 'сегодня 08:00 Поздно', '25:00 X', 'пн Привет'] as $s) throws(fn() => $p($s), $s);
ok(!isset($p('Новый текст', false)['kind']) && !isset($p('пн-пт 08:30', false)['title']), 'правка');

// Случайные
for ($i = 0; $i < 500; $i++) {
    $t = randomTimes(600, 1260, 4, 60);
    ok(count($t) === 4 && $t[0] >= 600 && $t[3] <= 1260 && $t[1] - $t[0] >= 60 && $t[2] - $t[1] >= 60 && $t[3] - $t[2] >= 60, 'интервал');
}
$r = array_merge(emptyReminder($now), $p('4x 10:00-21:00 60м Вода'));
$mid = at('2026-12-04', 900);
$pl = todayPlan($r, $mid);
ok(count($pl['times']) === 4 && min($pl['times']) > 900, 'посреди дня');
$r['today'] = $pl['raw'];
ok(!todayPlan($r, $mid + 3600)['changed'] && todayPlan($r, $mid + 3600)['times'] === $pl['times'], 'план стабилен');
ok(todayPlan(['count' => 5] + $r, $mid)['changed'] && todayPlan($r, at('2026-12-05', 1))['changed'], 'перегенерация');
$r2 = ['days' => [0], 'today' => ''] + $r; $pl = todayPlan($r2, $mid); $r2['today'] = $pl['raw'];
ok($pl['times'] === [] && !todayPlan($r2, $mid)['changed'], 'не тот день, без лишних записей');

// Срабатывание
$rep = array_merge(emptyReminder(0), ['kind' => 'repeat', 'times' => [540, 840], 'days' => [0, 1, 2, 3, 4]]);
$t9 = at('2026-12-04', 540);
ok(isDue($rep, $t9, null) && !isDue($rep, $t9 - 60, null) && isDue($rep, $t9 + 600, null) && !isDue($rep, $t9 + 1800, null), 'окно');
ok(!isDue(['last' => $t9] + $rep, $t9 + 60, null) && !isDue($rep, at('2026-12-05', 540), null), 'повторы/выходной');
ok(nextRun($rep, at('2026-12-04', 900), null) === at('2026-12-07', 540), 'следующий');

// Полный цикл с поддельными API
$db = []; $sent = []; $failNotion = false;
function page(string $id, array $props): array {
    foreach ($props as &$v) foreach (['title', 'rich_text'] as $k) if (isset($v[$k])) foreach ($v[$k] as &$t) $t['plain_text'] = $t['text']['content'];
    return ['id' => $id, 'url' => "https://n/$id", 'created_time' => '2026-12-01T00:00:00.000Z', 'properties' => $props];
}
$GLOBALS['HTTP_MOCK'] = function ($m, $url, $b) use (&$db, &$sent, &$failNotion) {
    json_encode($b, JSON_THROW_ON_ERROR);
    if (strpos($url, 'telegram')) { $sent[] = [basename($url), $b]; return [200, ['ok' => true, 'result' => true]]; }
    if (substr($url, -6) === '/query') return [200, ['results' => array_values(array_map('page', array_keys($db), $db)), 'has_more' => false]];
    if ($failNotion) return [500, ['message' => 'x']];
    if ($m === 'POST') { $id = str_pad(dechex(count($db) + 1), 32, 'a'); $db[$id] = $b['properties']; return [200, page($id, $db[$id])]; }
    $id = basename($url);
    if (!empty($b['in_trash'])) unset($db[$id]);
    if (isset($b['properties'])) $db[$id] = array_merge($db[$id], $b['properties']);
    return [200, page($id, $db[$id] ?? [])];
};
$msg = fn($t, $from = 7, $reply = null) => ['message' => ['message_id' => 1, 'text' => $t, 'from' => ['id' => $from], 'chat' => ['id' => $from, 'type' => 'private']] + ($reply ? ['reply_to_message' => ['text' => $reply]] : [])];
$press = fn($d) => ['callback_query' => ['id' => 'q', 'data' => $d, 'from' => ['id' => 7], 'message' => ['message_id' => 2, 'text' => 'карточка', 'chat' => ['id' => 7, 'type' => 'private']]]];
$last = function () use (&$sent) { return end($sent)[1]['text'] ?? ''; };
handleUpdate($msg('09:00 X', 9), $now); ok(!$sent, 'до /start молчит');
handleUpdate($msg('/start'), $now); ok(strpos($last(), 'Как создать') !== false, 'start');
$c = count($sent); handleUpdate($msg('/start', 9), $now); ok(count($sent) === $c, 'чужой игнорируется');
handleUpdate($msg('завтра 10:30 Позвонить <b>'), $now); $id = array_key_first($db);
ok(strpos($last(), 'Создано') !== false && strpos($last(), 'завтра 10:30') !== false && strpos($last(), '&lt;b&gt;') !== false, 'создание');
$t = at('2026-12-05', 630);
$cnt = function () use (&$sent) { return count(array_filter($sent, fn($s) => $s[0] === 'sendMessage' && strpos($s[1]['text'], '🔔') !== false)); };
tick($t - 60); ok($cnt() === 0, 'рано');
$failNotion = true; tick($t); $failNotion = false; ok($cnt() === 1, 'пришло');
tick($t + 60); ok($cnt() === 1, 'без повтора при сбое Notion');
ok($db[$id]['Активно']['checkbox'] === false, 'разовое выключилось');
handleUpdate($press("s10:$id"), $t + 120); tick($t + 660); ok($cnt() === 1, 'отложено: рано');
tick($t + 720); tick($t + 780); ok($cnt() === 2 && $db[$id]['Отложено до']['date'] === null, 'отложенное пришло один раз');
ok(strpos($last(), 'Напоминаю ещё раз') !== false && strpos($last(), 'Было назначено: сегодня в 10:30 (12 мин назад)') !== false, 'исходное время: ' . $last());
handleUpdate($press("zm:r:$id"), $t + 800); ok(strpos($last(), 'Когда напомнить') !== false, 'меню'); handleUpdate($press("zt:r:$id"), $t + 800); handleUpdate($msg('завтра 11:00'), $t + 800);
ok(strpos($last(), 'Напомню завтра 11:00') !== false && $db[$id]['Отложено до']['date']['start'] === '2026-12-06T11:00:00', 'своё время: ' . $last()); tick(at('2026-12-06', 660)); ok(strpos($last(), 'вчера в 10:30 (1 день назад)') !== false, 'на другой день: ' . $last());
handleUpdate($press("v:$id"), $t); ok(strpos($last(), "ID: $id") !== false, 'карточка');
handleUpdate($msg('пн-пт 08:30', 7, "ID: $id"), $t); ok($db[$id]['Тип']['select']['name'] === 'Повтор' && strpos($last(), 'Изменено') !== false, 'правка ответом');
handleUpdate($press("tg:$id"), $t); ok($db[$id]['Активно']['checkbox'] === false, 'пауза');
handleUpdate($msg('/list'), $t); ok(strpos($last(), '08:30 · по будням') !== false, 'list');
handleUpdate($msg('3x 10:00-21:00 Вода'), at('2026-12-05', 700)); handleUpdate($msg('/today'), at('2026-12-05', 700)); ok(substr_count($last(), 'Вода') === 3, 'today');
handleUpdate($press("dl:$id"), $t); ok(isset($db[$id]), 'спросил'); handleUpdate($press("dy:$id"), $t); ok(!isset($db[$id]), 'удалил');
ensureWebhook(); $c = count($sent); ensureWebhook(); ok(count($sent) === $c && strlen(state()['secret']) === 48, 'webhook один раз');
ok(!is_file($sf . '.log') || strpos(file_get_contents($sf . '.log'), 'Notion PATCH: 500') !== false, 'лог');
echo ($bad ? "FAILED $bad of $n" : "OK, $n проверок") . "\n";
exit($bad ? 1 : 0);
