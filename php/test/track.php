<?php
// php php/test/track.php — счётчики, приём, привычки, графики (без сети)
require __DIR__ . '/../app/lib.php';
set_error_handler(function ($n, $m, $f, $l) { throw new ErrorException($m, 0, $n, $f, $l); });
$dir = sys_get_temp_dir() . '/trk' . getmypid();
mkdir($dir);
cfg(['BOT_TOKEN' => '1:TESTTOKEN', 'NOTION_TOKEN' => 'ntn_test', 'NOTION_DATA_SOURCE_ID' => 'rem', 'WEBHOOK_URL' => 'https://x/webhook.php', 'TIMEZONE' => 'Europe/Berlin',
    'STATE_FILE' => "$dir/state.json", 'CACHE_FILE' => "$dir/cache.json", 'LOG_FILE' => "$dir/error.log"]);
$n = 0; $bad = 0;
function ok($c, $name) { global $n, $bad; $n++; if (!$c) { $bad++; echo "FAIL: $name\n"; } }
function throws(callable $f, $name) { try { $f(); ok(false, $name); } catch (SpecError $e) { ok(true, $name); } }

// Настоящие поля баз Notion
const SCHEMA = [
    'counters' => ['Name' => 'title', 'Start Date' => 'date', 'Режим' => 'select', 'Цель, дней' => 'number', 'Рекорд' => 'number', 'Progress' => 'status'],
    'pills' => ['Препарат' => 'title', 'Доза' => 'rich_text', 'Время' => 'rich_text', 'Начал' => 'date', 'Приём, дней' => 'number', 'Сколько дней перерыв' => 'number', 'Циклов' => 'number',
        'Каждые N дней' => 'number', 'Дни недели' => 'multi_select', 'Активно' => 'checkbox', 'Когда закончить' => 'date', 'Когда начать следующий прием' => 'date', 'Закончил' => 'date'],
    'dates' => ['Событие' => 'title', 'Дата' => 'date', 'Повтор' => 'select', 'Напомнить' => 'multi_select'],
    'log' => ['Запись' => 'title', 'Событие' => 'select', 'Дата' => 'date', 'Счётчик' => 'relation', 'Препарат' => 'relation'],
    'kaizen' => ['Name' => 'title', 'Type' => 'multi_select', 'Progress' => 'status', 'Date' => 'date', 'HighTask' => 'relation', 'Done/Undone Date' => 'date', 'Invest/Spend' => 'multi_select'],
];
$db = ['counters' => [], 'pills' => [], 'log' => [], 'kaizen' => [], 'dates' => [], 'rem' => []];
$sent = []; $seq = 0; $down = false; $clock = '2026-12-01T00:00:00.000Z'; $calls = 0; $tpl = 0; $noTpl = false;
function pg($id, $p, $born) {
    foreach ($p as &$v) foreach (['title', 'rich_text'] as $k) if (isset($v[$k])) foreach ($v[$k] as &$t) $t['plain_text'] = $t['text']['content'];
    unset($v, $t);
    return ['id' => $id, 'url' => "https://n/$id", 'created_time' => $born, 'properties' => $p];
}
function match_f($f, $p) {
    if (!$f) return true;
    if (isset($f['and'])) { foreach ($f['and'] as $x) if (!match_f($x, $p)) return false; return true; }
    if (isset($f['or'])) return true;
    if (isset($f['timestamp'])) return true;
    $v = $p['properties'][$f['property']] ?? [];
    if (isset($f['multi_select'])) return in_array($f['multi_select']['contains'], array_column($v['multi_select'] ?? [], 'name'), true);
    if (isset($f['status'])) return ($v['status']['name'] ?? '') !== $f['status']['does_not_equal'];
    if (isset($f['relation'])) return ($v['relation'][0]['id'] ?? '') === $f['relation']['contains'];
    if (isset($f['date'])) return substr($v['date']['start'] ?? '', 0, 10) >= $f['date']['on_or_after'];
    throw new Exception('filter');
}
function checkProps($ds, $props) {
    $s = array_search($ds, DS, true);
    if (!$s) return;
    foreach ($props as $name => $v) { ok((SCHEMA[$s][$name] ?? null) === key($v), "поле $s.$name"); ok(!isset($v['select']) || $v['select'] === null || in_array($v['select']['name'], ['Строгий', 'Мягкий', 'Срыв', 'Принял', 'Пропустил', 'Каждую неделю', 'Каждый месяц', 'Каждый год'], true), 'опция'); }
}
function checkTg($m, $b) {
    $t = $b['text'] ?? '';
    if ($m !== 'sendPhoto' && $m !== 'answerCallbackQuery' && isset($b['text'])) {
        $st = [];
        preg_match_all('#<(/?)(\w+)[^>]*>#', $t, $x, PREG_SET_ORDER);
        foreach ($x as $y) { if ($y[1]) { ok(array_pop($st) === $y[2], "HTML: $t"); } else $st[] = $y[2]; }
        ok(!$st, "HTML не закрыт: $t");
    }
    foreach ($b['reply_markup']['inline_keyboard'] ?? [] as $row) { ok($row && count($row) <= 8, 'ряд кнопок'); foreach ($row as $k) ok(isset($k['url']) || strlen($k['callback_data']) <= 64, 'длина кнопки ' . ($k['callback_data'] ?? '')); }
}
$GLOBALS['HTTP_MOCK'] = function ($m, $url, $b) use (&$db, &$sent, &$seq, &$down, &$clock, &$calls, &$tpl, &$noTpl) {
    json_encode($b, JSON_THROW_ON_ERROR);
    if (strpos($url, 'telegram')) { checkTg(basename($url), $b); $sent[] = [basename($url), $b]; return [200, ['ok' => true, 'result' => ['message_id' => count($sent)]]]; }
    $calls++;
    if ($down) return [404, ['message' => 'Could not find data_source']];
    if (preg_match('#/data_sources/([^/?]+)/query#', $url, $x)) {
        $k = array_search($x[1], DS, true) ?: 'rem';
        return [200, ['results' => array_values(array_filter($db[$k], fn($p) => match_f($b['filter'] ?? null, $p))), 'has_more' => false]];
    }
    if (preg_match('#/data_sources/([^/?]+)$#', $url)) { $r = []; foreach (SCHEMA['kaizen'] as $n => $t) $r[$n] = ['id' => 'a%5B' . md5($n)]; $r['Invest/Spend']['multi_select']['options'] = [['name' => '💪 Will'], ['name' => '❤️ I. Health'], ['name' => 'S. Money'], ['name' => '📘 I. Knowledge/Productivity']]; return [200, ['properties' => $r]]; }
    if (isset($b['icon']) && $b['icon']['emoji'] === '🫨') return [400, ['message' => 'body failed validation: body.icon.emoji should be a valid emoji']];
    ok(!array_key_exists('properties', $b ?? []) || $b['properties'], 'пустые свойства не шлём');
    if ($m === 'POST') {
        if (isset($b['template'])) { $tpl++; if ($noTpl) return [404, ['message' => 'Could not find page with ID']]; }
        $ds = $b['parent']['data_source_id'];
        checkProps($ds, $b['properties']);
        $id = str_pad(dechex(++$seq), 32, '0', STR_PAD_LEFT);
        return [200, $db[array_search($ds, DS, true) ?: 'rem'][$id] = pg($id, $b['properties'], $clock) + ['icon' => $b['icon'] ?? null]];
    }
    $id = basename($url);
    foreach ($db as $k => $rows) if (isset($rows[$id])) {
        if (!empty($b['in_trash'])) { unset($db[$k][$id]); return [200, []]; }
        if (isset($b['template'])) { $tpl++; $b['properties'] = ['Type' => ['multi_select' => [['name' => 'Project']]], 'Name' => ['title' => [['text' => ['content' => 'ProjectTemplate']]]]]; }
        if ($m === 'GET') return [200, $db[$k][$id]];
        if (array_key_exists('icon', $b)) $db[$k][$id]['icon'] = $b['icon'];
        $b += ['properties' => []];
        checkProps(DS[$k] ?? '', $b['properties']);
        $q = pg($id, $b['properties'], $clock);
        $db[$k][$id]['properties'] = array_merge($db[$k][$id]['properties'], $q['properties']);
        return [200, $db[$k][$id]];
    }
    return [404, ['message' => 'Could not find page']];
};
$uid = 0;
$go = function ($t, $now) use (&$uid) { handleUpdate(['update_id' => ++$uid, 'message' => ['message_id' => 1, 'text' => $t, 'from' => ['id' => 7], 'chat' => ['id' => 7, 'type' => 'private']]], $now); };
$press = function ($d, $now) use (&$uid) { handleUpdate(['update_id' => ++$uid, 'callback_query' => ['id' => 'q', 'data' => $d, 'from' => ['id' => 7], 'message' => ['message_id' => 2, 'text' => 'x', 'chat' => ['id' => 7, 'type' => 'private']]]], $now); };
$last = function () use (&$sent) { for ($i = count($sent) - 1; $i >= 0; $i--) if (in_array($sent[$i][0], ['sendMessage', 'editMessageText'], true)) return $sent[$i][1]['text']; };
$alert = function () use (&$sent) { for ($i = count($sent) - 1; $i >= 0; $i--) if ($sent[$i][0] === 'answerCallbackQuery') return $sent[$i][1]['text'] ?? ''; };
$count = function ($s) use (&$sent) { return count(array_filter($sent, fn($x) => $x[0] === 'sendMessage' && strpos($x[1]['text'], $s) !== false)); };
$first = fn($sec) => array_key_first(cache()[$sec]);

