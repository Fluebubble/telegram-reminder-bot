<?php
// Обратный отсчёт: сколько осталось до события.
declare(strict_types=1);

const REPEATS = ['w' => 'Каждую неделю', 'm' => 'Каждый месяц', 'y' => 'Каждый год'];
const NOTIFY = ['За месяц', 'За неделю', 'За день', 'За час', 'В момент события'];

/** Сдвиг на месяцы с сохранением числа: 31 января → 28 февраля → 31 марта. */
function addMonths(string $day, int $n, ?int $dom = null): string {
    $m = (int) substr($day, 0, 4) * 12 + (int) substr($day, 5, 2) - 1 + $n;
    $y = intdiv($m, 12);
    $m = $m % 12 + 1;
    return sprintf('%04d-%02d-%02d', $y, $m, min($dom ?? (int) substr($day, 8, 2), (int) date('t', gmmktime(12, 0, 0, $m, 1, $y))));
}

/** «25.03.2027 18:30», «25 марта», «пятница 19:00», «через 100 дней», «через 2 ч 30 мин» → момент; dt = указано ли время. */
function parseWhen(string $t, int $now): array {
    $t = trim(preg_replace('/\s+/u', ' ', mb_strtolower($t)));
    $today = dayKey($now);
    $time = null;
    $t = trim(preg_replace_callback('/(?:^|[\s,])(?:в )?(\d{1,2}):(\d{2})(?=$|[\s,])/u', function ($m) use (&$time) {
        $time = parseHM("$m[1]:$m[2]");
        if ($time === null) throw new SpecError('Не понял время. Напиши, например, 18:30');
        return ' ';
    }, $t), ' ,');
    $exact = null;
    if (preg_match('/^через (.+)$/u', $t, $m)) {
        $day = $today;
        $min = 0;
        $fine = false;
        if (!preg_match('/^(?:(?:\d{1,5} ?)?(?:мин\pL*|мес\pL*|м|час\pL*|ч|нед\pL*|д|дн\pL*|ден\pL*|год\pL*|лет)(?:[ ,]+(?:и )?|$))+$/u', $m[1]) || !preg_match_all('/(\d{1,5})? ?(мин|мес|м|час|ч|нед|д|год|лет)\pL*/u', $m[1], $x, PREG_SET_ORDER)) throw new SpecError('Не понял. Напиши, например: через 100 дней или через 2 ч 30 мин');
        foreach ($x as $p) {
            $n = $p[1] === '' ? 1 : (int) $p[1];
            if ($p[2] === 'мин' || $p[2] === 'м') { $min += $n; $fine = true; }
            elseif ($p[2] === 'ч' || $p[2] === 'час') { $min += $n * 60; $fine = true; }
            elseif ($p[2] === 'мес') $day = addMonths($day, $n);
            elseif ($p[2] === 'год' || $p[2] === 'лет') $day = addMonths($day, 12 * $n);
            else $day = addDays($day, $p[2] === 'нед' ? 7 * $n : $n);
        }
        if ($fine) $exact = at($day, minutesOf($now)) + $min * 60;
    } elseif ($t === '') {
        if ($time === null) throw new SpecError('Напиши дату, например 25.03.2027 18:30');
        $day = at($today, $time) > $now ? $today : addDays($today, 1);
    } else {
        $t = preg_replace_callback('/^(\d{1,2}) (янв|фев|мар|апр|ма[йя]|июн|июл|авг|сен|окт|ноя|дек)\pL*(?: (\d{4}))?(?: г\pL*\.?)?$/u', function ($m) {
            $i = array_search(mb_substr($m[2], 0, 3), ['янв', 'фев', 'мар', 'апр', 'май', 'июн', 'июл', 'авг', 'сен', 'окт', 'ноя', 'дек'], true);
            return $m[1] . '.' . ($i === false ? 5 : $i + 1) . (isset($m[3]) ? '.' . $m[3] : '');
        }, $t);
        $day = null;
        if (preg_match('/^(?:во? )?(пн|вт|ср|чт|пт|сб|вс|понедельник|вторник|сред[ау]|четверг|пятниц[ау]|суббот[ау]|воскресенье)$/u', $t, $m)) {
            $i = ['по' => 0, 'пн' => 0, 'вт' => 1, 'ср' => 2, 'че' => 3, 'чт' => 3, 'пя' => 4, 'пт' => 4, 'су' => 5, 'сб' => 5, 'во' => 6, 'вс' => 6][mb_substr($m[1], 0, 2)];
            $day = addDays($today, ($i - wdOf($today) + 7) % 7 ?: 7);
        }
        $day = $day ?? parseDate($t, $today);
        if ($day === null) throw new SpecError('Не понял дату. Напиши, например: 25.03.2027 18:30, «25 марта» или «через 100 дней»');
    }
    $dt = $exact !== null || $time !== null;
    $at = $exact ?? at($day, $time ?? 0);
    if ($dt ? $at <= $now : $day < $today) throw new SpecError('Эта дата уже прошла. Сколько дней прошло с события, считают 🗓 Счётчики');
    return ['at' => $at, 'dt' => $dt];
}

