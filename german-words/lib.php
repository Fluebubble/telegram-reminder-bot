<?php
// Слова: Notion, кэш, интервалы, выбор задания (PHP 7.4+, нужны curl, mbstring, json).
declare(strict_types=1);

const TZ = 'Europe/Berlin';
const LADDER = [1, 3, 7, 14, 30, 60];   // интервалы в днях, как у кнопок Repeat+ / Repeat-
const OPEN_RU = 7;                      // с какого интервала DE→RU открывается RU→DE
// Поля Notion по направлениям: d = с немецкого на русский, r = с русского на немецкий
const FIELDS = [
    'd' => ['lvl' => 'Knowledge Level', 'int' => 'Через сколько повторить?', 'date' => 'Repeated date'],
    'r' => ['lvl' => 'Уровень RU→DE', 'int' => 'Интервал RU→DE', 'date' => 'Дата RU→DE'],
];

// ---------- Файлы, HTTP ----------

function cfg(?array $set = null): array {
    static $c = null;
    if ($set !== null) $c = $set;
    if ($c === null) $c = require __DIR__ . '/config.php';
    return $c;
}

/** Читает JSON-файл и, если передана функция, меняет его под блокировкой. */
function jsonFile(string $file, ?callable $change): array {
    $fh = fopen((cfg()['DATA_DIR'] ?? __DIR__) . '/' . $file, 'c+');
    if (!$fh) throw new RuntimeException("Не открывается $file");
    flock($fh, LOCK_EX);
    try {
        $s = json_decode(stream_get_contents($fh) ?: '{}', true) ?: [];
        if ($change) {
            $s = $change($s);
            $raw = json_encode($s, JSON_UNESCAPED_UNICODE);
            if ($raw === false) throw new RuntimeException("$file: " . json_last_error_msg());
            rewind($fh);
            ftruncate($fh, 0);
            fwrite($fh, $raw);
            fflush($fh);
        }
        return $s;
    } finally {
        fclose($fh);
    }
}

function state(?callable $change = null): array { return jsonFile('state.json', $change); }
function words(?callable $change = null): array { return jsonFile('words.json', $change); }

function http(string $method, string $url, array $headers, ?array $body): array {
    if (isset($GLOBALS['HTTP_MOCK'])) return $GLOBALS['HTTP_MOCK']($method, $url, $body);
    $ch = curl_init($url);
    $opt = [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => strpos($url, 'googleapis') ? 75 : 25,
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
    ];
    if ($body !== null) $opt[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE);
    curl_setopt_array($ch, $opt);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($raw === false) return [0, ['message' => curl_error($ch)]];
    return [$code, json_decode((string) $raw, true) ?: []];
}

function notion(string $method, string $path, ?array $body = null): array {
    [$code, $r] = http($method, 'https://api.notion.com/v1' . $path, [
        'Authorization: Bearer ' . cfg()['NOTION_TOKEN'], 'Notion-Version: 2025-09-03',
    ], $body);
    if ($code < 200 || $code > 299) throw new RuntimeException("Notion $method: $code " . ($r['message'] ?? ''), $code);
    return $r;
}

function logErr(Throwable $e): void {
    file_put_contents((cfg()['DATA_DIR'] ?? __DIR__) . '/error.log', loc(time())->format('Y-m-d H:i ') . $e->getMessage() . "\n", FILE_APPEND);
}

// ---------- Время ----------

function loc(int $ts): DateTimeImmutable { return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone(TZ)); }
function dayKey(int $ts): string { return loc($ts)->format('Y-m-d'); }
function minutesOf(int $ts): int { return (int) loc($ts)->format('G') * 60 + (int) loc($ts)->format('i'); }
function addDays(string $day, int $n): string { return (new DateTimeImmutable($day, new DateTimeZone('UTC')))->modify("$n days")->format('Y-m-d'); }
function daysWord(int $n): string {
    $a = $n % 100;
    $b = $n % 10;
    return $n . ' ' . ($a > 10 && $a < 20 ? 'дней' : ($b === 1 ? 'день' : ($b > 1 && $b < 5 ? 'дня' : 'дней')));
}