// ---------- Чистая логика ----------
ok(pDays('21') === 21 && pDays('3 недели') === 21 && pDays('2 месяца') === 60 && pDays('месяц') === 30 && pDays('30 дней') === 30 && pDays('год') === 365, 'длительность');
throws(fn() => pDays('много'), 'длительность: ошибка');
ok(nearDate('12.12', '2027-01-01') === '2026-12-12' && nearDate('5.1', '2026-12-30') === '2027-01-05' && nearDate('вчера', '2027-01-01') === '2026-12-31' && nearDate('понедельник', '2027-01-01') === '2027-01-04', 'ближайшая дата');
ok(slipDays('12.12, 14.12-16.12', '2027-01-01') === ['2026-12-12', '2026-12-14', '2026-12-15', '2026-12-16'], 'несколько дат');
ok(slipDays('30.12 - 01.01', '2027-01-01') === ['2026-12-30', '2026-12-31', '2027-01-01'], 'период через новый год');
throws(fn() => slipDays('02.01', '2027-01-01'), 'срыв в будущем');
$p = ['start' => '2026-11-02', 'len' => 30, 'rest' => 30, 'cycles' => null, 'every' => 1, 'days' => [], 'times' => [540], 'on' => true, 'born' => 0, 'id' => 'x'];
ok(phase($p, '2026-12-01')['n'] === 30 && phase($p, '2026-12-02')['k'] === 'off' && phase($p, '2026-12-31')['left'] === 1 && phase($p, '2027-01-01')['n'] === 1 && phase($p, '2027-01-01')['cyc'] === 2, 'месяц через месяц');
ok(phase(['cycles' => 2] + $p, '2027-01-31')['k'] === 'done' && phase(['cycles' => 2] + $p, '2027-01-30')['k'] === 'on', 'два цикла');
ok(phase(['rest' => 0, 'len' => 21] + $p, '2026-11-22')['k'] === 'on' && phase(['rest' => 0, 'len' => 21] + $p, '2026-11-23')['k'] === 'done', '3 недели');
ok(phase($p, '2026-11-01')['k'] === 'soon' && phase(['len' => null] + $p, '2027-06-01')['k'] === 'on', 'до начала и без конца');
ok(count(slots(['every' => 2] + $p, '2026-11-03')) === 0 && count(slots(['every' => 2] + $p, '2026-11-04')) === 1 && !slots(['days' => [0]] + $p, '2026-11-03'), 'частота');
ok(count(slots($p, '2026-12-10')) === 0, 'в перерыв не напоминаем');
$sl = planSlots(60, [540], 1, [], '2027-01-01', at('2027-01-01', 600));
ok(count($sl) === 60 && dayKey($sl[0]) === '2027-01-02' && loc(end($sl))->format('H:i') === '09:00' && dayKey(end($sl)) === '2027-03-02', '60 повторений');
ok(array_map('dayKey', planSlots(3, [540], 1, [0, 2], '2027-01-01', 0)) === ['2027-01-04', '2027-01-06', '2027-01-11'], 'по дням недели');

