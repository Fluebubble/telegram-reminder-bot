<?php
// Тесты без сети: php test/run.php
require dirname(__DIR__) . '/bot.php';
$fails = 0;
function ok(string $n, bool $c): void { global $fails; echo $c ? 'ok   ' : 'FAIL ', $n, "\n"; if (!$c) $fails++; }
$dir = sys_get_temp_dir() . '/gw' . getmypid();
mkdir($dir);
cfg(['BOT_TOKEN' => 't', 'NOTION_TOKEN' => 'n', 'DATA_DIR' => $dir] + require dirname(__DIR__) . '/config.example.php');
$sent = []; $db = []; $down = false; $mid = 100;
$page = function (string $w, string $tr, string $pos, array $o = []) use (&$db): string {
    $id = str_pad(dechex(count($db) + 1), 32, 'a', STR_PAD_LEFT);
    $rt = function ($s) { return ['rich_text' => $s === '' ? [] : [['plain_text' => $s]]]; };
    $db[$id] = ['id' => $id, 'url' => "https://notion/$id", 'properties' => [
        'Word' => ['title' => [['plain_text' => $w]]], 'Translate' => $rt($tr), 'Главный перевод' => ['formula' => ['string' => implode(', ', array_slice(explode(', ', $tr), 0, 3))]],
        'Часть речи' => ['formula' => ['string' => $pos]], 'Другие времена' => $rt($o['forms'] ?? ''), 'Пример использования' => $rt(''), 'Примечания' => $rt(''),
        'Priority' => ['checkbox' => false], 'Выучил?' => ['checkbox' => false], 'Сколько раз повторил' => ['number' => $o['n'] ?? null],
        'Knowledge Level' => ['number' => $o['lvl'] ?? null], 'Через сколько повторить?' => ['number' => $o['int'] ?? null], 'Repeated date' => ['date' => isset($o['date']) ? ['start' => $o['date']] : null],
        'Уровень RU→DE' => ['number' => null], 'Интервал RU→DE' => ['number' => $o['int2'] ?? null], 'Дата RU→DE' => ['date' => isset($o['date2']) ? ['start' => $o['date2']] : null],
    ]];
    return $id;
};
$GLOBALS['HTTP_MOCK'] = function (string $m, string $url, ?array $b) use (&$sent, &$db, &$down, &$mid): array {
    if (strpos($url, 'api.telegram.org')) { $sent[] = [basename($url), $b]; return [200, ['ok' => true, 'result' => ['message_id' => ++$mid]]]; }
    if ($down) return [503, ['message' => 'down']];
    if (strpos($url, '/query')) return [200, ['results' => array_values($db), 'has_more' => false]];
    if (strpos($url, '/children')) return [200, ['results' => [['type' => 'heading_3', 'heading_3' => ['rich_text' => [['plain_text' => 'Примеры использования:']]]], ['type' => 'paragraph', 'paragraph' => ['rich_text' => [['plain_text' => 'Beispiel <b>. Пример.']]]]]]];
    if ($m === 'PATCH') { $id = basename($url); foreach ($b['properties'] as $k => $v) $db[$id]['properties'][$k] = $v; return [200, $db[$id]]; }
    return [404, []];
};
$T = function (string $s): int { return (new DateTimeImmutable($s, new DateTimeZone(TZ)))->getTimestamp(); };
$say = function (string $t, int $now, int $uid = 1) use (&$sent) { $sent = []; handleUpdate(['message' => ['chat' => ['id' => $uid, 'type' => 'private'], 'from' => ['id' => $uid], 'text' => $t]], $now); };
$press = function (string $d, int $now, int $uid = 1) use (&$sent) { $sent = []; handleUpdate(['callback_query' => ['id' => 'q', 'data' => $d, 'from' => ['id' => $uid], 'message' => ['message_id' => state()['q']['mid'] ?? 5, 'chat' => ['id' => $uid, 'type' => 'private']]]], $now); };
$last = function (string $m = '') use (&$sent) { foreach (array_reverse($sent) as $x) if ($m === '' ? strpos($x[0], 'Message') : $x[0] === $m) return $x[1]; return null; };

// Интервалы
$w = ['d' => ['lvl' => 2, 'int' => null, 'date' => null], 'r' => ['lvl' => null, 'int' => null, 'date' => null], 'n' => 3, 'done' => false];
$path = []; for ($i = 0; $i < 7; $i++) { $w = answer($w, 'd', true, '2026-12-28'); $path[] = $w['d']['int']; }
ok('верно: 1→3→7→14→30→60→60', $path === [1, 3, 7, 14, 30, 60, 60] && $w['d']['lvl'] === 9 && $w['n'] === 10);
ok('одно направление ещё не «выучено»', !$w['done']);
$x = answer($w, 'd', false, '2026-12-28'); ok('ошибка: интервал 1, уровень −1', $x['d']['int'] === 1 && $x['d']['lvl'] === 8);
$w['r'] = ['lvl' => 5, 'int' => 60, 'date' => '2026-10-01']; ok('оба по 60: выучено', answer($w, 'r', true, '2026-12-28')['done']);
foreach ([[1, 'день'], [3, 'дня'], [7, 'дней'], [14, 'дней'], [30, 'дней'], [21, 'день']] as [$n, $s]) ok("$n $s", daysWord($n) === "$n $s");

