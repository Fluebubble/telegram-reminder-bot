<?php
// Тесты на сохранённых страницах от 27.12.2026: php test/run.php [--show]
date_default_timezone_set('Europe/Berlin');
require dirname(__DIR__) . '/bot.php';
$F = __DIR__ . '/fixtures/';
$fails = 0;
function ok(string $n, bool $c): void { global $fails; echo $c ? 'ok   ' : 'FAIL ', $n, "\n"; if (!$c) $fails++; }
$sent = []; $down = []; $mid = 100; $cancel = false;
$GLOBALS['HTTP_MOCK'] = function (string $url, ?array $post) use ($F, &$sent, &$down, &$mid, &$cancel): string {
    foreach ($down as $d) if (strpos($url, $d) !== false) throw new RuntimeException("$d: HTTP 503");
    if (strpos($url, 'api.telegram.org') !== false) {
        $m = basename($url); if ($m === 'getChatMember') return json_encode(['ok' => true, 'result' => ['status' => $post['chat_id'] == -300 ? 'creator' : 'left']]); $mid++; $sent[] = [$m, $post];
        return json_encode(['ok' => true, 'result' => ['message_id' => $mid, 'poll' => ['id' => 'P1']]]);
    }
    if (strpos($url, 'events-od.php')) return file_get_contents($F . 'stadt.json');
    if (preg_match('~/koeln/veranstaltungen/(?:\?from=(\d+))?$~', $url, $m)) { $f = $F . 'mvp' . ((int) ($m[1] ?? 0) / 40) . '.html'; return is_file($f) ? file_get_contents($f) : ''; }
    if ($cancel) return '"eventStatus":"https:\/\/schema.org\/EventCancelled"';
    $h = ''; for ($i = 27; $i <= 31; $i++) $h .= " $i. Dezember 2026, 19:00 Uhr "; for ($i = 1; $i <= 5; $i++) $h .= " $i. Januar 2027, 19:00 Uhr ";
    return $h;
};
$sf = tempnam(sys_get_temp_dir(), 'dg');
cfg(['BOT_TOKEN' => 't', 'STATE_FILE' => $sf] + require dirname(__DIR__) . '/config.example.php');
$at = function (string $t) { return new DateTimeImmutable($t); };
$go = function (string $t) use (&$sent, $at) { $sent = []; tick($at($t)); return $sent; };
$of = function (string $m) use (&$sent) { return array_values(array_map(function ($x) { return $x[1]; }, array_filter($sent, function ($x) use ($m) { return $x[0] === $m; }))); };
$press = function (string $data, int $uid, string $name, string $t, $chat = -100) use ($at, &$sent) { $sent = []; handleUpdate(['callback_query' => ['id' => 'q', 'data' => $data, 'from' => ['id' => $uid, 'first_name' => $name], 'message' => ['chat' => ['id' => $chat]]]], $at($t)); };
$pm = function (int $uid, string $text) use ($at, &$sent) { $sent = []; handleUpdate(['message' => ['chat' => ['id' => $uid, 'type' => 'private'], 'from' => ['id' => $uid], 'text' => $text]], $at('2026-12-28 10:00')); };
$add = function (int $uid, int $chat) use ($at, &$sent) { $sent = []; handleUpdate(['my_chat_member' => ['chat' => ['id' => $chat, 'type' => 'supergroup'], 'from' => ['id' => $uid], 'old_chat_member' => ['status' => 'left'], 'new_chat_member' => ['status' => 'member']]], $at('2026-12-28 10:00')); };