function leftText(array $d, int $now): string {
    if ($d['at'] === null) return '⚠️ дата не указана';
    $n = diffDays(dayKey($now), dayKey($d['at']));
    if ($d['dt'] && $d['at'] > $now) {
        $m = intdiv($d['at'] - $now, 60);
        $o = [];
        if ($m >= 1440) $o[] = daysN(intdiv($m, 1440));
        if ($m >= 60) $o[] = intdiv($m % 1440, 60) . ' ч';
        return implode(' ', $o) . ($o ? ' ' : '') . ($m ? $m % 60 . ' мин' : 'меньше минуты');
    }
    return $n > 0 ? daysN($n) : ($n === 0 ? '🎉 сегодня' : 'прошло ' . daysN(-$n));
}

function whenText(array $d): string { return $d['at'] === null ? '—' : WD[wdOf(dayKey($d['at']))] . ', ' . loc($d['at'])->format($d['dt'] ? 'd.m.Y H:i' : 'd.m.Y'); }
function step(string $r): callable { return fn(string $day, int $n, ?int $dom = null) => $r === 'Каждую неделю' ? addDays($day, 7 * $n) : addMonths($day, ($r === 'Каждый год' ? 12 : 1) * $n, $dom); }

function datesSorted(int $now): array {
    $r = array_values(cache()['dates']);
    $key = fn($d) => $d['at'] === null ? [2, 0] : (dayKey($d['at']) >= dayKey($now) ? [0, $d['at']] : [1, -$d['at']]);
    usort($r, fn($a, $b) => $key($a) <=> $key($b));
    return $r;
}

function datesView(int $now): array {
    fresh(['dates'], $now);
    $l = ['<b>⏳ Обратный отсчёт</b>', ''];
    $k = [];
    foreach (array_slice(datesSorted($now), 0, 40) as $d) {
        $l[] = '<b>' . esc($d['name']) . '</b> — ' . leftText($d, $now) . "\n<i>" . whenText($d) . ($d['repeat'] ? ' · ' . mb_strtolower($d['repeat']) : '') . '</i>';
        $k[] = btn(mb_substr($d['name'], 0, 28), 'd:v:' . $d['id']);
    }
    if (!$k) $l[] = 'Пока пусто. Добавь отпуск, день рождения или срок.';
    $k = array_chunk($k, 2);
    $k[] = [btn('➕ Новый', 'd:new'), btn('🔄 Обновить', 'd:l')];
    return [implode("\n", $l), kb($k)];
}

function dateCard(string $id, int $now): array {
    $d = item('dates', $id);
    $l = ['<b>⏳ ' . esc($d['name']) . '</b>', '', '<b>' . leftText($d, $now) . '</b>'];
    if ($d['at'] !== null && $d['at'] > $now) {
        $from = $d['repeat'] ? at(step($d['repeat'])(dayKey($d['at']), -1), 0) : $d['born'];
        if ($d['at'] > $from) { $p = ($now - $from) / ($d['at'] - $from); $l[] = bar($p, 12) . ' ' . (int) floor(100 * max(0, min(1, $p))) . '%'; }
        $n = diffDays(dayKey($now), dayKey($d['at']));
        if ($n >= 14) $l[] = 'Это ' . plural(intdiv($n, 7), 'неделя', 'недели', 'недель') . ($n % 7 ? ' и ' . daysN($n % 7) : '');
    }
    $l[] = "\n📆 " . whenText($d);
    if ($d['repeat']) $l[] = '🔁 ' . $d['repeat'];
    $l[] = '🔔 ' . ($d['notify'] ? esc(implode(', ', array_map('mb_strtolower', $d['notify']))) : 'без напоминаний');
    return [implode("\n", $l), kb([
        [btn('🔄 Обновить', "d:v:$id"), btn('📆 Дата', "d:when:$id")],
        [btn('🔔 Напоминания', "d:notify:$id"), btn('🔁 Повтор', "d:repeat:$id")],
        [btn('✏️ Имя', "d:name:$id"), btn('🗑 Удалить', "d:x:$id")],
        [['text' => '🔗 Notion', 'url' => $d['url']], btn('« К списку', 'd:l')],
    ])];
}

