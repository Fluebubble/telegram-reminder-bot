<?php
// Бот-напоминальщик: вся логика (PHP 7.4+, нужны curl, mbstring, json).
declare(strict_types=1);

const GRACE = 15 * 60;            // догоняем пропущенный запуск не дольше 15 минут
const ONCE_GRACE = 24 * 3600;     // разовое — не дольше суток
const DEFAULT_GAP = 30;
const WD = ['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'];
const KINDS = ['Разово' => 'once', 'Повтор' => 'repeat', 'Случайно' => 'random'];

class SpecError extends Exception {}

// ---------- Настройки, состояние, HTTP ----------

function cfg(?array $set = null): array {
    static $c = null;
    if ($set !== null) $c = $set;
    if ($c === null) $c = require __DIR__ . '/config.php';
    return $c;
}

function tz(): DateTimeZone { return new DateTimeZone(cfg()['TIMEZONE'] ?? 'Europe/Berlin'); }

/** Читает state.json и, если передана функция, меняет его под блокировкой. */
function state(?callable $change = null): array { return jsonFile(cfg()['STATE_FILE'] ?? __DIR__ . '/state.json', $change); }

function jsonFile(string $path, ?callable $change = null): array {
    $fh = fopen($path, 'c+');
    flock($fh, LOCK_EX);
    $s = json_decode(stream_get_contents($fh) ?: '{}', true) ?: [];
    if ($change) {
        $s = $change($s);
        rewind($fh);
        ftruncate($fh, 0);
        fwrite($fh, json_encode($s, JSON_UNESCAPED_UNICODE));
        fflush($fh);
    }
    fclose($fh);
    return $s;
}

function http(string $method, string $url, array $headers, ?array $body): array {
    if (isset($GLOBALS['HTTP_MOCK'])) return $GLOBALS['HTTP_MOCK']($method, $url, $body);
    $ch = curl_init($url);
    $opt = [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 25,
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
    ];
    if ($body !== null) $opt[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE);
    curl_setopt_array($ch, $opt);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    if ($raw === false) return [0, ['message' => $err]];
    return [$code, json_decode((string) $raw, true) ?: []];
}

function tg(string $method, array $params): array {
    [$code, $r] = http('POST', 'https://api.telegram.org/bot' . cfg()['BOT_TOKEN'] . '/' . $method, [], $params);
    if (empty($r['ok'])) {
        $d = $r['description'] ?? $r['message'] ?? '';
        if (strpos($d, 'message is not modified') !== false) return [];
        throw new RuntimeException("Telegram $method: $code $d");
    }
    return is_array($r['result']) ? $r['result'] : [];
}

function notion(string $method, string $path, ?array $body = null): array {
    for ($try = 0; ; $try++) {
        [$code, $r] = http($method, 'https://api.notion.com/v1' . $path, [
            'Authorization: Bearer ' . cfg()['NOTION_TOKEN'], 'Notion-Version: 2025-09-03',
        ], $body);
        if ($code !== 429 || $try === 3) break; // лимит Notion: 3 запроса в секунду
        sleep(2 + $try);
    }
    if ($code < 200 || $code > 299) throw new RuntimeException("Notion $method: $code " . ($r['message'] ?? ''));
    return $r;
}

// ---------- Время ----------

function loc(int $ts): DateTimeImmutable { return (new DateTimeImmutable('@' . $ts))->setTimezone(tz()); }
function dayKey(int $ts): string { return loc($ts)->format('Y-m-d'); }
function minutesOf(int $ts): int { return (int) loc($ts)->format('G') * 60 + (int) loc($ts)->format('i'); }
function addDays(string $day, int $n): string { return (new DateTimeImmutable($day, new DateTimeZone('UTC')))->modify("$n days")->format('Y-m-d'); }
function wdOf(string $day): int { return (int) (new DateTimeImmutable($day, new DateTimeZone('UTC')))->format('N') - 1; }
function at(string $day, int $min): int { return (new DateTimeImmutable($day . ' ' . hm($min), tz()))->getTimestamp(); }
function hm(int $m): string { return sprintf('%02d:%02d', intdiv($m, 60), $m % 60); }

function parseHM(string $s): ?int {
    if (!preg_match('/^\s*(\d{1,2})(?:[:.](\d{2}))?\s*$/', $s, $m)) return null;
    $h = (int) $m[1];
    $i = (int) ($m[2] ?? 0);
    return $h > 23 || $i > 59 ? null : $h * 60 + $i;
}

function parseTimes(string $s): array {
    $out = [];
    foreach (preg_split('/[,;\s]+/', $s, -1, PREG_SPLIT_NO_EMPTY) as $t) {
        $v = parseHM($t);
        if ($v === null) return [];
        $out[] = $v;
    }
    sort($out);
    return array_values(array_unique($out));
}

