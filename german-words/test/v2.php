<?php
// Тесты версии 2 без сети: php test/v2.php
require dirname(__DIR__) . '/bot.php';
$fails = 0;
function ok(string $n, bool $c): void { global $fails; echo $c ? 'ok   ' : 'FAIL ', $n, "\n"; if (!$c) $fails++; }
$dir = sys_get_temp_dir() . '/gv' . getmypid();
mkdir($dir);
cfg(['BOT_TOKEN' => 't', 'NOTION_TOKEN' => 'n', 'GEMINI_KEY' => 'g', 'DATA_DIR' => $dir] + require dirname(__DIR__) . '/config.example.php');

// Сверка текста
$W = function (string $w, string $tr, string $pos = 'Глагол', array $d = [], array $r = []) { return ['w' => $w, 'full' => $tr, 'tr' => $tr, 'forms' => '', 'ex' => '', 'note' => '', 'pos' => $pos, 'pri' => false, 'done' => false, 'n' => 3, 'url' => 'https://n/x', 'd' => $d + ['lvl' => 1, 'int' => 1, 'date' => '2026-12-20'], 'r' => $r + ['lvl' => null, 'int' => null, 'date' => null]]; };
$all = [$W('liegen', 'лежать'), $W('legen', 'класть'), $W('der Aufzug', 'лифт', 'Существительное'), $W('sich er·holen (von)', 'отдыхать'), $W('die Prüfung', 'экзамен, проверка', 'Существительное')];
$de = function (string $in, int $i) use ($all) { $c = checkDe($in, $all[$i], $all); return ($c['ok'] ? 'ok' : ($c['near'] ? 'near' : 'no')) . ($c['note'] !== '' ? '+' : ''); };
foreach ([['legen', 1, 'ok'], ['liegen', 1, 'no'], ['der Aufzug', 2, 'ok'], ['der aufzug', 2, 'ok+'], ['Aufzug', 2, 'near+'], ['die Aufzug', 2, 'near+'], ['der Aufzog', 2, 'ok+'], ['sich erholen', 3, 'ok'], ['erholen', 3, 'ok+'], ['die Pruefung', 4, 'ok'], ['die Prüfing', 4, 'ok+'], ['das Haus', 4, 'no']] as [$in, $i, $want]) ok("«{$in}» → $want", $de($in, $i) === $want);
ok('по-русски: любое значение, ё и опечатка', checkRu('проверка', $all[4])['ok'] && checkRu('Экзамэн', $all[4])['ok'] && !checkRu('лифт', $all[4])['ok'] && checkRu('самолет', $W('x', 'самолёт'))['ok']);
ok('уровни слова', [wordLevel($W('a', 'б')), wordLevel($W('a', 'б', '', ['int' => 3])), wordLevel($W('a', 'б', '', ['int' => 7])), wordLevel($W('a', 'б', '', ['int' => 7], ['int' => 3, 'date' => 'x'])), wordLevel($W('a', 'б', '', ['int' => 14], ['int' => 14, 'date' => 'x']))] === [1, 2, 3, 4, 5]);

// Сайт
$verb = '<html><body><section class="rBox"><span class="bZrt">A1</span><h2></h2></section><section><div class="vTbl"><h2>Презенс</h2><table><tr><td>ich</td><td>geb<u>e</u></td><td>ab</td></tr><tr><td>du</td><td>g<b>i</b>bst</td><td>ab⁶</td></tr></table></div></section>'
    . '<section><h2>Примеры</h2><ul><li><span><q>Gib</q></span> das <q>ab</q> . <a><svg></svg></a><br><span>Give it back.</span></li></ul></section><section><h2>Значения</h2><ul><li><i>jemandem etwas geben</i></li></ul></section>'
    . '<section><h2>Предлоги</h2><ul><li>etwas an <g>jemanden</g> ab</li></ul></section><dl><dd lang="ru"><span class="vLng"><img alt="Русский">Р</span><span>отдавать, отда́ть, отдать</span></dd></dl></body></html>';