foreach (['🧘', '🧘🏽‍♂️', '🇩🇪', '1️⃣', '❤️', '👨‍👩‍👧', '✍️', '☑️', '⭐', '🫨', '🏴󠁧󠁢󠁥󠁮󠁧󠁿', 'ℹ️'] as $x) ok(isEmoji($x), "эмодзи $x");
foreach (['', 'а', 'ab', '7', '🧘🔥', '🇩🇪🇺🇦', '🧘 ', '+', '!'] as $x) ok(!isEmoji($x), "не эмодзи «{$x}»");
// ---------- Обратный отсчёт: разбор дат ----------
$N = at('2027-01-02', 60); // суббота 01:00
$W = function ($t) use ($N) { $r = parseWhen($t, $N); return loc($r['at'])->format($r['dt'] ? 'Y-m-d H:i' : 'Y-m-d'); };
foreach (['25.03.2027 18:30' => '2027-03-25 18:30', '25.03' => '2027-03-25', '1.1' => '2028-01-01', '25 марта' => '2027-03-25', '9 мая 2028 г. в 10:00' => '2028-05-09 10:00', 'завтра 18:00' => '2027-01-03 18:00',
    'в пятницу 19:00' => '2027-01-08 19:00', 'сб' => '2027-01-09', 'среду' => '2027-01-06', 'через 100 дней' => '2027-04-12', 'через неделю' => '2027-01-09', 'через 2 месяца' => '2027-03-02', 'через год' => '2028-01-02',
    'через 2 ч 30 мин' => '2027-01-02 03:30', 'через 1 день и 2 часа' => '2027-01-03 03:00', 'через 90 минут' => '2027-01-02 02:30', 'через 3 дня в 18:00' => '2027-01-05 18:00', '00:30' => '2027-01-03 00:30', '18:30' => '2027-01-02 18:30', 'сегодня' => '2027-01-02'] as $a => $b) ok($W((string) $a) === $b, "дата «{$a}» → " . $W((string) $a));
foreach (['', 'когда-нибудь', '01.01.2027', 'сегодня 00:30', '25:00', '32.01', 'через сто лет назад', 'через 3 попугая', 'через'] as $a) throws(fn() => $W($a), "ошибка: «{$a}»");
ok(addMonths('2027-01-31', 1) === '2027-02-28' && addMonths('2027-02-28', 1, 31) === '2027-03-31' && addMonths('2027-01-15', -1) === '2026-12-15' && addMonths('2028-02-29', 12) === '2029-02-28', 'месяцы');
$D = ['dt' => true, 'at' => at('2027-01-05', 125)];
ok(leftText($D, $N) === '3 дня 1 ч 5 мин' && leftText(['dt' => false] + $D, $N) === '3 дня' && leftText($D, $D['at'] - 90) === '1 мин' && leftText($D, $D['at'] + 60) === '🎉 сегодня' && leftText($D, $D['at'] + 2 * 86400) === 'прошло 2 дня', 'осталось: ' . leftText($D, $N));