function humanWhen(int $ts, int $now): string {
    $d = dayKey($ts);
    $t = loc($ts)->format('H:i');
    if ($d === dayKey($now)) return "сегодня $t";
    if ($d === addDays(dayKey($now), 1)) return "завтра $t";
    return loc($ts)->format('d.m H:i');
}

// ---------- Напоминания в Notion ----------

function emptyReminder(int $now): array {
    return ['id' => '', 'url' => '', 'title' => '', 'text' => '', 'kind' => null, 'date' => null, 'times' => [],
        'days' => [], 'from' => null, 'to' => null, 'count' => null, 'gap' => null, 'active' => true, 'tags' => [],
        'next' => null, 'today' => '', 'last' => null, 'snooze' => null, 'created' => $now];
}

function notionDate(?array $d): ?int {
    if (empty($d['start'])) return null;
    $s = $d['start'];
    if (strlen($s) === 10) $s .= ' 09:00';
    return (new DateTimeImmutable($s, new DateTimeZone($d['time_zone'] ?? tz()->getName())))->getTimestamp();
}

function toReminder(array $p): array {
    $x = $p['properties'];
    $txt = function (string $n) use ($x): string {
        $o = '';
        foreach ($x[$n]['title'] ?? $x[$n]['rich_text'] ?? [] as $t) $o .= $t['plain_text'] ?? '';
        return trim($o);
    };
    $days = [];
    foreach ($x['Дни']['multi_select'] ?? [] as $o) {
        $i = array_search($o['name'], WD, true);
        if ($i !== false) $days[] = $i;
    }
    sort($days);
    return [
        'id' => str_replace('-', '', $p['id']), 'url' => $p['url'] ?? '',
        'title' => $txt('Название'), 'text' => $txt('Текст'),
        'kind' => KINDS[$x['Тип']['select']['name'] ?? ''] ?? null,
        'date' => notionDate($x['Дата']['date'] ?? null), 'times' => parseTimes($txt('Время')), 'days' => $days,
        'from' => parseHM($txt('Окно с')), 'to' => parseHM($txt('Окно до')),
        'count' => isset($x['Сколько раз']['number']) ? (int) $x['Сколько раз']['number'] : null,
        'gap' => isset($x['Интервал, мин']['number']) ? max(0, (int) $x['Интервал, мин']['number']) : null,
        'active' => (bool) ($x['Активно']['checkbox'] ?? false),
        'tags' => array_column($x['Теги']['multi_select'] ?? [], 'name'),
        'next' => notionDate($x['Следующий запуск']['date'] ?? null), 'today' => $txt('Сегодня'),
        'last' => notionDate($x['Последняя отправка']['date'] ?? null),
        'snooze' => notionDate($x['Отложено до']['date'] ?? null),
        'created' => strtotime($p['created_time']),
    ];
}

function toProps(array $patch): array {
    $rt = fn(string $s) => ['rich_text' => $s === '' ? [] : [['text' => ['content' => mb_substr($s, 0, 1900)]]]];
    $dt = fn(?int $t) => ['date' => $t === null ? null : ['start' => loc($t)->format('Y-m-d\TH:i:s'), 'time_zone' => tz()->getName()]];
    $o = [];
    foreach ($patch as $k => $v) {
        switch ($k) {
            case 'title': $o['Название'] = ['title' => [['text' => ['content' => mb_substr($v, 0, 200)]]]]; break;
            case 'text': $o['Текст'] = $rt($v); break;
            case 'kind': $o['Тип'] = ['select' => ['name' => array_search($v, KINDS, true)]]; break;
            case 'date': $o['Дата'] = $dt($v); break;
            case 'times': $o['Время'] = $rt(implode(', ', array_map('hm', $v))); break;
            case 'days': $o['Дни'] = ['multi_select' => array_map(fn($d) => ['name' => WD[$d]], $v)]; break;
            case 'from': $o['Окно с'] = $rt($v === null ? '' : hm($v)); break;
            case 'to': $o['Окно до'] = $rt($v === null ? '' : hm($v)); break;
            case 'count': $o['Сколько раз'] = ['number' => $v]; break;
            case 'gap': $o['Интервал, мин'] = ['number' => $v]; break;
            case 'active': $o['Активно'] = ['checkbox' => $v]; break;
            case 'next': $o['Следующий запуск'] = $dt($v); break;
            case 'today': $o['Сегодня'] = $rt($v); break;
            case 'last': $o['Последняя отправка'] = $dt($v); break;
            case 'snooze': $o['Отложено до'] = $dt($v); break;
        }
    }
    return $o;
}

