<?php
// Предложения (11 ступеней), новые слова, подробная карточка.
declare(strict_types=1);

// Ступени: уровень языка и вид задания. Вверх — 8 верных из последних 10, вниз — не больше 2 верных из 6 и более.
const STEPS = [
    ['A2', 'build'], ['A2', 'gap'], ['A2', 'tr'], ['A2', 'own'],
    ['B1', 'gap'], ['B1', 'tr'], ['B1', 'own'], ['B1', 'text'],
    ['B2', 'tr'], ['B2', 'own'], ['B2', 'text'],
];
const KIND = ['build' => '🧩 Собери предложение', 'gap' => '✏️ Вставь пропущенное слово', 'tr' => '✍️ Переведи на немецкий', 'own' => '💭 Составь своё предложение', 'text' => '📝 Переведи текст'];
const KIND_S = ['build' => 'сборка', 'gap' => 'пропуск', 'tr' => 'перевод', 'own' => 'своё предложение', 'text' => 'текст'];
const SESSION = 5;

function step(): int { return max(1, min(count(STEPS), (int) (state()['sk']['step'] ?? 1))); }
function stepName(int $n): string { return STEPS[$n - 1][0] . ', ' . KIND_S[STEPS[$n - 1][1]]; }
function pool(?callable $c = null): array { return jsonFile('sent.json', $c); }
function typing(): void { try { tg('sendChatAction', ['chat_id' => state()['owner'], 'action' => 'typing']); } catch (RuntimeException $e) { /* не важно */ } }

function noKey(?int $mid = null): void {
    show('🔑 Для этого нужен ключ Gemini. Впиши его в файл <code>german-words/gemini.php</code> на хостинге, и раздел сразу заработает.', [[btn('🏠 Меню', 'menu')]], $mid);
}
function aiFail(Throwable $e, ?int $mid = null): void {
    logErr($e);
    $why = $e->getCode() === 429 ? 'исчерпан лимит запросов, попробуй позже' : (in_array($e->getCode(), [400, 401, 403], true) ? 'ключ не принят, проверь gemini.php' : 'нет ответа, попробуй ещё раз');
    show("⚠️ Gemini: $why.", [[btn('🔁 Ещё раз', 'sent'), btn('🏠 Меню', 'menu')]], $mid);
}

// ---------- Запас предложений ----------

function fits(array $x, string $cefr, string $kind): bool {
    if ($x['cefr'] !== $cefr || $x['long'] !== ($kind === 'text')) return false;
    $n = count(explode(' ', $x['de']));
    return $kind === 'gap' ? $x['gap'] !== '' : ($kind === 'build' ? $n >= 3 && $n <= 12 : true);
}

function refill(string $cefr, bool $long): void {
    $items = array_filter(words()['items'] ?? [], function ($w) { return usable($w) && !$w['done'] && $w['pos'] !== 'Предложение'; });
    $started = array_filter($items, function ($w) { return !isNew($w); });
    $from = count($started) >= 8 ? $started : $items;
    $ids = array_keys($from);
    shuffle($ids);
    // Сначала те, что уже почти выучены: им пора в предложения
    usort($ids, function ($a, $b) use ($from) { return (wordLevel($from[$b]) >= 4 ? 1 : 0) <=> (wordLevel($from[$a]) >= 4 ? 1 : 0); });
    $pick = $known = [];
    foreach (array_slice($ids, 0, $long ? 4 : 8) as $id) $pick[$id] = $from[$id];
    foreach (array_slice($ids, $long ? 4 : 8, 30) as $id) $known[] = $from[$id]['w'];
    if (!$pick) throw new RuntimeException('Нет слов для предложений');
    $tags = state()['tags'] ?? [];
    arsort($tags);
    $new = makeSentences($pick, $known, $cefr, $long, array_slice(array_keys(array_filter($tags, function ($n) { return $n >= 3; })), 0, 3));
    if (!$new) throw new RuntimeException('Gemini не прислал подходящих предложений');
    pool(function ($p) use ($new) { $p['s'] = array_slice(array_merge($p['s'] ?? [], $new), -200); return $p; });
}

