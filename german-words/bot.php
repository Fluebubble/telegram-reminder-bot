<?php
// Бот для слов: меню, вопросы, тренировка, настройки.
declare(strict_types=1);
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/check.php';
require_once __DIR__ . '/site.php';
require_once __DIR__ . '/ai.php';
require_once __DIR__ . '/study.php';

const DEFAULTS = ['count' => 5, 'from' => 9, 'to' => 21, 'new' => 7, 'train' => 10, 'type' => 'auto', 'pause' => '', 'sug' => 3, 'mix' => 1];
const TYPES = ['auto' => 'авто', 'choice' => '4 варианта', 'type' => 'писать текстом', 'recall' => 'вспомнить самому'];
const B_TRAIN = '🏋️ Тренировка';
const B_NOW = '❓ Вопрос сейчас';
const B_STATS = '📊 Статистика';
const B_SET = '⚙️ Настройки';
const FOREVER = '9999-12-31';

// ---------- Telegram ----------

function tg(string $method, array $params): array {
    [$code, $r] = http('POST', 'https://api.telegram.org/bot' . cfg()['BOT_TOKEN'] . '/' . $method, [], $params);
    if (empty($r['ok'])) {
        $d = $r['description'] ?? $r['message'] ?? '';
        if (strpos($d, 'message is not modified') !== false) return [];
        throw new RuntimeException("Telegram $method: $code $d");
    }
    return is_array($r['result']) ? $r['result'] : [];
}

function esc(string $s): string { return htmlspecialchars($s, ENT_NOQUOTES, 'UTF-8'); }
function cut(string $s, int $n): string { return mb_strlen($s) > $n ? rtrim(mb_substr($s, 0, $n - 1), ' ,') . '…' : $s; }
function btn(string $t, string $d): array { return ['text' => $t, 'callback_data' => $d]; }
function setting(string $k) { return state()['set'][$k] ?? DEFAULTS[$k]; }

/** Новое сообщение или правка старого, если передан $mid. Возвращает номер сообщения. */
function show(string $text, array $rows = [], ?int $mid = null, bool $silent = false): int {
    $p = ['chat_id' => state()['owner'], 'text' => $text, 'parse_mode' => 'HTML', 'link_preview_options' => ['is_disabled' => true]];
    $p['reply_markup'] = ['inline_keyboard' => $rows];
    if ($mid) {
        try {
            tg('editMessageText', $p + ['message_id' => $mid]);
            return $mid;
        } catch (RuntimeException $e) {
            if (strpos($e->getMessage(), '400') === false) throw $e; // старое сообщение не правится: пришлём новое
        }
    }
    if (!$rows) $p['reply_markup'] = mainMenu();
    if ($silent) $p['disable_notification'] = true;
    return (int) (tg('sendMessage', $p)['message_id'] ?? 0);
}

function mainMenu(): array {
    return ['keyboard' => [[['text' => B_TRAIN], ['text' => B_NOW]], [['text' => B_STATS], ['text' => B_SET]]],
        'resize_keyboard' => true, 'is_persistent' => true];
}

function drop(int $mid): void {
    try { tg('deleteMessage', ['chat_id' => state()['owner'], 'message_id' => $mid]); } catch (RuntimeException $e) { /* уже удалено или старше 48 часов */ }
}

// ---------- Вопрос ----------

function dirLabel(string $dir): string { return $dir === 'd' ? '🇩🇪 → 🇷🇺' : '🇷🇺 → 🇩🇪'; }

function newLeft(string $today): int { return max(0, setting('new') - (state()['hist'][$today]['new'] ?? 0)); }

/** Задаёт следующий вопрос. $mode: rnd — случайный, now — по кнопке, train — тренировка. false, если повторять нечего. */
function ask(string $mode, int $now, ?int $mid = null): bool {
    $today = dayKey($now);
    $items = words()['items'] ?? [];
    $s = state();
    $skip = $mode === 'train' ? array_flip($s['train']['seen'] ?? []) : [];
    $p = pick($items, $today, newLeft($today), $skip);
    if (!$p) return false;
    [$id, $dir] = [(string) $p[0], $p[1]];
    $w = $items[$id];
    $type = setting('type');
    if ($type === 'auto') $type = ($w[$dir]['int'] ?? 0) >= 3 ? 'type' : 'choice'; // выучил с вариантами — дальше пишешь сам
    $opts = $type === 'choice' ? options($items, $id) : [];
    if ($type === 'choice' && count($opts) < 4) $type = 'type';
    $q = ['k' => bin2hex(random_bytes(3)), 'id' => $id, 'dir' => $dir, 'type' => $type, 'opts' => $opts, 'mode' => $mode, 'at' => $now];

    $head = $mode === 'train' ? 'Тренировка ' . (count($s['train']['seen']) + 1) . ' из ' . $s['train']['size'] : dirLabel($dir);
    $word = $dir === 'd' ? $w['w'] : $w['tr'];
    $l = wordLevel($w);
    $todo = [
        'choice' => 'Выбери перевод:',
        'type' => $dir === 'd' ? '✍️ Напиши перевод по-русски.' : '✍️ Напиши по-немецки' . ($w['pos'] === 'Существительное' ? ', с артиклем.' : '.'),
        'recall' => $dir === 'd' ? 'Вспомни перевод, потом открой ответ.' : 'Вспомни слово по-немецки, потом открой ответ.',
    ];
    $text = ($mode === 'train' ? "<i>$head</i>  " . dirLabel($dir) : $head) . (isNew($w) ? '  🆕' : '') . "\n\n<b>" . esc($word) . '</b>'
        . ($dir === 'r' && $w['pos'] !== '' ? "\n<i>" . esc(mb_strtolower($w['pos'])) . '</i>' : '')
        . "\n<i>" . bar($l, 5) . " уровень $l из 5</i>\n\n" . $todo[$type];
    $rows = [];
    if ($type === 'choice') {
        foreach ($opts as $i => $o) $rows[] = [btn(cut($dir === 'd' ? $items[$o]['tr'] : $items[$o]['w'], 45), "a:{$q['k']}:$i")];
        $rows[] = [btn('🤷 Не знаю', "a:{$q['k']}:x")];
    } else {
        $rows[] = $type === 'type' ? [btn('💡 Подсказка', "h:{$q['k']}"), btn('🤷 Не помню', "s:{$q['k']}")] : [btn('👁 Показать ответ', "s:{$q['k']}")];
    }
    if ($mode === 'train') $rows[] = [btn('⏹ Закончить', 'end')];

    $q['text'] = $text;
    closeTask($mid);
    $q['mid'] = show($text, $rows, $mid);
    state(function ($s) use ($q) {
        $s['q'] = $q;
        if ($q['mode'] === 'train') { $s['train']['seen'][] = $q['id']; $s['train']['at'] = $q['at']; }
        return $s;
    });
    return true;
}