function listAll(bool $onlyActive): array {
    $out = [];
    $cursor = null;
    do {
        $body = ['page_size' => 100, 'sorts' => [['timestamp' => 'created_time', 'direction' => 'ascending']]];
        if ($onlyActive) $body['filter'] = ['or' => [
            ['property' => 'Активно', 'checkbox' => ['equals' => true]],
            ['property' => 'Отложено до', 'date' => ['is_not_empty' => true]],
        ]];
        if ($cursor) $body['start_cursor'] = $cursor;
        $r = notion('POST', '/data_sources/' . cfg()['NOTION_DATA_SOURCE_ID'] . '/query', $body);
        foreach ($r['results'] as $p) $out[] = toReminder($p);
        $cursor = !empty($r['has_more']) ? $r['next_cursor'] : null;
    } while ($cursor);
    return $out;
}

function getReminder(string $id): array { return toReminder(notion('GET', "/pages/$id")); }
function updateReminder(string $id, array $patch): array { return toReminder(notion('PATCH', "/pages/$id", ['properties' => toProps($patch)])); }
function createReminder(array $patch): array {
    return toReminder(notion('POST', '/pages', [
        'parent' => ['type' => 'data_source_id', 'data_source_id' => cfg()['NOTION_DATA_SOURCE_ID']],
        'properties' => toProps($patch),
    ]));
}

// ---------- Расписание ----------

/** До $count случайных времён в [$start, $to] с интервалом не меньше $gap минут. */
function randomTimes(int $start, int $to, int $count, int $gap): array {
    if ($count <= 0 || $to < $start) return [];
    $len = $to - $start;
    $gap = max(1, $gap);
    $k = min($count, intdiv($len, $gap) + 1);
    $free = $len - ($k - 1) * $gap;
    $p = [];
    for ($i = 0; $i < $k; $i++) $p[] = random_int(0, $free);
    sort($p);
    foreach ($p as $i => $v) $p[$i] = $start + $v + $i * $gap;
    return $p;
}

function dayOk(array $r, string $day): bool { return !$r['days'] || in_array(wdOf($day), $r['days'], true); }

/** План случайных времён на сегодня: ['day','times','raw','changed','missing'] */
function todayPlan(array $r, int $now): array {
    $day = dayKey($now);
    $sig = hm($r['from'] ?? 0) . '-' . hm($r['to'] ?? 0) . '×' . ($r['count'] ?? 0) . '/' . ($r['gap'] ?? DEFAULT_GAP)
        . ($r['days'] ? ' ' . implode(',', array_map(fn($d) => WD[$d], $r['days'])) : '');
    $prefix = "$day [$sig]: ";
    if (strncmp($r['today'] . ' ', $prefix, strlen($prefix)) === 0) {
        preg_match_all('/\d{2}:\d{2}/', substr($r['today'], strlen($prefix)), $m);
        return ['day' => $day, 'times' => array_map('parseHM', $m[0]), 'raw' => $r['today'], 'changed' => false, 'missing' => 0];
    }
    $times = [];
    $missing = 0;
    if ($r['from'] !== null && $r['to'] !== null && $r['count'] && dayOk($r, $day)) {
        $start = max($r['from'], minutesOf($now) + 1);
        $times = randomTimes($start, $r['to'], $r['count'], $r['gap'] ?? DEFAULT_GAP);
        $missing = $start <= $r['to'] ? $r['count'] - count($times) : 0;
    }
    $raw = $prefix . ($times ? implode(', ', array_map('hm', $times)) : '—');
    return ['day' => $day, 'times' => $times, 'raw' => $raw, 'changed' => true, 'missing' => $missing];
}

function occurrences(array $r, string $day, ?array $plan): array {
    if ($r['kind'] === 'once') return $r['date'] !== null && dayKey($r['date']) === $day ? [$r['date']] : [];
    if ($r['kind'] === 'repeat') return dayOk($r, $day) ? array_map(fn($t) => at($day, $t), $r['times']) : [];
    if ($r['kind'] === 'random') return $plan && $plan['day'] === $day ? array_map(fn($t) => at($day, $t), $plan['times']) : [];
    return [];
}

function isDue(array $r, int $now, ?array $plan): bool {
    if (!$r['active'] || !$r['kind']) return false;
    if ($r['kind'] === 'once') {
        $d = $r['date'];
        return $d !== null && $d <= $now && $now - $d <= ONCE_GRACE && ($r['last'] === null || $r['last'] < $d);
    }
    $floor = max($r['last'] ?? 0, $r['created'] - 60);
    $today = dayKey($now);
    foreach ([addDays($today, -1), $today] as $day)
        foreach (occurrences($r, $day, $plan) as $t)
            if ($t <= $now && $now - $t <= GRACE && $t > $floor) return true;
    return false;
}