// ---------- Счётчики ----------
$T = at('2027-01-01', 12 * 60);
$go('/start', $T);
ok(isset(end($sent)[1]['reply_markup']['keyboard']), 'меню');
$down = true; $go('🗓 Счётчики', $T); ok(strpos($last(), '/check') !== false, 'понятная ошибка доступа'); $go('/check', $T); ok(substr_count($last(), '❌') === 6, 'check'); $down = false;
$go('/check', $T); ok(substr_count($last(), '✅') === 6, 'check ок');
$go('🗓 Счётчики', $T); ok(strpos($last(), 'Пока пусто') !== false, 'пусто');
$press('c:new', $T); $go('Не курю <x>', $T); $go('чушь', $T); ok(strpos($last(), '🤔') !== false, 'переспрашивает');
$go('01.12', $T); $press('f:строгий', $T); $press('f:30', $T);
$c = $first('counters');
ok(strpos($last(), '31 день') !== false && strpos($last(), '31 из 30') !== false && $db['counters'][$c]['properties']['Progress']['status']['name'] === 'Actual', 'создан: ' . $last());
$press("c:s:$c", $T); $go('11.12, 20.12', $T);
ok(strpos($last(), 'Стрик: <b>12 дней') !== false && strpos($last(), 'Рекорд: 12') !== false && strpos($last(), '29 из 31 (94%)') !== false && count($db['log']) === 2, 'строгий режим: ' . $last());
$press("c:m:$c", $T); ok(strpos($last(), 'Стрик: <b>29 дней') !== false, 'мягкий режим');
$press("c:m:$c", $T); $press("c:u:$c", $T); ok(strpos($last(), 'Стрик: <b>21 день') !== false && count($db['log']) === 1, 'убрать срыв');
$press("c:s:$c", $T); $press('f:сегодня', $T); ok(strpos($last(), 'Стрик: <b>0 дней') !== false && strpos($last(), 'Рекорд: 21') !== false && cache()['counters'][$c]['record'] === 21, 'срыв сегодня');
$press("c:s:$c", $T); $go('25.12', $T); ok(strpos($last(), 'Рекорд: 14') !== false, 'срыв задним числом уменьшил рекорд');
$press("c:s:$c", $T); $go('25.11', $T); ok(strpos($last(), 'не может быть раньше') !== false, 'срыв до начала'); $press('f:!', $T);
$press("c:r:$c", $T); $press("c:ry:$c", $T); ok(strpos($last(), 'Рекорд: 14') !== false && strpos($last(), 'Срывов: 1') !== false, 'заново: рекорд сохранён ' . $last());
$T2 = at('2027-01-08', 720); sync('counters', $T2); ok(counterStats(cache()['counters'][$c], [], '2027-01-08')['record'] === 14, 'рекорд после синхронизации');
$db['counters'][$c]['properties']['Start Date']['date']['start'] = '2026-06-01'; sync('counters', $T2); ok(counterStats(cache()['counters'][$c], ['2026-06-10'], '2027-01-08')['record'] === 212, 'дату сдвинули в Notion');
$db['counters'][$c]['properties']['Start Date']['date']['start'] = '2027-01-01'; sync('counters', $T2);
$press("c:h:$c", $T); ok(end($sent)[0] === 'answerCallbackQuery' && $sent[count($sent) - 2][0] === 'sendPhoto', 'график счётчика'); $press('c:hh', $T);
$press("c:a:$c", $T); $press('c:al', $T); ok(strpos($last(), 'Архив') !== false && !cache()['counters'][$c]['on'], 'архив'); $press("c:a:$c", $T);