/** Заранее готовит предложения, чтобы не ждать во время занятия. */
function poolJob(int $now): void {
    if (aiKey() === '' || (state()['aiOff'] ?? 0) > $now) return;
    [$cefr, $kind] = STEPS[step() - 1];
    if ($kind === 'own') return;
    if (count(array_filter(pool()['s'] ?? [], function ($x) use ($cefr, $kind) { return fits($x, $cefr, $kind); })) >= 3) return;
    state(function ($s) use ($now) { $s['aiOff'] = $now + 180; return $s; }); // не чаще раза в 3 минуты, даже при ошибках
    refill($cefr, $kind === 'text');
}

// ---------- Задание ----------

/** Закрывает открытое задание и убирает его сообщение. */
function closeTask(?int $keep): void {
    $old = [];
    state(function ($s) use (&$old) {
        foreach (['q', 't'] as $k) if (isset($s[$k])) { $old[] = $s[$k]['mid'] ?? 0; unset($s[$k]); }
        return $s;
    });
    foreach ($old as $m) if ($m && $m !== $keep) drop($m);
}

function startSentences(int $now, ?int $mid = null): void {
    if (aiKey() === '') { noKey($mid); return; }
    state(function ($s) { unset($s['train']); $s['ses'] = ['n' => 0, 'ok' => 0]; return $s; });
    askSentence('ses', $now, $mid);
}

function askSentence(string $mode, int $now, ?int $mid = null): bool {
    $n = step();
    if ($n > 1 && random_int(1, 100) <= 25) $n = random_int(1, $n - 1); // иногда повторяем пройденное
    [$cefr, $kind] = STEPS[$n - 1];
    $items = words()['items'] ?? [];
    if ($kind === 'own') {
        $good = array_filter($items, function ($w) { return usable($w) && in_array($w['pos'], ['Глагол', 'Существительное', 'Прилагательное', 'Наречие'], true); });
        $best = array_filter($good, function ($w) { return !isNew($w); }) ?: $good;
        if (!$best) return false;
        $id = (string) array_rand($best);
        $x = ['id' => $id, 'ru' => '', 'de' => '', 'alt' => [], 'gap' => ''];
    } else {
        $x = null;
        for ($try = 0; $try < 2 && !$x; $try++) {
            pool(function ($p) use ($cefr, $kind, &$x) {
                foreach ($p['s'] ?? [] as $i => $s) if (fits($s, $cefr, $kind)) { $x = $s; array_splice($p['s'], $i, 1); break; }
                return $p;
            });
            if ($x || $try) break;
            if ($mode === 'rnd') return false;
            $mid = show('🤖 Готовлю предложения с твоими словами, это до полминуты…', [], $mid);
            typing();
            try { refill($cefr, $kind === 'text'); } catch (RuntimeException $e) { aiFail($e, $mid); return false; }
        }
        if (!$x) { aiFail(new RuntimeException('Не нашлось предложения для этого задания'), $mid); return false; }
    }
    $w = $items[$x['id']] ?? null;
    $t = ['k' => bin2hex(random_bytes(3)), 'kind' => $kind, 'cefr' => $cefr, 'step' => $n, 'mode' => $mode, 'at' => $now, 'got' => [], 'toks' => [],
        'word' => $w ? $w['w'] : '', 'tr' => $w ? $w['tr'] : ''] + $x;
    if ($kind === 'build') {
        $t['toks'] = explode(' ', (string) preg_replace('/[.!?]+$/u', '', $x['de']));
        $src = $t['toks'];
        for ($i = 0; $i < 5 && $t['toks'] === $src; $i++) shuffle($t['toks']);
    }
    closeTask($mid);
    $t['mid'] = show(taskText($t), taskRows($t), $mid);
    state(function ($s) use ($t) { $s['t'] = $t; return $s; });
    return true;
}