function nextRun(array $r, int $now, ?array $plan): ?int {
    $opt = [];
    if ($r['snooze'] !== null && $r['snooze'] > $now) $opt[] = $r['snooze'];
    if ($r['active'] && $r['kind'] === 'once' && $r['date'] !== null && $r['date'] > $now) $opt[] = $r['date'];
    if ($r['active'] && in_array($r['kind'], ['repeat', 'random'], true)) {
        for ($i = 0; $i < 8; $i++) {
            $f = array_filter(occurrences($r, addDays(dayKey($now), $i), $plan), fn($t) => $t > $now);
            if ($f) { $opt[] = min($f); break; }
        }
    }
    return $opt ? min($opt) : null;
}

/** Применяет изменения и досчитывает служебные поля. Возвращает [патч, напоминание, план]. */
function materialize(array $base, array $patch, int $now): array {
    $r = array_merge($base, $patch);
    $plan = null;
    if ($r['kind'] === 'random' && $r['active']) {
        $plan = todayPlan($r, $now);
        if ($plan['changed']) $patch['today'] = $r['today'] = $plan['raw'];
    }
    $next = nextRun($r, $now, $plan);
    $m = fn(?int $t) => $t === null ? null : intdiv($t, 60);
    if ($m($next) !== $m($base['next'])) $patch['next'] = $next;
    $r['next'] = $next;
    return [$patch, $r, $plan];
}

// ---------- Разбор текста ----------

function parseDays(string $t): ?array {
    if ($t === 'будни') return [0, 1, 2, 3, 4];
    if ($t === 'выходные') return [5, 6];
    if ($t === 'ежедневно') return [];
    $names = array_map('mb_strtolower', WD);
    $out = [];
    foreach (array_filter(explode(',', $t), 'strlen') as $part) {
        $ab = explode('-', $part);
        $a = array_search($ab[0], $names, true);
        $b = array_search($ab[count($ab) - 1], $names, true);
        if (count($ab) > 2 || $a === false || $b === false) return null;
        for ($i = $a; ; $i = ($i + 1) % 7) { $out[$i] = $i; if ($i === $b) break; }
    }
    sort($out);
    return $out ?: null;
}

function parseDuration(string $t): ?int {
    if (!preg_match('/^(\d{1,5})(мин|м|min|m|ч|h)$/iu', $t, $m)) return null;
    return (int) $m[1] * (in_array(mb_strtolower($m[2]), ['ч', 'h'], true) ? 60 : 1);
}

function parseDate(string $t, string $today): ?string {
    $w = ['сегодня' => 0, 'завтра' => 1, 'послезавтра' => 2];
    if (isset($w[$t])) return addDays($today, $w[$t]);
    if (!preg_match('/^(\d{1,2})\.(\d{1,2})(?:\.(\d{4}|\d{2}))?$/', $t, $m)) return null;
    $y = isset($m[3]) ? (int) $m[3] : (int) substr($today, 0, 4);
    if ($y < 100) $y += 2000;
    if (!checkdate((int) $m[2], (int) $m[1], $y)) return null;
    $d = sprintf('%04d-%02d-%02d', $y, $m[2], $m[1]);
    if (!isset($m[3]) && $d < $today) $d = sprintf('%04d-%02d-%02d', $y + 1, $m[2], $m[1]);
    return $d;
}