$p = parseSite($verb, 'abgeben');
ok('страница глагола', $p['level'] === 'A1' && $p['ru'] === ['отдавать', 'отда́ть'] && $p['forms']['Презенс'] === ['ich gebe ab', 'du gibst ab'] && $p['ex'] === ['Gib das ab. — Give it back.'] && $p['defs'] === ['jemandem etwas geben'] && $p['prep'] === ['etwas an jemanden ab']);
$list = '<html><body><div class="bTrf"><p class="rU6px">damals</p><span class="bZrt">A2</span><p class="rInf rU3px rNt">zu jener Zeit</p><p class="rU3px rNt">» Damals war alles anders .</p></div></body></html>';
$p = parseSite($list, 'damals'); ok('наречие из списка', $p['level'] === 'A2' && $p['defs'] === ['zu jener Zeit'] && $p['ex'] === ['Damals war alles anders.']);
ok('пустая страница', parseSite('<html><body>Ой</body></html>', 'x') === null);
ok('что ищем на сайте', siteWord('sich er·holen (von)') === 'erholen' && siteWord('der Aufzug') === 'Aufzug' && siteWord('auf jeden Fall') === null);

// Бот целиком
$sent = []; $ai = []; $aiDown = false; $made = []; $patched = []; $mid = 100; $asked = 0;
$GLOBALS['HTTP_MOCK'] = function (string $m, string $url, ?array $b) use (&$sent, &$ai, &$aiDown, &$made, &$patched, &$mid, &$asked, $verb): array {
    if (strpos($url, 'telegram')) { $sent[] = [basename($url), $b]; return [200, ['ok' => true, 'result' => ['message_id' => ++$mid]]]; }
    if ($m === 'HTML') return [200, ['html' => $verb]];
    if (strpos($url, 'googleapis')) { $asked++; if ($aiDown) return [503, ['error' => ['message' => 'down']]]; return [200, ['candidates' => [['content' => ['parts' => [['text' => json_encode(array_shift($ai), JSON_UNESCAPED_UNICODE)]]]]]]]; }
    if ($m === 'POST' && substr($url, -6) === '/pages') { $made[] = $b; return [200, ['id' => str_repeat('b', 32), 'url' => 'https://n/b', 'properties' => $b['properties'] + ['Часть речи' => ['formula' => ['string' => 'Существительное']]]]]; }
    if ($m === 'PATCH') { $patched[] = [$url, $b]; return [200, []]; }
    return [200, ['results' => [], 'has_more' => false]];
};
$items = []; foreach ($all as $i => $w) $items[str_pad((string) $i, 32, 'a')] = $w;
words(function () use ($items) { return ['items' => $items, 'at' => time(), 'full' => time()]; });
state(function () { return ['owner' => '1']; });
$T = (new DateTimeImmutable('2027-01-02 12:00', new DateTimeZone(TZ)))->getTimestamp();
$say = function (string $t, array $x = []) use (&$sent, $T) { $sent = []; handleUpdate($x + ['message' => ['chat' => ['id' => 1, 'type' => 'private'], 'from' => ['id' => 1], 'text' => $t]], $T); };
$press = function (string $d) use (&$sent, $T) { $sent = []; handleUpdate(['callback_query' => ['id' => 'q', 'data' => $d, 'from' => ['id' => 1], 'message' => ['message_id' => state()['q']['mid'] ?? state()['t']['mid'] ?? 5, 'chat' => ['id' => 1, 'type' => 'private']]]], $T); };
$last = function () use (&$sent) { foreach (array_reverse($sent) as $x) if (isset($x[1]['text'], $x[1]['chat_id'])) return $x[1]['text']; return ''; };
$keys = function () use (&$sent) { $o = []; foreach (array_reverse($sent) as $x) if (isset($x[1]['reply_markup']['inline_keyboard'])) { foreach ($x[1]['reply_markup']['inline_keyboard'] as $r) foreach ($r as $b) $o[] = $b['callback_data'] ?? 'url'; break; } return $o; };
$q = function (int $i, string $d) use ($items, $T) { $id = str_pad((string) $i, 32, 'a'); $x = ['k' => 'kk' . random_int(100, 999), 'id' => $id, 'dir' => $d, 'type' => 'type', 'opts' => [], 'mode' => 'now', 'at' => $T, 'mid' => 7, 'text' => 'Вопрос']; words(function ($c) use ($id, $items) { $c['items'][$id] = $items[$id]; return $c; }); state(function ($s) use ($x) { unset($s['t']); $s['q'] = $x; return $s; }); return $x; };