// ---------- Приём ----------
$go('💊 Приём', $T); $press('p:new', $T); $go('Ашваганда', $T); $go('1 капсула', $T); $go('09:00, 21:00', $T); $press('f:1', $T); $press('f:30', $T); $press('f:30', $T); $press('f:-', $T); $press('f:сегодня', $T);
ok(strpos($last(), 'курс 30 дней, перерыв 30 дней, повторять постоянно') !== false, 'план: ' . $last());
$press('f:ok', $T); $p1 = $first('pills'); ok(strpos($last(), 'день 1 из 30') !== false, 'создан курс');
$press('p:new', $T); $go('Крем', $T); $press('f:-', $T); $press('f:21:00', $T); $press('f:1', $T); $go('3 недели', $T); $press('f:-', $T); $press('f:сегодня', $T);
ok(strpos($last(), 'курс 21 день без повторов') !== false && strpos($last(), 'Всё верно') !== false, 'без перерыва циклы не спрашиваем'); $press('f:ok', $T);
$p2 = array_key_last(cache()['pills']);
$clock = '2027-01-01T11:00:00.000Z';
trackTick($T); ok($count('Приём в') === 0, 'старое время не шлём');
ok(cache()['pills'][$p1]['end'] === '2027-01-31' && cache()['pills'][$p1]['next'] === '2027-03-02', 'даты для формул');
$e = at('2027-01-01', 1260); trackTick($e); trackTick($e + 60); ok($count('Приём в 21:00') === 1 && strpos($last(), 'Ашваганда') && strpos($last(), 'Крем'), 'одно сообщение на два препарата');
$press("pt:$e:$p1", $e + 60); ok(strpos($last(), '✅ <b>Ашваганда') !== false && strpos($last(), '▫️ <b>Крем') !== false, 'отметил один');
$press("zs:p:$e:15", $e + 120); trackTick($e + 600); ok($count('Приём в 21:00') === 1, 'отложено'); trackTick($e + 1080); ok($count('Приём в 21:00') === 2 && strpos($last(), 'Напоминаю ещё раз') !== false && strpos($last(), 'Было назначено: сегодня в 21:00 (18 мин назад)') !== false, 'напомнил снова: ' . $last());
trackTick($e + 1080 + 3600); ok($count('Ещё не отмечено') === 1, 'повтор через час');
$press("pa:$e", $e + 5000); ok(strpos($last(), '▫️') === false, 'принял всё'); trackTick($e + 9000); ok($count('Ещё не отмечено') === 1, 'после отметки тишина');
$press("pu:$e:$p2", $e + 9000); ok(!isset(marks()[$p2][$e]), 'отмена'); $press("ps:$e:$p2", $e + 9000);
$d2 = at('2027-01-02', 1300); $s = pillStats(cache()['pills'][$p1], $d2); ok([$s['due'], $s['ok']] === [2, 1], 'пропуск утром посчитан: ' . json_encode($s));
$press("p:v:$p1", $d2); ok(strpos($last(), 'Принято 1 из 2 (50%)') !== false, 'карточка');
foreach (['p:h:' . $p1, 'p:hh'] as $x) $press($x, $d2);
$press("p:times:$p1", $d2); $go('08:00', $d2); ok(cache()['pills'][$p1]['times'] === [480], 'новое время');
$f1 = at('2027-01-31', 600); trackTick($d2 + 60); trackTick($f1); ok($count('начался перерыв') === 1, 'перерыв объявлен'); trackTick($f1 + 60); ok($count('начался перерыв') === 1, 'один раз');
trackTick(at('2027-03-02', 600)); ok($count('начинается цикл 2') === 1, 'новый цикл');
$press("p:a:$p1", $d2); ok(!cache()['pills'][$p1]['on'] && !pillsAt(at('2027-01-03', 480)), 'пауза'); $press("p:a:$p1", at('2027-01-06', 600));
$press("pt:" . at('2027-01-06', 480) . ":$p1", at('2027-01-06', 601)); ok((pillStats(cache()['pills'][$p1], at('2027-01-06', 700))['days']['2027-01-04'] ?? null) === null, 'дни паузы не пропуски');
$press("p:a:$p2", $f1); $press("p:a:$p2", $f1); ok(cache()['pills'][$p2]['start'] === '2027-01-31', 'законченный курс начинается заново');