/** Карточка слова: формы, все значения, пример. */
function card(string $id, array $w): string {
    if ($w['ex'] === '' && !isset($w['exp'])) {
        try {
            $w['exp'] = pageExample($id);
            words(function ($c) use ($id, $w) { if (isset($c['items'][$id])) $c['items'][$id]['exp'] = $w['exp']; return $c; });
        } catch (RuntimeException $e) { logErr($e); }
    }
    $ex = $w['ex'] !== '' ? $w['ex'] : ($w['exp'] ?? '');
    $lv = details()[$id]['level'] ?? '';
    $t = '<b>' . esc($w['w']) . '</b> — ' . esc($w['tr']) . ($lv !== '' ? "  <i>$lv</i>" : '');
    if ($w['forms'] !== '') $t .= "\n<i>" . esc($w['forms']) . '</i>';
    $rest = array_diff(meanings($w['full']), meanings($w['tr']));
    if ($rest) $t .= "\n\nЕщё: " . esc(implode(', ', array_slice($rest, 0, 6)));
    if ($ex !== '') $t .= "\n\n💬 " . esc(cut($ex, 300));
    if ($w['note'] !== '') $t .= "\n\n📝 " . esc(cut($w['note'], 300));
    return $t;
}

/** Засчитывает ответ: сначала на диск, потом сообщение, потом Notion. */
function grade(array $q, bool $right, int $now, string $note = ''): void {
    $today = dayKey($now);
    $id = $q['id'];
    $w = null;
    $fresh = false;
    $prev = null;
    words(function ($c) use ($q, $id, $right, $today, $now, &$w, &$fresh, &$prev) {
        if (!isset($c['items'][$id])) return $c;
        $prev = array_intersect_key($c['items'][$id], ['d' => 1, 'r' => 1, 'n' => 1, 'done' => 1]);
        $fresh = isNew($c['items'][$id]);
        $c['items'][$id] = answer($c['items'][$id], $q['dir'], $right, $today) + ['t' => $now];
        $c['items'][$id]['t'] = $now;
        $w = $c['items'][$id];
        return $c;
    });
    if (!$w) { show('Этого слова больше нет в базе.', [[btn('➡️ Дальше', 'next')]], $q['mid']); return; }
    $s = state(function ($s) use ($q, $id, $w, $right, $today, $fresh, $prev) {
        $s['last'] = ['k' => $q['k'], 'id' => $id, 'dir' => $q['dir'], 'mode' => $q['mode'], 'day' => $today, 'prev' => $prev];
        $s['pending'][$id] = progressProps($w, $q['dir']) + ($s['pending'][$id] ?? []);
        $h = $s['hist'][$today] ?? ['n' => 0, 'ok' => 0, 'new' => 0];
        $h['n']++;
        if ($right) $h['ok']++;
        if ($fresh) $h['new']++;
        $s['hist'][$today] = $h;
        if ($q['mode'] === 'train' && isset($s['train'])) { if ($right) $s['train']['ok']++; else $s['train']['bad'][] = $id; }
        return $s;
    });
    $when = $w['done'] ? '🎓 Слово выучено в обе стороны!' : 'Повтор через ' . daysWord($w[$q['dir']]['int']) . '.';
    $text = ($right ? '✅ Верно. ' : '❌ Пока нет. ') . $when . ($note !== '' ? "\n" . $note : '') . "\n\n" . card($id, $w);
    $rows = [];
    if ($q['mode'] === 'train') {
        $last = count($s['train']['seen'] ?? []) >= ($s['train']['size'] ?? 0);
        $rows[] = $last ? [btn('🏁 Итог', 'next')] : [btn('⏹ Закончить', 'end'), btn('➡️ Дальше', 'next')];
    } else {
        $rows[] = [btn('➡️ Ещё вопрос', 'more'), btn('🏠 Меню', 'menu')];
    }
    if (!$right && !empty($q['typed'])) $rows[] = [btn('✔️ Засчитать, я был прав', "fix:{$q['k']}")];
    $rows[] = array_merge([btn('📚 Подробнее', "info:$id")], $w['url'] !== '' ? [['text' => '📖 Notion', 'url' => $w['url']]] : []);
    show($text, $rows, $q['mid']);
    flushPending();
}

