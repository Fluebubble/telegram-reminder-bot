<?php
// «Напомнить позже» для напоминаний (r), приёма (p) и привычек (h).
declare(strict_types=1);

function agoText(int $sec): string {
    $m = intdiv(max(0, $sec), 60);
    if ($m < 1) return 'только что';
    return ($m < 60 ? "$m мин" : ($m < 1440 ? intdiv($m, 60) . ' ч' . ($m % 60 ? ' ' . $m % 60 . ' мин' : '') : daysN(intdiv($m, 1440)))) . ' назад';
}

/** «Было назначено: сегодня в 08:00 (1 ч 30 мин назад)» */
function dueNote(?int $ts, int $now): string {
    if ($ts === null || $ts > $now) return '';
    $d = diffDays(dayKey($ts), dayKey($now));
    return "\n\n📌 Было назначено: " . ($d === 0 ? 'сегодня' : ($d === 1 ? 'вчера' : dm(dayKey($ts)))) . ' в ' . loc($ts)->format('H:i') . ' (' . agoText($now - $ts) . ')';
}

function snoozeRow(string $t, string $v): array {
    return [btn('⏰ 15 мин', "zs:$t:$v:15"), btn('⏰ 1 час', "zs:$t:$v:60"), btn('🕐 Другое', "zm:$t:$v")];
}

/** Последний наступивший момент по расписанию напоминания. */
function lastDue(array $r, int $now, ?array $plan): ?int {
    if ($r['kind'] === 'once') return $r['date'];
    $o = array_filter(array_merge(occurrences($r, addDays(dayKey($now), -1), $plan), occurrences($r, dayKey($now), $plan)), fn($t) => $t <= $now);
    return $o ? max($o) : null;
}

function reminderMsg(array $r): array {
    return ['🔔 <b>' . esc(titleOf($r)) . '</b>' . ($r['text'] !== '' && $r['text'] !== $r['title'] ? "\n" . esc($r['text']) : ''),
        kb([[btn('✅ Готово', 'ok:' . $r['id'])], snoozeRow('r', $r['id'])])];
}

/** Само дело: текст, кнопки и время, на которое оно было назначено. */
function snoozeItem(string $t, string $v, int $now): array {
    if ($t === 'p') { $m = pillMsg((int) $v); return [$m[0], $m[1], (int) $v]; }
    if ($t === 'h') { $x = item('tasks', $v); $m = taskMsg($v, $now); return [$m[0], $m[1], $x['dt'] ? $x['at'] : null]; }
    $m = reminderMsg(getReminder($v));
    return [$m[0], $m[1], state()['orig'][$v] ?? null];
}

function snoozeMenu(string $t, string $v, int $now): array {
    [$text, , $due] = snoozeItem($t, $v, $now);
    $b = [];
    foreach (['30' => '30 мин', '120' => '2 часа', '180' => '3 часа'] as $c => $n) $b[] = btn($n, "zs:$t:$v:$c");
    $d = [];
    if (minutesOf($now) < 1190) $d[] = btn('Вечером, 20:00', "zs:$t:$v:eve");
    $d[] = btn('Завтра, 09:00', "zs:$t:$v:tom");
    return [$text . dueNote($due, $now) . "\n\n🕐 <b>Когда напомнить?</b>", kb([$b, $d, [btn('✏️ Указать время', "zt:$t:$v")], [btn('« Назад', "zb:$t:$v")]])];
}

function snoozeUntil(string $c, int $now): int {
    if ($c === 'eve') return max(at(dayKey($now), 1200), $now + 60);
    if ($c === 'tom') return at(addDays(dayKey($now), 1), 540);
    return intdiv($now, 60) * 60 + 60 * max(1, (int) $c);
}

/** «18:30», «18», «40 мин», «через 2 ч», «завтра 10:00», «пятница» → момент. */
function snoozeParse(string $t, int $now): int {
    $t = trim(mb_strtolower($t));
    if (preg_match('/^(?:в )?(\d{1,2})$/u', $t, $m)) $t = $m[1] . ':00';
    elseif (preg_match('/^\d{1,4} ?(м|мин|ч|час|д|дн|ден|нед|мес)\pL*( |$)/u', $t)) $t = "через $t";
    $w = parseWhen($t, $now);
    $at = $w['dt'] ? $w['at'] : at(dayKey($w['at']), 540);
    if ($at <= $now) throw new SpecError('Это время уже прошло');
    return $at;
}

function snoozeSet(string $t, string $v, int $until, int $now): array {
    if ($t === 'r') {
        $r = getReminder($v);
        [$patch] = materialize($r, ['snooze' => $until], $now);
        updateReminder($v, $patch);
    } else state(function ($s) use ($t, $v, $until) {
        $s['q'] = array_values(array_filter($s['q'] ?? [], fn($q) => !($q['t'] === $t && (string) $q['v'] === $v))); // новое время заменяет старое
        $s['q'][] = ['at' => $until, 't' => $t, 'v' => $v];
        if ($t === 'p') unset($s['pm'][$v]);
        return $s;
    });
    [$text, $k] = snoozeItem($t, $v, $now);
    return [$text . "\n\n⏰ Напомню " . humanWhen($until, $now), $k];
}

function snoozeButton(array $a, int $now): array {
    [$x, $t, $v] = $a;
    if ($x === 'zm') return snoozeMenu($t, $v, $now);
    if ($x === 'zb') { [$text, $k, $due] = snoozeItem($t, $v, $now); return [$text . ($due !== null && $now - $due > 300 ? dueNote($due, $now) : ''), $k]; }
    if ($x === 'zs') return snoozeSet($t, $v, snoozeUntil($a[3] ?? '15', $now), $now);
    flowSet(['k' => 'z', 'step' => 'z', 'd' => [], 'id' => null, 'at' => $now, 't' => $t, 'v' => $v]);
    return snoozeAsk();
}

function snoozeAsk(): array {
    return ["✏️ <b>Когда напомнить?</b>\n\nНапиши время: <code>18:30</code>, <code>40 мин</code>, <code>2 ч</code>, <code>завтра 10:00</code>, <code>пятница 19:00</code>", kb([[btn('« Назад', 'f:!')]])];
}
