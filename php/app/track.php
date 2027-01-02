<?php
// Счётчики дней, приём бадов и таблеток, привычки из Kaizen.
// Данные живут в Notion; cache.json — их копия, чтобы бот отвечал быстро.
declare(strict_types=1);

const DS = [
    'counters' => '7f334f03-deb8-4cf7-ac1c-86562e353fd7',
    'pills' => '999e8295-0d75-4640-b9b7-643398d4ffb4',
    'log' => '448c3817-e630-81cf-9096-000bb085aa20',
    'kaizen' => '72055a7a-76bf-48fe-aeba-24c5b125fc95',
    'dates' => '448c3817-e630-8117-8291-000b91d23648',
];
const SEC = ['c' => 'counters', 'p' => 'pills', 'h' => 'habits', 'd' => 'dates'];
const TEMPLATE = '581e5dfa67ff4b659befae2d48fc2aae'; // ProjectTemplate в Kaizen DB
const MILESTONES = [3, 7, 14, 21, 30, 45, 60, 90, 120, 150, 180, 200, 250, 300, 365];
const NAG = 3600;      // повторить напоминание о приёме через час
const DIGEST = 1290;   // 21:30 — вечерняя сводка
const DONE = ['Done', 'Done Week'];

function ds(string $k): string { return cfg()['DS_' . strtoupper($k)] ?? DS[$k]; }
function diffDays(string $a, string $b): int { return (int) round((strtotime($b . ' UTC') - strtotime($a . ' UTC')) / 86400); }
function dm(string $day): string { return substr($day, 8, 2) . '.' . substr($day, 5, 2); }
function dmy(string $day): string { return dm($day) . '.' . substr($day, 0, 4); }
function plural(int $n, string $a, string $b, string $c): string {
    $m = abs($n) % 100;
    $k = $m % 10;
    return $n . ' ' . ($m > 10 && $m < 20 ? $c : ($k === 1 ? $a : ($k > 1 && $k < 5 ? $b : $c)));
}
function daysN(int $n): string { return plural($n, 'день', 'дня', 'дней'); }
function bar(float $part, int $w = 10): string {
    $f = (int) round(max(0, min(1, $part)) * $w);
    return str_repeat('▰', $f) . str_repeat('▱', $w - $f);
}
function setting(string $k): bool { return state()['set'][$k] ?? true; }

// ---------- Копия данных Notion ----------

function cache(?callable $change = null): array {
    return jsonFile(cfg()['CACHE_FILE'] ?? __DIR__ . '/cache.json', $change) + ['counters' => [], 'pills' => [], 'log' => [], 'habits' => [], 'tasks' => [], 'dates' => []];
}

/** Меняет строку в копии. rev нужен, чтобы параллельная синхронизация не затёрла правку. */
function put(string $sec, string $id, ?array $row): void {
    cache(function ($c) use ($sec, $id, $row) {
        if ($row === null) unset($c[$sec][$id]); else $c[$sec][$id] = $row;
        $c['rev'][$sec] = ($c['rev'][$sec] ?? 0) + 1;
        return $c;
    });
}

function pText(array $x, string $n): string {
    $o = '';
    foreach ($x[$n]['title'] ?? $x[$n]['rich_text'] ?? [] as $t) $o .= $t['plain_text'] ?? '';
    return trim($o);
}
function pNum(array $x, string $n): ?int { return isset($x[$n]['number']) ? (int) $x[$n]['number'] : null; }
function pDay(array $x, string $n): ?string { $t = notionDate($x[$n]['date'] ?? null); return $t === null ? null : dayKey($t); }
function pRel(array $x, string $n): ?string { return isset($x[$n]['relation'][0]['id']) ? str_replace('-', '', $x[$n]['relation'][0]['id']) : null; }

/** Эмодзи страницы; null — иконки нет, '' — своя картинка, её не трогаем. */
function pIcon(array $p): ?string { return empty($p['icon']) ? null : ($p['icon']['emoji'] ?? ''); }
function pInv(array $x): array { return array_column($x['Invest/Spend']['multi_select'] ?? [], 'name'); }

function rowOf(string $sec, array $p): array {
    $x = $p['properties'];
    $r = ['id' => str_replace('-', '', $p['id']), 'url' => $p['url'] ?? '', 'born' => strtotime($p['created_time'] ?? 'now')];
    if ($sec === 'counters') return $r + ['name' => pText($x, 'Name') ?: 'Без названия', 'start' => pDay($x, 'Start Date'), 'soft' => ($x['Режим']['select']['name'] ?? '') === 'Мягкий',
        'goal' => pNum($x, 'Цель, дней'), 'record' => pNum($x, 'Рекорд') ?? 0, 'on' => ($x['Progress']['status']['name'] ?? '') === 'Actual'];
    if ($sec === 'pills') {
        $wd = [];
        foreach ($x['Дни недели']['multi_select'] ?? [] as $o) if (($i = array_search($o['name'], WD, true)) !== false) $wd[] = $i;
        sort($wd);
        return $r + ['name' => pText($x, 'Препарат') ?: 'Без названия', 'dose' => pText($x, 'Доза'), 'times' => parseTimes(pText($x, 'Время')) ?: [540],
            'start' => pDay($x, 'Начал'), 'len' => pNum($x, 'Приём, дней') ?: null, 'rest' => pNum($x, 'Сколько дней перерыв') ?: 0, 'cycles' => pNum($x, 'Циклов') ?: null,
            'every' => max(1, pNum($x, 'Каждые N дней') ?? 1), 'days' => $wd, 'on' => (bool) ($x['Активно']['checkbox'] ?? false),
            'end' => pDay($x, 'Когда закончить'), 'next' => pDay($x, 'Когда начать следующий прием')];
    }
    if ($sec === 'dates') {
        $w = $x['Дата']['date']['start'] ?? '';
        return $r + ['name' => pText($x, 'Событие') ?: 'Без названия', 'dt' => strlen($w) > 10, 'at' => $w === '' ? null : (strlen($w) > 10 ? notionDate($x['Дата']['date']) : at($w, 0)),
            'repeat' => $x['Повтор']['select']['name'] ?? null, 'notify' => array_column($x['Напомнить']['multi_select'] ?? [], 'name')];
    }
    if ($sec === 'log') return ['id' => $r['id'], 'ev' => $x['Событие']['select']['name'] ?? '', 'at' => notionDate($x['Дата']['date'] ?? null) ?? $r['born'],
        'c' => pRel($x, 'Счётчик'), 'p' => pRel($x, 'Препарат')];
    if ($sec === 'habits') return $r + ['name' => pText($x, 'Name') ?: 'Без названия', 'st' => $x['Progress']['status']['name'] ?? '', 'inv' => pInv($x), 'icon' => pIcon($p)];
    return ['id' => $r['id'], 'h' => pRel($x, 'HighTask'), 'name' => pText($x, 'Name'), 'at' => notionDate($x['Date']['date'] ?? null),
        'dt' => strlen($x['Date']['date']['start'] ?? '') > 10, 'st' => $x['Progress']['status']['name'] ?? '', 'inv' => pInv($x), 'icon' => pIcon($p)];
}

function queryAll(string $ds, ?array $filter, array $props = []): array {
    $q = '';
    if ($props) {
        // В Kaizen много тяжёлых формул, поэтому просим только нужные поля
        $ids = cache()['ids'][$ds] ?? null;
        if (!$ids) {
            foreach (notion('GET', "/data_sources/$ds")['properties'] ?? [] as $n => $p) $ids[$n] = rawurldecode($p['id']);
            cache(function ($c) use ($ds, $ids) { $c['ids'][$ds] = $ids; return $c; });
        }
        foreach ($props as $n) if (isset($ids[$n])) $q .= ($q ? '&' : '?') . 'filter_properties[]=' . rawurlencode($ids[$n]);
    }
    $out = [];
    $cur = null;
    do {
        $b = ['page_size' => 100];
        if ($filter) $b['filter'] = $filter;
        if ($cur) $b['start_cursor'] = $cur;
        try { $r = notion('POST', "/data_sources/$ds/query$q", $b); }
        catch (RuntimeException $e) {
            if ($q === '' || strpos($e->getMessage(), ': 400') === false) throw $e;
            $q = ''; // поле переименовали: читаем всё
            cache(function ($c) use ($ds) { unset($c['ids'][$ds]); return $c; });
            $r = notion('POST', "/data_sources/$ds/query", $b);
        }
        foreach ($r['results'] as $p) $out[] = $p;
        $cur = !empty($r['has_more']) ? $r['next_cursor'] : null;
    } while ($cur);
    return $out;
}

/** Обновляет раздел копии из Notion. */
function sync(string $sec, int $now): void {
    $c = cache();
    $rev = [$sec => $c['rev'][$sec] ?? 0];
    $new = [];
    if ($sec === 'habits') {
        $rev['tasks'] = $c['rev']['tasks'] ?? 0;
        $f = [['property' => 'Type', 'multi_select' => ['contains' => 'Habit']], ['property' => 'Type', 'multi_select' => ['contains' => 'Project']]];
        foreach (['Done', 'Done Week', 'Undone'] as $s) $f[] = ['property' => 'Progress', 'status' => ['does_not_equal' => $s]];
        $new = ['habits' => [], 'tasks' => []];
        foreach (queryAll(ds('kaizen'), ['and' => $f], ['Name', 'Progress', 'Type', 'Invest/Spend']) as $p) { $r = rowOf('habits', $p); $new['habits'][$r['id']] = $r; }
        foreach ($new['habits'] as $id => $h)
            foreach (queryAll(ds('kaizen'), ['property' => 'HighTask', 'relation' => ['contains' => $id]], ['Name', 'Progress', 'Date', 'HighTask', 'Invest/Spend']) as $p) {
                $r = rowOf('tasks', $p);
                $r['h'] = $id;
                $new['tasks'][$r['id']] = $r;
            }
    } else {
        $full = $sec !== 'log' || ($c['at']['logfull'] ?? 0) < $now - 86400;
        $f = null;
        if ($sec === 'log') $f = $full ? ['property' => 'Дата', 'date' => ['on_or_after' => addDays(dayKey($now), -400)]]
            : ['timestamp' => 'last_edited_time', 'last_edited_time' => ['on_or_after' => gmdate('Y-m-d\TH:i:s\Z', $c['at']['log'] - 180)]];
        $new[$sec] = $full ? [] : $c['log'];
        foreach (queryAll(ds($sec), $f) as $p) { $r = rowOf($sec, $p); $new[$sec][$r['id']] = $r; }
    }
    cache(function ($c) use ($sec, $rev, $new, $now, &$full) {
        foreach ($rev as $s => $v) if (($c['rev'][$s] ?? 0) !== $v) return $c; // пока читали, что-то поменяли: прочитаем в следующий раз
        foreach ($new as $s => $rows) $c[$s] = $rows;
        $c['at'][$sec] = $now;
        if ($sec === 'log' && $full) $c['at']['logfull'] = $now;
        return $c;
    });
}

/** Перечитывает разделы, если копия старше $age секунд. */
function fresh(array $secs, int $now, int $age = 120): void {
    foreach ($secs as $s) {
        $at = cache()['at'][$s] ?? 0;
        if ($at > $now - $age) continue;
        try { sync($s, $now); } catch (Throwable $e) { if (!$at) throw $e; logErr($e); }
    }
}

// ---------- Запись в Notion ----------

function nProps(array $p): array {
    $rt = fn($s) => $s === '' || $s === null ? [] : [['text' => ['content' => mb_substr((string) $s, 0, 1900)]]];
    $o = [];
    foreach ($p as $n => $v) {
        [$t, $v] = $v;
        if ($t === 'title') $o[$n] = ['title' => $rt(mb_substr($v, 0, 200))];
        elseif ($t === 'text') $o[$n] = ['rich_text' => $rt($v)];
        elseif ($t === 'num') $o[$n] = ['number' => $v];
        elseif ($t === 'check') $o[$n] = ['checkbox' => $v];
        elseif ($t === 'select' || $t === 'status') $o[$n] = [$t => $v === null ? null : ['name' => $v]];
        elseif ($t === 'multi') $o[$n] = ['multi_select' => array_map(fn($x) => ['name' => $x], $v)];
        elseif ($t === 'rel') $o[$n] = ['relation' => [['id' => $v]]];
        elseif ($t === 'day') $o[$n] = ['date' => $v === null ? null : ['start' => $v]];
        elseif ($t === 'time') $o[$n] = ['date' => $v === null ? null : ['start' => loc($v)->format('Y-m-d\TH:i:s'), 'time_zone' => tz()->getName()]];
    }
    return $o;
}