/** Выбор нескольких напоминаний. */
function notifyAsk(array $f): array {
    $k = [];
    foreach (NOTIFY as $i => $n) $k[] = btn((in_array($n, $f['sel'], true) ? '✅ ' : '') . $n, "f:#$i");
    $k = array_chunk($k, 2);
    $k[] = [btn($f['sel'] ? '➡️ Готово' : '➡️ Без напоминаний', 'f:#ok')];
    $k[] = [btn('✖️ Отмена', 'f:!')];
    return [(isset($f['d']['name']) ? '<b>' . esc($f['d']['name']) . "</b>\n\n" : '') . "🔔 <b>Когда напомнить?</b>\n\nМожно выбрать несколько. Если время события не указано, напишу в 09:00.", kb($k)];
}
function notifyInput(array &$f, string $v): bool {
    if ($v === '#ok') { $f['d']['notify'] = $f['sel']; return true; }
    $n = preg_match('/^#(\d+)$/', $v, $m) ? (NOTIFY[(int) $m[1]] ?? null) : null;
    if ($n === null) throw new SpecError('Выбери кнопками');
    $f['sel'] = array_values(array_filter(NOTIFY, fn($o) => ($o === $n) !== in_array($o, $f['sel'], true)));
    return false;
}

/** Моменты напоминаний о событии. */
function notifyTimes(array $d): array {
    if ($d['at'] === null) return [];
    $day = dayKey($d['at']);
    $m = $d['dt'] ? minutesOf($d['at']) : 540;
    $o = [];
    foreach ($d['notify'] as $n) {
        if ($n === 'За месяц') $o[] = at(addMonths($day, -1), $m);
        elseif ($n === 'За неделю') $o[] = at(addDays($day, -7), $m);
        elseif ($n === 'За день') $o[] = at(addDays($day, -1), $m);
        elseif ($n === 'За час') { if ($d['dt']) $o[] = $d['at'] - 3600; }
        elseif ($n === 'В момент события') $o[] = at($day, $m);
    }
    return $o;
}

function remindDates(int $chat, int $now): void {
    foreach (cache()['dates'] as $d) {
        foreach (notifyTimes($d) as $t) {
            if ($t > $now || $now - $t > GRACE || $t < $d['born'] - 60 || !once('t' . $d['id'] . $t, $now)) continue;
            $n = '<b>' . esc($d['name']) . '</b>';
            say($chat, $d['at'] > $now ? "⏳ $n: осталось " . leftText($d, $now) . "\n" . whenText($d) : "🎉 $n: " . ($d['dt'] ? 'время пришло!' : 'сегодня!'), kb([[btn('Открыть', 'd:v:' . $d['id'])]]));
        }
        // Повторяющееся событие прошло: переносим дату вперёд
        if ($d['at'] === null || !$d['repeat'] || dayKey($d['at']) >= dayKey($now)) continue;
        $s = state()['dom'][$d['id']] ?? null;
        $dom = $s && $s['at'] === $d['at'] ? $s['dom'] : (int) substr(dayKey($d['at']), 8, 2);
        $day = dayKey($d['at']);
        while ($day < dayKey($now)) $day = step($d['repeat'])($day, 1, $dom);
        $at = at($day, minutesOf($d['at']));
        save('dates', $d['id'], ['at' => $at, 'dt' => $d['dt']]);
        state(function ($s) use ($d, $dom, $at) { $s['dom'][$d['id']] = ['dom' => $dom, 'at' => $at]; return $s; });
    }
}