/** До $count случайных минут в [$start, $to] с промежутком не меньше $gap. */
function randomTimes(int $start, int $to, int $count, int $gap): array {
    if ($count <= 0 || $to < $start) return [];
    $len = $to - $start;
    $k = min($count, intdiv($len, $gap) + 1);
    $free = $len - ($k - 1) * $gap;
    $p = [];
    for ($i = 0; $i < $k; $i++) $p[] = random_int(0, $free);
    sort($p);
    foreach ($p as $i => $v) $p[$i] = $start + $v + $i * $gap;
    return $p;
}

// ---------- Слово ----------

function clean(string $s): string { return trim((string) preg_replace('/[\s\x{00a0}\x{200b}]+/u', ' ', $s)); }

/** Отдельные значения перевода без ударений: «сло́во, речь» → ['слово', 'речь'] */
function meanings(string $s): array {
    $s = mb_strtolower((string) preg_replace('/\x{0301}/u', '', $s));
    return array_values(array_unique(array_filter(array_map('trim', preg_split('/[,;\/]/u', $s) ?: []), 'strlen')));
}

function toWord(array $p): array {
    $x = $p['properties'];
    $txt = function (string $n) use ($x): string {
        $o = '';
        foreach ($x[$n]['title'] ?? $x[$n]['rich_text'] ?? [] as $t) $o .= $t['plain_text'] ?? '';
        return clean($o);
    };
    $num = function (string $n) use ($x): ?int { return isset($x[$n]['number']) ? (int) $x[$n]['number'] : null; };
    $full = $txt('Translate');
    $main = clean((string) ($x['Главный перевод']['formula']['string'] ?? ''));
    $w = [
        'w' => $txt('Word'), 'full' => $full,
        'tr' => $main !== '' ? $main : implode(', ', array_slice(meanings($full), 0, 3)),
        'forms' => clean((string) preg_replace('/[⁰¹²³⁴-⁹]/u', '', $txt('Другие времена'))),
        'ex' => $txt('Пример использования'), 'note' => $txt('Примечания'),
        'pos' => (string) ($x['Часть речи']['formula']['string'] ?? ''),
        'pri' => (bool) ($x['Priority']['checkbox'] ?? false), 'done' => (bool) ($x['Выучил?']['checkbox'] ?? false),
        'n' => $num('Сколько раз повторил') ?? 0, 'url' => (string) ($p['url'] ?? ''),
    ];
    foreach (FIELDS as $dir => $f) $w[$dir] = [
        'lvl' => $num($f['lvl']), 'int' => $num($f['int']),
        'date' => isset($x[$f['date']]['date']['start']) ? substr($x[$f['date']]['date']['start'], 0, 10) : null,
    ];
    return $w;
}

/** Можно ли это спрашивать: немецкое слово с переводом. Старые русские карточки пропускаем. */
function usable(array $w): bool { return $w['w'] !== '' && $w['tr'] !== '' && $w['pos'] !== 'Русская карточка'; }

function isNew(array $w): bool { return !$w['n'] && !$w['d']['lvl'] && !$w['r']['lvl']; }

/** Пора ли повторять слово в этом направлении. */
function isDue(array $w, string $dir, string $today): bool {
    if ($w['done']) return false;
    if (!isNew($w) && $w[$dir === 'd' ? 'r' : 'd']['date'] === $today) return false; // в другую сторону уже спросили сегодня
    $p = $w[$dir];
    if ($dir === 'r' && $p['date'] === null && ($w['d']['int'] ?? 0) < OPEN_RU) return false;
    return $p['date'] === null || addDays($p['date'], max(1, $p['int'] ?? 1)) <= $today;
}