// ---------- Привычки ----------
$clock = '2026-12-01T00:00:00.000Z';
$go('🔁 Привычки', $T); ok(strpos($last(), 'Пока пусто') !== false, 'привычек нет');
$press('h:new', $T); $go('Медитация 60д', $T); ok(strpos($last(), 'сами задачи') !== false, 'спросил имя задач'); $go('Медитация', $T);
ok(strpos($last(), 'иконка у проекта') !== false, 'спросил иконку'); foreach (['абв', 'a', '7', '🧘🔥'] as $x) { $go($x, $T); ok(strpos($last(), 'один эмодзи') !== false, "не эмодзи: $x"); } $go('🧘🏽‍♂️', $T); $press('f:🎯', $T);
ok(strpos($last(), 'Invest/Spend') !== false, 'спросил Invest/Spend'); $go('текст', $T); ok(strpos($last(), 'Выбери кнопками') !== false, 'текст вместо кнопки');
$press('f:#1', $T); $press('f:#0', $T); $press('f:#2', $T); $press('f:#2', $T); ok(state()['flow']['sel'] === ['💪 Will', '❤️ I. Health'], 'выбор и отмена варианта');
$press('f:#split', $T); ok(strpos($last(), 'для задач') !== false, 'отдельно для задач'); $press('f:#1', $T); $press('f:#ok', $T); $press('f:#0', $T); ok(strpos($alert(), 'неактуален') !== false, 'старая кнопка выбора'); $press('f:60', $T); $go('07:30', $T); $press('f:1', $T); $press('f:завтра', $T);
ok(strpos($last(), '02.01.2027 — 02.03.2027') !== false, 'сроки: ' . $last()); $press('f:ok', $T);
$h = $first('habits'); ok(strpos($last(), '0 из 60') !== false && strpos($last(), 'осталось: 60') !== false, 'счёт до записи');
ok(array_column($db['kaizen'][$h]['properties']['Type']['multi_select'], 'name') === ['Project', 'Habit'], 'тип Habit');
ok($tpl === 1, 'создан из шаблона');
$ready = function () { state(function ($s) { foreach ($s['jobs'] ?? [] as $i => $j) unset($s['jobs'][$i]['after']); return $s; }); };
$db['kaizen'][$h]['properties']['Type']['multi_select'] = [['name' => 'Project']]; $db['kaizen'][$h]['properties']['Invest/Spend']['multi_select'] = []; // шаблон перезаписал свойства
state(function ($s) { foreach ($s['jobs'] as $i => $j) if (isset($j['after'])) $s['jobs'][$i]['after'] = time() + 45; return $s; }); trackTick($T + 240); ok(count(state()['jobs']) === 1 && isset(cache()['habits'][$h]), 'ждёт, пока шаблон применится');
$press("h:name:$h", $T); $go('Медитация 2 мес', $T); $press("h:name:$h", $T); $go('Медитация 60д', $T);
$ready(); trackTick($T + 300); ok(array_column($db['kaizen'][$h]['properties']['Type']['multi_select'], 'name') === ['Project', 'Habit'], 'тип Habit восстановлен'); $ts = tasksOf($h); ok(count($ts) === 60 && empty(state()['jobs']) && $ts[59]['name'] === 'Медитация (60)', '60 задач в Kaizen');
$inv = fn($id) => array_column($db['kaizen'][$id]['properties']['Invest/Spend']['multi_select'], 'name');
ok(state()['plan'][$h]['times'] === [450] && $inv($h) === ['💪 Will', '❤️ I. Health'] && $inv($ts[0]['id']) === ['❤️ I. Health'] && $db['kaizen'][$h]['properties']['Name']['title'][0]['plain_text'] === 'Медитация 60д', 'Invest/Spend у проекта и задач');
sync('habits', $T + 700); ok(count(tasksOf($h)) === 60 && tasksOf($h)[0]['dt'], 'прочитались обратно');
$m = at('2027-01-02', 450); trackTick($m); ok($count('Повторение 1 из 60') === 1, 'напоминание'); trackTick($m + 60); ok($count('Повторение 1 из 60') === 1, 'без дублей');
$press('hd:' . $ts[0]['id'], $m + 60); ok(strpos($last(), '✅ Сделано') !== false && $db['kaizen'][$ts[0]['id']]['properties']['Progress']['status']['name'] === 'Done', 'выполнено');
$press('hu:' . $ts[0]['id'], $m + 60); ok(isOpen(cache()['tasks'][$ts[0]['id']]), 'отмена'); $press('hd:' . $ts[0]['id'], $m + 60);
$press('hz:15:' . $ts[1]['id'], at('2027-01-03', 451)); ok(strpos($last(), 'Напомню сегодня 07:46') !== false, 'старая кнопка'); $press('zs:h:' . $ts[1]['id'] . ':15', at('2027-01-03', 451)); trackTick(at('2027-01-03', 467)); ok($count('Повторение 2 из 60') === 1 && strpos($last(), 'сегодня в 07:30 (17 мин назад)') !== false, 'отложенная привычка: ' . $last());
$z2 = $ts[1]['id']; $press("zm:h:$z2", at('2027-01-03', 470)); ok(strpos($last(), 'Когда напомнить') !== false, 'меню «Другое»'); $press("zt:h:$z2", at('2027-01-03', 470)); $go('позже', at('2027-01-03', 470)); ok(strpos($last(), '🤔') !== false, 'не понял'); $press('f:!', at('2027-01-03', 470)); ok(strpos($last(), 'Когда напомнить') !== false, 'назад в меню');
$press("zs:h:$z2:60", at('2027-01-03', 470)); $press("zt:h:$z2", at('2027-01-03', 470)); $go('19', at('2027-01-03', 470)); ok(strpos($last(), 'Напомню сегодня 19:00') !== false && count(state()['q']) === 1, 'своё время заменило прежнее');
$w = $count('Напоминаю ещё раз'); trackTick(at('2027-01-03', 540)); ok($count('Напоминаю ещё раз') === $w, 'старое время не сработало'); trackTick(at('2027-01-03', 1140)); ok($count('Напоминаю ещё раз') === $w + 1 && strpos($last(), '(11 ч 30 мин назад)') !== false, 'в 19:00');
$press("zs:h:$z2:tom", at('2027-01-03', 1141)); $press("hd:$z2", at('2027-01-03', 1142)); trackTick(at('2027-01-04', 540)); ok($count('Напоминаю ещё раз') === $w + 1, 'после отметки не напоминает'); $press("hu:$z2", at('2027-01-04', 541));
foreach (['18:30' => '2027-01-03 18:30', '19' => '2027-01-03 19:00', 'в 7' => '2027-01-04 07:00', '40 мин' => '2027-01-03 08:30', '2ч' => '2027-01-03 09:50', 'через 1 час' => '2027-01-03 08:50', 'завтра' => '2027-01-04 09:00', 'пятница 19:00' => '2027-01-08 19:00', '3 дня' => '2027-01-06 09:00'] as $a => $b) ok(($w = loc(snoozeParse((string) $a, at('2027-01-03', 470)))->format('Y-m-d H:i')) === $b, "отложить «{$a}» → $w");
$press('hx:' . $ts[1]['id'], at('2027-01-03', 470));
$q = at('2027-01-05', 700); $press("h:v:$h", $q); ok(strpos($last(), 'По плану на сегодня: 4, сделано: 1 (отстаёшь на 3)') !== false && strpos($last(), 'Не отмечено') !== false, 'план и факт: ' . $last());
$press("h:h:$h", $q); $press("h:p:$h", $q); $press("h:py:$h", $q); trackTick($q); $o = array_values(array_filter(tasksOf($h), 'isOpen'));
ok(dayKey($o[0]['at']) === '2027-01-06' && count($o) === 58 && $db['kaizen'][$o[0]['id']]['properties']['Date']['date']['start'] === '2027-01-06T07:30:00', 'сдвиг плана');
$press("h:times:$h", $q); $go('20:00', $q); trackTick($q + 60); ok(loc(array_values(array_filter(tasksOf($h), 'isOpen'))[0]['at'])->format('d H:i') === '05 20:00', 'новое время привычки');
$press("h:more:$h", $q); $press('f:10', $q); trackTick($q + 120); $ts = tasksOf($h); ok(count($ts) === 70 && end($ts)['name'] === 'Медитация (70)' && count(array_unique(array_column($ts, 'at'))) === 70, 'ещё 10');
$press("h:a:$h", $q); $z = $count('Повторение'); trackTick(at('2027-01-05', 1200)); ok($count('Повторение') === $z, 'пауза привычки'); $press("h:a:$h", $q);