/** Ответ текстом: сначала сверяем сами, спорное отдаём Gemini. */
function onTyped(array $q, string $in, int $now): void {
    $items = words()['items'] ?? [];
    $w = $items[$q['id']] ?? null;
    if (!$w) { take($q['k'], true); show('Этого слова больше нет в базе.', [[btn('🏠 Меню', 'menu')]]); return; }
    $in = mb_substr(clean($in), 0, 100);
    $c = $q['dir'] === 'd' ? checkRu($in, $w) : checkDe($in, $w, $items);
    if (!$c['ok'] && !$c['near'] && aiKey() !== '') {
        typing();
        try {
            $j = judgeWord($w, $q['dir'], $in);
            if ($j['verdict'] === 'synonym' && $q['dir'] === 'r') { // верно, но загадано другое: вопрос остаётся открытым
                show('👍 <b>' . esc($in) . '</b> тоже подходит, но загадано другое слово. ' . hintWord($w, 'r'), [[btn('🤷 Не помню', "s:{$q['k']}")]]);
                return;
            }
            $c = ['ok' => $j['verdict'] !== 'wrong', 'near' => false, 'note' => esc($j['note'])];
        } catch (RuntimeException $e) { logErr($e); }
    }
    if (!take($q['k'], true)) return;
    drop($q['mid']);
    $q['mid'] = null;
    $q['typed'] = 1;
    grade($q, $c['ok'], $now, ($c['ok'] ? '' : 'Твой ответ: <s>' . esc($in) . '</s>') . ($c['note'] !== '' ? ($c['ok'] ? '' : "\n") . $c['note'] : ''));
}

function hintWord(array $w, string $dir): string {
    $s = $dir === 'd' ? (meanings($w['tr'])[0] ?? $w['tr']) : clean((string) preg_replace('/^(der|die|das|sich) |\(.*?\)|·/u', '', $w['w']));
    return '💡 Начинается на <b>' . esc(mb_substr($s, 0, min(2, max(1, mb_strlen($s) - 2)))) . '…</b>, букв: ' . mb_strlen(str_replace(' ', '', $s));
}

/** «Засчитать, я был прав»: отменяет ошибку и ставит верный ответ. */
function fixLast(string $key, int $now, ?int $mid): bool {
    $x = null;
    state(function ($s) use ($key, &$x) { if (($s['last']['k'] ?? '') === $key) { $x = $s['last']; unset($s['last']); } return $s; });
    if (!$x) return false;
    $w = null;
    words(function ($c) use ($x, $now, &$w) {
        if (!isset($c['items'][$x['id']])) return $c;
        $c['items'][$x['id']] = ['t' => $now] + answer($x['prev'] + $c['items'][$x['id']], $x['dir'], true, $x['day']);
        $w = $c['items'][$x['id']];
        return $c;
    });
    if (!$w) return false;
    $s = state(function ($s) use ($x, $w) {
        $s['pending'][$x['id']] = progressProps($w, $x['dir']) + ($s['pending'][$x['id']] ?? []);
        if (isset($s['hist'][$x['day']])) $s['hist'][$x['day']]['ok']++;
        if ($x['mode'] === 'train' && isset($s['train'])) { $s['train']['ok']++; $s['train']['bad'] = array_values(array_diff($s['train']['bad'], [$x['id']])); }
        return $s;
    });
    show('✅ Засчитано. Повтор через ' . daysWord($w[$x['dir']]['int']) . ".\n\n" . card($x['id'], $w), [[$x['mode'] === 'train' && isset($s['train']) ? btn('➡️ Дальше', 'next') : btn('➡️ Ещё вопрос', 'more'), btn('📚 Подробнее', "info:{$x['id']}")]], $mid);
    flushPending();
    return true;
}

/** Забирает открытый вопрос, чтобы двойное нажатие не засчиталось дважды. */
function take(string $key, bool $close): ?array {
    $q = null;
    state(function ($s) use ($key, $close, &$q) {
        if (($s['q']['k'] ?? '') !== $key) return $s;
        $q = $s['q'];
        if ($close) unset($s['q']);
        return $s;
    });
    return $q;
}

// ---------- Тренировка ----------

function nothing(?int $mid = null): void {
    $t = newLeft(dayKey(time())) === 0 ? "\nЛимит новых слов на сегодня тоже исчерпан, его можно поднять в настройках." : '';
    show('🎉 На сегодня всё повторено.' . $t, [[btn(B_STATS, 'stats'), btn(B_SET, 'set')]], $mid);
}