/** Новый прогресс после ответа: те же правила, что у кнопок Repeat+ / Repeat-. */
function answer(array $w, string $dir, bool $right, string $today): array {
    $p = $w[$dir];
    $was = $p['int'] ?? 0;
    $next = LADDER[0];
    if ($right) {
        $next = LADDER[count(LADDER) - 1];
        foreach (LADDER as $i => $step) if ($was < $step) { $next = $step; break; }
    }
    $w[$dir] = ['lvl' => ($p['lvl'] ?? 0) + ($right ? 1 : -1), 'int' => $next, 'date' => $today];
    $w['n']++;
    // Выучено: этот шаг пройден после 60 дней, и второе направление тоже дошло до 60
    if ($right && $was >= 60 && ($w[$dir === 'd' ? 'r' : 'd']['int'] ?? 0) >= 60) $w['done'] = true;
    return $w;
}

/** Поля для записи в Notion. */
function progressProps(array $w, string $dir): array {
    $f = FIELDS[$dir];
    $o = [
        $f['lvl'] => ['number' => $w[$dir]['lvl']], $f['int'] => ['number' => $w[$dir]['int']],
        $f['date'] => ['date' => ['start' => $w[$dir]['date']]], 'Сколько раз повторил' => ['number' => $w['n']],
    ];
    if ($w['done']) $o['Выучил?'] = ['checkbox' => true];
    return $o;
}

// ---------- Выбор ----------

/** Следующее задание: [id, направление] или null. $newLeft — сколько новых слов ещё можно сегодня. */
function pick(array $items, string $today, int $newLeft, array $skip = []): ?array {
    $rep = $new = [];
    foreach ($items as $id => $w) {
        if (isset($skip[$id]) || !usable($w)) continue;
        if (isNew($w)) { if (isDue($w, 'd', $today)) $new[$id] = $w; continue; }
        foreach (['d', 'r'] as $dir) if (isDue($w, $dir, $today)) {
            $p = $w[$dir];
            $late = $p['date'] === null ? 1 : (strtotime($today) - strtotime($p['date'])) / 86400 / max(1, $p['int'] ?? 1);
            $rep[] = [$id, $dir, min(3, $late) + ($w['pri'] ? 2 : 0) + (($p['lvl'] ?? 0) < 0 ? 1 : 0) + random_int(0, 200) / 100];
        }
    }
    if ($newLeft > 0 && $new && (!$rep || random_int(1, 100) <= 30)) {
        $best = array_filter($new, function ($w) { return $w['pri']; }) ?: $new;
        return [array_rand($best), 'd'];
    }
    if (!$rep) return null;
    usort($rep, function ($a, $b) { return $b[2] <=> $a[2]; });
    return [$rep[0][0], $rep[0][1]];
}

/** Четыре варианта: номера слов, правильный среди них. Значения не пересекаются. */
function options(array $items, string $id): array {
    $me = $items[$id];
    $taken = array_merge(meanings($me['full']), meanings($me['tr']));
    $same = $other = [];
    foreach ($items as $k => $w) if ($k !== $id && usable($w)) { if ($w['pos'] === $me['pos']) $same[] = $k; else $other[] = $k; }
    shuffle($same);
    shuffle($other);
    $out = [$id];
    $names = [mb_strtolower($me['w'])];
    foreach (array_merge($same, $other) as $k) {
        if (count($out) === 4) break;
        $k = (string) $k;
        $m = array_merge(meanings($items[$k]['full']), meanings($items[$k]['tr']));
        $n = mb_strtolower($items[$k]['w']);
        if (array_intersect($m, $taken) || in_array($n, $names, true)) continue;
        $out[] = $k;
        $names[] = $n;
        $taken = array_merge($taken, $m);
    }
    shuffle($out);
    return $out;
}