$inv = function ($id) use (&$db) { return array_column($db['kaizen'][$id]['properties']['Invest/Spend']['multi_select'], 'name'); };
ok($inv(end($ts)['id']) === ['❤️ I. Health'] && $db['kaizen'][end($ts)['id']]['icon']['emoji'] === '🎯' && $db['kaizen'][$h]['icon']['emoji'] === '🧘🏽‍♂️', 'добавленные повторения с тем же Invest/Spend');
$press("h:tname:$h", $q); $go('Медитация утром', $q); trackTick($q + 180); $ts = tasksOf($h); ok($db['kaizen'][$ts[0]['id']]['properties']['Name']['title'][0]['plain_text'] === 'Медитация утром (1)' && preg_match('/^Медитация утром \(70\)$/u', end($ts)['name']), 'переименовал задачи');
$press("h:icon:$h", $q); $press('f:📚', $q); $press("h:ticon:$h", $q); $press('f:=', $q); trackTick($q + 200); ok($db['kaizen'][$h]['icon']['emoji'] === '📚' && $db['kaizen'][$ts[9]['id']]['icon']['emoji'] === '📚' && strpos($last(), '<b>📚 ') !== false, 'сменил иконки');
$press("h:icon:$h", $q); $go('🫨', $q); ok(strpos($last(), 'не принимает') !== false, 'Notion не знает иконку'); $press("h:ticon:$h", $q); $press('f:-', $q); trackTick($q + 210); ok($db['kaizen'][$ts[9]['id']]['icon'] === null, 'убрал иконку');
$press("h:inv:$h", $q); ok(state()['flow']['sel'] === ['💪 Will', '❤️ I. Health'], 'текущий выбор отмечен'); $press('f:#0', $q); $press('f:#3', $q); $press('f:#ok', $q); trackTick($q + 240);
ok($inv($h) === ['❤️ I. Health', '📘 I. Knowledge/Productivity'] && $inv($ts[5]['id']) === $inv($h) && empty(state()['jobs']), 'сменил Invest/Spend'); ok(strpos($last(), '💎 ❤️ I. Health, 📘 I. Knowledge/Productivity') !== false, 'карточка: ' . $last());
// вариант «как проект» и без Invest/Spend
$press('h:new', $q); $go('Бег', $q); $press('f:-', $q); $go('🫨', $q); $press('f:=', $q); $press('f:#ok', $q); $press('f:10', $q); $press('f:09:00', $q); $press('f:1', $q); $press('f:завтра', $q); ok(strpos($last(), 'Задачи: 🫨 Бег (1)') !== false && strpos($last(), '💎') === false, 'как проект'); $noTpl = true; $press('f:ok', $q); $noTpl = false; $ready(); trackTick($q + 300);
$run = array_key_last(cache()['habits']); ok(count(tasksOf($run)) === 10 && tasksOf($run)[0]['name'] === 'Бег (1)' && $inv($run) === [] && $db['kaizen'][$run]['icon'] === null, 'бег создан, незнакомая иконка не мешает'); $press("h:xy:$run", $q); trackTick($q + 360);
$press("h:tpl:$h", $q); $press("h:ty:$h", $q); trackTick($q + 400); ok($tpl === 3 && $db['kaizen'][$h]['properties']['Name']['title'][0]['plain_text'] === 'ProjectTemplate', 'шаблон на готовый проект');
$ready(); trackTick($q + 460); ok($db['kaizen'][$h]['properties']['Name']['title'][0]['plain_text'] === 'Медитация 60д' && array_column($db['kaizen'][$h]['properties']['Type']['multi_select'], 'name') === ['Project', 'Habit'], 'свойства сохранились');