const FIELDS = [
    'counters' => ['name' => ['Name', 'title'], 'start' => ['Start Date', 'day'], 'goal' => ['Цель, дней', 'num'], 'record' => ['Рекорд', 'num']],
    'pills' => ['name' => ['Препарат', 'title'], 'dose' => ['Доза', 'text'], 'start' => ['Начал', 'day'], 'len' => ['Приём, дней', 'num'], 'rest' => ['Сколько дней перерыв', 'num'],
        'cycles' => ['Циклов', 'num'], 'every' => ['Каждые N дней', 'num'], 'on' => ['Активно', 'check'], 'end' => ['Когда закончить', 'day'],
        'next' => ['Когда начать следующий прием', 'day'], 'fin' => ['Закончил', 'day']],
    'dates' => ['name' => ['Событие', 'title'], 'repeat' => ['Повтор', 'select'], 'notify' => ['Напомнить', 'multi']],
    'habits' => ['name' => ['Name', 'title'], 'st' => ['Progress', 'status'], 'inv' => ['Invest/Spend', 'multi']],
    'tasks' => ['name' => ['Name', 'title'], 'at' => ['Date', 'time'], 'st' => ['Progress', 'status'], 'h' => ['HighTask', 'rel'], 'fin' => ['Done/Undone Date', 'time'], 'inv' => ['Invest/Spend', 'multi']],
];

function toNotion(string $sec, array $p): array {
    $o = [];
    foreach ($p as $k => $v) {
        if ($sec === 'dates' && $k === 'at') $o['Дата'] = $p['dt'] ? ['time', $v] : ['day', dayKey($v)];
        elseif (isset(FIELDS[$sec][$k]) && !($sec === 'counters' && $k === 'on')) $o[FIELDS[$sec][$k][0]] = [FIELDS[$sec][$k][1], $v];
        elseif ($k === 'soft') $o['Режим'] = ['select', $v ? 'Мягкий' : 'Строгий'];
        elseif ($k === 'on') $o['Progress'] = ['status', $v ? 'Actual' : 'Not actual'];
        elseif ($k === 'times') $o['Время'] = ['text', implode(', ', array_map('hm', $v))];
        elseif ($k === 'days') $o['Дни недели'] = ['multi', array_map(fn($d) => WD[$d], $v)];
    }
    if ($sec === 'habits' && !isset($p['id']) && isset($p['name'], $p['st'])) $o['Type'] = ['multi', ['Project', 'Habit']];
    return nProps($o);
}

/** Свойства и иконка страницы для запроса к Notion. */
function pageBody(string $sec, array $p): array {
    $b = [];
    if ($x = toNotion($sec, $p)) $b['properties'] = $x;
    if (array_key_exists('icon', $p)) $b['icon'] = $p['icon'] ? ['type' => 'emoji', 'emoji' => $p['icon']] : null;
    return $b;
}

/** Запрос к странице. Если Notion не знает такой эмодзи, обходимся без иконки. */
function sendPage(string $method, string $path, array $b): array {
    try { return notion($method, $path, $b); }
    catch (RuntimeException $e) {
        if (empty($b['icon']) || !preg_match('/: 400 .*(icon|emoji)/is', $e->getMessage())) throw $e;
        unset($b['icon']);
        if (!$b) throw new SpecError('Notion не принимает такую иконку. Пришли другой эмодзи');
        logErr($e);
        return notion($method, $path, $b);
    }
}

function save(string $sec, string $id, array $patch): array {
    $b = pageBody($sec, $patch);
    sendPage('PATCH', "/pages/$id", $b);
    if ($sec === 'habits') state(function ($s) use ($id, $b) { // правка не должна откатиться после шаблона
        foreach ($s['jobs'] ?? [] as $i => $j) if ($j['op'] === 'fix' && $j['id'] === $id) {
            $s['jobs'][$i]['props'] = ($b['properties'] ?? []) + $j['props'];
            if (array_key_exists('icon', $b)) $s['jobs'][$i]['icon'] = $b['icon'];
        }
        return $s;
    });
    $row = array_merge(cache()[$sec][$id] ?? ['id' => $id], $patch);
    put($sec, $id, $row);
    return $row;
}

function template(): array { return ['type' => 'template_id', 'template_id' => cfg()['TEMPLATE'] ?? TEMPLATE, 'timezone' => tz()->getName()]; }

function add(string $sec, array $row, bool $tpl = false): array {
    $b = ['parent' => ['type' => 'data_source_id', 'data_source_id' => ds(isset(DS[$sec]) ? $sec : 'kaizen')]] + pageBody($sec, $row);
    if (empty($b['icon'])) unset($b['icon']);
    try { $p = sendPage('POST', '/pages', $tpl ? $b + ['template' => template()] : $b); }
    catch (RuntimeException $e) {
        if (!$tpl || !preg_match('/: 40[04]/', $e->getMessage())) throw $e;
        logErr($e); // шаблон удалили: создаём без него
        $p = sendPage('POST', '/pages', $b);
    }
    $row = ['id' => str_replace('-', '', $p['id']), 'url' => $p['url'] ?? '', 'born' => time()] + $row;
    put($sec, $row['id'], $row);
    return $row;
}

function addLog(string $ev, string $kind, array $item, int $at, bool $dayOnly): void {
    $title = ($kind === 'c' ? 'Срыв: ' . $item['name'] : $item['name'] . ' ' . loc($at)->format('d.m H:i'));
    $p = notion('POST', '/pages', ['parent' => ['type' => 'data_source_id', 'data_source_id' => ds('log')], 'properties' => nProps([
        'Запись' => ['title', $title], 'Событие' => ['select', $ev], 'Дата' => $dayOnly ? ['day', dayKey($at)] : ['time', $at],
        ($kind === 'c' ? 'Счётчик' : 'Препарат') => ['rel', $item['id']]])]);
    $id = str_replace('-', '', $p['id']);
    put('log', $id, ['id' => $id, 'ev' => $ev, 'at' => $at, 'c' => $kind === 'c' ? $item['id'] : null, 'p' => $kind === 'p' ? $item['id'] : null]);
}

function trash(string $sec, string $id): void {
    notion('PATCH', "/pages/$id", ['in_trash' => true]);
    put($sec, $id, null);
}

function item(string $sec, string $id): array {
    $r = cache()[$sec][$id] ?? null;
    if (!$r) throw new SpecError('Не нашёл эту запись. Возможно, она удалена в Notion');
    return $r;
}

// ---------- Счётчики ----------

/** Дни срывов с начала счёта, по возрастанию. */
function slips(array $c, string $today): array {
    $d = [];
    foreach (cache()['log'] as $l) if ($l['c'] === $c['id'] && $l['ev'] === 'Срыв') $d[dayKey($l['at'])] = 1;
    $d = array_filter(array_keys($d), fn($x) => $x >= $c['start'] && $x <= $today);
    sort($d);
    return $d;
}

function counterStats(array $c, array $slips, string $today): array {
    $total = max(0, diffDays($c['start'] ?? $today, $today));
    $prev = $c['start'] ?? $today;
    $runs = [];
    foreach ($slips as $s) { $runs[] = diffDays($prev, $s); $prev = $s; }
    $runs[] = max(0, diffDays($prev, $today));
    $clean = max(0, $total - count($slips));
    $base = recordBase($c);
    return ['total' => $total, 'slips' => count($slips), 'clean' => $clean, 'streak' => $c['soft'] ? $clean : end($runs), 'run' => end($runs), 'runs' => $runs,
        'record' => max($base, max($runs)), 'pct' => $total ? (int) round(100 * $clean / $total) : 100];
}

/** Рекорд прошлых попыток. Текущая всегда пересчитывается: срыв могли отметить задним числом. */
function recordBase(array $c): int {
    $r = state()['rec'][$c['id']] ?? null;
    if (!$r || $c['record'] !== $r['w']) return $c['record'];   // рекорд вписан вручную в Notion
    return $c['start'] > $r['st'] ? $r['w'] : $r['base'];       // начали заново
}

function saveRecord(string $id, int $now): void {
    $c = item('counters', $id);
    $v = counterStats($c, slips($c, dayKey($now)), dayKey($now))['record'];
    $b = recordBase($c);
    state(function ($s) use ($c, $v, $b) { $s['rec'][$c['id']] = ['base' => $b, 'w' => $v, 'st' => $c['start']]; return $s; });
    if ($v !== $c['record']) save('counters', $id, ['record' => $v]);
}

function countersView(int $now, bool $archive = false): array {
    fresh(['counters', 'log'], $now);
    $today = dayKey($now);
    $rows = [];
    foreach (cache()['counters'] as $c) if ($c['on'] !== $archive) { $c['s'] = counterStats($c, slips($c, $today), $today); $rows[] = $c; }
    usort($rows, fn($a, $b) => $archive ? strcmp($a['name'], $b['name']) : $b['s']['streak'] <=> $a['s']['streak']);
    $l = [$archive ? '<b>📦 Архив счётчиков</b>' : '<b>🗓 Счётчики</b>', ''];
    $k = [];
    foreach ($rows as $c) {
        $s = $c['s'];
        if (!$archive) $l[] = '<b>' . esc($c['name']) . '</b> — ' . daysN($s['streak']) . ($c['goal'] ? "\n" . bar($s['streak'] / $c['goal']) . " {$s['streak']}/{$c['goal']}" : '') . ($s['slips'] ? "\n<i>срывов: {$s['slips']}, чистых дней {$s['pct']}%</i>" : '');
        $k[] = btn(mb_substr($c['name'], 0, 28), 'c:v:' . $c['id']);
    }
    if (!$rows) $l[] = 'Пока пусто.';
    $k = array_chunk($k, 2);
    $k[] = $archive ? [btn('« Назад', 'c:l')] : [btn('➕ Новый', 'c:new'), btn('📊 График', 'c:hh'), btn('📦 Архив', 'c:al')];
    return [implode("\n", $l), kb($k)];
}

function counterCard(string $id, int $now): array {
    $c = item('counters', $id);
    $today = dayKey($now);
    $sl = slips($c, $today);
    $s = counterStats($c, $sl, $today);
    $l = ['<b>🗓 ' . esc($c['name']) . '</b>', '', '🔥 Стрик: <b>' . daysN($s['streak']) . '</b>'];
    if ($c['goal']) $l[] = bar($s['streak'] / $c['goal'], 12) . " {$s['streak']} из {$c['goal']}" . ($s['streak'] >= $c['goal'] ? ' 🎉' : '');
    if ($c['soft'] && $s['slips']) $l[] = 'Без срывов подряд: ' . daysN($s['run']);
    $l[] = '🏆 Рекорд: ' . daysN($s['record']);
    $l[] = "✨ Чистых дней: {$s['clean']} из {$s['total']} ({$s['pct']}%)";
    $l[] = '💥 Срывов: ' . $s['slips'] . ($sl ? ', последний ' . dmy(end($sl)) : '');
    $l[] = '📌 Счёт с ' . ($c['start'] ? dmy($c['start']) : '—');
    $l[] = $c['soft'] ? '⚙️ Мягкий: срыв вычитает один день, счёт идёт дальше' : '⚙️ Строгий: после срыва стрик считается заново';
    return [implode("\n", $l), kb([
        [btn('💥 Отметить срыв', "c:s:$id")], $sl ? [btn('↩️ Убрать последний срыв', "c:u:$id")] : [],
        [btn('📊 График', "c:h:$id"), btn($c['soft'] ? '⚙️ Сделать строгим' : '⚙️ Сделать мягким', "c:m:$id")],
        [btn('🎯 Цель', "c:goal:$id"), btn('📌 Дата начала', "c:cstart:$id"), btn('✏️ Имя', "c:name:$id")],
        [btn('🔄 Начать заново', "c:r:$id"), btn($c['on'] ? '📦 В архив' : '♻️ Вернуть', "c:a:$id"), btn('🗑', "c:x:$id")],
        [['text' => '🔗 Notion', 'url' => $c['url']], btn('« К списку', 'c:l')],
    ])];
}

// ---------- Приём ----------

/** Фаза курса в указанный день: soon, on, off, done. to — первый день следующей фазы. */
function phase(array $p, string $day): array {
    $d = diffDays($p['start'] ?? $day, $day);
    if ($d < 0) return ['k' => 'soon', 'left' => -$d, 'to' => $p['start'], 'i' => 0];
    if (!$p['len']) return ['k' => 'on', 'n' => $d + 1, 'of' => null, 'to' => null, 'i' => $d, 'cyc' => 1];
    $n = $p['rest'] ? $p['cycles'] : 1;
    $len = $p['len'] + $p['rest'];
    $cyc = intdiv($d, $len);
    $i = $d % $len;
    if ($n && $d >= ($n - 1) * $len + $p['len']) return ['k' => 'done', 'to' => null, 'i' => $i, 'end' => addDays($p['start'], ($n - 1) * $len + $p['len'])];
    $from = addDays($p['start'], $cyc * $len);
    if ($i < $p['len']) return ['k' => 'on', 'n' => $i + 1, 'of' => $p['len'], 'to' => addDays($from, $p['len']), 'i' => $i, 'cyc' => $cyc + 1, 'next' => $p['rest'] && (!$n || $cyc + 1 < $n) ? addDays($from, $len) : null];
    return ['k' => 'off', 'left' => $len - $i, 'to' => addDays($from, $len), 'i' => $i, 'cyc' => $cyc + 1, 'end' => addDays($from, $p['len'])];
}