function taskText(array $t, string $extra = ''): string {
    $s = state()['ses'] ?? ['n' => 0];
    $x = ($t['mode'] === 'ses' ? '<i>' . ($s['n'] + 1) . ' из ' . SESSION . '</i>  ' : '') . '<b>' . KIND[$t['kind']] . "</b>  <i>{$t['cefr']}</i>\n\n";
    if ($t['kind'] === 'own') $x .= 'Слово: <b>' . esc($t['word']) . '</b> — ' . esc($t['tr']) . "\n\nНапиши с ним предложение по-немецки.";
    elseif ($t['kind'] === 'gap') $x .= esc((string) preg_replace('/(?<!\p{L})' . preg_quote($t['gap'], '/') . '(?!\p{L})/u', '_____', $t['de'], 1)) . "\n\n<i>" . esc($t['ru']) . '</i>'
        . ($t['cefr'] === 'A2' && $t['word'] !== '' ? "\n\nСлово: <b>" . esc($t['word']) . '</b>, поставь его в нужную форму.' : "\n\nНапиши пропущенное слово.");
    else $x .= '<b>' . esc($t['ru']) . '</b>';
    if ($t['kind'] === 'build') $x .= "\n\n" . ($t['got'] ? '➡️ ' . esc(implode(' ', array_map(function ($i) use ($t) { return $t['toks'][$i]; }, $t['got']))) : 'Нажимай слова по порядку.');
    if ($t['kind'] === 'tr' || $t['kind'] === 'text') $x .= "\n\nНапиши перевод сообщением.";
    return $x . ($extra !== '' ? "\n\n$extra" : '');
}

function taskRows(array $t): array {
    $rows = [];
    if ($t['kind'] === 'build') {
        $b = [];
        foreach ($t['toks'] as $i => $w) if (!in_array($i, $t['got'], true)) $b[] = btn($w, "w:{$t['k']}:$i");
        $rows = array_chunk($b, 3);
        if ($t['got']) $rows[] = [btn('↩️ Убрать последнее', "wz:{$t['k']}")];
    } else $rows[] = [btn('💡 Подсказка', "th:{$t['k']}")];
    $rows[] = [btn('🤷 Показать ответ', "tx:{$t['k']}"), btn('⏹ Закончить', 'sesend')];
    return $rows;
}

function takeTask(string $key, bool $close): ?array {
    $t = null;
    state(function ($s) use ($key, $close, &$t) {
        if (($s['t']['k'] ?? '') !== $key) return $s;
        $t = $s['t'];
        if ($close) unset($s['t']);
        return $s;
    });
    return $t;
}

/** Нажато слово в «Собери предложение» или «Убрать последнее» ($i = null). */
function tapWord(string $key, ?int $i, int $now): bool {
    $t = null;
    state(function ($s) use ($key, $i, &$t) {
        if (($s['t']['k'] ?? '') !== $key) return $s;
        if ($i === null) array_pop($s['t']['got']);
        elseif (isset($s['t']['toks'][$i]) && !in_array($i, $s['t']['got'], true)) $s['t']['got'][] = $i;
        $t = $s['t'];
        return $s;
    });
    if (!$t) return false;
    if (count($t['got']) < count($t['toks'])) { show(taskText($t), taskRows($t), $t['mid']); return true; }
    answerTask($t, implode(' ', array_map(function ($i) use ($t) { return $t['toks'][$i]; }, $t['got'])), $now);
    return true;
}

function hintTask(array $t): void {
    if ($t['kind'] === 'gap') $h = 'Первая буква: <b>' . esc(mb_substr($t['gap'], 0, 1)) . '</b>, букв: ' . mb_strlen($t['gap']);
    elseif ($t['kind'] === 'own') {
        $d = details()[$t['id']] ?? [];
        $h = !empty($d['ex']) ? 'Пример: ' . esc($d['ex'][0]) : (!empty($d['prep']) ? esc($d['prep'][0]) : 'Начни просто: Ich …');
    } else {
        $w = explode(' ', $t['de']);
        $h = 'Начало: <b>' . esc(implode(' ', array_slice($w, 0, max(2, (int) ceil(count($w) / 3))))) . ' …</b>';
    }
    show(taskText($t, "💡 $h"), taskRows($t), $t['mid']);
}