// ---------- Обратный отсчёт: бот ----------
$clock = '2026-12-01T00:00:00.000Z';
$go('⏳ Отсчёт', $q); ok(strpos($last(), 'Пока пусто') !== false, 'отсчёт пуст');
$press('d:new', $q); $go('Отпуск', $q); $go('01.01.2020', $q); ok(strpos($last(), 'уже прошла') !== false, 'прошлая дата'); $go('10.01.2027 18:30', $q); $press('f:-', $q);
ok(state()['flow']['sel'] === ['За день', 'В момент события'], 'напоминания по умолчанию'); $press('f:#3', $q); $press('f:#ok', $q);
$d1 = $first('dates'); ok(strpos($last(), '5 дней 6 ч 50 мин') !== false && strpos($last(), 'за день, за час, в момент события') !== false, 'карточка отсчёта: ' . $last());
ok($db['dates'][$d1]['properties']['Дата']['date']['start'] === '2027-01-10T18:30:00', 'время в Notion');
$ev = at('2027-01-10', 1110); foreach ([$ev - 86400, $ev - 3600, $ev, $ev + 60] as $x) trackTick($x);
ok($count('осталось 1 день 0 ч 0 мин') === 1 && $count('осталось 1 ч 0 мин') === 1 && $count('время пришло') === 1, 'три напоминания');
$press('d:new', $q); $go('Аренда', $q); $go('31.01', $q); $press('f:m', $q); ok(state()['flow']['sel'] === ['За день'], 'без времени'); $press('f:#4', $q); $press('f:#ok', $q); $d2x = array_key_last(cache()['dates']);
ok($db['dates'][$d2x]['properties']['Дата']['date'] === ['start' => '2027-01-31'] && cache()['dates'][$d2x]['repeat'] === 'Каждый месяц', 'только дата'); sync('dates', $q + 1000); ok(!cache()['dates'][$d2x]['dt'] && dayKey(cache()['dates'][$d2x]['at']) === '2027-01-31', 'прочиталась обратно');
trackTick(at('2027-01-31', 540)); ok($count('Аренда</b>: сегодня') === 1, 'в 09:00'); trackTick(at('2027-02-01', 1)); ok(dayKey(cache()['dates'][$d2x]['at']) === '2027-02-28', 'перенос на 28 февраля'); trackTick(at('2027-03-01', 1)); ok(dayKey(cache()['dates'][$d2x]['at']) === '2027-03-31', 'и снова на 31 марта');
$press("d:notify:$d1", $q); $press('f:#0', $q); $press('f:#ok', $q); $press("d:repeat:$d1", $q); $press('f:y', $q); $press("d:when:$d1", $q); $go('через 100 дней', $q); $press("d:name:$d1", $q); $go('Море', $q);
ok(strpos($last(), 'Море') !== false && strpos($last(), '100 дней') !== false && strpos($last(), '14 недель и 2 дня') !== false && strpos($last(), 'Каждый год') !== false && strpos($last(), 'за месяц') !== false, 'правка отсчёта: ' . $last());
$go('📅 Сегодня', $q); ok(strpos($last(), '⏳ Осталось') !== false && strpos($last(), 'Море — 100 дней') !== false, 'отсчёт на экране «Сегодня»');
$press("d:x:$d2x", $q); $press("d:xy:$d2x", $q); ok(!isset($db['dates'][$d2x]) && strpos($last(), 'Аренда') === false, 'удалил отсчёт'); ok($count('появился раздел') === 1, 'меню показано один раз');

// ---------- Сегодня, статистика, сводка ----------
$y = at('2027-01-05', 1210); $go('📅 Сегодня', $y); ok(strpos($last(), '📚 Медитация') !== false && strpos($last(), 'Счётчики') !== false, 'сегодня: ' . $last());
$it = todayItems($y); foreach ($it as $i) $press($i['cb'], $y); ok(!array_filter(todayItems($y), fn($i) => $i['s'] !== 1), 'отметил всё'); $press($it[0]['cb'], $y); ok(todayItems($y)[0]['s'] === 0, 'снял отметку');
$z = $count('Остались неотмеченные'); trackTick(at('2027-01-05', 1295)); trackTick(at('2027-01-05', 1296)); ok($count('Остались неотмеченные') === $z + 1, 'вечерняя сводка');
foreach ([7, 30, 90, 365] as $d) $press("m:stats:$d", $y); ok(strpos($last(), 'Привычки') !== false, 'статистика'); $press('m:pic:30', $y); ok($sent[count($sent) - 2][0] === 'sendPhoto', 'картинка');
$press('m:set', $y); $press('m:set:nag', $y); ok(!setting('nag') && setting('evening'), 'настройки');
$go('через 20м Бельё', $y); ok(strpos($last(), 'Создано') !== false && count($db['rem']) === 1, 'обычное напоминание не мешает');
$b = count($sent); handleUpdate(['update_id' => $uid, 'message' => ['message_id' => 1, 'text' => '/stats', 'from' => ['id' => 7], 'chat' => ['id' => 7, 'type' => 'private']]], $y); ok(count($sent) === $b, 'повтор от Telegram игнорируется');
$press("h:f:$h", $y); $press("h:fy:$h", $y); trackTick($y + 60); ok($db['kaizen'][$h]['properties']['Progress']['status']['name'] === 'Done' && count($db['kaizen']) === 1 + count(array_filter($db['kaizen'], fn($p) => isset($p['properties']['HighTask']) )), 'завершено');
ok(!array_filter($db['kaizen'], fn($p) => ($p['properties']['Progress']['status']['name'] ?? '') === 'Not started'), 'лишние задачи убраны');
$press("c:xy:$c", $y); ok(!isset($db['counters'][$c]), 'счётчик удалён'); $press("p:xy:$p1", $y); $press("p:v:$p1", $y); ok(strpos($alert(), 'Не нашёл') !== false, 'старая кнопка');
$err = is_file("$dir/error.log") ? file_get_contents("$dir/error.log") : '';
foreach (explode("\n", trim($err)) as $l) ok($l === '' || strpos($l, 'Could not find') !== false || strpos($l, 'valid emoji') !== false, "ошибка в логе: $l");
echo ($bad ? "FAILED $bad of $n" : "OK, $n проверок") . "\n";
array_map('unlink', glob("$dir/*")); rmdir($dir);
exit($bad ? 1 : 0);