$go('2026-12-28 09:00'); ok('webhook ставится', count($of('setWebhook')) === 1);
$go('2026-12-28 13:00'); ok('без группы молчит', !$sent);
$pm(1, '/start'); ok('первый /start = владелец', state()['owner'] === '1');
$pm(2, '/start'); ok('чужим не отвечает', !$sent);
$add(2, -666); ok('чужая группа не подключается', empty(state()['chat']) && !$sent);
$add(1, -100); ok('группа владельца подключается', state()['chat'] === '-100');
$down = ['mvp.de']; $go('2026-12-28 09:59'); $down = []; $sent = [];
handleUpdate(['message' => ['chat' => ['id' => -100, 'type' => 'supergroup'], 'from' => ['id' => 1], 'text' => '/here']], $at('2026-12-28 10:00'));
state(function ($s) { unset($s['ev'], $s['shown'], $s['board'], $s['sent']); return $s; });
$go('2026-12-28 10:02'); $board = $of('sendMessage')[0] ?? null;
ok('афиша создана без звука и закреплена', count($sent) === 2 && $board['disable_notification'] && count($of('pinChatMessage')) === 1 && $of('pinChatMessage')[0]['disable_notification']);
$n = count(array_merge(...$board['reply_markup']['inline_keyboard']));
ok("в афише $n событий, у каждого ссылка", $n === 10 && substr_count($board['text'], '>Подробнее') === $n);
$d = new DOMDocument(); ok('разметка корректна', $d->loadXML('<r>' . $board['text'] . '</r>'));
ok('нет прошедших, туров, других городов', !preg_match('/Fire In The Attic|abgesagt|Brauhaus|Gutschein|Pulheim|Burscheid/iu', $board['text']));
$go('2026-12-28 10:04'); ok('без изменений молчит', !$sent);
$down = ['mvp.de']; $go('2026-12-28 13:00'); ok('сбой источника: ждёт', empty(state()['sent']) || !$sent); $down = [];
$go('2026-12-28 13:10'); ok('днём новых сообщений нет', !$of('sendMessage'));
$ended = ''; foreach (state()['board']['ids'] as $k => $_) if (state()['ev'][$k]['day'] === '2026-12-28' && state()['ev'][$k]['time'] === '19:00') $ended = $k;
$go('2026-12-28 19:02'); $ed = $of('editMessageText');
ok('начавшееся событие убрано правкой', $ended !== '' && count($sent) === 1 && strpos($ed[0]['text'], esc(shortTitle(state()['ev'][$ended]))) === false);
$go('2026-12-29 13:00'); $n = count(state()['board']['ids']); $tue = $of('editMessageText')[0] ?? null;
ok("на следующий день пополнено до $n, без нового сообщения", $n === 10 && $tue && !$of('sendMessage'));

$id = ''; foreach (state()['ev'] as $k => $e) if ($e['day'] === '2026-12-30' && $e['time'] === '19:00') $id = $k;
ok('есть событие на среду', $id !== '');
$press("c:$id", 5, 'Аня', '2026-12-29 14:00'); ok('номер открывает карточку', count($of('sendMessage')) === 1);
$press("c:$id", 6, 'Макс', '2026-12-29 14:01'); ok('вторая карточка не создаётся', !$of('sendMessage') && $of('answerCallbackQuery')[0]['show_alert'] === true);
$press("g:$id", 5, 'Аня', '2026-12-29 14:02'); $go('2026-12-29 14:04'); $ed = $of('editMessageText')[0]['text'] ?? '';
ok('афиша: «уже собираемся» и счётчик', strpos($ed, 'Уже собираемся') !== false && strpos($ed, 'идут: 1') !== false);
$go('2026-12-29 18:00'); ok('один человек: не напоминает', !$of('sendMessage'));
$press("g:$id", 6, 'Макс <b>', '2026-12-29 18:01'); $card = $of('editMessageText')[0];
ok('имена в карточке, спецсимволы безопасны', strpos($card['text'], 'Идут (2):</b> Аня, Макс &lt;b&gt;') !== false);
$press("m:$id", 7, 'Лена', '2026-12-29 18:02'); $card = $of('editMessageText')[0]; ok('«думают» отдельно', strpos($card['text'], 'Думают (1):</b> Лена') !== false);
$press("g:$id", 8, 'Чужой', '2026-12-29 18:02', -777); ok('кнопки вне группы не работают', !isset(state()['ev'][$id]['who']['8']));
$go('2026-12-29 18:04'); $eve = $of('sendMessage')[0] ?? null; ok('напоминание накануне', $eve && strpos($eve['text'], 'Завтра идём') !== false && strpos($eve['text'], 'tg://user?id=5') !== false && strpos($eve['text'], 'id=7') === false);
$go('2026-12-29 18:06'); ok('не повторяется', !$sent);
$go('2026-12-30 13:00');
$cancel = true; $go('2026-12-30 16:00'); $soon = $of('sendMessage')[0] ?? null; ok('за 3 часа: отмена замечена', strpos($soon['text'] ?? '', 'отменили') !== false); $cancel = false;