function counts(array $items, string $today): array {
    $c = ['all' => 0, 'done' => 0, 'new' => 0, 'd' => 0, 'r' => 0];
    foreach ($items as $w) {
        if (!usable($w)) continue;
        $c['all']++;
        if ($w['done']) $c['done']++;
        elseif (isNew($w)) $c['new']++;
        else foreach (['d', 'r'] as $dir) if (isDue($w, $dir, $today)) $c[$dir]++;
    }
    return $c;
}

// ---------- Notion ----------

/** Слова из Notion. С $since — только изменённые после этого времени. */
function fetchWords(?int $since): array {
    $out = [];
    $cursor = null;
    do {
        $body = ['page_size' => 100];
        if ($since !== null) $body['filter'] = ['timestamp' => 'last_edited_time', 'last_edited_time' => ['on_or_after' => gmdate('Y-m-d\TH:i:s\Z', $since)]];
        if ($cursor) $body['start_cursor'] = $cursor;
        $r = notion('POST', '/data_sources/' . cfg()['NOTION_DATA_SOURCE_ID'] . '/query', $body);
        foreach ($r['results'] as $p) if (isset($p['properties'])) $out[str_replace('-', '', $p['id'])] = toWord($p);
        $cursor = !empty($r['has_more']) ? $r['next_cursor'] : null;
    } while ($cursor);
    return $out;
}

/** Обновляет кэш. Прогресс слов, которые ещё не записались в Notion, не трогаем. */
function sync(int $now, bool $full): void {
    $since = $full ? null : (int) (words()['at'] ?? 0) - 180;
    $fresh = fetchWords($since);
    if ($full && !$fresh) throw new RuntimeException('Notion вернул пустую базу, кэш не меняю');
    words(function ($c) use ($fresh, $full, $now) {
        $wait = state()['pending'] ?? [];
        $old = $c['items'] ?? [];
        foreach ($fresh as $id => $w) {
            // если ответ пришёл, пока шла загрузка, в кэше данные новее
            if (isset($old[$id]) && (isset($wait[$id]) || ($old[$id]['t'] ?? 0) > $now - 180)) $fresh[$id] = array_merge($w, array_intersect_key($old[$id], ['d' => 1, 'r' => 1, 'n' => 1, 'done' => 1, 't' => 1]));
        }
        $c['items'] = $full ? $fresh : array_merge($old, $fresh);
        $c['at'] = $now;
        if ($full) $c['full'] = $now;
        return $c;
    });
}

/** Отправляет в Notion накопленные ответы. */
function flushPending(): void {
    $l = fopen((cfg()['DATA_DIR'] ?? __DIR__) . '/notion.lock', 'c');
    if (!flock($l, LOCK_EX | LOCK_NB)) return; // уже отправляет другой процесс, остаток заберёт cron
    try {
        foreach (state()['pending'] ?? [] as $id => $props) {
            $id = (string) $id;
            try {
                notion('PATCH', "/pages/$id", ['properties' => $props]);
            } catch (RuntimeException $e) {
                logErr($e);
                if (!in_array($e->getCode(), [400, 404], true)) return; // нет связи или лимит: повторим через минуту
                state(function ($s) use ($id, $props) { // страницу удалили: убираем, чтобы не застрять
                    if (($s['pending'][$id] ?? null) === $props) unset($s['pending'][$id]);
                    return $s;
                });
                continue;
            }
            state(function ($s) use ($id, $props) {
                if (($s['pending'][$id] ?? null) === $props) unset($s['pending'][$id]);
                return $s;
            });
        }
    } finally {
        fclose($l);
    }
}

/** Пример со страницы слова: первый пункт после заголовка «Примеры…». */
function pageExample(string $id): string {
    $r = notion('GET', "/blocks/$id/children?page_size=30");
    $on = false;
    foreach ($r['results'] ?? [] as $b) {
        $t = '';
        foreach ($b[$b['type']]['rich_text'] ?? [] as $x) $t .= $x['plain_text'] ?? '';
        $t = clean($t);
        if (preg_match('/^Пример/u', $t)) { $on = true; continue; }
        if ($on && $t !== '') return $t;
    }
    return '';
}