// Сроки
$mk = function (array $d, array $r = []) { return ['w' => 'x', 'tr' => 'y', 'pos' => 'Глагол', 'done' => false, 'pri' => false, 'n' => 5, 'd' => $d + ['lvl' => 1, 'int' => 1, 'date' => null], 'r' => $r + ['lvl' => null, 'int' => null, 'date' => null]]; };
ok('срок наступил', isDue($mk(['int' => 3, 'date' => '2026-12-25']), 'd', '2026-12-28'));
ok('срок не наступил', !isDue($mk(['int' => 3, 'date' => '2026-12-26']), 'd', '2026-12-28'));
ok('RU→DE закрыто при 3 днях', !isDue($mk(['int' => 3, 'date' => '2026-12-01']), 'r', '2026-12-28'));
ok('RU→DE открыто при 7 днях', isDue($mk(['int' => 7, 'date' => '2026-12-27']), 'r', '2026-12-28'));
ok('не в тот же день в обе стороны', !isDue($mk(['int' => 7, 'date' => '2026-12-28']), 'r', '2026-12-28'));

// Первый запуск
$now = $T('2026-12-28 08:00');
$down = true; tick($now); ok('вебхук ставится', $last('setWebhook')['url'] === cfg()['WEBHOOK_URL'] && strlen(state()['secret']) === 48);
$say('/start', $now, 1); ok('пока слов нет, просит подождать', strpos($last()['text'], 'Загружаю') === 0 && isset($last()['reply_markup']['keyboard']));
$sent = []; tick($now); tick($now + 60); ok('об ошибке Notion говорит один раз', count(array_filter($sent, function ($x) { return $x[0] === 'sendMessage'; })) === 1 && strpos($last()['text'], '503') !== false);
$down = false;
$say('/start', $now, 2); ok('чужому не отвечает', !$sent && state()['owner'] === '1');
$v = ['понятие, термин', 'чувство, ощущение', 'район, округ', 'взнос, вклад', 'лифт, подъемник', 'термин, слово', 'власть, чин', 'взлом, кража'];
foreach (['der Begriff', 'das Gefühl', 'der Bezirk', 'der Beitrag', 'der Aufzug', 'das Wort', 'das Amt', 'der Einbruch'] as $i => $n) $page($n, $v[$i], 'Существительное', ['n' => 3, 'lvl' => 1, 'int' => 1, 'date' => '2026-12-20', 'forms' => 'x⁴ · y']);
$sicher = $page('sicher', 'безопасный, точно', 'Прилагательное', ['n' => 9, 'lvl' => 4, 'int' => 14, 'date' => '2026-12-26']);
$page('понятие, термин', '', 'Русская карточка');
for ($i = 0; $i < 10; $i++) $page("neu$i", "новое$i", 'Глагол', ['int' => 1, 'date' => '2026-12-26']);
$sent = []; tick($now + 120); ok('слова загрузились, бот здоровается', strpos($last()['text'], 'В базе 19 слов') !== false);
$c = counts(words()['items'], '2026-12-28'); ok('подсчёт', $c === ['all' => 19, 'done' => 0, 'new' => 10, 'd' => 8, 'r' => 1]);

// Варианты
$good = true; $items = words()['items']; $ids = array_keys($items);
for ($i = 0; $i < 200; $i++) { $o = options($items, $ids[0]); $m = []; foreach ($o as $k) $m = array_merge($m, meanings($items[$k]['full'])); if (count($o) !== 4 || !in_array($ids[0], $o, true) || count($m) !== count(array_unique($m))) $good = false; }
ok('4 варианта без общих значений', $good);

// План дня
$plan = state()['plan']['times']; ok('5 случайных времён 9–21 с паузой от 30 минут', count($plan) === 5 && $plan[0] >= 540 && $plan[4] <= 1260 && min(array_map(function ($a, $b) { return $b - $a; }, array_slice($plan, 0, 4), array_slice($plan, 1))) >= 30);
$at = function (int $m) use ($T) { return $T('2026-12-28 ' . sprintf('%02d:%02d', intdiv($m, 60), $m % 60)); };
$sent = []; tick($at($plan[0]) - 60); ok('раньше времени молчит', $last('sendMessage') === null);
tick($at($plan[0])); ok('вопрос приходит вовремя', $last('sendMessage') !== null && isset(state()['q']));
$sent = []; tick($at($plan[1])); ok('без ответа второй не приходит', $last('sendMessage') === null);