/** Проверяет ответ и показывает разбор. */
function answerTask(array $t, string $in, int $now): void {
    $in = mb_substr(clean($in), 0, 600);
    $typed = $t['kind'] !== 'build';
    $r = ['ok' => false, 'fixed' => '', 'tip' => '', 'errors' => []];
    $known = false;
    foreach (array_merge([$t['de']], $t['alt']) as $v) if ($v !== '' && sameSentence($in, $v)) $known = true;
    if ($t['kind'] === 'gap') {
        $a = foldDe($in);
        $b = foldDe($t['gap']);
        $r['ok'] = $a === $b || sameSentence($in, $t['de']);
        if (!$r['ok'] && typoOk($a, $b)) $r['tip'] = 'Почти: проверь окончание и написание.';
    } elseif ($known) $r['ok'] = true;
    else {
        $wait = $typed ? show('🤖 Проверяю…') : $t['mid'];
        if (!$typed) show('🤖 Проверяю…', [], $wait);
        typing();
        try {
            $r = judgeSentence($t, $in);
        } catch (RuntimeException $e) {
            logErr($e);
            if ($typed) drop($wait);
            show("⚠️ Gemini сейчас не отвечает. Сравни сам.\n\nТвой ответ: " . esc($in) . ($t['de'] !== '' ? "\nОбразец: <b>" . esc($t['de']) . '</b>' : ''),
                [[btn('✅ Верно', "tg:{$t['k']}:1"), btn('❌ Есть ошибки', "tg:{$t['k']}:0")]], $typed ? null : $t['mid']);
            return;
        }
        if ($typed) drop($wait);
    }
    if (!takeTask($t['k'], true)) return; // уже проверено
    if ($typed) { drop($t['mid']); $t['mid'] = null; }
    $x = ($r['ok'] ? ($r['errors'] ? '🟡 <b>Почти без ошибок</b>' : '✅ <b>Верно</b>') : '❌ <b>Есть ошибки</b>') . "\n\n";
    $de = $t['de'];
    if ($t['kind'] === 'gap') $x .= ($r['ok'] ? '' : 'Твой ответ: <s>' . esc($in) . "</s>\n") . str_replace(esc($t['gap']), '<b>' . esc($t['gap']) . '</b>', esc($de));
    else {
        $x .= 'Твой ответ: ' . esc($in);
        if ($r['fixed'] !== '' && !sameSentence($r['fixed'], $in)) { $x .= "\nИсправлено: <b>" . esc($r['fixed']) . '</b>'; if ($de === '') $de = $r['fixed']; }
        if ($t['de'] !== '' && !sameSentence($t['de'], $in)) $x .= "\nОбразец: " . esc($t['de']);
        if ($de === '') $de = $in;
    }
    foreach ($r['errors'] as $e) $x .= "\n\n• <b>" . esc((string) ($e['tag'] ?? '')) . '</b>: ' . esc((string) ($e['was'] ?? '')) . ' → <b>' . esc((string) ($e['now'] ?? '')) . "</b>\n" . esc((string) ($e['why'] ?? ''));
    if ($r['tip'] !== '') $x .= "\n\n💡 " . esc($r['tip']);
    finishTask($t, $r['ok'], $x, $de, array_column($r['errors'], 'tag'), $now);
}