/** Моменты приёма в указанный день. */
function slots(array $p, string $day): array {
    $f = phase($p, $day);
    if ($f['k'] !== 'on' || $f['i'] % $p['every'] !== 0 || ($p['days'] && !in_array(wdOf($day), $p['days'], true))) return [];
    return array_map(fn($t) => at($day, $t), $p['times']);
}

function phaseText(array $p, int $now): string {
    if (!$p['on']) return '⏸ напоминания выключены';
    $f = phase($p, dayKey($now));
    if ($f['k'] === 'soon') return '🕓 начнётся ' . dm($f['to']) . ', через ' . daysN($f['left']);
    if ($f['k'] === 'done') return '✅ курс закончен';
    if ($f['k'] === 'off') return '🌙 перерыв до ' . dm($f['to']) . ', ещё ' . daysN($f['left']);
    return "💊 день {$f['n']}" . ($f['of'] ? " из {$f['of']}, до " . dm(addDays($f['to'], -1)) : '') . ($p['rest'] ? ", цикл {$f['cyc']}" . ($p['cycles'] ? " из {$p['cycles']}" : '') : '');
}

function freqText(int $every, array $days): string {
    if ($days) return $days === [0, 1, 2, 3, 4] ? 'по будням' : ($days === [5, 6] ? 'по выходным' : implode(', ', array_map(fn($d) => WD[$d], $days)));
    return $every === 1 ? 'каждый день' : ($every === 2 ? 'через день' : "раз в $every дн.");
}

function planText(array $p): string {
    return ($p['dose'] !== '' ? esc($p['dose']) . "\n" : '') . '⏰ ' . implode(', ', array_map('hm', $p['times'])) . ' · ' . freqText($p['every'], $p['days'])
        . "\n📆 " . ($p['len'] ? 'курс ' . daysN($p['len']) . ($p['rest'] ? ', перерыв ' . daysN($p['rest']) . ($p['cycles'] ? ', всего ' . plural($p['cycles'], 'цикл', 'цикла', 'циклов') : ', повторять постоянно') : ' без повторов') : 'без конца');
}

/** Отметки о приёме: [id препарата][время] => запись журнала. */
function marks(): array {
    $m = [];
    foreach (cache()['log'] as $l) if ($l['p'] && $l['ev'] !== 'Срыв') $m[$l['p']][$l['at']] = $l;
    return $m;
}

/** Соблюдение: сколько приёмов было назначено и сделано. Считаем с первой отметки. */
function pillStats(array $p, int $now, int $back = 400): array {
    $m = marks()[$p['id']] ?? [];
    $r = ['due' => 0, 'ok' => 0, 'skip' => 0, 'streak' => 0, 'days' => []];
    if (!$m) return $r;
    $offs = state()['offs'][$p['id']] ?? [];
    $first = min(array_keys($m));
    $last = $p['on'] ? $now : max(array_keys($m));
    for ($day = max(dayKey($first), addDays(dayKey($now), -$back)); $day <= dayKey($last); $day = addDays($day, 1)) {
        $due = $ok = 0;
        $pause = (bool) array_filter($offs, fn($o) => $day >= $o[0] && $day <= ($o[1] ?? '9'));
        foreach ($pause ? [] : slots($p, $day) as $t) {
            $e = $m[$t]['ev'] ?? '';
            if ($t < $first || ($e === '' && $t + 7200 > $last)) continue;
            $due++;
            if ($e === 'Принял') { $ok++; $r['streak']++; } else { $r['streak'] = 0; if ($e) $r['skip']++; }
        }
        // приёмы, отмеченные по старому расписанию
        foreach ($m as $t => $e) if (dayKey($t) === $day && ($pause || !in_array($t, slots($p, $day), true))) { $due++; if ($e['ev'] === 'Принял') { $ok++; $r['streak']++; } }
        $r['due'] += $due;
        $r['ok'] += $ok;
        $r['days'][$day] = $due ? $ok / $due : null;
    }
    return $r;
}

function pillsView(int $now): array {
    fresh(['pills', 'log'], $now);
    $l = ['<b>💊 Приём</b>', ''];
    $k = [];
    $rows = array_values(cache()['pills']);
    usort($rows, fn($a, $b) => [$b['on'], $a['name']] <=> [$a['on'], $b['name']]);
    foreach ($rows as $p) {
        $s = pillStats($p, $now);
        $l[] = '<b>' . esc($p['name']) . '</b>' . ($s['due'] ? ' · ' . round(100 * $s['ok'] / $s['due']) . '%' : '') . "\n" . phaseText($p, $now);
        $k[] = btn(($p['on'] ? '' : '⏸ ') . mb_substr($p['name'], 0, 26), 'p:v:' . $p['id']);
    }
    if (!$rows) $l[] = 'Пока пусто.';
    $k = array_chunk($k, 2);
    $k[] = [btn('➕ Новый курс', 'p:new'), btn('📊 График', 'p:hh')];
    return [implode("\n", $l), kb($k)];
}

function pillCard(string $id, int $now): array {
    $p = item('pills', $id);
    $s = pillStats($p, $now);
    $l = ['<b>💊 ' . esc($p['name']) . '</b>', phaseText($p, $now), '', planText($p), '📌 Начало ' . ($p['start'] ? dmy($p['start']) : 'не указано'), ''];
    if ($p['on']) { $f = phase($p, dayKey($now)); if (!empty($f['next'])) $l[] = '🔄 Следующий цикл с ' . dmy($f['next']); }
    $l[] = $s['due'] ? '✅ Принято ' . $s['ok'] . ' из ' . $s['due'] . ' (' . round(100 * $s['ok'] / $s['due']) . '%)' . "\n🔥 Подряд без пропусков: " . $s['streak'] : 'Отметок пока нет.';
    return [implode("\n", $l), kb([
        [btn($p['on'] ? '⏸ Пауза' : '▶️ Включить', "p:a:$id"), btn('📊 График', "p:h:$id")],
        [btn('⏰ Время', "p:times:$id"), btn('🔁 Частота', "p:freq:$id"), btn('💧 Доза', "p:dose:$id")],
        [btn('📆 Курс', "p:len:$id"), btn('🌙 Перерыв', "p:rest:$id"), btn('🔢 Циклы', "p:cycles:$id")],
        [btn('📌 Начало', "p:start:$id"), btn('✏️ Имя', "p:name:$id"), btn('🗑', "p:x:$id")],
        [['text' => '🔗 Notion', 'url' => $p['url']], btn('« К списку', 'p:l')],
    ])];
}

/** Все препараты, которые нужно принять в этот момент. */
function pillsAt(int $ts): array {
    return array_filter(cache()['pills'], fn($p) => $p['on'] && in_array($ts, slots($p, dayKey($ts)), true));
}

function pillMsg(int $ts): array {
    $m = marks();
    $l = ['💊 <b>Приём в ' . loc($ts)->format('H:i') . '</b>' . (dayKey($ts) !== dayKey(time()) ? ' · ' . dm(dayKey($ts)) : ''), ''];
    $k = [];
    $open = 0;
    foreach (pillsAt($ts) as $p) {
        $e = $m[$p['id']][$ts]['ev'] ?? '';
        $l[] = ($e === 'Принял' ? '✅' : ($e ? '⏭' : '▫️')) . ' <b>' . esc($p['name']) . '</b>' . ($p['dose'] !== '' ? ', ' . esc($p['dose']) : '');
        if ($e) { $k[] = [btn('↩️ ' . mb_substr($p['name'], 0, 30), "pu:$ts:{$p['id']}")]; continue; }
        $open++;
        $k[] = [btn('✅ ' . mb_substr($p['name'], 0, 24), "pt:$ts:{$p['id']}"), btn('⏭ Пропустить', "ps:$ts:{$p['id']}")];
    }
    if ($open > 1) array_unshift($k, [btn('✅ Принял всё', "pa:$ts")]);
    if ($open) $k[] = snoozeRow('p', (string) $ts);
    return [implode("\n", $l), kb($k), $open];
}

function markPill(string $id, int $ts, string $ev): void {
    $old = marks()[$id][$ts] ?? null;
    if ($old && $old['ev'] === $ev) return;
    if ($old) trash('log', $old['id']);
    if ($ev !== '') addLog($ev, 'p', item('pills', $id), $ts, false);
}

// ---------- Привычки ----------

function tasksOf(string $h): array {
    $t = array_values(array_filter(cache()['tasks'], fn($t) => $t['h'] === $h));
    usort($t, fn($a, $b) => [$a['at'] ?? PHP_INT_MAX, $a['name']] <=> [$b['at'] ?? PHP_INT_MAX, $b['name']]);
    return $t;
}
/** «Медитация (5)» → «Медитация» */
function bareName(string $n): string { return trim(preg_replace('/\s*\(\d+\)$/u', '', $n)) ?: $n; }

/** Варианты Invest/Spend прямо из Kaizen DB: добавишь новый в Notion — появится и здесь. */
function investOptions(int $now): array {
    $o = cache()['inv'] ?? null;
    if ($o && $o['at'] > $now - 3600) return $o['list'];
    try { $l = array_column(notion('GET', '/data_sources/' . ds('kaizen'))['properties']['Invest/Spend']['multi_select']['options'] ?? [], 'name'); }
    catch (RuntimeException $e) { if (!$o) throw $e; logErr($e); return $o['list']; }
    cache(function ($c) use ($l, $now) { $c['inv'] = ['at' => $now, 'list' => $l]; return $c; });
    return $l;
}
function isOpen(array $t): bool { return !in_array($t['st'], ['Done', 'Done Week', 'Undone'], true); }
function jobsLeft(string $h, string $op = ''): int { return count(array_filter(state()['jobs'] ?? [], fn($j) => $j['h'] === $h && ($op === '' ? $j['op'] !== 'fix' : $j['op'] === $op))); }

function habitStats(array $tasks, int $now): array {
    $r = ['all' => count($tasks), 'done' => 0, 'due' => 0, 'dueOk' => 0, 'fail' => 0, 'streak' => 0, 'best' => 0, 'last' => null, 'next' => null, 'late' => []];
    foreach ($tasks as $t) {
        $ok = in_array($t['st'], DONE, true);
        if ($ok) $r['done']++;
        if ($t['at']) $r['last'] = max($r['last'] ?? 0, $t['at']);
        $past = $t['at'] && ($t['dt'] ? $t['at'] <= $now : dayKey($t['at']) < dayKey($now));
        if (isOpen($t) && !$past) { if ($t['at'] && !$r['next']) $r['next'] = $t; continue; }
        if (!$t['at'] && !$ok) continue;
        if (isOpen($t) && $t['at'] + 7200 > $now) { $r['late'][] = $t; continue; } // ещё можно успеть
        $r['due']++;
        if ($ok) { $r['dueOk']++; $r['streak']++; $r['best'] = max($r['best'], $r['streak']); } else { $r['streak'] = 0; if (isOpen($t)) $r['late'][] = $t; else $r['fail']++; }
    }
    return $r;
}

function habitsView(int $now): array {
    fresh(['habits'], $now, 300);
    $l = ['<b>🔁 Привычки</b>', ''];
    $k = [];
    foreach (cache()['habits'] as $h) {
        $s = habitStats(tasksOf($h['id']), $now);
        $all = $s['all'] + jobsLeft($h['id'], 'add');
        $l[] = ($h['st'] === 'Paused' ? '⏸ ' : '') . (($h['icon'] ?? '') ? $h['icon'] . ' ' : '') . '<b>' . esc($h['name']) . "</b>\n" . ($all ? bar($s['done'] / $all) . " {$s['done']}/$all" . ($s['streak'] > 1 ? " · 🔥 {$s['streak']}" : '') : 'задач пока нет');
        $k[] = btn((($h['icon'] ?? '') ? $h['icon'] . ' ' : '') . mb_substr($h['name'], 0, 28), 'h:v:' . $h['id']);
    }
    if (!$k) $l[] = "Пока пусто. Создай привычку здесь или поставь проекту в Kaizen типы <b>Project</b> и <b>Habit</b>.";
    $k = array_chunk($k, 2);
    $k[] = [btn('➕ Новая привычка', 'h:new'), btn('🔄 Обновить', 'h:sync')];
    return [implode("\n", $l), kb($k)];
}