$x = $q(4, 'r'); $say('die Prüfung'); ok('ответ текстом засчитан', strpos($last(), '✅') === 0 && words()['items'][$x['id']]['r']['int'] === 1 && !isset(state()['q']));
$x = $q(4, 'r'); $say('der Prüfung'); ok('неверный артикль — ошибка без запроса к ИИ', strpos($last(), '❌') === 0 && strpos($last(), 'артикль') !== false && $asked === 0);
$press("fix:{$x['k']}"); ok('«я был прав» исправляет', strpos($last(), 'Засчитано') !== false && words()['items'][$x['id']]['r']['lvl'] === 1); $press("fix:{$x['k']}"); ok('второй раз не срабатывает', $last() === '');
$x = $q(4, 'r'); $ai = [['verdict' => 'synonym', 'note' => '']]; $say('der Test'); ok('синоним: вопрос остаётся открытым', isset(state()['q']) && strpos($last(), 'другое слово') !== false);
$press("h:{$x['k']}"); ok('подсказка', strpos($last(), 'Pr…') !== false);
$x = $q(4, 'd'); $ai = [['verdict' => 'ok', 'note' => 'Тоже годится.']]; $say('испытание'); ok('ИИ засчитал другой перевод', strpos($last(), '✅') === 0);
$x = $q(4, 'd'); $aiDown = true; $say('испытание'); ok('ИИ недоступен: ошибка с кнопкой «Засчитать»', strpos($last(), '❌') === 0 && in_array("fix:{$x['k']}", $keys(), true)); $aiDown = false;

// Предложения
$S = function (string $ru, string $de, string $gap) { return ['n' => 1, 'ru' => $ru, 'de' => $de, 'alt' => ['Ich muss heute die Prüfung machen.'], 'gap' => $gap]; };
$ai = [['items' => [$S('Я делаю экзамен сегодня.', 'Ich mache heute die Prüfung.', 'Prüfung'), $S('кривое', 'нет', 'x')]]];
$press('sent'); $t = state()['t']; ok('сборка: слова перемешаны, плохое предложение отброшено', $t['kind'] === 'build' && count($t['toks']) === 5 && count(pool()['s']) === 0);
foreach (explode(' ', 'Ich mache heute die Prüfung') as $w) $press("w:{$t['k']}:" . array_search($w, $t['toks'], true));
ok('сборка верна', strpos($last(), '✅') === 0 && state()['sk']['log'] === [1] && state()['ses']['n'] === 1);
$press('save'); ok('предложение дописано в Notion', count($patched) > 0 && strpos(end($patched)[0], '/children') !== false);
$set = function (int $n, array $s) use ($T) { state(function ($x) use ($n) { $x['sk'] = ['step' => $n, 'log' => []]; $x['ses'] = ['n' => 0, 'ok' => 0]; unset($x['t'], $x['q']); return $x; }); };
$mk = function (string $kind, string $de, string $gap = '') use ($T) { state(function ($x) use ($kind, $de, $gap, $T) { unset($x['q']); $x['t'] = ['k' => 'tt' . random_int(100, 999), 'kind' => $kind, 'cefr' => 'A2', 'step' => $x['sk']['step'], 'mode' => 'ses', 'at' => $T, 'got' => [], 'toks' => [], 'word' => 'die Prüfung', 'tr' => 'экзамен', 'id' => str_pad('4', 32, 'a'), 'ru' => $kind === 'own' ? '' : 'Я готовлюсь к экзамену.', 'de' => $de, 'alt' => [], 'gap' => $gap, 'mid' => 9]; return $x; }); };
$set(2, []); $mk('gap', 'Ich lerne für die Prüfung.', 'Prüfung'); $say('pruefung'); ok('пропуск', strpos($last(), '✅') === 0);
$set(3, []); $n0 = $asked; $mk('tr', 'Ich lerne für die Prüfung.'); $say('ich lerne fuer die pruefung'); ok('совпало с образцом: ИИ не нужен', strpos($last(), '✅') === 0 && $asked === $n0);
$mk('tr', 'Ich lerne für die Prüfung.'); $ai = [['ok' => false, 'fixed' => 'Ich lerne für die Prüfung.', 'errors' => [['tag' => 'артикль', 'was' => 'der <b>', 'now' => 'die', 'why' => 'Prüfung женского рода.']], 'tip' => '']]; $say('Ich lerne für der Prüfung');
ok('разбор ошибок, HTML безопасен', strpos($last(), '❌') === 0 && strpos($last(), 'женского рода') !== false && strpos($last(), 'der &lt;b&gt;') !== false && state()['tags']['артикль'] == 1);
$mk('own', ''); $aiDown = true; $say('Die Prüfung ist schwer.'); ok('Gemini лежит: самооценка', strpos($last(), 'Сравни сам') !== false && isset(state()['t'])); $press('tg:' . state()['t']['k'] . ':1'); ok('самооценка засчитана', !isset(state()['t']) && array_sum(state()['sk']['log']) === 2); $aiDown = false;
$set(3, []); for ($i = 0; $i < 8; $i++) { $mk('tr', 'Ja.'); $say('Ja'); } ok('8 верных поднимают ступень', state()['sk']['step'] === 4 && strpos($last(), '🚀') !== false);
$set(3, []); for ($i = 0; $i < 6; $i++) { $mk('tr', 'Ja.'); $press('tx:' . state()['t']['k']); } ok('ошибки опускают ступень', state()['sk']['step'] === 2);
$n = state()['ses']['n']; $press('snext'); ok('после 5 заданий итог', $n >= 5 && strpos($last(), '🏁') === 0);
$mk('tr', 'Nein.'); $u = ['update_id' => 77]; $say('Nein', $u); $mk('tr', 'Nein.'); $say('Nein', $u); ok('повтор от Telegram не проверяется дважды', isset(state()['t'])); state(function ($s) { unset($s['t'], $s['ses']); return $s; });