function finishTask(array $t, bool $ok, string $text, string $de, array $tags, int $now): void {
    $day = dayKey($now);
    $move = 0;
    $s = state(function ($s) use ($t, $ok, $day, $tags, $de, &$move) {
        $h = $s['hist'][$day] ?? ['n' => 0, 'ok' => 0, 'new' => 0];
        $h['s'] = ($h['s'] ?? 0) + 1;
        $h['sok'] = ($h['sok'] ?? 0) + ($ok ? 1 : 0);
        $s['hist'][$day] = $h;
        foreach (array_unique($tags) as $g) if (in_array($g, TAGS, true)) $s['tags'][$g] = min(20, ($s['tags'][$g] ?? 0) + 1);
        if ($ok && !$tags) foreach ($s['tags'] ?? [] as $g => $n) $s['tags'][$g] = max(0, $n - 0.25); // без ошибок: слабые места понемногу забываются
        $k = $s['sk'] ?? ['step' => 1, 'log' => []];
        if ($t['step'] === $k['step']) { // повторение пройденного на ступень не влияет
            $k['log'] = array_slice(array_merge($k['log'], [$ok ? 1 : 0]), -10);
            $sum = array_sum($k['log']);
            if ($sum >= 8 && $k['step'] < count(STEPS)) $move = 1;
            elseif (count($k['log']) >= 6 && $sum <= 2 && $k['step'] > 1) $move = -1;
            if ($move) $k = ['step' => $k['step'] + $move, 'log' => []];
        }
        $s['sk'] = $k;
        if ($t['mode'] === 'ses' && isset($s['ses'])) { $s['ses']['n']++; if ($ok) $s['ses']['ok']++; }
        $s['save'] = ['id' => $t['id'], 'de' => $de, 'ru' => $t['ru']];
        return $s;
    });
    if ($move) $text .= "\n\n" . ($move > 0 ? '🚀 <b>Новая ступень: ' : '↘️ <b>Вернёмся на ступень: ') . $s['sk']['step'] . ' из ' . count(STEPS) . '</b> (' . stepName($s['sk']['step']) . ')';
    else $text .= "\n\n<i>Ступень {$s['sk']['step']} из " . count(STEPS) . ', ' . stepName($s['sk']['step']) . ': верно ' . array_sum($s['sk']['log']) . ' из 8 нужных</i>';
    $ses = $s['ses'] ?? null;
    $rows = [[btn($t['mode'] === 'ses' ? ($ses && $ses['n'] >= SESSION ? '🏁 Итог' : '➡️ Дальше') : '✍️ Ещё предложения', $t['mode'] === 'ses' ? 'snext' : 'sent'), btn('🏠 Меню', 'menu')]];
    $rows[] = [btn('💾 В Notion', 'save'), btn('📚 О слове', "info:{$t['id']}")];
    show($text, $rows, $t['mid']);
}

function nextSentence(int $now, ?int $mid): void {
    $s = state();
    if (isset($s['t']) && $s['t']['mode'] === 'ses') return; // двойное нажатие
    if (isset($s['ses']) && $s['ses']['n'] < SESSION) { askSentence('ses', $now, $mid); return; }
    endSession($mid);
}

function endSession(?int $mid): void {
    $ses = state()['ses'] ?? ['n' => 0, 'ok' => 0];
    closeTask($mid);
    state(function ($s) { unset($s['ses']); return $s; });
    show($ses['n'] ? "🏁 <b>Занятие закончено</b>\nВерно: {$ses['ok']} из {$ses['n']}\nСтупень: " . step() . ' из ' . count(STEPS) . ' (' . stepName(step()) . ')' : 'Занятие остановлено.',
        [[btn('🔁 Ещё ' . SESSION, 'sent'), btn(B_TRAIN, 'train')], [btn('🏠 Меню', 'menu')]], $mid);
}

/** Дописывает разобранное предложение на страницу слова. */
function saveSentence(): string {
    $x = null;
    state(function ($s) use (&$x) { $x = $s['save'] ?? null; unset($s['save']); return $s; });
    if (!$x) return 'Уже сохранено';
    try {
        notion('PATCH', "/blocks/{$x['id']}/children", ['children' => [bullet($x['de'] . ($x['ru'] !== '' ? ' — ' . $x['ru'] : ''))]]);
    } catch (RuntimeException $e) {
        logErr($e);
        state(function ($s) use ($x) { $s['save'] = $x; return $s; });
        return 'Notion не ответил, попробуй ещё раз';
    }
    return '💾 Записано на страницу слова';
}

function rich(string $s): array { return ['rich_text' => $s === '' ? [] : [['type' => 'text', 'text' => ['content' => mb_substr($s, 0, 1900)]]]]; }
function bullet(string $s): array { return ['object' => 'block', 'type' => 'bulleted_list_item', 'bulleted_list_item' => rich($s)]; }

// ---------- Подробная карточка ----------