function habitCard(string $id, int $now): array {
    $h = item('habits', $id);
    $ts = tasksOf($id);
    $s = habitStats($ts, $now);
    $wait = jobsLeft($id);
    $all = $s['all'] + jobsLeft($id, 'add');
    $l = ['<b>' . (($h['icon'] ?? '') ?: '🔁') . ' ' . esc($h['name']) . '</b>' . ($h['st'] === 'Paused' ? ' · ⏸ пауза' : ''), ''];
    $l[] = $all ? bar($s['done'] / $all, 12) . ' ' . $s['done'] . ' из ' . $all . ' (' . round(100 * $s['done'] / $all) . '%)' : 'Задач пока нет.';
    if ($s['due']) {
        $gap = $s['due'] - $s['dueOk'];
        $l[] = "📈 По плану на сегодня: {$s['due']}, сделано: {$s['dueOk']}" . ($gap ? " (отстаёшь на $gap)" : ' — точно по плану');
        $l[] = "🔥 Серия: {$s['streak']} · 🏆 лучшая: {$s['best']}";
    }
    $tn = $ts ? bareName($ts[0]['name']) : '';
    if ($tn !== '' && $tn !== $h['name']) $l[] = '📝 Задачи: ' . esc($tn);
    $ti = $ts ? ($ts[0]['inv'] ?? []) : [];
    $hi = $h['inv'] ?? [];
    if ($hi || $ti) $l[] = '💎 ' . ($hi === $ti || !$ts ? esc(implode(', ', $hi)) : 'Проект: ' . esc(implode(', ', $hi) ?: '—') . "\n💎 Задачи: " . esc(implode(', ', $ti) ?: '—'));
    if ($s['next']) $l[] = '➡️ Следующая: ' . ($s['next']['dt'] ? humanWhen($s['next']['at'], $now) : dm(dayKey($s['next']['at'])));
    if ($s['last']) $l[] = '🏁 По плану до ' . loc($s['last'])->format('d.m.Y');
    if ($wait) $l[] = "\n⏳ Записываю в Notion, осталось: $wait";
    $k = [];
    $late = array_slice($s['late'], -4);
    if ($late) $l[] = "\nНе отмечено (нажми, если сделал):";
    foreach (array_chunk($late, 2) as $c) $k[] = array_map(fn($t) => btn('▫️ ' . ($t['dt'] ? loc($t['at'])->format('d.m H:i') : dm(dayKey($t['at']))), 'h:t:' . $t['id']), $c);
    if ($s['next'] && !$late && dayKey($s['next']['at']) === dayKey($now)) $k[] = [btn('✅ Сделал следующую раньше', 'h:t:' . $s['next']['id'])];
    $k[] = [btn('📊 График', "h:h:$id"), btn($h['st'] === 'Paused' ? '▶️ Продолжить' : '⏸ Пауза', "h:a:$id")];
    $k[] = [btn('⏰ Время', "h:times:$id"), btn('➕ Повторения', "h:more:$id"), btn('💎 Invest/Spend', "h:inv:$id")];
    $k[] = [btn('✏️ Имя проекта', "h:name:$id"), btn('📝 Имя задач', "h:tname:$id")];
    $k[] = [btn('🎨 Иконка проекта', "h:icon:$id"), btn('🎨 Иконка задач', "h:ticon:$id")];
    $k[] = [btn('⏩ Сдвинуть план на сегодня', "h:p:$id")];
    $k[] = [btn('📄 Применить ProjectTemplate', "h:tpl:$id")];
    $k[] = [btn('🏁 Завершить', "h:f:$id"), btn('🗑 Удалить', "h:x:$id")];
    $k[] = [['text' => '🔗 Notion', 'url' => $h['url']], btn('« К списку', 'h:l')];
    return [implode("\n", $l), kb($k)];
}

/** $count будущих моментов по расписанию, начиная с дня $start. */
function planSlots(int $count, array $times, int $every, array $days, string $start, int $now): array {
    $out = [];
    for ($i = 0; count($out) < $count && $i < 3000; $i++) {
        $day = addDays($start, $i);
        if ($days ? !in_array(wdOf($day), $days, true) : $i % $every !== 0) continue;
        foreach ($times as $t) if (($x = at($day, $t)) > $now && count($out) < $count) $out[] = $x;
    }
    return $out;
}

/** Расписание привычки: сохранённое при создании или угаданное по задачам. */
function habitPlan(string $id): array {
    $s = state()['plan'][$id] ?? null;
    if ($s) return $s;
    $times = $wd = [];
    foreach (tasksOf($id) as $t) if ($t['at']) { if ($t['dt']) $times[minutesOf($t['at'])] = 1; $wd[wdOf(dayKey($t['at']))] = 1; }
    $times = array_keys($times) ?: [540];
    $wd = array_keys($wd);
    sort($times);
    sort($wd);
    return ['times' => array_slice($times, 0, 6), 'every' => 1, 'days' => count($wd) >= 6 || !$wd ? [] : $wd];
}

function setPlan(string $id, array $plan): void { state(function ($s) use ($id, $plan) { $s['plan'][$id] = $plan; return $s; }); }
function pushJobs(array $jobs): void { state(function ($s) use ($jobs) { $s['jobs'] = array_merge($s['jobs'] ?? [], $jobs); return $s; }); }

/** Переносит все невыполненные задачи привычки вперёд, начиная с ближайшего времени. */
function replan(string $id, int $now): int {
    $p = habitPlan($id);
    $open = array_values(array_filter(tasksOf($id), 'isOpen'));
    $sl = planSlots(count($open), $p['times'], $p['every'], $p['days'], dayKey($now), $now);
    $jobs = [];
    foreach ($open as $i => $t) {
        if (!isset($sl[$i]) || ($t['at'] === $sl[$i] && $t['dt'])) continue;
        put('tasks', $t['id'], ['at' => $sl[$i], 'dt' => true] + $t);
        $jobs[] = ['op' => 'date', 'h' => $id, 'id' => $t['id'], 'at' => $sl[$i]];
    }
    state(function ($s) use ($id, $jobs) { // новый план заменяет недописанный старый
        $s['jobs'] = array_merge(array_values(array_filter($s['jobs'] ?? [], fn($j) => !($j['h'] === $id && $j['op'] === 'date'))), $jobs);
        return $s;
    });
    return count($jobs);
}

function markTask(string $id, string $st, int $now): void {
    save('tasks', $id, ['st' => $st, 'fin' => $st === 'Not started' ? null : $now]);
}

function taskMsg(string $id, int $now): array {
    $t = item('tasks', $id);
    $h = cache()['habits'][$t['h']] ?? ['name' => $t['name']];
    $all = tasksOf($t['h']);
    $s = habitStats($all, $now);
    $n = array_search($id, array_column($all, 'id'), true) + 1;
    $nm = bareName($t['name']);
    $l = [(($t['icon'] ?? '') ?: (($h['icon'] ?? '') ?: '🔁')) . ' <b>' . esc($nm) . '</b>' . ($nm !== $h['name'] ? "\n<i>" . esc($h['name']) . '</i>' : ''), "Повторение $n из " . count($all) . ($t['at'] && dayKey($t['at']) !== dayKey($now) ? ' · ' . dm(dayKey($t['at'])) : '')];
    if (!isOpen($t)) {
        $l[] = ($t['st'] === 'Undone' ? '❌ Не сделано' : '✅ Сделано') . "\n" . bar($s['done'] / max(1, $s['all'])) . " {$s['done']}/{$s['all']}" . ($s['streak'] > 1 ? " · 🔥 {$s['streak']}" : '');
        return [implode("\n", $l), kb([[btn('↩️ Отменить', "hu:$id"), btn('Открыть', 'h:v:' . $t['h'])]])];
    }
    return [implode("\n", $l), kb([[btn('✅ Сделал', "hd:$id"), btn('❌ Не сделал', "hx:$id")], snoozeRow('h', $id)])];
}

// ---------- Сегодня ----------

function todayItems(int $now): array {
    $day = dayKey($now);
    $m = marks();
    $it = [];
    $c = cache();
    foreach ($c['pills'] as $p) if ($p['on']) foreach (slots($p, $day) as $t) {
        $e = $m[$p['id']][$t]['ev'] ?? '';
        $it[] = ['at' => $t, 'n' => '💊 ' . $p['name'], 's' => $e === '' ? 0 : ($e === 'Принял' ? 1 : 2), 'cb' => "y:p:$t:{$p['id']}"];
    }
    foreach ($c['tasks'] as $t) if ($t['at'] && dayKey($t['at']) === $day && ($c['habits'][$t['h']]['st'] ?? 'Paused') !== 'Paused')
        $it[] = ['at' => $t['at'], 'n' => (($t['icon'] ?? '') ?: (($c['habits'][$t['h']]['icon'] ?? '') ?: '🔁')) . ' ' . bareName($t['name'] ?: $c['habits'][$t['h']]['name']), 's' => isOpen($t) ? 0 : ($t['st'] === 'Undone' ? 2 : 1), 'cb' => 'y:h:' . $t['id']];
    usort($it, fn($a, $b) => [$a['at'], $a['n']] <=> [$b['at'], $b['n']]);
    return $it;
}

function dayView(int $now): array {
    $warn = '';
    foreach ([['counters', 120], ['dates', 120], ['pills', 120], ['log', 120], ['habits', 300]] as [$s, $age])
        try { fresh([$s], $now, $age); } catch (Throwable $e) { logErr($e); $warn = "\n\n⚠️ Часть баз недоступна: /check"; }
    $it = todayItems($now);
    $l = ['<b>📅 Сегодня, ' . dm(dayKey($now)) . '</b>', ''];
    $k = [];
    foreach ($it as $x) {
        $i = ['▫️', '✅', '❌'][$x['s']];
        $l[] = "$i " . loc($x['at'])->format('H:i') . ' ' . esc($x['n']);
        if (count($k) < 24) $k[] = btn("$i " . loc($x['at'])->format('H:i') . ' ' . mb_substr($x['n'], 0, 20), $x['cb']);
    }
    if ($it) {
        $ok = count(array_filter($it, fn($x) => $x['s'] === 1));
        array_splice($l, 1, 0, [bar($ok / count($it), 12) . " $ok из " . count($it)]);
    } else $l[] = 'Приёмов и привычек на сегодня нет.';
    try {
        $r = [];
        foreach (listAll(true) as $x) {
            [$patch, $x2, $plan] = materialize($x, [], $now);
            if ($patch) updateReminder($x['id'], $patch);
            if ($x['active']) foreach (occurrences($x2, dayKey($now), $plan) as $t) $r[] = [$t, titleOf($x)];
            if ($x['snooze'] && dayKey($x['snooze']) === dayKey($now)) $r[] = [$x['snooze'], titleOf($x) . ' (отложено)'];
        }
        sort($r);
        if ($r) $l[] = "\n<b>🔔 Напоминания</b>";
        foreach ($r as [$t, $n]) $l[] = ($t <= $now ? '<s>' . loc($t)->format('H:i') . '</s> ' : loc($t)->format('H:i') . ' ') . esc($n);
    } catch (Throwable $e) { logErr($e); $warn = "\n\n⚠️ Часть баз недоступна: /check"; }
    $c = [];
    foreach (cache()['counters'] as $x) if ($x['on']) $c[] = [counterStats($x, slips($x, dayKey($now)), dayKey($now))['streak'], $x['name']];
    rsort($c);
    if ($c) $l[] = "\n<b>🗓 Счётчики</b>";
    foreach ($c as [$n, $name]) $l[] = esc($name) . ' — ' . daysN($n);
    $d = array_slice(array_filter(datesSorted($now), fn($x) => $x['at'] !== null && dayKey($x['at']) >= dayKey($now)), 0, 5);
    if ($d) $l[] = "\n<b>⏳ Осталось</b>";
    foreach ($d as $x) $l[] = esc($x['name']) . ' — ' . leftText($x, $now);
    return [implode("\n", $l) . $warn, kb(array_merge(array_chunk($k, 2), [[btn('🔄 Обновить', 'm:today')]]))];
}

// ---------- Статистика ----------

function statRows(int $now, int $back): array {
    $from = addDays(dayKey($now), -$back + 1);
    $rows = [];
    foreach (cache()['pills'] as $p) {
        $s = pillStats($p, $now, $back - 1);
        if ($s['due']) $rows[] = ['n' => $p['name'], 'p' => $s['ok'] / $s['due'], 't' => "{$s['ok']}/{$s['due']}", 'k' => 'Приём'];
    }
    foreach (cache()['habits'] as $h) {
        $s = habitStats(array_filter(tasksOf($h['id']), fn($t) => $t['at'] && dayKey($t['at']) >= $from), $now);
        if ($s['due']) $rows[] = ['n' => $h['name'], 'p' => $s['dueOk'] / $s['due'], 't' => "{$s['dueOk']}/{$s['due']}", 'k' => 'Привычки'];
    }
    foreach (cache()['counters'] as $c) if ($c['on'] && $c['start']) {
        $sl = array_filter(slips($c, dayKey($now)), fn($d) => $d >= $from);
        $d = min($back, diffDays($c['start'], dayKey($now)));
        if ($d > 0) $rows[] = ['n' => $c['name'], 'p' => max(0, $d - count($sl)) / $d, 't' => max(0, $d - count($sl)) . "/$d", 'k' => 'Счётчики'];
    }
    return $rows;
}