// Новые слова
$ai = [['items' => [['de' => 'der Aufzug', 'ru' => 'лифт', 'pos' => 'Существительное', 'forms' => '', 'ex' => ''], ['de' => 'der Termin', 'ru' => 'встреча', 'pos' => 'Существительное', 'forms' => 'Termins · Termine', 'ex' => 'Ich habe einen Termin. — У меня встреча.'], ['de' => 'der Antrag', 'ru' => 'заявление', 'pos' => 'Существительное', 'forms' => '', 'ex' => ''], ['de' => 'kündigen', 'ru' => 'увольнять', 'pos' => 'Глагол', 'forms' => '', 'ex' => '']]]];
$press('sug'); $c = sug()['cur']; ok('слово из базы не предлагается', $c['de'] === 'der Termin' && strpos($last(), 'A1') !== false);
$press("sa:{$c['k']}"); $P = $made[0]['properties']; ok('слово записано в Notion', count($made) === 1 && $P['Word']['title'][0]['text']['content'] === 'der Termin' && $P['Type']['multi_select'][0]['name'] === 'das Substantiv' && count($made[0]['children']) === 3);
ok('и сразу есть в боте', isset(words()['items'][str_repeat('b', 32)]) && sug()['cur']['de'] === 'der Antrag');
$press("sk:" . sug()['cur']['k']); ok('«уже знаю» запомнено', sug()['known'] === ['antrag']);
$press('sugend'); ok('конец подбора', strpos($last(), 'Добавлено слов: 1') !== false);
$say('Aufzug'); ok('слово из чата: своя карточка', strpos($last(), '📚 <b>der Aufzug') === 0);
$ai = [['exists' => true, 'de' => 'die Miete', 'ru' => 'аренда', 'pos' => 'Существительное', 'forms' => '', 'ex' => '', 'level' => 'A2']]; $say('Miete'); ok('новое слово из чата предлагается добавить', strpos($last(), '➕ <b>die Miete') === 0);
$press('info:' . str_pad('0', 32, 'a')); ok('подробная карточка', strpos($last(), 'Презенс') !== false && strpos($last(), 'уровень') !== false);
$ai = [['use' => 'О положении.', 'differs' => '', 'memo' => '', 'phrases' => ['im Bett liegen — лежать в кровати'], 'ex' => []]]; $press('ai:' . str_pad('0', 32, 'a')); ok('объяснение', strpos($last(), 'О положении') !== false);
foreach (['stats', 'set', 'set2', 'mix', 'st:1', '+:sug', 'menu'] as $b) { $press($b); ok("экран $b", strlen($last()) > 20 && mb_strlen($last()) < 4096); }
ok('в журнале только отказы Gemini', !preg_match('/^(?!.*(Gemini: 503)).+$/m', (string) @file_get_contents("$dir/error.log")));
array_map('unlink', glob("$dir/*")); rmdir($dir);
echo $fails ? "\nУпало: $fails\n" : "\nВсё прошло\n";
exit($fails ? 1 : 0);