/** Текст → патч напоминания. $isNew: нужны и расписание, и текст. */
function parseSpec(string $input, int $now, bool $isNew): array {
    $input = preg_replace('/(\d)\s*[-–]\s*(?=\d{1,2}[:.]\d{2})/u', '$1-', trim($input));
    $tok = preg_split('/[ \t]+|(?=\n)/u', $input, -1, PREG_SPLIT_NO_EMPTY);
    $times = [];
    $days = $date = $after = $count = $from = $to = $gap = null;
    for ($i = 0; $i < count($tok); $i++) {
        $t = mb_strtolower(rtrim(trim($tok[$i]), ','));
        if ($t === 'через' && isset($tok[$i + 1]) && ($d = parseDuration(mb_strtolower($tok[$i + 1]))) !== null) { $after = $d; $i++; continue; }
        if (preg_match('/^(?:(\d{1,3})[xх]|[xх](\d{1,3}))$/u', $t, $m)) { $count = (int) ($m[2] ?? $m[1]); continue; }
        if (preg_match('/^(\d{1,2}[:.]\d{2})-(\d{1,2}[:.]\d{2})$/', $t, $m)) {
            $from = parseHM($m[1]);
            $to = parseHM($m[2]);
            if ($from === null || $to === null) throw new SpecError("Не понял окно «{$t}»");
            if ($to <= $from) throw new SpecError('Окно должно быть в пределах одного дня, например 10:00-21:00');
            continue;
        }
        if (preg_match('/^\d{1,2}:\d{2}(,\d{1,2}:\d{2})*$/', $t)) {
            $v = parseTimes($t);
            if (!$v) throw new SpecError("Не понял время «{$t}»");
            $times = array_merge($times, $v);
            continue;
        }
        if (($count !== null || $from !== null) && $gap === null && ($d = parseDuration($t)) !== null) { $gap = $d; continue; }
        if (($d = parseDate($t, dayKey($now))) !== null) { $date = $d; continue; }
        if (($d = parseDays($t)) !== null) { $days = $d; continue; }
        break;
    }
    $text = trim(implode(' ', array_slice($tok, $i)));
    $s = null;
    if ($after !== null) {
        $s = ['kind' => 'once', 'date' => intdiv($now, 60) * 60 + $after * 60];
    } elseif ($count !== null || $from !== null) {
        if ($count === null) throw new SpecError('Укажи, сколько раз, например 4x');
        if ($from === null) throw new SpecError('Укажи окно, например 10:00-21:00');
        if ($count < 1 || $count > 50) throw new SpecError('Количество раз — от 1 до 50');
        $s = ['kind' => 'random', 'from' => $from, 'to' => $to, 'count' => $count, 'gap' => $gap ?? DEFAULT_GAP];
    } elseif ($date !== null) {
        if (count($times) > 1) throw new SpecError('Для разового напоминания укажи одно время');
        $s = ['kind' => 'once', 'date' => at($date, $times[0] ?? 540)];
    } elseif ($times) {
        sort($times);
        $s = ['kind' => 'repeat', 'times' => array_values(array_unique($times))];
    } elseif ($days !== null) {
        throw new SpecError('Укажи время, например «пн-пт 09:00»');
    }
    if ($isNew && $s === null) throw new SpecError('Не хватает времени. Пример: «09:00 Принять витамины»');
    if ($isNew && $text === '') throw new SpecError('Не хватает текста напоминания');
    if ($s === null && $text === '') throw new SpecError('Не понял, что изменить');
    if ($s && $s['kind'] === 'once' && $s['date'] <= $now) throw new SpecError('Это время уже прошло');
    $patch = $text === '' ? [] : ['title' => mb_substr($text, 0, 100), 'text' => $text];
    if ($s) $patch += $s + ['date' => null, 'times' => [], 'days' => $s['kind'] === 'once' ? [] : ($days ?? []), 'from' => null,
        'to' => null, 'count' => null, 'gap' => null, 'today' => '', 'snooze' => null, 'last' => null, 'active' => true];
    return $patch;
}

// ---------- Тексты ----------

function esc(string $s): string { return htmlspecialchars($s, ENT_NOQUOTES, 'UTF-8'); }
function titleOf(array $r): string { return $r['title'] ?: ($r['text'] ?: 'Без названия'); }

function describe(array $r): string {
    $d = $r['days'];
    $days = !$d || count($d) === 7 ? 'каждый день' : ($d === [0, 1, 2, 3, 4] ? 'по будням'
        : ($d === [5, 6] ? 'по выходным' : implode(', ', array_map(fn($i) => WD[$i], $d))));
    if ($r['kind'] === 'once') return $r['date'] === null ? '⚠️ разово, но дата не указана' : 'разово ' . loc($r['date'])->format('d.m.Y в H:i');
    if ($r['kind'] === 'repeat') return $r['times'] ? implode(', ', array_map('hm', $r['times'])) . " · $days" : '⚠️ повтор, но время не указано';
    if ($r['kind'] === 'random') return $r['from'] === null || $r['to'] === null || !$r['count'] ? '⚠️ случайно, но окно или количество не указаны'
        : "{$r['count']}× случайно " . hm($r['from']) . '–' . hm($r['to']) . ', интервал ≥' . ($r['gap'] ?? DEFAULT_GAP) . " мин · $days";
    return '⚠️ тип не выбран';
}

function summary(array $r, ?array $plan, int $now): string {
    $l = ['<b>' . esc(titleOf($r)) . '</b>', describe($r)];
    if ($plan) {
        $l[] = $plan['times'] ? 'Сегодня: ' . implode(', ', array_map('hm', $plan['times'])) : 'Сегодня больше не придёт, продолжу в следующий подходящий день';
        if ($plan['missing'] > 0 && $plan['times']) $l[] = '⚠️ Сегодня поместилось только ' . count($plan['times']) . " из {$r['count']}";
    }
    if ($r['next'] !== null) $l[] = 'Следующий раз: ' . humanWhen($r['next'], $now);
    return implode("\n", $l);
}

function menuKb(): array {
    return ['keyboard' => [[['text' => '📅 Сегодня'], ['text' => '📊 Статистика']], [['text' => '🗓 Счётчики'], ['text' => '⏳ Отсчёт']],
        [['text' => '💊 Приём'], ['text' => '🔁 Привычки']], [['text' => '🔔 Напоминания']]], 'resize_keyboard' => true, 'is_persistent' => true];
}
function btn(string $t, string $d): array { return ['text' => $t, 'callback_data' => $d]; }
function kb(array $rows): array { return ['inline_keyboard' => array_values(array_filter($rows))]; }