function statsView(int $now, int $back = 30): array {
    fresh(['counters', 'pills', 'log'], $now);
    fresh(['habits'], $now, 300);
    $l = ["<b>📊 Статистика за $back дней</b>"];
    $k = '';
    foreach (statRows($now, $back) as $r) {
        if ($r['k'] !== $k) $l[] = "\n<b>" . ($k = $r['k']) . '</b>';
        $l[] = esc($r['n']) . "\n" . bar($r['p']) . ' ' . round(100 * $r['p']) . "% ({$r['t']})";
    }
    if ($k === '') $l[] = "\nДанных пока нет. Они появятся после первых отметок.";
    return [implode("\n", $l), kb([array_map(fn($d) => btn(($d === $back ? '• ' : '') . "$d дней", "m:stats:$d"), [7, 30, 90, 365]), [btn('🖼 Картинкой', "m:pic:$back"), btn('⚙️ Настройки', 'm:set')]])];
}

const SETTINGS = ['nag' => 'Повторять, если не отметил приём', 'evening' => 'Вечерняя сводка в 21:30', 'week' => 'Отчёт по воскресеньям', 'miles' => 'Поздравлять с вехами счётчиков'];
function settingsView(): array {
    $k = [];
    foreach (SETTINGS as $n => $t) $k[] = [btn((setting($n) ? '✅ ' : '▫️ ') . $t, "m:set:$n")];
    $k[] = [btn('« К статистике', 'm:stats:30')];
    return ["<b>⚙️ Настройки</b>\n\nНажми, чтобы включить или выключить.", kb($k)];
}

function checkView(): string {
    $l = ["<b>Доступ к базам Notion</b>\n"];
    $bad = false;
    foreach ([['Напоминалки', cfg()['NOTION_DATA_SOURCE_ID'], '674e73a0ad4641cb83e687dabc670003'], ['Day Counter', ds('counters'), '674e73a0ad4641cb83e687dabc670003'],
        ['Журнал бота', ds('log'), '674e73a0ad4641cb83e687dabc670003'], ['Обратный отсчёт', ds('dates'), '674e73a0ad4641cb83e687dabc670003'], ['Прием бадов и таблеток', ds('pills'), '153c3817e630807abe52e1826296ff9d'],
        ['Kaizen DB', ds('kaizen'), '8aa519d327594c339c41bca59a0eae06']] as [$n, $id, $page]) {
        try { notion('POST', "/data_sources/$id/query", ['page_size' => 1]); $l[] = "✅ $n"; }
        catch (Throwable $e) { $bad = true; $l[] = "❌ $n — <a href=\"https://app.notion.com/p/$page\">открыть страницу</a>"; }
    }
    if ($bad) $l[] = "\nНа странице нажми ••• → More → Connections и добавь интеграцию <b>Notifications Bot</b>. Потом снова /check.";
    return implode("\n", $l);
}

// ---------- Пошаговые вопросы ----------

function pDays(string $t): int {
    $t = mb_strtolower(trim($t));
    if (!preg_match('/^(\d{1,4})?\s*(дн\S*|ден\S*|нед\S*|мес\S*|год\S*|лет)?$/u', $t, $m) || $t === '') throw new SpecError('Напиши число дней, например 21, «3 недели» или «2 месяца»');
    $n = ($m[1] ?? '') === '' ? 1 : (int) $m[1];
    $u = mb_substr($m[2] ?? '', 0, 3);
    return $n * ($u === 'нед' ? 7 : ($u === 'мес' ? 30 : ($u === 'год' || $u === 'лет' ? 365 : 1)));
}

/** Дата, ближайшая к сегодня: «вчера», «12.12», «12.12.2026». */
function nearDate(string $t, string $today): string {
    $t = mb_strtolower(trim($t));
    $w = ['позавчера' => -2, 'вчера' => -1, 'сегодня' => 0, 'завтра' => 1, 'послезавтра' => 2, 'понедельник' => 7 - wdOf($today)];
    if (isset($w[$t])) return addDays($today, $w[$t]);
    if (!preg_match('/^(\d{1,2})\.(\d{1,2})(?:\.(\d{4}|\d{2}))?$/', $t, $m)) throw new SpecError('Не понял дату. Напиши, например, «вчера» или 12.12');
    $y = isset($m[3]) ? (int) $m[3] : 0;
    $ys = $y ? [$y < 100 ? $y + 2000 : $y] : array_map(fn($d) => (int) substr($today, 0, 4) + $d, [-1, 0, 1]);
    $best = null;
    foreach ($ys as $y) if (checkdate((int) $m[2], (int) $m[1], $y)) {
        $d = sprintf('%04d-%02d-%02d', $y, $m[2], $m[1]);
        if ($best === null || abs(diffDays($today, $d)) < abs(diffDays($today, $best))) $best = $d;
    }
    if ($best === null) throw new SpecError('Такой даты нет');
    return $best;
}

/** «12.12», «12.12, 14.12», «12.12-15.12» → список прошедших дней. */
function slipDays(string $t, string $today): array {
    $out = [];
    foreach (preg_split('/[,;\s]+/u', preg_replace('/\s*[-–]\s*/u', '-', $t), -1, PREG_SPLIT_NO_EMPTY) as $part) {
        $ab = explode('-', $part);
        $a = nearDate($ab[0], $today);
        $b = nearDate(end($ab), $today);
        if ($a > $b || $b > $today) throw new SpecError('Дата должна быть не позже сегодняшней');
        if (diffDays($a, $b) > 366) throw new SpecError('Слишком длинный период');
        for (; $a <= $b; $a = addDays($a, 1)) $out[$a] = $a;
    }
    if (!$out) throw new SpecError('Не понял дату');
    return array_values($out);
}

// поле => [вопрос, [подпись => значение, ...]]
const ASK = [
    'name' => ['Как назвать?', []],
    'tname' => ["Как назвать сами задачи? Номер добавлю в конце: «Медитация (1)»", ['Как проект' => '-']],
    'icon' => ['Какая иконка у проекта? Выбери или пришли любой эмодзи', ['🧘' => '🧘', '💪' => '💪', '🏃' => '🏃', '📚' => '📚', '🧠' => '🧠', '💧' => '💧', '😴' => '😴', '🦷' => '🦷', '🔁' => '🔁', '✍️' => '✍️', 'Без иконки' => '-']],
    'ticon' => ['Какая иконка у задач? Выбери или пришли любой эмодзи', ['Как у проекта' => '=', 'Без иконки' => '-', '✅' => '✅', '🎯' => '🎯', '🔥' => '🔥', '⭐' => '⭐', '☑️' => '☑️']],
    'cstart' => ['С какого дня считать? Можно написать дату: 12.12 или 12.12.2026', ['Сегодня' => 'сегодня', 'Вчера' => 'вчера']],
    'mode' => ["Что делать со стриком после срыва?\n\n<b>Строгий</b> — считать заново\n<b>Мягкий</b> — вычесть один день и считать дальше", ['Строгий' => 'строгий', 'Мягкий' => 'мягкий']],
    'goal' => ['Какая цель в днях? Можно написать своё число', ['7' => '7', '30' => '30', '90' => '90', '365' => '365', 'Без цели' => '-']],
    'when' => ["Когда событие? Время можно не писать.\n\nПримеры: 25.03.2027 18:30, 25 марта, пятница 19:00, через 100 дней, через 2 ч 30 мин", ['Завтра' => 'завтра', 'Через неделю' => 'через неделю', 'Через месяц' => 'через месяц']],
    'repeat' => ['Событие повторяется? После него я сам начну новый отсчёт', ['Один раз' => '-', 'Каждую неделю' => 'w', 'Каждый месяц' => 'm', 'Каждый год' => 'y']],
    'slip' => ["Когда был срыв?\n\nМожно написать дату, несколько дат или период: 12.12, 14.12-16.12", ['Сегодня' => 'сегодня', 'Вчера' => 'вчера', 'Позавчера' => 'позавчера']],
    'dose' => ['Доза или комментарий? Например: 1 капсула после еды', ['Пропустить' => '-']],
    'times' => ['Во сколько напоминать? Можно написать несколько: 08:30, 20:00', ['09:00' => '09:00', '21:00' => '21:00', '09:00 и 21:00' => '09:00,21:00', '08, 14 и 20' => '08:00,14:00,20:00']],
    'freq' => ['Как часто? Можно написать дни: пн,ср,пт или «раз в 3 дня»', ['Каждый день' => '1', 'Через день' => '2', 'По будням' => 'пн-пт', 'По выходным' => 'сб,вс']],
    'len' => ['Сколько длится курс? Можно написать: 21, 3 недели, 2 месяца', ['1 неделя' => '7', '2 недели' => '14', '3 недели' => '21', '30 дней' => '30', 'Без конца' => '-']],
    'rest' => ['Какой перерыв после курса?', ['Без перерыва' => '-', '1 неделя' => '7', '2 недели' => '14', '30 дней' => '30']],
    'cycles' => ['Сколько раз повторить курс?', ['Постоянно' => '-', '2' => '2', '3' => '3', '6' => '6']],
    'start' => ['Когда начало? Можно написать дату, в том числе прошедшую', ['Сегодня' => 'сегодня', 'Завтра' => 'завтра', 'С понедельника' => 'понедельник']],
    'count' => ['Сколько повторений? Можно написать своё число', ['10' => '10', '21' => '21', '30' => '30', '60' => '60', '90' => '90']],
    'more' => ['Сколько повторений добавить?', ['5' => '5', '10' => '10', '30' => '30']],
];
const FLOWS = ['d' => ['name', 'when', 'repeat', 'notify'], 'c' => ['name', 'cstart', 'mode', 'goal'], 'p' => ['name', 'dose', 'times', 'freq', 'len', 'rest', 'cycles', 'start', 'ok'], 'h' => ['name', 'tname', 'icon', 'ticon', 'inv', 'count', 'times', 'freq', 'start', 'ok']];

/** Ответ на вопрос → изменения полей. */
function readAnswer(string $f, string $t, int $now): array {
    $t = trim($t);
    $none = in_array(mb_strtolower($t), ['-', 'нет', '0'], true);
    $today = dayKey($now);
    switch ($f) {
        case 'name': if ($t === '' || $t[0] === '/') throw new SpecError('Напиши название'); return ['name' => mb_substr($t, 0, 100)];
        case 'tname': if ($t === '') throw new SpecError('Напиши название'); return ['tname' => $none ? '' : mb_substr($t, 0, 90)];
        case 'ticon': if ($t === '=') return ['ticon' => '=']; // дальше как у проекта
        case 'icon':
            if (!$none && !isEmoji($t)) throw new SpecError('Пришли один эмодзи, например 🧘');
            return [$f => $none ? null : $t];
        case 'cstart': $d = nearDate($t, $today); if ($d > $today) throw new SpecError('Дата должна быть не позже сегодняшней'); return ['start' => $d];
        case 'when': return parseWhen($t, $now);
        case 'repeat': if (!$none && !isset(REPEATS[$t])) throw new SpecError('Выбери кнопкой'); return ['repeat' => $none ? null : REPEATS[$t]];
        case 'mode': $m = mb_strtolower($t); if (!in_array($m, ['строгий', 'мягкий'], true)) throw new SpecError('Выбери кнопкой'); return ['soft' => $m === 'мягкий'];
        case 'goal': return ['goal' => $none ? null : pDays($t)];
        case 'dose': return ['dose' => $none ? '' : $t];
        case 'times': $x = parseTimes(str_replace(' и ', ' ', $t)); if (!$x || count($x) > 8) throw new SpecError('Не понял время. Напиши, например: 09:00, 21:00'); return ['times' => $x];
        case 'freq':
            if (preg_match('/^(?:раз в\s*)?(\d{1,3})(?:\s*д\S*)?$/u', mb_strtolower($t), $m) && $m[1] > 0) return ['every' => (int) $m[1], 'days' => []];
            $d = parseDays(preg_replace('/\s*,\s*|\s+/u', ',', mb_strtolower($t)));
            if ($d === null) throw new SpecError('Не понял. Напиши, например: пн,ср,пт или «раз в 3 дня»');
            return ['every' => 1, 'days' => count($d) === 7 ? [] : $d];
        case 'len': if ($none) return ['len' => null, 'rest' => 0, 'cycles' => null]; return ['len' => max(1, pDays($t))];
        case 'rest': return $none ? ['rest' => 0, 'cycles' => null] : ['rest' => pDays($t)];
        case 'cycles': if (!$none && !ctype_digit($t)) throw new SpecError('Напиши число'); return ['cycles' => $none ? null : (int) $t];
        case 'start': return ['start' => nearDate($t, $today)];
        case 'count': case 'more':
            if (!ctype_digit($t) || $t < 1 || $t > 400) throw new SpecError('Напиши число от 1 до 400');
            return [$f => (int) $t];
    }
    return [];
}