function startTraining(int $now, ?int $mid = null): void {
    state(function ($s) { $s['train'] = ['size' => $s['set']['train'] ?? DEFAULTS['train'], 'seen' => [], 'ok' => 0, 'bad' => []]; return $s; });
    if (!ask('train', $now, $mid)) { state(function ($s) { unset($s['train']); return $s; }); nothing($mid); }
}

function finishTraining(?int $mid): void {
    $t = null;
    $q = null;
    state(function ($s) use (&$t, &$q) {
        $t = $s['train'] ?? null;
        if (($s['q']['mode'] ?? '') === 'train') { $q = $s['q']; unset($s['q']); }
        unset($s['train']);
        return $s;
    });
    if (!$t) { show('Тренировка уже закончена.', [[btn('🔁 Новая', 'train')]], $mid); return; }
    $n = $t['ok'] + count($t['bad']);
    if (!$n) { show('Тренировка остановлена.', [[btn('🏋️ Начать заново', 'train')]], $mid); return; }
    $text = "🏁 <b>Тренировка закончена</b>\nВерно: {$t['ok']} из $n";
    if ($t['bad']) {
        $items = words()['items'] ?? [];
        $text .= "\n\nЕщё раз посмотри:";
        foreach ($t['bad'] as $id) if (isset($items[$id])) $text .= "\n• <b>" . esc($items[$id]['w']) . '</b> — ' . esc($items[$id]['tr']);
    }
    show($text, [[btn('🔁 Ещё ' . setting('train'), 'train'), btn(B_STATS, 'stats')], [btn('🏠 Меню', 'menu')]], $mid);
}

// ---------- Экраны ----------

function statsView(int $now): array {
    $today = dayKey($now);
    $items = words()['items'] ?? [];
    $c = counts($items, $today);
    $hist = state()['hist'] ?? [];
    $h = $hist[$today] ?? ['n' => 0, 'ok' => 0, 'new' => 0];
    $n = $ok = $row = 0;
    for ($i = 0; $i < 7; $i++) { $d = $hist[addDays($today, -$i)] ?? null; if ($d) { $n += $d['n']; $ok += $d['ok']; } }
    for ($i = isset($hist[$today]) ? 0 : 1; isset($hist[addDays($today, -$i)]); $i++) $row++;
    $t = "📊 <b>Статистика</b>\n\n<b>Сегодня:</b> ответов {$h['n']}, верно {$h['ok']}, новых слов {$h['new']} из " . setting('new')
        . "\n<b>За 7 дней:</b> ответов $n" . ($n ? ', верно ' . round($ok / $n * 100) . '%' : '')
        . "\n<b>Дней подряд:</b> $row"
        . "\n\n<b>Ждут повторения</b>\n🇩🇪 → 🇷🇺: {$c['d']}\n🇷🇺 → 🇩🇪: {$c['r']}\nЕщё не начаты: {$c['new']}"
        . "\n\n<b>Всего слов:</b> {$c['all']}, выучено {$c['done']}";
    $hard = array_filter($items, function ($w) { return usable($w) && !$w['done'] && min($w['d']['lvl'] ?? 0, $w['r']['lvl'] ?? 0) < 0; });
    uasort($hard, function ($a, $b) { return min($a['d']['lvl'] ?? 0, $a['r']['lvl'] ?? 0) <=> min($b['d']['lvl'] ?? 0, $b['r']['lvl'] ?? 0); });
    $ss = $sok = 0;
    for ($i = 0; $i < 7; $i++) { $d = $hist[addDays($today, -$i)] ?? []; $ss += $d['s'] ?? 0; $sok += $d['sok'] ?? 0; }
    $lv = array_fill(1, 6, 0);
    foreach ($items as $w) if (usable($w) && !isNew($w)) $lv[wordLevel($w)]++;
    $t .= "\n\n<b>Уровни начатых слов</b>";
    foreach ($lv as $l => $k) if ($k) $t .= "\n" . ($l > 5 ? '🎓' : bar($l, 5)) . " $k — " . LEVELS[$l];
    $t .= "\n\n<b>Предложения:</b> ступень " . step() . ' из ' . count(STEPS) . ' (' . stepName(step()) . ')' . ($ss ? ", за 7 дней верно $sok из $ss" : '');
    $tags = array_filter(state()['tags'] ?? [], function ($n) { return $n >= 2; });
    arsort($tags);
    if ($tags) $t .= "\n<b>Слабые места:</b> " . implode(', ', array_slice(array_keys($tags), 0, 3));
    if ($hard) {
        $t .= "\n\n<b>Самые трудные</b>";
        foreach (array_slice($hard, 0, 5) as $w) $t .= "\n• " . esc($w['w']) . ' — ' . esc($w['tr']);
    }
    return [$t, [[btn('🏋️ Тренировка', 'train'), btn('✍️ Предложения', 'sent')], [btn('🏠 Меню', 'menu')]]];
}

function paused(string $today): bool { return setting('pause') !== '' && setting('pause') > $today; }