$go('2026-12-31 13:00'); $thu = $of('sendMessage')[0]; $poll = $of('sendPoll')[0] ?? null;
ok('четверг: одна подборка и опрос, без звука', count($of('sendMessage')) === 1 && $poll && $thu['disable_notification'] && !$poll['is_anonymous'] && count($poll['options']) <= 7);
ok('длина до 4096', mb_strlen(strip_tags($thu['text'])) < 4096);
ok('варианты до 100 знаков', max(array_map(function ($o) { return mb_strlen($o['text']); }, $poll['options'])) <= 100);
ok('только выходные', !preg_match('/сегодня|чт 31/u', $thu['text']));
$go('2026-12-31 13:02'); ok('второй раз не шлёт', !$of('sendMessage') && !$of('sendPoll'));
foreach ([5 => [0, 1], 6 => [1], 7 => [1, 6]] as $u => $o) handleUpdate(['poll_answer' => ['poll_id' => 'P1', 'user' => ['id' => $u, 'first_name' => "U$u"], 'option_ids' => $o]], $at('2026-12-31 15:00'));
$go('2027-01-01 11:00'); $win = $of('sendMessage'); ok('карточка победителя опроса', count($win) === 1 && strpos($win[0]['text'], 'голосов: 3') !== false && strpos($win[0]['text'], 'U5, U6, U7') !== false);
$gone = true; $sent = []; $save = $GLOBALS['HTTP_MOCK'];
$GLOBALS['HTTP_MOCK'] = function ($u, $p) use ($save) { if (strpos($u, 'editMessageText')) throw new RuntimeException('HTTP 400 message to edit not found'); return $save($u, $p); };
$go('2027-01-01 19:30'); ok('афишу удалили: создаёт и закрепляет заново', count($of('sendMessage')) === 1 && count($of('pinChatMessage')) === 1); $GLOBALS['HTTP_MOCK'] = $save;
$go('2027-01-05 09:00'); ok('прошедшее удалено с именами', !isset(state()['ev'][$id]));
$pm(1, '/preview'); $go('2027-01-05 10:00'); $pv = $of('sendMessage'); ok('/preview только владельцу', count($pv) === 1 && $pv[0]['chat_id'] === '1' && !isset($pv[0]['reply_markup']));
$down = ['mvp.de', 'stadt-koeln']; $go('2027-01-05 14:00'); ok('всё лежит: ничего не шлёт', !$of('sendMessage'));
handleUpdate(['message' => ['chat' => ['id' => -100, 'type' => 'group'], 'migrate_to_chat_id' => -200]], $at('2027-01-02 15:00')); ok('смена номера группы', state()['chat'] === '-200');
ok('время из schema.org по нужной дате', startTime('{"startDate":"2026-12-28T20:15:00+01:00"},{"startDate":"2027-05-19T19:00:00+02:00"}', '2027-05-19') === '19:00');
// Настройки
$set = function (string $c, int $uid = 1, $chat = 1) use (&$sent, $at) { $sent = []; handleUpdate(['callback_query' => ['id' => 'q', 'data' => "s:$c", 'from' => ['id' => $uid, 'first_name' => 'X'], 'message' => ['message_id' => 9, 'chat' => ['id' => $chat]]]], $at('2026-12-28 10:00')); };
$down = []; state(function ($s) { unset($s['ev'], $s['shown'], $s['board'], $s['sent'], $s['posted'], $s['poll'], $s['ask']); return $s; });
$pm(2, '/settings'); ok('чужому настроек не показывает', !$sent);
$pm(1, '/settings'); $menu = $of('sendMessage')[0]; ok('меню настроек', count($menu['reply_markup']['inline_keyboard']) === 12);
$set('pause', 2, 2); ok('чужой настройки не меняет', empty(state()['set']));
$set('pause', 1, -200); ok('в группе настройки не меняются', empty(state()['set']));
$set('at:30'); ok('время 13:30, меню перерисовано', opt()['SEND_AT'] === '13:30' && strpos(json_encode($of('editMessageText')[0]), '13:30') !== false);
for ($i = 0; $i < 30; $i++) $set('at:30'); ok('время не позже 21:00', opt()['SEND_AT'] === '21:00');
for ($i = 0; $i < 30; $i++) $set('at:-30'); ok('и не раньше 08:00', opt()['SEND_AT'] === '08:00');
$secs = function () { $x = []; foreach (array_keys(state()['board']['ids']) as $i) $x[state()['ev'][$i]['sec']] = 1; return $x; };
$set('now'); $go('2026-12-28 07:00'); $full = $secs();
ok('ручное обновление не отменяет плановое', empty(state()['sent']) && isset($full['music'], $full['stage']));
$set('sec:music'); $go('2026-12-28 07:02'); ok('раздел выключен: концерты ушли из афиши', !isset($secs()['music']) && $of('editMessageText'));
foreach (['stage', 'expo', 'free'] as $k) $set("sec:$k"); ok('последний раздел не выключается', count(opt()['OFF']) === 3);
foreach (['music', 'stage', 'expo'] as $k) $set("sec:$k");
$set('price'); $go('2026-12-28 07:04'); $mx = 0; foreach (array_keys(state()['board']['ids']) as $i) $mx = max($mx, priceNum(state()['ev'][$i])); ok("цена до 20: самое дорогое $mx", $mx > 0 && $mx <= 20);
for ($i = 0; $i < 3; $i++) $set('price'); ok('цена снова любая', opt()['MAX_PRICE'] === 0);
for ($i = 0; $i < 20; $i++) $set('size:-1'); $go('2026-12-28 07:06'); ok('размер афиши 3', count(state()['board']['ids']) === 3);
for ($i = 0; $i < 20; $i++) $set('size:1'); $set('city'); $set('city'); $go('2026-12-30 07:08'); $tw = array_filter(array_map(function ($i) { return state()['ev'][$i]['town'] ?? ''; }, array_keys(state()['board']['ids']))); 
ok('размер 15', count(state()['board']['ids']) === 15 && opt()['CITIES'] === '/./u');
$set('city');
foreach (['music', 'stage', 'free'] as $k) $set("sec:$k"); $go('2026-12-30 07:10'); ok('только выставки: ' . count(state()['board']['ids']), array_keys($secs()) === ['expo'] && count(state()['board']['ids']) >= 3);
foreach (['music', 'stage', 'free'] as $k) $set("sec:$k");
$set('pause'); $go('2026-12-31 13:00'); ok('на паузе в группу ничего', !$sent);
$set('pause'); $set('day'); $go('2026-12-31 13:02'); ok('день опроса пятница: в четверг опроса нет', !$of('sendPoll'));
$go('2027-01-01 13:00'); ok('в пятницу есть, на эти же выходные', count($of('sendPoll')) === 1 && strpos($of('sendMessage')[0]['text'], '1 января – 3 января') !== false);
ok('среда: пт–вс той же недели', weekendDays('2026-12-30') === ['2027-01-01', '2027-01-03']);
// Подключение группы в любом порядке
$reset = function () { state(function ($s) { unset($s['chat'], $s['seen'], $s['thread'], $s['board'], $s['ask']); return $s; }); };
$grp = function (array $m, int $chat) use ($at) { handleUpdate(['message' => $m + ['chat' => ['id' => $chat, 'type' => 'supergroup'], 'from' => ['id' => 50], 'text' => 'привет']], $at('2026-12-28 10:00')); };
$reset(); state(function ($s) { unset($s['owner']); return $s; }); $add(1, -300); ok('добавили до /start: ждёт', empty(state()['chat']));
$pm(1, '/start'); ok('после /start группа подключилась сама', (state()['chat'] ?? '') === '-300');
$reset(); $grp([], -300); ok('подключается по любому сообщению', (state()['chat'] ?? '') === '-300');
$reset(); $grp([], -666); ok('чужая группа по сообщению не подключается', empty(state()['chat']));
$reset(); $grp(['text' => '/here', 'sender_chat' => ['id' => -300]], -300); ok('/here от анонимного админа', (state()['chat'] ?? '') === '-300');
$reset(); $grp(['text' => '/here', 'sender_chat' => ['id' => -666]], -666); ok('/here из чужой группы не работает', empty(state()['chat']));
$reset(); $add(1, -300); handleUpdate(['my_chat_member' => ['chat' => ['id' => -300, 'type' => 'supergroup'], 'from' => ['id' => 1], 'old_chat_member' => ['status' => 'member'], 'new_chat_member' => ['status' => 'left']]], $at('2026-12-28 10:00')); ok('удалили из группы: отключается', empty(state()['chat']));
array_map('unlink', glob("$sf*")); @unlink(dirname(__DIR__) . '/error.log');
if (in_array('--show', $argv, true)) {
    foreach ($menu['reply_markup']['inline_keyboard'] as $row) echo '[ ', implode(' | ', array_column($row, 'text')), " ]\n";
    foreach ([$board['text'], $ed, $card['text'], $eve['text'], $thu['text'], $win[0]['text']] as $t) echo "\n==========\n", html_entity_decode(strip_tags($t), ENT_QUOTES), "\n";
    echo "\n", implode("\n", array_column($poll['options'], 'text')), "\n";
}
echo $fails ? "\nОшибок: $fails\n" : "\nВсё в порядке\n";
exit($fails ? 1 : 0);