function flowSet(?array $f): void { state(function ($s) use ($f) { if ($f) $s['flow'] = $f; else unset($s['flow']); return $s; }); }

/** Ровно один эмодзи: с оттенком кожи, флаг, цифра в рамке или составной. */
function isEmoji(string $t): bool {
    $one = '(?:[\x{1F1E6}-\x{1F1FF}]{2}|[0-9#*]\x{FE0F}?\x{20E3}|(?:[\x{2139}\x{203C}\x{2049}]|[^\x{0}-\x{7F}\pL\pN\pP\pZ\pM\p{Cc}\x{200D}\x{1F1E6}-\x{1F1FF}\x{1F3FB}-\x{1F3FF}])[\x{FE0F}\x{1F3FB}-\x{1F3FF}\x{E0020}-\x{E007F}]*)';
    return (bool) preg_match("/^$one(?:\\x{200D}$one)*$/u", $t);
}
function taskIcon(array $d): ?string { return $d['ticon'] === '=' ? $d['icon'] : $d['ticon']; }
function taskName(array $d): string { return ($d['tname'] ?? '') !== '' ? $d['tname'] : $d['name']; }
function invText(array $d): string {
    if (!$d['inv'] && !$d['tinv']) return '';
    if ($d['inv'] === $d['tinv']) return "\n💎 " . esc(implode(', ', $d['inv']));
    return "\n💎 Проект: " . esc(implode(', ', $d['inv']) ?: '—') . "\n💎 Задачи: " . esc(implode(', ', $d['tinv']) ?: '—');
}

/** Выбор нескольких вариантов Invest/Spend: сначала для проекта, при желании отдельно для задач. */
function invAsk(array $f): array {
    $b = [];
    foreach ($f['opts'] as $i => $n) $b[] = btn((in_array($n, $f['sel'], true) ? '✅ ' : '') . $n, "f:#$i");
    $k = array_chunk($b, 2);
    $tasks = isset($f['d']['inv']);
    $k[] = [btn($f['sel'] ? '➡️ Готово' . ($tasks ? '' : ': проекту и задачам') : '➡️ Без Invest/Spend', 'f:#ok')];
    if (!$tasks && $f['sel']) $k[] = [btn('🔀 Задачам выбрать другое', 'f:#split')];
    $k[] = [btn('✖️ Отмена', 'f:!')];
    return [(isset($f['d']['name']) ? '<b>' . esc($f['d']['name']) . "</b>\n\n" : '') . '💎 <b>Invest/Spend ' . ($tasks ? 'для задач' : 'для проекта и задач') . "</b>\n\nМожно выбрать несколько.", kb($k)];
}

/** true — выбор закончен, ответ в $f['d']. */
function invInput(array &$f, string $v): bool {
    if ($v === '#ok') {
        if (!isset($f['d']['inv'])) $f['d']['inv'] = $f['sel'];
        $f['d']['tinv'] = $f['sel'];
        return true;
    }
    if ($v === '#split' && !isset($f['d']['inv'])) { $f['d']['inv'] = $f['sel']; $f['sel'] = []; return false; }
    $n = preg_match('/^#(\d+)$/', $v, $m) ? ($f['opts'][(int) $m[1]] ?? null) : null;
    if ($n === null) throw new SpecError('Выбери кнопками');
    // порядок как в Notion
    $f['sel'] = array_values(array_filter($f['opts'], fn($o) => ($o === $n) !== in_array($o, $f['sel'], true)));
    return false;
}

function flowAsk(array $f, int $now): array {
    $step = $f['step'];
    if ($step === 'z') return snoozeAsk();
    if ($step === 'inv') return invAsk($f);
    if ($step === 'notify') return notifyAsk($f);
    if ($step === 'ok') {
        $d = $f['d'];
        if ($f['k'] === 'p') $t = '<b>💊 ' . esc($d['name']) . "</b>\n" . planText($d) . "\n📌 Начало " . dmy($d['start']);
        else {
            $sl = planSlots($d['count'], $d['times'], $d['every'], $d['days'], max($d['start'], dayKey($now)), $now);
            $t = '<b>' . ($d['icon'] ?: '🔁') . ' ' . esc($d['name']) . "</b>\n📝 Задачи: " . (($i = taskIcon($d)) ? "$i " : '') . esc(taskName($d)) . ' (1), (2)…' . invText($d) . "\n" . plural($d['count'], 'повторение', 'повторения', 'повторений') . "\n⏰ " . implode(', ', array_map('hm', $d['times'])) . ' · ' . freqText($d['every'], $d['days'])
                . "\n📆 " . loc($sl[0])->format('d.m.Y') . ' — ' . loc(end($sl))->format('d.m.Y') . "\n\nСоздам проект в Kaizen и по задаче на каждое повторение.";
        }
        return [$t . "\n\nВсё верно?", kb([[btn('✅ Создать', 'f:ok'), btn('✖️ Отмена', 'f:!')]])];
    }
    [$q, $opts] = ASK[$step];
    $b = [];
    foreach ($opts as $n => $v) $b[] = btn((string) $n, 'f:' . $v);
    $k = $step === 'icon' ? array_chunk($b, 5) : array_chunk($b, count($b) > 3 && mb_strlen(implode('', array_keys($opts))) > 30 ? 2 : 5);
    $k[] = [btn('✖️ Отмена', 'f:!')];
    return [(isset($f['d']['name']) && empty($f['id']) ? '<b>' . esc($f['d']['name']) . "</b>\n\n" : '') . $q, kb($k)];
}

/** Принимает ответ. Возвращает следующий экран [текст, кнопки]. */
function flowInput(string $v, int $now): array {
    $f = state()['flow'] ?? null;
    if (!$f) throw new SpecError('Этот вопрос уже неактуален. Открой раздел заново');
    $k = $f['k'];
    if ($k === 'z') {
        $at = $v === '!' ? null : snoozeParse($v, $now);
        flowSet(null);
        return $at === null ? snoozeMenu($f['t'], $f['v'], $now) : snoozeSet($f['t'], $f['v'], $at, $now);
    }
    if ($v === '!') {
        flowSet(null);
        return !empty($f['id']) ? cardOf($k, $f['id'], $now) : sectionOf($k, $now);
    }
    if ($v !== '' && $v[0] === '#' && !in_array($f['step'], ['inv', 'notify'], true)) throw new SpecError('Этот вопрос уже неактуален');
    if ($f['step'] === 'inv' && !invInput($f, $v)) { flowSet($f); return invAsk($f); }
    if ($f['step'] === 'notify' && !notifyInput($f, $v)) { flowSet($f); return notifyAsk($f); }
    if (!empty($f['id'])) { // правка одного поля
        $id = $f['id'];
        if ($f['step'] === 'inv') {
            if (jobsLeft($id, 'add')) throw new SpecError('Задачи ещё создаются. Попробуй через пару минут');
            flowSet(null);
            save('habits', $id, ['inv' => $f['d']['inv']]);
            return cardOf('h', $id, $now, '💎 Изменено' . editTasks($id, fn($t, $i) => ['inv' => $f['d']['tinv']]));
        }
        if ($f['step'] === 'slip') {
            $c = item('counters', $id);
            $days = array_diff(slipDays($v, dayKey($now)), slips($c, dayKey($now)));
            if ($c['start'] && min($days ?: [$c['start']]) < $c['start']) throw new SpecError('Счёт идёт с ' . dmy($c['start']) . ', срыв не может быть раньше');
            flowSet(null);
            foreach ($days as $d) addLog('Срыв', 'c', $c, at($d, 0), true);
            saveRecord($id, $now);
            return cardOf('c', $id, $now, $days ? '📝 Записал. Это одна точка на графике, а не конец пути.' : 'Этот день уже отмечен.');
        }
        $a = $f['step'] === 'notify' ? $f['d'] : readAnswer($f['step'], $v, $now);
        flowSet(null);
        if ($k === 'h') return habitEdit($id, $a, $now);
        if ($k === 'c' && isset($a['start'])) saveRecord($id, $now);
        save(SEC[$k], $id, $a);
        if ($k === 'p') state(function ($s) use ($id) { unset($s['ph'][$id]); return $s; });
        return cardOf($k, $id, $now, '✏️ Изменено');
    }
    if ($f['step'] === 'ok') {
        if ($v !== 'ok') throw new SpecError('Нажми «Создать» или «Отмена»');
        flowSet(null);
        return create($k, $f['d'], $now);
    }
    if (!in_array($f['step'], ['inv', 'notify'], true)) $f['d'] = array_merge($f['d'], readAnswer($f['step'], $v, $now));
    $steps = FLOWS[$k];
    $i = array_search($f['step'], $steps, true) + 1;
    while (isset($steps[$i]) && (($steps[$i] === 'rest' && empty($f['d']['len'])) || ($steps[$i] === 'cycles' && empty($f['d']['rest'])))) $i++;
    if (!isset($steps[$i])) { flowSet(null); return create($k, $f['d'], $now); }
    $f['step'] = $steps[$i];
    if ($f['step'] === 'inv') $f += ['opts' => investOptions($now), 'sel' => []];
    if ($f['step'] === 'notify') $f['sel'] = $f['d']['dt'] ? ['За день', 'В момент события'] : ['За день'];
    flowSet($f);
    return flowAsk($f, $now);
}

function create(string $k, array $d, int $now): array {
    if ($k === 'd') return cardOf('d', add('dates', $d)['id'], $now, '✅ Создано');
    if ($k === 'c') return cardOf('c', add('counters', $d + ['record' => 0, 'on' => true])['id'], $now, '✅ Создано');
    if ($k === 'p') return cardOf('p', add('pills', $d + ['len' => null, 'rest' => 0, 'cycles' => null, 'on' => true, 'end' => null, 'next' => null])['id'], $now, '✅ Создано');
    $h = add('habits', ['name' => $d['name'], 'st' => 'In process (I am)', 'inv' => $d['inv'], 'icon' => $d['icon']], true);
    setPlan($h['id'], ['times' => $d['times'], 'every' => $d['every'], 'days' => $d['days']]);
    addTasks($h['id'], taskName($d), $d['tinv'], taskIcon($d), planSlots($d['count'], $d['times'], $d['every'], $d['days'], max($d['start'], dayKey($now)), $now), 0);
    // Шаблон применяется в фоне и может перезаписать свойства: в конце ставим свои ещё раз
    pushJobs([['op' => 'fix', 'h' => $h['id'], 'id' => $h['id'], 'after' => $now + 45, 'props' => toNotion('habits', ['name' => $d['name'], 'st' => 'In process (I am)', 'inv' => $d['inv']]), 'icon' => pageBody('habits', ['icon' => $d['icon']])['icon']]]);
    return cardOf('h', $h['id'], $now, '✅ Создано. Задачи появятся в Kaizen за минуту-две');
}

function addTasks(string $h, string $name, array $inv, ?string $icon, array $sl, int $n): void {
    $jobs = [];
    foreach ($sl as $i => $t) $jobs[] = ['op' => 'add', 'h' => $h, 'name' => $name . ' (' . ($n + $i + 1) . ')', 'at' => $t, 'inv' => $inv, 'icon' => $icon];
    pushJobs($jobs);
}

/** Меняет поля у всех задач привычки; в Notion записывает в фоне. $patch($задача, $номер) → изменения. */
function editTasks(string $id, callable $patch): string {
    $jobs = [];
    foreach (tasksOf($id) as $i => $t) {
        $p = array_filter($patch($t, $i + 1), fn($v, $k) => !array_key_exists($k, $t) || $t[$k] !== $v, ARRAY_FILTER_USE_BOTH);
        if (!$p) continue;
        put('tasks', $t['id'], $p + $t);
        $jobs[] = ['op' => 'prop', 'h' => $id, 'id' => $t['id'], 'p' => $p];
    }
    pushJobs($jobs);
    return $jobs ? '. Задачи в Kaizen обновятся за минуту-две' : '';
}