function infoText(string $id, array $w, array $d): string {
    $l = wordLevel($w);
    $t = '📚 <b>' . esc($w['w']) . '</b>' . (!empty($d['level']) ? "  <i>{$d['level']}</i>" : '') . "\n" . esc($w['full'] !== '' ? cut($w['full'], 300) : $w['tr'])
        . "\n\n" . ($l > 5 ? '🎓 выучено' : bar($l, 5) . " уровень $l из 5: " . LEVELS[$l]);
    if (!empty($d['ai'])) return $t . "\n\n" . $d['ai'];
    if (!empty($d['defs'])) $t .= "\n\n<b>Значения</b>\n• " . implode("\n• ", array_map(function ($x) { return esc(cut($x, 180)); }, $d['defs']));
    if (!empty($d['prep'])) $t .= "\n\n<b>Управление</b>\n• " . implode("\n• ", array_map(function ($x) { return esc(cut($x, 120)); }, $d['prep']));
    foreach ($d['forms'] ?? [] as $h => $rows) $t .= "\n\n<b>" . esc((string) $h) . "</b>\n" . esc(implode(', ', $rows));
    if (!empty($d['ex'])) $t .= "\n\n<b>Примеры</b>\n• " . implode("\n• ", array_map(function ($x) { return esc(cut($x, 220)); }, $d['ex']));
    return $t;
}

function showInfo(string $id, int $now): void {
    $w = words()['items'][$id] ?? null;
    if (!$w) { show('Этого слова больше нет в базе.'); return; }
    $d = details()[$id] ?? null;
    if (!$d) { typing(); try { $d = loadDetails($id, $w['w'], $now); } catch (RuntimeException $e) { logErr($e); } }
    $rows = [];
    if (empty($d['ai'])) $rows[] = [btn('🤖 Объяснить по-русски', "ai:$id")];
    $rows[] = $w['url'] !== '' ? [['text' => '📖 Notion', 'url' => $w['url']], ['text' => '🔊 Сайт', 'url' => SITE . rawurlencode(siteWord($w['w']) ?? $w['w'])]] : [btn('🏠 Меню', 'menu')];
    show(infoText($id, $w, array_diff_key($d ?? [], ['ai' => 1])), $rows);
}

function showExplain(string $id, ?int $mid): void {
    $w = words()['items'][$id] ?? null;
    if (!$w) return;
    if (aiKey() === '') { noKey(); return; }
    $d = details()[$id] ?? [];
    if (empty($d['ai'])) {
        typing();
        try { $d['ai'] = explainWord($w); } catch (RuntimeException $e) { aiFail($e); return; }
        details(function ($a) use ($id, $d) { $a[$id] = ($a[$id] ?? ['none' => 1, 'at' => 0]) + ['ai' => $d['ai']]; return $a; });
    }
    show(infoText($id, $w, $d), [[btn('📚 Формы и значения', "info:$id"), btn('🏠 Меню', 'menu')]]);
}

// ---------- Новые слова ----------

function sug(?callable $c = null): array { return jsonFile('sug.json', $c); }

function startSuggest(int $now, ?int $mid = null): void {
    if (aiKey() === '') { noKey($mid); return; }
    sug(function ($g) { $g['left'] = max(1, setting('sug')); $g['added'] = 0; unset($g['cur']); return $g; });
    nextSuggest($mid);
}

function nextSuggest(?int $mid): void {
    $g = sug();
    if (($g['left'] ?? 0) <= 0) {
        show('👌 На сегодня хватит. Добавлено слов: ' . ($g['added'] ?? 0) . '.', [[btn('➕ Ещё слова', 'sug'), btn('🏠 Меню', 'menu')]], $mid);
        return;
    }
    $have = array_flip(haveWords());
    $x = null;
    for ($try = 0; $try < 2 && !$x; $try++) {
        sug(function ($g) use ($have, &$x) { while (!empty($g['queue'])) { $c = array_shift($g['queue']); if (!isset($have[bareWord($c['de'])])) { $x = $c; break; } } return $g; });
        if ($x || $try) break;
        $mid = show('🤖 Подбираю слова под твой уровень…', [], $mid);
        typing();
        $seen = array_merge(haveWords(), $g['known'] ?? [], $g['no'] ?? []);
        try { $new = makeSuggestions(STEPS[step() - 1][0], $seen); } catch (RuntimeException $e) { aiFail($e, $mid); return; }
        sug(function ($g) use ($new) { $g['queue'] = $new; return $g; });
    }
    if (!$x) { show('Сейчас новых слов не нашлось, попробуй позже.', [[btn('🏠 Меню', 'menu')]], $mid); return; }
    offer($x, $mid, true);
}