function settingsView(int $now): array {
    $today = dayKey($now);
    $p = paused($today);
    $plan = state()['plan'] ?? [];
    $t = "⚙️ <b>Настройки</b>\n\n";
    if ($p) $t .= '⏸ Пауза' . (setting('pause') === FOREVER ? '' : ' до ' . (new DateTimeImmutable(setting('pause')))->format('d.m')) . '. Тренировка и «Вопрос сейчас» работают как обычно.';
    else {
        $left = ($plan['day'] ?? '') === $today ? count($plan['times']) : 0;
        $t .= "Случайных вопросов сегодня осталось: $left. Время не показываю, чтобы был сюрприз.";
    }
    if (setting('type') === 'auto') $t .= "\n\nЗадания «авто»: сначала 4 варианта, а с интервала 3 дня пишешь ответ текстом.";
    $line = function (string $label, string $k): array { return [btn('➖', "-:$k"), btn($label, 'noop'), btn('➕', "+:$k")]; };
    return [$t, [
        $line('Вопросов в день: ' . setting('count'), 'count'),
        $line('Начало: ' . setting('from') . ':00', 'from'),
        $line('Конец: ' . setting('to') . ':00', 'to'),
        $line('Новых в день: ' . setting('new'), 'new'),
        $line('Тренировка: ' . setting('train') . ' слов', 'train'),
        [btn('Задания: ' . TYPES[setting('type')], 'type')],
        $p ? [btn('▶️ Снять паузу', 'pause:0')] : [btn('⏸ До завтра', 'pause:1'), btn('⏸ На неделю', 'pause:7'), btn('⏸ Без срока', 'pause:x')],
        [btn('🔄 Слова из Notion', 'sync'), btn('✍️ Предложения…', 'set2')],
        [btn('✖️ Закрыть', 'close')],
    ]];
}

function settings2View(): array {
    $n = step();
    return ["⚙️ <b>Предложения и новые слова</b>\n\nСтупень меняется сама: 8 верных из последних 10 поднимают, много ошибок опускают. Можно сдвинуть и вручную.\n\nСейчас: <b>$n из " . count(STEPS) . '</b>, ' . stepName($n) . (aiKey() === '' ? "\n\n🔑 Ключ Gemini ещё не вписан (german-words/gemini.php)." : ''), [
        [btn('➖', 'st:-1'), btn("Ступень: $n", 'noop'), btn('➕', 'st:1')],
        [btn('➖', '-:sug'), btn('Новых слов предлагать: ' . setting('sug'), 'noop'), btn('➕', '+:sug')],
        [btn('Предложения среди случайных вопросов: ' . (setting('mix') ? 'да' : 'нет'), 'mix')],
        [btn('⬅️ Назад', 'set1')],
    ]];
}

function changeSetting(string $k, int $sign, int $now): void {
    $lim = ['count' => [1, 15, 1], 'from' => [6, 22, 1], 'to' => [7, 23, 1], 'new' => [0, 30, 1], 'train' => [5, 30, 5], 'sug' => [0, 10, 1]];
    if (!isset($lim[$k])) return;
    [$min, $max, $step] = $lim[$k];
    state(function ($s) use ($k, $sign, $min, $max, $step) {
        $set = ($s['set'] ?? []) + DEFAULTS;
        $set[$k] = max($min, min($max, $set[$k] + $sign * $step));
        if ($set['from'] < $set['to']) $s['set'] = $set; // окно не может схлопнуться
        return $s;
    });
    if (in_array($k, ['count', 'from', 'to'], true)) makePlan($now, true);
}

// ---------- Сообщения и кнопки ----------

function handleUpdate(array $u, int $now): void {
    $m = $u['message'] ?? null;
    $cb = $u['callback_query'] ?? null;
    $chat = $m['chat'] ?? $cb['message']['chat'] ?? null;
    $from = (string) ($m['from']['id'] ?? $cb['from']['id'] ?? '');
    if (!$chat || ($chat['type'] ?? 'private') !== 'private' || $from === '') return;
    if (empty(state()['owner']) && strpos($m['text'] ?? '', '/start') === 0) {
        $must = (string) (cfg()['OWNER_ID'] ?? 0);
        if ($must !== '0' && $must !== $from) return;
        state(function ($s) use ($from) { if (empty($s['owner'])) $s['owner'] = $from; return $s; });
    }
    if ((state()['owner'] ?? '') !== $from) return; // чужим не отвечаем
    if (isset($u['update_id'])) { // пока Gemini думает, Telegram может прислать то же самое ещё раз
        $dup = false;
        state(function ($s) use ($u, &$dup) { $dup = in_array($u['update_id'], $s['upd'] ?? [], true); $s['upd'] = array_slice(array_merge($s['upd'] ?? [], [$u['update_id']]), -30); return $s; });
        if ($dup) return;
    }
    if ($cb) onButton($cb, $now);
    elseif ($m) onText(trim((string) ($m['text'] ?? '')), $now);
}