function habitEdit(string $id, array $a, int $now): array {
    $h = item('habits', $id);
    if (isset($a['name'])) { save('habits', $id, $a); return cardOf('h', $id, $now, '✏️ Изменено'); }
    if (array_key_exists('icon', $a)) { save('habits', $id, $a); return cardOf('h', $id, $now, '🎨 Изменено'); }
    if (array_key_exists('ticon', $a)) {
        if (jobsLeft($id, 'add')) throw new SpecError('Задачи ещё создаются. Попробуй через пару минут');
        $i = $a['ticon'] === '=' ? (($h['icon'] ?? null) ?: null) : $a['ticon'];
        return cardOf('h', $id, $now, '🎨 Изменено' . editTasks($id, fn() => ['icon' => $i]));
    }
    if (isset($a['tname'])) {
        if (jobsLeft($id, 'add')) throw new SpecError('Задачи ещё создаются. Попробуй через пару минут');
        $n = $a['tname'] !== '' ? $a['tname'] : $h['name'];
        return cardOf('h', $id, $now, '📝 Изменено' . editTasks($id, fn($t, $i) => ['name' => $n . ' (' . (preg_match('/\((\d+)\)$/', $t['name'], $m) ? $m[1] : $i) . ')']));
    }
    $p = habitPlan($id);
    if (isset($a['times'])) {
        setPlan($id, ['times' => $a['times']] + $p);
        if (jobsLeft($id, 'add')) throw new SpecError('Задачи ещё создаются. Поменяй время через пару минут');
        replan($id, $now);
        return cardOf('h', $id, $now, '⏰ Новое время. Невыполненные задачи переношу, начиная с сегодня');
    }
    $ts = tasksOf($id);
    $n = count($ts) + jobsLeft($id, 'add');
    $ends = array_merge([$now], array_column($ts, 'at'), array_column(array_filter(state()['jobs'] ?? [], fn($j) => $j['h'] === $id && $j['op'] === 'add'), 'at'));
    $last = max($ends);
    // считаем от последнего дня, чтобы «через день» не сбилось
    $w = array_values(array_filter(state()['jobs'] ?? [], fn($j) => $j['h'] === $id && $j['op'] === 'add'));
    $one = $ts[0] ?? $w[0] ?? ['name' => $h['name'], 'inv' => $h['inv'] ?? []]; // новые задачи такие же, как прежние
    addTasks($id, bareName($one['name']), $one['inv'] ?? [], ($one['icon'] ?? null) ?: null, planSlots($a['more'], $p['times'], $p['every'], $p['days'], dayKey($last), $last), $n);
    return cardOf('h', $id, $now, '➕ Добавляю повторения');
}

// ---------- Экраны и кнопки ----------

function cardOf(string $k, string $id, int $now, string $note = ''): array {
    [$t, $b] = $k === 'd' ? dateCard($id, $now) : ($k === 'c' ? counterCard($id, $now) : ($k === 'p' ? pillCard($id, $now) : habitCard($id, $now)));
    return [($note ? "$note\n\n" : '') . $t, $b];
}
function sectionOf(string $k, int $now): array { return $k === 'd' ? datesView($now) : ($k === 'c' ? countersView($now) : ($k === 'p' ? pillsView($now) : habitsView($now))); }

function say(int $chat, string $t, ?array $k = null): array {
    return tg('sendMessage', ['chat_id' => $chat, 'text' => mb_substr($t, 0, 4000), 'parse_mode' => 'HTML', 'link_preview_options' => ['is_disabled' => true]] + ($k ? ['reply_markup' => $k] : []));
}

/** true — сообщение обработано здесь. */
function trackUpdate(?array $cb, string $text, ?array $msg, int $chat, int $now): bool {
    if ($cb) {
        $d = $cb['data'] ?? '';
        if (!preg_match('/^(c|p|h|d|m|f|y|pt|ps|pu|pa|pz|hd|hx|hu|hz|zm|zs|zt|zb):/', $d)) return false;
        $mid = $cb['message']['message_id'];
        $note = '';
        try { $v = trackButton($d, $chat, $now, $mid, $note); }
        catch (SpecError $e) { $v = null; $note = $e->getMessage(); }
        catch (Throwable $e) {
            try { tg('answerCallbackQuery', ['callback_query_id' => $cb['id']]); } catch (Throwable $x) {}
            throw $e;
        }
        try { tg('answerCallbackQuery', ['callback_query_id' => $cb['id']] + ($note ? ['text' => mb_substr($note, 0, 190), 'show_alert' => mb_strlen($note) > 60] : [])); } catch (Throwable $e) { logErr($e); }
        if ($v) tg('editMessageText', ['chat_id' => $chat, 'message_id' => $mid, 'text' => mb_substr($v[0], 0, 4000), 'parse_mode' => 'HTML', 'link_preview_options' => ['is_disabled' => true], 'reply_markup' => $v[1]]);
        return true;
    }
    $map = ['📅 Сегодня' => 'today', '/today' => 'today', '📊 Статистика' => 'stats', '/stats' => 'stats', '🗓 Счётчики' => 'c', '/counters' => 'c', '⏳ Отсчёт' => 'd', '/left' => 'd', '💊 Приём' => 'p', '/pills' => 'p',
        '🔁 Привычки' => 'h', '/habits' => 'h', '🔔 Напоминания' => 'list', '/check' => 'check'];
    $s = $map[$text] ?? null;
    if ($s === null) {
        $f = state()['flow'] ?? null;
        if (!$f || $text === '' || $text[0] === '/' || isset($msg['reply_to_message']) || $f['at'] < $now - 3600) { if ($f && $text !== '') flowSet(null); return false; }
        try { [$t, $k] = flowInput($text, $now); }
        catch (SpecError $e) { [$t, $k] = flowAsk($f, $now); $t = '🤔 ' . esc($e->getMessage()) . "\n\n$t"; }
        say($chat, $t, $k);
        return true;
    }
    flowSet(null);
    if ($s === 'check') { say($chat, checkView()); return true; }
    if ($s === 'list') [$t, $k] = listView($now);
    elseif ($s === 'today') [$t, $k] = dayView($now);
    elseif ($s === 'stats') [$t, $k] = statsView($now);
    else [$t, $k] = sectionOf($s, $now);
    say($chat, $t, $k);
    return true;
}

function ask(string $k, string $step, ?string $id, int $now): array {
    $f = ['k' => $k, 'step' => $step, 'd' => [], 'id' => $id, 'at' => $now];
    if ($step === 'notify') $f['sel'] = item('dates', $id)['notify'];
    if ($step === 'inv') $f += ['opts' => investOptions($now), 'sel' => item('habits', $id)['inv'] ?? []];
    flowSet($f);
    return flowAsk($f, $now);
}

function trackButton(string $d, int $chat, int $now, int $mid, string &$note): ?array {
    $a = explode(':', $d, 4);
    $x = $a[0];
    $act = $a[1] ?? '';
    $id = $a[2] ?? '';
    if ($x[0] === 'z') return snoozeButton($a, $now);
    if ($x === 'f') return flowInput(substr($d, 2), $now);
    if ($x === 'm') {
        if ($act === 'today') return dayView($now);
        if ($act === 'stats') return statsView($now, in_array((int) $id, [7, 30, 90, 365], true) ? (int) $id : 30);
        if ($act === 'pic') { sendChart($chat, chartBars('Статистика за ' . (int) $id . ' дней', statRows($now, max(1, (int) $id)))); return null; }
        if ($act === 'close') { tg('deleteMessage', ['chat_id' => $chat, 'message_id' => $mid]); return null; }
        if (isset(SETTINGS[$id])) state(function ($s) use ($id) { $s['set'][$id] = !($s['set'][$id] ?? true); return $s; });
        return settingsView();
    }
    if ($x === 'y') { // отметка на экране «Сегодня»
        if ($act === 'p') { $has = marks()[$a[3]][(int) $id] ?? null; markPill($a[3], (int) $id, $has ? '' : 'Принял'); }
        else markTask($id, isOpen(item('tasks', $id)) ? 'Done' : 'Not started', $now);
        return dayView($now);
    }
    if ($x[0] === 'p' && strlen($x) === 2) {
        $ts = (int) $act;
        if ($x === 'pz') {
            return snoozeSet('p', (string) $ts, snoozeUntil($id, $now), $now);
        }
        if ($x === 'pa') { $m = marks(); foreach (pillsAt($ts) as $p) if (empty($m[$p['id']][$ts])) markPill($p['id'], $ts, 'Принял'); }
        else markPill($id, $ts, ['pt' => 'Принял', 'ps' => 'Пропустил', 'pu' => ''][$x]);
        [$t, $k] = pillMsg($ts);
        return [$t, $k];
    }
    if ($x[0] === 'h' && strlen($x) === 2) {
        if ($x === 'hz') {
            return snoozeSet('h', $id, snoozeUntil($act, $now), $now);
        }
        markTask($act, ['hd' => 'Done', 'hx' => 'Undone', 'hu' => 'Not started'][$x], $now);
        return taskMsg($act, $now);
    }

    // Разделы c, p, h
    if ($act === 'l') return sectionOf($x, $now);
    if ($act === 'new') return ask($x, 'name', null, $now);
    if ($act === 'v') return cardOf($x, $id, $now);
    $sec = SEC[$x];
    if ($act === 'x') {
        $r = item($sec, $id);
        $w = $x === 'h' ? "\n\nВ корзину Notion уйдут проект и все невыполненные задачи. Выполненные останутся." : "\n\nЗапись уйдёт в корзину Notion.";
        return ['🗑 Удалить «' . esc($r['name']) . '»?' . $w, kb([[btn('Да, удалить', "$x:xy:$id"), btn('Отмена', "$x:v:$id")]])];
    }
    if ($act === 'xy') {
        if ($x === 'h') dropOpen($id);
        trash($sec, $id);
        $note = 'Удалено';
        return sectionOf($x, $now);
    }
    if ($act === 'hh') {
        if ($x === 'c') sendChart($chat, chartCounters($now)); else sendChart($chat, chartBars('Приём за 30 дней', array_filter(statRows($now, 30), fn($r) => $r['k'] === 'Приём')));
        return null;
    }
    if ($act === 'h') { sendChart($chat, $x === 'c' ? chartCounter($id, $now) : ($x === 'p' ? chartPill($id, $now) : chartHabit($id, $now))); return null; }
    if (isset(ASK[$act]) || $act === 'inv' || $act === 'notify') return ask($x, $act, $id, $now);

    if ($x === 'd') return sectionOf('d', $now);
    if ($x === 'c') {
        if ($act === 'al') return countersView($now, true);
        if ($act === 's') return ask('c', 'slip', $id, $now);
        $c = item('counters', $id);
        if ($act === 'm') save('counters', $id, ['soft' => !$c['soft']]);
        if ($act === 'a') { saveRecord($id, $now); save('counters', $id, ['on' => !$c['on']]); $note = $c['on'] ? 'В архиве' : 'Снова активен'; }
        if ($act === 'u') {
            $l = array_filter(cache()['log'], fn($l) => $l['c'] === $id && $l['ev'] === 'Срыв');
            usort($l, fn($a, $b) => $b['at'] <=> $a['at']);
            if ($l) { trash('log', $l[0]['id']); saveRecord($id, $now); }
        }
        if ($act === 'r') return ['🔄 Начать «' . esc($c['name']) . '» заново с сегодняшнего дня?' . "\n\nСрывы до этой даты больше не учитываются, рекорд сохранится.", kb([[btn('Да, начать', "c:ry:$id"), btn('Отмена', "c:v:$id")]])];
        if ($act === 'ry') { saveRecord($id, $now); save('counters', $id, ['start' => dayKey($now)]); }
        return cardOf('c', $id, $now);
    }
    if ($x === 'p') {
        $p = item('pills', $id);
        if ($act === 'a') {
            $patch = ['on' => !$p['on']];
            if (!$p['on'] && (!$p['start'] || phase($p, dayKey($now))['k'] === 'done')) $patch['start'] = dayKey($now); // новый курс вместо законченного
            save('pills', $id, $patch);
            state(function ($s) use ($id, $p, $now) { // дни паузы не считаются пропусками
                unset($s['ph'][$id]);
                $o = $s['offs'][$id] ?? [];
                if ($p['on']) $o[] = [dayKey($now), null];
                elseif ($o && end($o)[1] === null) $o[count($o) - 1][1] = addDays(dayKey($now), -1);
                $s['offs'][$id] = $o;
                return $s;
            });
            $note = $p['on'] ? 'Пауза' : (isset($patch['start']) ? 'Включено, курс начинается сегодня' : 'Включено');
        }
        return cardOf('p', $id, $now);
    }
    if ($act === 'sync') { sync('habits', $now); $note = 'Обновлено'; return habitsView($now); }
    if ($act === 't') { $t = item('tasks', $id); markTask($id, 'Done', $now); return cardOf('h', $t['h'], $now); }
    $h = item('habits', $id);
    if ($act === 'a') {
        $on = $h['st'] === 'Paused';
        save('habits', $id, ['st' => $on ? 'In process (I am)' : 'Paused']);
        $note = $on ? 'Продолжаем. Чтобы перенести пропущенное вперёд, нажми «Сдвинуть план»' : 'Пауза, напоминаний не будет';
    }
    if ($act === 'p') {
        if (jobsLeft($id, 'add')) throw new SpecError('Задачи ещё создаются. Попробуй через пару минут');
        $n = count(array_filter(tasksOf($id), 'isOpen'));
        return ["⏩ Перенести все невыполненные задачи ($n) вперёд, начиная с сегодня?\n\nКоличество повторений не изменится, сдвинутся даты в Kaizen.", kb([[btn('Да, сдвинуть', "h:py:$id"), btn('Отмена', "h:v:$id")]])];
    }
    if ($act === 'tpl') return ["📄 Добавить на страницу проекта содержимое шаблона <b>ProjectTemplate</b>?\n\nОно встанет после того, что там уже есть. Новые привычки получают шаблон сами, повторно применять его не нужно.", kb([[btn('Да, применить', "h:ty:$id"), btn('Отмена', "h:v:$id")]])];
    if ($act === 'ty') {
        pushJobs([['op' => 'tpl', 'h' => $id, 'id' => $id]]);
        $note = 'Применяю, займёт минуту-две';
    }
    if ($act === 'py') $note = 'Переношу: ' . replan($id, $now);
    if ($act === 'f') return ['🏁 Завершить «' . esc($h['name']) . '»?' . "\n\nПроект получит статус Done, а невыполненные задачи уйдут в корзину Notion.", kb([[btn('Да, завершить', "h:fy:$id"), btn('Отмена', "h:v:$id")]])];
    if ($act === 'fy') {
        dropOpen($id);
        save('habits', $id, ['st' => 'Done']);
        put('habits', $id, null);
        $note = 'Завершено 🎉';
        return habitsView($now);
    }
    return cardOf('h', $id, $now);
}