function helpText(): string {
    return "<b>Как создать напоминание</b>\nПросто напиши сообщение:\n\n"
        . "<code>09:00 Принять витамины</code> — каждый день\n"
        . "<code>09:00, 13:30, 18:00 Размяться</code> — несколько раз в день\n"
        . "<code>пн-пт 09:00 Проверить почту</code> — по будням\n"
        . "<code>завтра 10:30 Позвонить</code> — разово\n"
        . "<code>05.01 14:00 Отправить документы</code> — по дате\n"
        . "<code>через 20м Достать бельё</code>\n"
        . "<code>4x 10:00-21:00 60м Выпить воды</code> — 4 раза в случайное время, не чаще раза в 60 мин\n\n"
        . "<b>Разделы</b> — кнопками внизу экрана:\n"
        . "📅 Сегодня — всё на день, отметки одним нажатием\n"
        . "🗓 Счётчики — сколько дней без чего-то, срывы и рекорды\n"
        . "⏳ Отсчёт — сколько осталось до события\n"
        . "💊 Приём — курсы с перерывами\n"
        . "🔁 Привычки — проекты Habit из Kaizen\n"
        . "📊 Статистика — графики и настройки\n"
        . "/check — проверить доступ к базам Notion\n\n"
        . "Чтобы изменить напоминание, открой его в /list и <b>ответь</b> на карточку новым расписанием или текстом. Можно править и в Notion.";
}

function listView(int $now): array {
    $all = array_slice(listAll(false), 0, 30);
    if (!$all) return ['Напоминаний пока нет. Напиши, например: <code>09:00 Принять витамины</code>', kb([])];
    $l = [];
    $b = [];
    foreach ($all as $i => $r) {
        $n = $i + 1;
        $next = $r['active'] && $r['next'] && $r['next'] > $now ? ' · ' . humanWhen($r['next'], $now) : '';
        $l[] = "$n. " . ($r['active'] ? '🟢' : '⏸') . ' <b>' . esc(mb_substr(titleOf($r), 0, 50)) . "</b>\n     " . esc(describe($r)) . $next;
        $b[] = btn((string) $n, 'v:' . $r['id']);
    }
    return ["<b>Напоминания</b> (нажми номер)\n\n" . implode("\n", $l), kb(array_chunk($b, 6))];
}

function card(array $r, int $now): array {
    $l = ['<b>' . esc(titleOf($r)) . '</b>'];
    if ($r['text'] !== '' && $r['text'] !== $r['title']) $l[] = esc(mb_substr($r['text'], 0, 1500));
    $l[] = '';
    $l[] = '🕒 ' . esc(describe($r));
    $l[] = $r['active'] ? '🟢 активно' : '⏸ на паузе';
    if ($r['next'] && $r['next'] > $now) $l[] = '➡️ следующий раз: ' . humanWhen($r['next'], $now);
    if ($r['tags']) $l[] = '🏷 ' . esc(implode(', ', $r['tags']));
    $l[] = "\n✏️ Чтобы изменить, <b>ответь на это сообщение</b>, например: <code>пн-пт 08:30</code>\n\n<i>ID: {$r['id']}</i>";
    return [implode("\n", $l), kb([
        [btn($r['active'] ? '⏸ Пауза' : '▶️ Включить', 'tg:' . $r['id']), btn('🗑 Удалить', 'dl:' . $r['id'])],
        [['text' => '🔗 Notion', 'url' => $r['url']], btn('« К списку', 'ls')],
    ])];
}

// ---------- Обработка сообщений ----------