function onText(string $t, int $now): void {
    $c = strtok($t, '@ ');
    if (empty(words()['items'])) {
        state(function ($s) { $s['hello'] = 1; return $s; });
        show('Загружаю слова из Notion. Напишу, когда всё будет готово, обычно это около минуты.');
        return;
    }
    if ($t === B_TRAIN || $c === '/train') { startTraining($now); return; }
    if ($t === B_NOW || $c === '/now') { state(function ($s) { unset($s['train']); return $s; }); if (!ask('now', $now)) nothing(); return; }
    if ($t === B_STATS || $c === '/stats') { [$x, $r] = statsView($now); show($x, $r); return; }
    if ($t === B_SET || $c === '/settings') { [$x, $r] = settingsView($now); show($x, $r); return; }
    if ($t === '/sentences' || $c === '/sentences') { startSentences($now); return; }
    if ($c === '/new') { startSuggest($now); return; }
    if ($c === '/menu') { menu(); return; }
    if ($t !== '' && $t[0] !== '/') {
        $s = state();
        $find = $t[0] === '?'; // «?Termin» — найти слово, даже если открыт вопрос
        if (!$find && isset($s['t']) && $s['t']['kind'] !== 'build') { answerTask($s['t'], $t, $now); return; }
        if (!$find && isset($s['q']) && $s['q']['type'] !== 'choice') { onTyped($s['q'], $t, $now); return; }
        if (lookupChat(ltrim($t, '? '), $now)) return;
    }
    hello();
}

function hello(): void {
    show('👋 Готов. Меню есть и под строкой ввода: если его не видно, нажми там значок с четырьмя кружками или квадратиками.');
    menu();
}

/** Меню прямо в сообщении: видно всегда, даже если Telegram свернул клавиатуру. */
function menu(): void {
    $n = counts(words()['items'] ?? [], dayKey(time()))['all'];
    show("🏠 <b>Меню</b>\nВ базе $n слов.\n\nКак учить:\n• я сам присылаю случайное слово несколько раз в день;\n• <b>Вопрос сейчас</b> — одно слово, когда есть минута;\n• <b>Тренировка</b> — " . setting('train') . " слов подряд;\n• <b>Предложения</b> — от сборки до своих текстов, с разбором ошибок.\n\nПришли любое слово, и я покажу его карточку или предложу добавить. Если открыт вопрос, поставь перед словом «?».",
        [[btn(B_TRAIN, 'train'), btn(B_NOW, 'now')], [btn('✍️ Предложения', 'sent'), btn('➕ Новые слова', 'sug')], [btn(B_STATS, 'stats'), btn(B_SET, 'set')]]);
}