/** Убирает невыполненные задачи привычки (в фоне) и отменяет ещё не созданные. */
function dropOpen(string $h): void {
    $jobs = [];
    foreach (tasksOf($h) as $t) if (isOpen($t)) { $jobs[] = ['op' => 'trash', 'h' => $h, 'id' => $t['id']]; put('tasks', $t['id'], null); }
    state(function ($s) use ($h, $jobs) {
        $s['jobs'] = array_merge(array_values(array_filter($s['jobs'] ?? [], fn($j) => $j['h'] !== $h)), $jobs);
        unset($s['plan'][$h]);
        return $s;
    });
}

// ---------- Раз в минуту ----------

function trackTick(int $now): void {
    $chat = (int) (state()['owner'] ?? 0);
    if (!$chat) return;
    if ((state()['menu'] ?? 0) < 2) { // один раз показываем обновлённое меню
        state(function ($s) { $s['menu'] = 2; return $s; });
        try { say($chat, "⏳ В меню появился раздел <b>Отсчёт</b>: сколько осталось до события, вплоть до минуты.", menuKb()); } catch (Throwable $e) { logErr($e); }
    }
    foreach (['remindPills', 'remindTasks', 'remindDates', 'remindQueue', 'nagPills', 'daily', 'evening', 'weekly'] as $f) try { $f($chat, $now); } catch (Throwable $e) { logErr($e); }
    try { runJobs(microtime(true) + 35); } catch (Throwable $e) { logErr($e); }
    if (!empty(state()['jobs'])) return; // сначала дописываем, потом читаем
    foreach (['counters', 'dates', 'pills', 'log', 'habits'] as $s) try { fresh([$s], $now, 300); } catch (Throwable $e) { logErr($e); }
}

/** Отмечает ключ и говорит, впервые ли. Защищает от повторных сообщений. */
function once(string $key, int $now): bool {
    $new = false;
    state(function ($s) use ($key, $now, &$new) {
        $s['rem'] = array_filter($s['rem'] ?? [], fn($t) => $t > $now - 3 * 86400);
        $new = !isset($s['rem'][$key]);
        $s['rem'][$key] = $s['rem'][$key] ?? $now;
        return $s;
    });
    return $new;
}

function sendPills(int $chat, int $ts, int $now, int $n, bool $again = false): void {
    [$t, $k, $open] = pillMsg($ts);
    if (!$open) return;
    $m = say($chat, ($n ? '🔁 Ещё не отмечено. ' : ($again ? '🔁 Напоминаю ещё раз. ' : '')) . $t . ($n || $again ? dueNote($ts, $now) : ''), $k);
    state(function ($s) use ($ts, $m, $n, $now) { $s['pm'][$ts] = ['mid' => $m['message_id'] ?? 0, 'n' => $n, 'at' => $now]; return $s; });
}

function remindPills(int $chat, int $now): void {
    $due = [];
    foreach (cache()['pills'] as $p) if ($p['on']) foreach ([addDays(dayKey($now), -1), dayKey($now)] as $day)
        foreach (slots($p, $day) as $t) if ($t <= $now && $now - $t <= GRACE && $t >= $p['born']) $due[$t] = 1;
    foreach (array_keys($due) as $t) if (once("p$t", $now)) sendPills($chat, $t, $now, 0);
}

function nagPills(int $chat, int $now): void {
    foreach (state()['pm'] ?? [] as $ts => $m) {
        $drop = $now - $ts > 86400 || $m['n'] >= 2 || !pillMsg((int) $ts)[2];
        if (!$drop && ($now - $m['at'] < NAG || !setting('nag'))) continue;
        state(function ($s) use ($ts) { unset($s['pm'][$ts]); return $s; });
        if ($drop || dayKey($now) !== dayKey((int) $ts)) continue;
        try { if ($m['mid']) tg('deleteMessage', ['chat_id' => $chat, 'message_id' => $m['mid']]); } catch (Throwable $e) {}
        sendPills($chat, (int) $ts, $now, $m['n'] + 1);
    }
}

function remindTasks(int $chat, int $now): void {
    $c = cache();
    foreach ($c['tasks'] as $t) {
        if (!$t['at'] || !$t['dt'] || $t['at'] > $now || $now - $t['at'] > GRACE || !isOpen($t) || ($c['habits'][$t['h']]['st'] ?? 'Paused') === 'Paused') continue;
        if (once('h' . $t['id'] . $t['at'], $now)) { [$x, $k] = taskMsg($t['id'], $now); say($chat, $x, $k); }
    }
}

function remindQueue(int $chat, int $now): void {
    $due = [];
    if (!array_filter(state()['q'] ?? [], fn($q) => $q['at'] <= $now)) return;
    state(function ($s) use ($now, &$due) {
        $due = array_filter($s['q'] ?? [], fn($q) => $q['at'] <= $now);
        $s['q'] = array_values(array_filter($s['q'] ?? [], fn($q) => $q['at'] > $now));
        return $s;
    });
    foreach ($due as $q) try {
        if ($q['t'] === 'p') sendPills($chat, (int) $q['v'], $now, 0, true);
        elseif (isOpen($x = item('tasks', $q['v']))) { [$t, $k] = taskMsg($q['v'], $now); say($chat, "🔁 Напоминаю ещё раз.\n$t" . dueNote($x['dt'] ? $x['at'] : null, $now), $k); }
    } catch (SpecError $e) { // задачу уже удалили
    } catch (Throwable $e) {
        logErr($e);
        state(function ($s) use ($q, $now) { $s['q'][] = ['at' => $now + 60] + $q; return $s; }); // не дошло: попробуем через минуту
    }
}

/** Раз в день после 10:00: вехи счётчиков, рекорды, смена фаз курса. */
function daily(int $chat, int $now): void {
    $today = dayKey($now);
    $c = cache();
    foreach ($c['pills'] as $p) if ($p['on'] && $p['start']) {
        $f = phase($p, $today);
        $key = $f['k'] . ($f['cyc'] ?? '');
        $old = state()['ph'][$p['id']] ?? null;
        if ($old === $key || ($old !== null && minutesOf($now) < 480)) continue;
        // Даты в Notion нужны твоим формулам
        $patch = ['end' => $f['k'] === 'on' ? $f['to'] : ($f['end'] ?? $p['end']), 'next' => $f['k'] === 'off' ? $f['to'] : ($f['next'] ?? null)];
        if (isset($f['end'])) $patch['fin'] = $f['end'];
        if (isset($f['end']) || $patch['end'] !== $p['end'] || $patch['next'] !== $p['next']) save('pills', $p['id'], $patch);
        state(function ($s) use ($p, $key) { $s['ph'][$p['id']] = $key; return $s; });
        if ($old === null) continue;
        $n = '<b>' . esc($p['name']) . '</b>';
        $st = pillStats($p, $now);
        $res = $st['due'] ? ' Принято ' . round(100 * $st['ok'] / $st['due']) . '% назначенного.' : '';
        if ($f['k'] === 'off') say($chat, "🌙 $n: курс закончен, начался перерыв. Напомню снова " . dmy($f['to']) . ".$res");
        if ($f['k'] === 'done') say($chat, "✅ $n: курс закончен.$res");
        if ($f['k'] === 'on') say($chat, "💊 $n: " . ($f['cyc'] > 1 ? "перерыв закончился, сегодня начинается цикл {$f['cyc']}." : 'сегодня начинается курс.'));
    }
    if (minutesOf($now) < 600 || !once("d$today", $now)) return;
    foreach ($c['counters'] as $x) if ($x['on'] && $x['start']) {
        $s = counterStats($x, slips($x, $today), $today);
        $n = $s['streak'];
        if (setting('miles') && $n && ($n === $x['goal'] || in_array($n, MILESTONES, true) || $n % 100 === 0 || $n % 365 === 0))
            say($chat, ($n === $x['goal'] ? '🎉 Цель достигнута! ' : '🏅 ') . '<b>' . esc($x['name']) . '</b>: ' . daysN($n) . ($s['slips'] === 0 || $n >= $s['record'] ? '. Это твой рекорд' : ''));
        saveRecord($x['id'], $now);
    }
}

function evening(int $chat, int $now): void {
    if (minutesOf($now) < DIGEST || !setting('evening') || !array_filter(todayItems($now), fn($x) => $x['s'] === 0 && $x['at'] <= $now)) return;
    if (!once('e' . dayKey($now), $now)) return;
    [$t, $k] = dayView($now);
    say($chat, "🌆 Остались неотмеченные дела. Если сделал, нажми на них:\n\n$t", $k);
}

function weekly(int $chat, int $now): void {
    if (wdOf(dayKey($now)) !== 6 || minutesOf($now) < 1200 || !setting('week')) return;
    $rows = statRows($now, 7);
    if ($rows && once('w' . dayKey($now), $now)) sendChart($chat, chartBars('Итоги недели', $rows));
}

/** Долгие записи в Notion: создание и перенос задач привычек. */
function runJobs(float $until): void {
    $fail = 0;
    while (($j = (state()['jobs'] ?? [])[0] ?? null) && microtime(true) < $until) {
        if (($j['after'] ?? 0) > time()) return;
        try {
            if ($j['op'] === 'add') add('tasks', ['h' => $j['h'], 'name' => $j['name'], 'at' => $j['at'], 'dt' => true, 'st' => 'Not started', 'inv' => $j['inv'] ?? [], 'icon' => $j['icon'] ?? null]);
            elseif ($j['op'] === 'date') notion('PATCH', '/pages/' . $j['id'], ['properties' => toNotion('tasks', ['at' => $j['at']])]);
            elseif ($j['op'] === 'fix') sendPage('PATCH', '/pages/' . $j['id'], ['properties' => $j['props']] + (array_key_exists('icon', $j) ? ['icon' => $j['icon']] : []));
            elseif ($j['op'] === 'tpl') {
                $g = notion('GET', '/pages/' . $j['id']);
                $x = $g['properties'];
                $keep = nProps(['Name' => ['title', pText($x, 'Name')], 'Type' => ['multi', array_column($x['Type']['multi_select'] ?? [], 'name')],
                    'Progress' => ['status', $x['Progress']['status']['name'] ?? 'In process (I am)'], 'Invest/Spend' => ['multi', pInv($x)]]);
                notion('PATCH', '/pages/' . $j['id'], ['template' => template()]);
                pushJobs([['op' => 'fix', 'h' => $j['h'], 'id' => $j['id'], 'after' => time() + 45, 'props' => $keep] + (in_array($g['icon']['type'] ?? '', ['emoji', 'external'], true) ? ['icon' => $g['icon']] : [])]);
            }
            elseif ($j['op'] === 'prop') sendPage('PATCH', '/pages/' . $j['id'], pageBody('tasks', $j['p']));
            else notion('PATCH', '/pages/' . $j['id'], ['in_trash' => true]);
        } catch (Throwable $e) {
            if (!$e instanceof SpecError) logErr($e);
            // Временный сбой: попробуем через минуту. Ошибка в самой задаче: пропускаем её.
            if (!$e instanceof SpecError && !preg_match('/^Notion \w+: 4(00|04)/', $e->getMessage()) || ++$fail > 5) return;
        }
        state(function ($s) use ($j) { if (($s['jobs'][0] ?? null) == $j) array_shift($s['jobs']); return $s; });
    }
}