function handleUpdate(array $u, int $now): void {
    $msg = $u['message'] ?? null;
    $cb = $u['callback_query'] ?? null;
    $from = (string) ($msg['from']['id'] ?? $cb['from']['id'] ?? '');
    $chat = $msg['chat'] ?? $cb['message']['chat'] ?? null;
    if ($from === '' || !$chat || ($chat['type'] ?? '') !== 'private') return;
    $text = trim($msg['text'] ?? '');

    // Владельцем становится тот, кто первым нажал /start; остальным бот не отвечает.
    $owner = (string) (state()['owner'] ?? '');
    if ($owner === '') {
        if (strncmp($text, '/start', 6) !== 0) return;
        $owner = (string) state(function ($s) use ($from) { $s['owner'] = $s['owner'] ?? $from; return $s; })['owner'];
    }
    if ($from !== $owner) return;
    if (isset($u['update_id'])) { // Telegram повторяет сообщение, если ответ задержался
        $seen = false;
        state(function ($s) use ($u, &$seen) {
            $seen = in_array($u['update_id'], $s['uid'] ?? [], true);
            $s['uid'] = array_slice(array_merge($s['uid'] ?? [], [$u['update_id']]), -20);
            return $s;
        });
        if ($seen) return;
    }

    $say = fn(string $t, ?array $k = null) => tg('sendMessage', ['chat_id' => $chat['id'], 'text' => $t, 'parse_mode' => 'HTML',
        'link_preview_options' => ['is_disabled' => true]] + ($k ? ['reply_markup' => $k] : []));
    try {
        if (trackUpdate($cb, $text, $msg, (int) $chat['id'], $now)) return;
        if ($cb) { handleButton($cb, $chat['id'], $now); return; }
        if ($text === '') { $say('Пока понимаю только текст. /help — подсказка.'); return; }
        $cmd = $text[0] === '/' ? strtolower(preg_split('/[\s@]/', $text)[0]) : '';
        if (in_array($cmd, ['/start', '/help', '/menu'], true)) { $say(helpText(), menuKb()); return; }
        if ($cmd === '/list') { [$t, $k] = listView($now); $say($t, $k); return; }
        if ($cmd === '/add') $text = trim((string) preg_replace('/^\S+/', '', $text));
        elseif ($cmd !== '') { $say('Не знаю такую команду. /help — подсказка.'); return; }

        if (preg_match('/ID: ([0-9a-f]{32})/', $msg['reply_to_message']['text'] ?? '', $m)) {
            [$patch, $r, $plan] = materialize(getReminder($m[1]), parseSpec($text, $now, false), $now);
            updateReminder($m[1], $patch);
            $say("✏️ Изменено\n" . summary($r, $plan, $now), kb([[btn('Открыть', 'v:' . $m[1])]]));
            return;
        }
        [$patch, $r, $plan] = materialize(emptyReminder($now), parseSpec($text, $now, true), $now);
        $new = createReminder($patch);
        $say("✅ Создано\n" . summary($r, $plan, $now), kb([[btn('Открыть', 'v:' . $new['id']), ['text' => 'Notion', 'url' => $new['url']]]]));
    } catch (SpecError $e) {
        $say('🤔 ' . esc($e->getMessage()) . "\n\nПримеры: /help");
    } catch (Throwable $e) {
        logErr($e);
        $say(errText($e));
    }
}

function handleButton(array $cb, int $chatId, int $now): void {
    $data = $cb['data'] ?? '';
    $mid = $cb['message']['message_id'];
    $old = esc($cb['message']['text'] ?? '');
    $edit = fn(string $t, ?array $k = null) => tg('editMessageText', ['chat_id' => $chatId, 'message_id' => $mid, 'text' => $t, 'parse_mode' => 'HTML',
        'link_preview_options' => ['is_disabled' => true]] + ($k ? ['reply_markup' => $k] : []));
    try { tg('answerCallbackQuery', ['callback_query_id' => $cb['id']]); } catch (Throwable $e) { logErr($e); }

    if ($data === 'ls') { [$t, $k] = listView($now); $edit($t, $k); return; }
    if (!preg_match('/^(v|tg|dl|dy|ok|s10|s60|st):([0-9a-f]{32})$/', $data, $m)) return;
    [, $act, $id] = $m;
    if ($act === 'ok') { $edit("$old\n\n✅ Готово"); return; }
    if ($act === 'dl') { $edit("$old\n\n<b>Удалить это напоминание?</b>", kb([[btn('🗑 Да, удалить', "dy:$id"), btn('Отмена', "v:$id")]])); return; }
    if ($act === 'dy') { notion('PATCH', "/pages/$id", ['in_trash' => true]); $edit('🗑 Удалено (лежит в корзине Notion)', kb([[btn('« К списку', 'ls')]])); return; }
    $r = getReminder($id);
    if ($act === 'tg') {
        [$patch, $r] = materialize($r, ['active' => !$r['active']], $now);
        updateReminder($id, $patch);
    }
    if ($act === 'v' || $act === 'tg') { [$t, $k] = card($r, $now); $edit($t, $k); return; }
    $until = $act === 'st' ? at(addDays(dayKey($now), 1), 540) : intdiv($now, 60) * 60 + (int) substr($act, 1) * 60;
    [$patch] = materialize($r, ['snooze' => $until], $now);
    updateReminder($id, $patch);
    $edit("$old\n\n⏰ Отложено: " . humanWhen($until, $now));
}

// ---------- Отправка по расписанию ----------