function onButton(array $cb, int $now): void {
    $d = (string) ($cb['data'] ?? '');
    $mid = (int) ($cb['message']['message_id'] ?? 0);
    $toast = '';
    $job = null;
    $a = explode(':', $d);
    switch ($a[0]) {
        case 'a': // выбран вариант
            $q = take($a[1] ?? '', true);
            if (!$q) { $toast = 'Этот вопрос уже закрыт'; break; }
            $i = $a[2] ?? 'x';
            $pick = $i === 'x' ? null : ($q['opts'][(int) $i] ?? null);
            $right = $pick === $q['id'];
            $toast = $right ? '✅ Верно' : '❌';
            $items = words()['items'] ?? [];
            $note = !$right && $pick !== null && isset($items[$pick]) ? 'Ты выбрал: <b>' . esc($items[$pick]['w']) . '</b> — ' . esc($items[$pick]['tr']) : '';
            $job = function () use ($q, $right, $now, $note) { grade($q, $right, $now, $note); };
            break;
        case 's': // показать ответ
            $q = take($a[1] ?? '', false);
            if (!$q) { $toast = 'Этот вопрос уже закрыт'; break; }
            $job = function () use ($q) {
                $w = words()['items'][$q['id']] ?? null;
                if (!$w) return;
                $rows = [[btn('✅ Знал', "g:{$q['k']}:1"), btn('❌ Не знал', "g:{$q['k']}:0")]];
                if ($q['mode'] === 'train') $rows[] = [btn('⏹ Закончить', 'end')];
                show(dirLabel($q['dir']) . "\n\n" . card($q['id'], $w) . "\n\nТы это знал?", $rows, $q['mid']);
            };
            break;
        case 'g': // знал / не знал
            $q = take($a[1] ?? '', true);
            if (!$q) { $toast = 'Этот вопрос уже закрыт'; break; }
            $right = ($a[2] ?? '') === '1';
            $job = function () use ($q, $right, $now) { grade($q, $right, $now); };
            break;
        case 'next':
            $job = function () use ($now, $mid) {
                $s = state();
                if (($s['q']['mode'] ?? '') === 'train') return; // двойное нажатие: следующий вопрос уже показан
                $t = $s['train'] ?? null;
                if (!$t || count($t['seen']) >= $t['size'] || !ask('train', $now, $mid)) finishTraining($mid);
            };
            break;
        case 'more':
            $job = function () use ($now) { if (!ask('now', $now)) nothing(); };
            break;
        case 'now':
            $job = function () use ($now) {
                state(function ($s) { unset($s['train']); return $s; });
                if (!ask('now', $now)) nothing();
            };
            break;
        case 'h': // подсказка
            $q = take($a[1] ?? '', false);
            if (!$q) { $toast = 'Этот вопрос уже закрыт'; break; }
            $job = function () use ($q) {
                $w = words()['items'][$q['id']] ?? null;
                if ($w) show($q['text'] . "\n\n" . hintWord($w, $q['dir']), [[btn('🤷 Не помню', "s:{$q['k']}")]], $q['mid']);
            };
            break;
        case 'fix': $job = function () use ($a, $now, $mid) { fixLast($a[1] ?? '', $now, $mid); }; break;
        case 'info': $job = function () use ($a, $now) { showInfo($a[1] ?? '', $now); }; break;
        case 'ai': $toast = '🤖 Готовлю…'; $job = function () use ($a, $mid) { showExplain($a[1] ?? '', $mid); }; break;
        case 'sent': $job = function () use ($now) { startSentences($now); }; break;
        case 'snext': $job = function () use ($now, $mid) { nextSentence($now, $mid); }; break;
        case 'sesend': $job = function () use ($mid) { endSession($mid); }; break;
        case 'w': case 'wz':
            $job = function () use ($a, $now) { tapWord($a[1] ?? '', $a[0] === 'w' ? (int) ($a[2] ?? 0) : null, $now); };
            break;
        case 'th':
            $q = takeTask($a[1] ?? '', false);
            if (!$q) { $toast = 'Задание уже закрыто'; break; }
            $job = function () use ($q) { hintTask($q); };
            break;
        case 'tx': case 'tg': // показать ответ или оценить себя, если Gemini не ответил
            $q = takeTask($a[1] ?? '', true);
            if (!$q) { $toast = 'Задание уже закрыто'; break; }
            $right = $a[0] === 'tg' && ($a[2] ?? '') === '1';
            $job = function () use ($q, $right, $now, $mid) {
                if ($q['mid'] !== $mid) drop($q['mid']);
                $q['mid'] = $mid;
                $ex = details()[$q['id']]['ex'][0] ?? '';
                finishTask($q, $right, ($right ? '✅ Засчитано.' : '📖 Запомни и попробуй в следующий раз.') . "\n\n" . ($q['de'] !== '' ? '<b>' . esc($q['de']) . "</b>\n" . esc($q['ru']) : '<b>' . esc($q['word']) . '</b> — ' . esc($q['tr']) . ($ex !== '' ? "\n\n💬 " . esc($ex) : '')), $q['de'] !== '' ? $q['de'] : $ex, [], $now);
            };
            break;
        case 'save': $toast = saveSentence(); break;
        case 'sug': $job = function () use ($now, $mid) { startSuggest($now); }; break;
        case 'sa': case 'sk': case 'sn':
            $job = function () use ($a, $now, $mid) { decide($a[1] ?? '', $a[0][1], $mid, $now); };
            break;
        case 'sugend':
            sug(function ($g) { $g['left'] = 0; unset($g['cur']); return $g; });
            $job = function () use ($mid) { nextSuggest($mid); };
            break;
        case 'set1': $job = function () use ($now, $mid) { [$x, $r] = settingsView($now); show($x, $r, $mid); }; break;
        case 'set2': case 'mix': case 'st':
            if ($a[0] === 'mix') state(function ($s) { $s['set']['mix'] = ($s['set']['mix'] ?? 1) ? 0 : 1; return $s; });
            if ($a[0] === 'st') state(function ($s) use ($a) { $s['sk'] = ['step' => max(1, min(count(STEPS), ($s['sk']['step'] ?? 1) + (($a[1] ?? '') === '1' ? 1 : -1))), 'log' => []]; return $s; });
            $job = function () use ($mid) { [$x, $r] = settings2View(); show($x, $r, $mid); };
            break;
        case 'menu': $job = function () { menu(); }; break;
        case 'train': $job = function () use ($now) { startTraining($now); }; break;
        case 'end': $job = function () use ($mid) { finishTraining($mid); }; break;
        case 'stats': $job = function () use ($now) { [$x, $r] = statsView($now); show($x, $r); }; break;
        case 'set': $job = function () use ($now) { [$x, $r] = settingsView($now); show($x, $r); }; break;
        case '-': case '+':
            changeSetting($a[1] ?? '', $a[0] === '+' ? 1 : -1, $now);
            $job = function () use ($now, $mid, $a) { [$x, $r] = ($a[1] ?? '') === 'sug' ? settings2View() : settingsView($now); show($x, $r, $mid); };
            break;
        case 'type':
            state(function ($s) {
                $k = array_keys(TYPES);
                $i = (int) array_search($s['set']['type'] ?? 'auto', $k, true);
                $s['set']['type'] = $k[($i + 1) % count($k)];
                return $s;
            });
            $job = function () use ($now, $mid) { [$x, $r] = settingsView($now); show($x, $r, $mid); };
            break;
        case 'pause':
            $v = $a[1] ?? '0';
            $until = $v === '0' ? '' : ($v === 'x' ? FOREVER : addDays(dayKey($now), (int) $v));
            state(function ($s) use ($until) { $s['set']['pause'] = $until; return $s; });
            if ($until === '') makePlan($now, true);
            $job = function () use ($now, $mid) { [$x, $r] = settingsView($now); show($x, $r, $mid); };
            break;
        case 'sync':
            state(function ($s) { $s['resync'] = 1; return $s; });
            $toast = 'Обновлю в течение минуты';
            break;
        case 'close': $job = function () use ($mid) { drop($mid); }; break;
    }
    try { tg('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => $toast]); } catch (RuntimeException $e) { /* нажатие устарело, само действие важнее */ }
    if ($job) $job();
}

// ---------- Расписание ----------

function makePlan(int $now, bool $force = false): void {
    $today = dayKey($now);
    state(function ($s) use ($now, $today, $force) {
        if (!$force && ($s['plan']['day'] ?? '') === $today) return $s;
        $set = ($s['set'] ?? []) + DEFAULTS;
        $done = ($s['plan']['day'] ?? '') === $today ? ($s['plan']['fired'] ?? 0) : 0;
        $start = max($set['from'] * 60, minutesOf($now) + 1);
        $s['plan'] = ['day' => $today, 'fired' => $done, 'times' => randomTimes($start, $set['to'] * 60, max(0, $set['count'] - $done), 30)];
        return $s;
    });
}

/** Случайный вопрос, если подошло время. */
function schedule(int $now): void {
    makePlan($now);
    $min = minutesOf($now);
    $today = dayKey($now);
    $hit = false;
    $off = paused($today);
    $s = state(function ($s) use ($min, $off, &$hit) {
        $rest = [];
        foreach ($s['plan']['times'] as $t) {
            if ($t > $min) { $rest[] = $t; continue; }
            if ($min - $t <= 30) $hit = true; // опоздали больше чем на полчаса: пропускаем
            if (!$off) $s['plan']['fired']++; // пропущенное на паузе не тратит дневной лимит
        }
        $s['plan']['times'] = $rest;
        return $s;
    });
    if (!$hit || $off) return;
    if (isset($s['train']) && $now - ($s['train']['at'] ?? 0) < 7200) return; // идёт тренировка
    // Пока вопрос без ответа, новый не присылаем. Вчерашний или брошенная тренировка заменяются.
    foreach (['q', 't'] as $k) if (isset($s[$k]) && !in_array($s[$k]['mode'], ['train', 'ses'], true) && dayKey($s[$k]['at']) === $today) return;
    if (isset($s['t']) && $s['t']['mode'] === 'ses' && $now - $s['t']['at'] < 7200) return; // идёт занятие с предложениями
    state(function ($s) { unset($s['train'], $s['ses']); return $s; });
    if (aiKey() !== '' && setting('mix') && random_int(1, 4) === 1 && askSentence('rnd', $now)) return;
    ask('rnd', $now);
}

function ensureWebhook(): void {
    $c = cfg();
    $key = md5($c['BOT_TOKEN'] . $c['WEBHOOK_URL'] . '3');
    $s = state();
    if (($s['hook'] ?? '') === $key) return;
    $secret = $s['secret'] ?? bin2hex(random_bytes(24));
    state(function ($s) use ($secret) { $s['secret'] = $secret; return $s; });
    tg('setWebhook', ['url' => $c['WEBHOOK_URL'], 'secret_token' => $secret, 'allowed_updates' => ['message', 'callback_query']]);
    tg('setMyCommands', ['commands' => [
        ['command' => 'menu', 'description' => 'Меню'], ['command' => 'train', 'description' => 'Тренировка'], ['command' => 'now', 'description' => 'Вопрос сейчас'],
        ['command' => 'sentences', 'description' => 'Предложения'], ['command' => 'new', 'description' => 'Новые слова'],
        ['command' => 'stats', 'description' => 'Статистика'], ['command' => 'settings', 'description' => 'Настройки'],
    ]]);
    state(function ($s) use ($key) { $s['hook'] = $key; return $s; });
}

function syncJob(int $now): void {
    $c = words();
    $s = state();
    $full = !empty($s['resync']) || ($c['full'] ?? 0) < $now - 86400;
    if (!$full && ($c['at'] ?? 0) > $now - 600) return;
    try {
        sync($now, $full);
    } catch (RuntimeException $e) {
        // Один раз объясняем, если слова ждут; дальше молча пробуем каждую минуту
        if ((!empty($s['resync']) || !empty($s['hello'])) && empty($s['told'])) {
            state(function ($s) { $s['told'] = 1; return $s; });
            show('⚠️ Не получается прочитать базу Notion: ' . esc(cut($e->getMessage(), 200)) . "\n\nПроверь ключ в config.php и доступ интеграции к базе «Немецкие слова». Я пробую снова каждую минуту.");
        }
        throw $e;
    }
    if (!empty($s['told'])) state(function ($s) { unset($s['told']); return $s; });
    if (!empty($s['resync'])) {
        state(function ($s) { unset($s['resync']); return $s; });
        show('🔄 Слова обновлены: ' . counts(words()['items'], dayKey($now))['all'] . '.');
    }
    if (!empty($s['hello'])) {
        state(function ($s) { unset($s['hello']); return $s; });
        hello();
    }
}

function tick(int $now): void {
    $jobs = [
        function () { ensureWebhook(); },
        function () { flushPending(); },
        function () use ($now) { syncJob($now); },
        function () use ($now) { if (!empty(state()['owner']) && !empty(words()['items'])) schedule($now); },
        function () use ($now) { if (!empty(state()['owner']) && !empty(words()['items'])) suggestJob($now); },
        function () use ($now) { if (!empty(state()['owner']) && !empty(words()['items'])) poolJob($now); },
        function () use ($now) { enrichJob($now); },
    ];
    foreach ($jobs as $j) try { $j(); } catch (Throwable $e) { logErr($e); }
    $old = addDays(dayKey($now), -400);
    if (min(array_keys(state()['hist'] ?? []) ?: ['9']) < $old) state(function ($s) use ($old) {
        $s['hist'] = array_filter($s['hist'], function ($d) use ($old) { return $d >= $old; }, ARRAY_FILTER_USE_KEY);
        return $s;
    });
}