function haveWords(): array {
    $o = [];
    foreach (words()['items'] ?? [] as $w) if ($w['w'] !== '' && $w['pos'] !== 'Русская карточка' && $w['pos'] !== 'Предложение') $o[] = bareWord($w['w']);
    return array_values(array_unique($o));
}

/** Карточка предложенного слова. Что нашлось на сайте, важнее ответа ИИ. */
function offer(array $x, ?int $mid, bool $series): void {
    try {
        $d = lookup($x['de']);
        if ($d) {
            if ($d['ru']) $x['full'] = implode(', ', $d['ru']);
            if ($d['level'] !== '') $x['level'] = $d['level'];
            $x['site'] = $d;
        }
    } catch (RuntimeException $e) { logErr($e); }
    $x['k'] = bin2hex(random_bytes(3));
    $x['series'] = $series;
    sug(function ($g) use ($x) { $g['cur'] = $x; return $g; });
    $t = '➕ <b>' . esc($x['de']) . '</b>  <i>' . esc($x['level']) . ', ' . esc(mb_strtolower($x['pos'])) . "</i>\n" . esc($x['ru']);
    if ($x['forms'] !== '') $t .= "\n<i>" . esc($x['forms']) . '</i>';
    if (!empty($x['site']['defs'])) $t .= "\n\n" . esc(cut($x['site']['defs'][0], 180));
    if ($x['ex']) $t .= "\n\n💬 " . esc($x['ex'][0]);
    $rows = [[btn('➕ Добавить', "sa:{$x['k']}"), btn('🙈 Уже знаю', "sk:{$x['k']}")]];
    $rows[] = $series ? [btn('🚫 Не нужно', "sn:{$x['k']}"), btn('⏹ Закончить', 'sugend')] : [btn('✖️ Не добавлять', 'close')];
    show($t, $rows, $mid);
}

/** Решение по предложенному слову: a — добавить, k — уже знаю, n — не нужно. */
function decide(string $key, string $how, ?int $mid, int $now): bool {
    $x = null;
    sug(function ($g) use ($key, $how, &$x) {
        if (($g['cur']['k'] ?? '') !== $key) return $g;
        $x = $g['cur'];
        unset($g['cur']);
        if ($how !== 'a') $g[$how === 'k' ? 'known' : 'no'] = array_slice(array_merge($g[$how === 'k' ? 'known' : 'no'] ?? [], [bareWord($x['de'])]), -500);
        if ($x['series']) $g['left'] = ($g['left'] ?? 1) - 1;
        return $g;
    });
    if (!$x) return false;
    if ($how === 'a') {
        try { createWord($x, $now); } catch (RuntimeException $e) {
            logErr($e);
            sug(function ($g) use ($x) { $g['cur'] = $x; if ($x['series']) $g['left']++; return $g; });
            show('⚠️ Notion не записал слово «' . esc($x['de']) . '». Если это повторяется, проверь, что у интеграции есть право добавлять записи.', [[btn('🔁 Ещё раз', "sa:{$x['k']}"), btn('🏠 Меню', 'menu')]]);
            return true;
        }
        sug(function ($g) { $g['added'] = ($g['added'] ?? 0) + 1; return $g; });
    }
    if ($x['series']) nextSuggest($mid);
    else show($how === 'a' ? '✅ <b>' . esc($x['de']) . '</b> теперь в базе.' : 'Хорошо, не добавляю.', [[btn('🏠 Меню', 'menu')]], $mid);
    return true;
}