// Ответ
$q = state()['q']; $before = words()['items'][$q['id']]; $t = $at($plan[1]) + 60;
if ($q['type'] === 'choice') { $press("a:{$q['k']}:" . array_search($q['id'], $q['opts'], true), $t); } else { $press("s:{$q['k']}", $t); ok('показывает ответ', isset(state()['q'])); $press("g:{$q['k']}:1", $t); }
$f = FIELDS[$q['dir']]; $pg = $db[$q['id']]['properties'];
ok('верный ответ записан в Notion', $pg[$f['lvl']]['number'] === ($before[$q['dir']]['lvl'] ?? 0) + 1 && $pg[$f['date']]['date']['start'] === '2026-12-28' && $pg['Сколько раз повторил']['number'] === $before['n'] + 1 && empty(state()['pending']));
ok('карточка с примером, без битого HTML', strpos($last('editMessageText')['text'], '✅ Верно') === 0 && strpos($last('editMessageText')['text'], 'Beispiel &lt;b&gt;') !== false);
$h = state()['hist']['2026-12-28']; $press("g:{$q['k']}:1", $t); $press("a:{$q['k']}:0", $t); ok('повторное нажатие не засчитывается', state()['hist']['2026-12-28'] === $h);

// Notion недоступен
$say(B_NOW, $t); $q = state()['q']; $down = true;
$press("s:{$q['k']}", $t); $press("g:{$q['k']}:0", $t); ok('Notion лежит: ответ сохранён и ждёт', isset(state()['pending'][$q['id']]) && strpos($last('editMessageText')['text'], '❌') === 0);
$down = false; tick($t + 60); ok('потом дописан', empty(state()['pending']) && $db[$q['id']]['properties'][FIELDS[$q['dir']]['int']]['number'] === 1);

// Тренировка
$press('train', $t); $n = 0; $seen = [];
ok('тренировка началась', state()['q']['mode'] === 'train');
$sent = []; tick($at(state()['plan']['times'][0] ?? 1259)); ok('во время тренировки случайные молчат', $last('sendMessage') === null);
while (($q = state()['q'] ?? null) && $n < 30) { $n++; $seen[] = $q['id']; $press("g:{$q['k']}:" . ($n % 2), $t); $press('next', $t); }
ok("тренировка: $n слов без повторов и итог", $n === 10 && count(array_unique($seen)) === 10 && strpos($last('editMessageText')['text'], 'Верно: 5 из 10') !== false && !isset(state()['train']));
$press('train', $t); $q = state()['q']; $press("a:{$q['k']}:x", $t); ok('«Не знаю» = ошибка', strpos($last('editMessageText')['text'], '❌') === 0);
$press('end', $t); ok('можно закончить раньше', strpos($last('editMessageText')['text'], 'из 1') !== false);
for ($i = 0; $i < 30 && ask('now', $t); $i++) { $q = state()['q']; $press("g:{$q['k']}:1", $t); }
ok('новых слов за день ровно 7', state()['hist']['2026-12-28']['new'] === 7);
$say(B_NOW, $t); ok('всё повторено', strpos($last('sendMessage')['text'], '🎉') === 0);

// Настройки и статистика
$say(B_STATS, $t); ok('статистика', strpos($last()['text'], 'новых слов 7 из 7') !== false && strpos($last()['text'], 'Дней подряд:</b> 1') !== false);
$say(B_SET, $t); ok('настройки', count($last()['reply_markup']['inline_keyboard']) === 9);
$press('+:count', $t); ok('больше вопросов', setting('count') === 6); $press('-:count', $t);
for ($i = 0; $i < 30; $i++) $press('+:from', $t); ok('начало не заходит за конец', setting('from') === 20);
for ($i = 0; $i < 30; $i++) $press('-:from', $t); $press('type', $t); ok('тип заданий', setting('type') === 'choice');
$press('pause:1', $t); ok('пауза до завтра', paused('2026-12-28') && !paused('2026-12-29'));
$press('pause:x', $t); $sent = []; $d2 = $T('2026-12-30 00:05'); tick($d2); foreach (state()['plan']['times'] as $m) tick($T('2026-12-30') + $m * 60); ok('на паузе молчит', $last('sendMessage') === null);
$press('pause:0', $T('2026-12-30 12:00')); $sent = []; tick($T('2026-12-30') + state()['plan']['times'][0] * 60); $a = state()['q'];
ok('после паузы снова спрашивает', $last('sendMessage') !== null);
$n1 = $T('2026-12-31 08:00'); tick($n1); $sent = []; tick($T('2026-12-31') + state()['plan']['times'][0] * 60);
ok('вчерашний вопрос заменяется новым', state()['q']['k'] !== $a['k'] && $last('deleteMessage')['message_id'] === $a['mid']);
$press('sync', $n1); unset($db[$sicher]); $sent = []; tick($n1 + 60); ok('обновление убирает удалённые слова', strpos($last('sendMessage')['text'], 'обновлены: 18') !== false);
ok('ошибки в журнале только от «лежащего» Notion', !preg_match('/^(?!.*(503|down)).+$/m', (string) @file_get_contents("$dir/error.log")));
array_map('unlink', glob("$dir/*")); rmdir($dir);
echo $fails ? "\nУпало: $fails\n" : "\nВсё прошло\n";
exit($fails ? 1 : 0);