function tick(int $now): void {
    $st = state();
    if (empty($st['owner'])) return;
    foreach (listAll(true) as $r) {
        try {
            $id = $r['id'];
            // Локальная отметка защищает от повторов, если запись в Notion не удалась
            if (isset($st['sent'][$id])) $r['last'] = max($r['last'] ?? 0, $st['sent'][$id]);
            [$patch, $r2, $plan] = materialize($r, [], $now);
            $snooze = $r['snooze'] !== null && $r['snooze'] <= $now;
            $snoozeSend = $snooze && ($r['last'] === null || $r['last'] < $r['snooze']);
            $due = isDue($r2, $now, $plan);
            if ($due || $snoozeSend) {
                if ($due) {
                    $orig = lastDue($r2, $now, $plan);
                    state(function ($s) use ($id, $orig) { $s['orig'][$id] = $orig; return $s; });
                }
                [$t, $k] = reminderMsg($r);
                if (!$due) $t = "🔁 Напоминаю ещё раз.\n$t" . dueNote(state()['orig'][$id] ?? null, $now);
                tg('sendMessage', ['chat_id' => $st['owner'], 'text' => $t, 'parse_mode' => 'HTML', 'reply_markup' => $k]);
                state(function ($s) use ($id, $now) {
                    $s['sent'] = array_filter($s['sent'] ?? [], fn($t) => $t > $now - 3 * 86400);
                    $s['sent'][$id] = $now;
                    return $s;
                });
                $patch['last'] = $now;
            }
            if ($snooze) $patch['snooze'] = null;
            if ($r['kind'] === 'once' && $r['active'] && $r['date'] !== null && $r['date'] <= $now
                && ($due || ($r['last'] ?? 0) >= $r['date'])) $patch['active'] = false;
            [$patch] = materialize($r, $patch, $now);
            if ($patch) updateReminder($id, $patch);
        } catch (Throwable $e) {
            logErr($e);
        }
    }
}

/** Подключает бота к Telegram, когда в config.php появился (или сменился) токен. */
function ensureWebhook(int $now = 0): void {
    $c = cfg();
    $key = hash('sha256', $c['BOT_TOKEN'] . '|' . $c['WEBHOOK_URL'] . '|3');
    $s = state();
    if (($s['hook'] ?? '') === $key) return;
    $secret = bin2hex(random_bytes(24));
    state(function ($s) use ($secret) { $s['secret'] = $secret; return $s; });
    tg('setWebhook', ['url' => $c['WEBHOOK_URL'], 'secret_token' => $secret, 'allowed_updates' => ['message', 'callback_query'], 'drop_pending_updates' => false]);
    tg('setMyCommands', ['commands' => [
        ['command' => 'menu', 'description' => 'Меню'],
        ['command' => 'today', 'description' => 'Сегодня'],
        ['command' => 'counters', 'description' => 'Счётчики дней'],
        ['command' => 'left', 'description' => 'Обратный отсчёт'],
        ['command' => 'pills', 'description' => 'Приём бадов и таблеток'],
        ['command' => 'habits', 'description' => 'Привычки из Kaizen'],
        ['command' => 'stats', 'description' => 'Статистика и графики'],
        ['command' => 'list', 'description' => 'Напоминания'],
        ['command' => 'check', 'description' => 'Проверить доступ к Notion'],
        ['command' => 'help', 'description' => 'Подсказка'],
    ]]);
    state(function ($s) use ($key) { $s['hook'] = $key; return $s; });
}

function errText(Throwable $e): string {
    $m = $e->getMessage();
    if (strpos($m, 'Could not find') !== false) return "🔒 Notion не пускает меня к этой базе: интеграция к ней не подключена.\n\nПроверь все базы командой /check, там же ссылки.";
    return strpos($m, 'Notion') === 0 ? '😵 Notion сейчас не отвечает. Попробуй ещё раз через минуту.' : '😵 Что-то пошло не так, запись есть в error.log.';
}

function logErr(Throwable $e): void {
    $msg = str_replace(array_filter([cfg()['BOT_TOKEN'] ?? '', cfg()['NOTION_TOKEN'] ?? '']), '***', $e->getMessage());
    $f = cfg()['LOG_FILE'] ?? __DIR__ . '/error.log';
    if (is_file($f) && filesize($f) > 500000) unlink($f);
    $h = md5($msg); // одинаковую ошибку пишем не чаще раза в час
    $t = jsonFile($f . '.seen', function ($s) use ($h) {
        $s = array_filter($s, fn($x) => $x['at'] > time() - 3600);
        $s[$h] = ['at' => $s[$h]['at'] ?? time(), 'n' => ($s[$h]['n'] ?? 0) + 1];
        return $s;
    });
    if ($t[$h]['n'] > 1) return;
    file_put_contents($f, date('c') . ' ' . $msg . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n", FILE_APPEND);
}

require __DIR__ . '/track.php';
require __DIR__ . '/chart.php';
require __DIR__ . '/dates.php';
require __DIR__ . '/snooze.php';