/** Новая запись в базе: те же поля, что заполняет скрипт с сайта. */
function createWord(array $x, int $now): void {
    if (in_array(bareWord($x['de']), haveWords(), true)) return; // успел добавиться другим путём
    $types = ['Существительное' => 'das Substantiv', 'Глагол' => 'das Verb', 'Прилагательное' => 'das Adjektiv', 'Наречие' => 'das Adverb', 'Фраза' => 'die Phrase'];
    $ex = array_slice(array_merge($x['ex'], $x['site']['ex'] ?? []), 0, 4);
    $body = [
        'parent' => ['type' => 'data_source_id', 'data_source_id' => cfg()['NOTION_DATA_SOURCE_ID']],
        'properties' => [
            'Word' => ['title' => rich($x['de'])['rich_text']], 'Translate' => rich($x['full'] ?? $x['ru']), 'Другие времена' => rich($x['forms']),
            'Type' => ['multi_select' => isset($types[$x['pos']]) ? [['name' => $types[$x['pos']]]] : []],
            'Примечания' => rich('Добавлено ботом' . ($x['level'] !== '' ? ", {$x['level']}" : '')),
            'Через сколько повторить?' => ['number' => 1], 'Repeated date' => ['date' => ['start' => addDays(dayKey($now), -2)]],
        ],
    ];
    if (isset($x['full'])) { // на сайте переводов много, главный берём у ИИ
        $body['properties']['Перевод вручную'] = rich($x['ru']);
        $body['properties']['VebformenLink'] = ['url' => SITE . rawurlencode(siteWord($x['de']) ?? $x['de'])];
    }
    if ($ex) $body['children'] = array_merge([['object' => 'block', 'type' => 'heading_3', 'heading_3' => rich('Примеры использования:')]], array_map('bullet', $ex));
    $p = notion('POST', '/pages', $body);
    $id = str_replace('-', '', (string) $p['id']);
    $w = toWord($p);
    if ($w['pos'] === '' || $w['pos'] === 'Русская карточка') $w['pos'] = $x['pos'];
    if ($w['tr'] === '') $w['tr'] = $x['ru'];
    words(function ($c) use ($id, $w, $now) { $c['items'][$id] = $w + ['t' => $now]; return $c; });
    if (!empty($x['site'])) details(function ($a) use ($id, $x, $now) { $a[$id] = $x['site'] + ['at' => $now]; return $a; });
}

/** Раз в день напоминает о новых словах, ничего не навязывая. */
function suggestJob(int $now): void {
    $n = setting('sug');
    $day = dayKey($now);
    if (!$n || aiKey() === '' || paused($day) || (sug()['day'] ?? '') === $day) return;
    $min = minutesOf($now);
    if ($min < setting('from') * 60 + 60 || $min >= setting('to') * 60) return;
    sug(function ($g) use ($day) { $g['day'] = $day; return $g; });
    show("➕ Подобрать $n " . ($n === 1 ? 'новое слово' : 'новых слова') . ' уровня ' . STEPS[step() - 1][0] . '?', [[btn('👀 Посмотреть', 'sug'), btn('Не сегодня', 'close')]], null, true);
}

/** Слово, присланное в чат просто так: ищем у себя, потом предлагаем добавить. */
function lookupChat(string $in, int $now): bool {
    $in = clean($in);
    if ($in === '' || mb_strlen($in) > 40 || count(explode(' ', $in)) > 4 || !preg_match('/^[\p{L}\s\-·()]+$/u', $in)) return false;
    $b = bareWord($in);
    $ru = foldRu($in);
    foreach (words()['items'] ?? [] as $id => $w) {
        if (!usable($w)) continue;
        if (bareWord($w['w']) === $b || in_array($ru, array_map('foldRu', meanings($w['tr'])), true)) { showInfo((string) $id, $now); return true; }
    }
    if (aiKey() === '') return false;
    typing();
    try { $x = describeWord($in); } catch (RuntimeException $e) { aiFail($e); return true; }
    if (!$x) { show('Такого слова не нашёл: <b>' . esc($in) . '</b>. Проверь написание.', [[btn('🏠 Меню', 'menu')]]); return true; }
    if (in_array(bareWord($x['de']), haveWords(), true)) { foreach (words()['items'] as $id => $w) if (bareWord($w['w']) === bareWord($x['de'])) { showInfo((string) $id, $now); return true; } }
    offer($x, null, false);
    return true;
}
