<?php
// Графики: рисуем PNG средствами GD и отправляем картинкой.
declare(strict_types=1);

const INK = '1f2933';
const MUTE = '7b8794';
const GRID = 'e4e7eb';
const GREEN = '2f9e6e';
const RED = 'e0574f';
const BLUE = '3b7dd8';
const AMBER = 'f0b429';
const MON = ['янв', 'фев', 'мар', 'апр', 'май', 'июн', 'июл', 'авг', 'сен', 'окт', 'ноя', 'дек'];

function canvas(int $w, int $h) {
    $im = imagecreatetruecolor($w, $h);
    imagefilledrectangle($im, 0, 0, $w, $h, col($im, 'ffffff'));
    imageantialias($im, true);
    return $im;
}
function col($im, string $hex): int { return imagecolorallocate($im, (int) hexdec(substr($hex, 0, 2)), (int) hexdec(substr($hex, 2, 2)), (int) hexdec(substr($hex, 4, 2))); }
function mix(string $a, string $b, float $k): string {
    $o = '';
    for ($i = 0; $i < 6; $i += 2) $o .= sprintf('%02x', (int) round(hexdec(substr($a, $i, 2)) * (1 - $k) + hexdec(substr($b, $i, 2)) * $k));
    return $o;
}
function font(bool $b): string { return __DIR__ . '/fonts/' . ($b ? 'Bold' : 'Sans') . '.ttf'; }
function textW(string $t, int $size, bool $b = false): int { $r = imagettfbbox($size, 0, font($b), $t); return $r[2] - $r[0]; }
/** Эмодзи в шрифте нет, поэтому убираем их; длинное обрезаем. */
function cleanText(string $t, int $size, int $max, bool $b = false): string {
    $t = trim(preg_replace('/[^\x{20}-\x{24F}\x{400}-\x{4FF}\x{2010}-\x{2026}×≥∞→]/u', '', $t)) ?: 'Без названия';
    if (textW($t, $size, $b) <= $max) return $t;
    while (mb_strlen($t) > 1 && textW($t . '…', $size, $b) > $max) $t = mb_substr($t, 0, -1);
    return rtrim($t) . '…';
}
/** $al: 0 — слева, 1 — по центру, 2 — справа */
function put_text($im, int $x, int $y, string $t, int $size, string $c = INK, bool $b = false, int $al = 0): void {
    if ($al) $x -= (int) (textW($t, $size, $b) / ($al === 1 ? 2 : 1));
    imagettftext($im, $size, 0, $x, $y, col($im, $c), font($b), $t);
}
function box($im, int $x, int $y, int $w, int $h, string $c, int $r = 5): void {
    if ($w < 1 || $h < 1) return;
    $r = min($r, intdiv($w, 2), intdiv($h, 2));
    $k = col($im, $c);
    imagefilledrectangle($im, $x + $r, $y, $x + $w - 1 - $r, $y + $h - 1, $k);
    imagefilledrectangle($im, $x, $y + $r, $x + $w - 1, $y + $h - 1 - $r, $k);
    if ($r > 0) foreach ([[$x + $r, $y + $r], [$x + $w - 1 - $r, $y + $r], [$x + $r, $y + $h - 1 - $r], [$x + $w - 1 - $r, $y + $h - 1 - $r]] as [$a, $b]) imagefilledellipse($im, $a, $b, 2 * $r - 1, 2 * $r - 1, $k);
}
function png($im): string { ob_start(); imagepng($im); $s = ob_get_clean(); if (PHP_VERSION_ID < 80000) imagedestroy($im); return $s; }
function head($im, string $title, string $sub): void {
    put_text($im, 40, 62, cleanText($title, 26, 920, true), 26, INK, true);
    put_text($im, 40, 98, cleanText($sub, 16, 920), 16, MUTE);
}

/** Сетка «неделя за неделей». $day($d) → цвет или null, если день не показываем. */
function heat($im, int $x, int $y, string $from, string $to, callable $day): int {
    $from = addDays($from, -wdOf($from));
    $weeks = intdiv(diffDays($from, $to), 7) + 1;
    $st = min(46, intdiv(870, max(1, $weeks)));
    $sz = $st - 5;
    foreach ([0, 2, 4, 6] as $i) put_text($im, $x, $y + 22 + $i * $st + intdiv($sz, 2) + 6, WD[$i], 13, MUTE);
    $lm = '';
    $lx = 0;
    for ($w = 0; $w < $weeks; $w++) {
        $d0 = addDays($from, $w * 7);
        $m = substr($d0, 5, 2);
        $px = $x + 44 + $w * $st;
        if ($m !== $lm && ($px - $lx > 44 || !$lx)) { put_text($im, $px, $y + 10, MON[(int) $m - 1], 13, MUTE); $lx = $px; }
        $lm = $m;
        for ($i = 0; $i < 7; $i++) {
            $d = addDays($d0, $i);
            $c = $d > $to ? null : $day($d);
            if ($c !== null) box($im, $px, $y + 22 + $i * $st, $sz, $sz, $c, 6);
        }
    }
    return $y + 22 + 7 * $st;
}

function legend($im, int $y, array $items): void {
    $x = 40;
    foreach ($items as [$c, $t]) {
        box($im, $x, $y - 15, 18, 18, $c, 4);
        put_text($im, $x + 26, $y, $t, 14, MUTE);
        $x += 56 + textW($t, 14);
    }
}

function heatFrom(string $start, string $today): string { return max(min($start, addDays($today, -83)), addDays($today, -181)); }

function chartCounter(string $id, int $now): array {
    $c = item('counters', $id);
    $today = dayKey($now);
    $sl = slips($c, $today);
    $s = counterStats($c, $sl, $today);
    $set = array_flip($sl);
    $start = $c['start'] ?? $today;
    $from = heatFrom($start, $today);
    $runs = array_slice($s['runs'], -12);
    $im = canvas(1000, 830);
    head($im, $c['name'], 'Стрик ' . daysN($s['streak']) . ' · рекорд ' . $s['record'] . ' · чистых дней ' . $s['pct'] . '%');
    $y = heat($im, 40, 130, $from, $today, fn($d) => isset($set[$d]) ? RED : ($d < $start ? 'f0f2f5' : ($d === $today ? mix(GREEN, 'ffffff', .45) : GREEN)));
    legend($im, $y + 30, [[GREEN, 'чистый день'], [RED, 'срыв'], [mix(GREEN, 'ffffff', .45), 'сегодня'], ['f0f2f5', 'до начала счёта']]);
    $top = $y + 120;
    put_text($im, 40, $top - 30, 'Длина стриков, дней', 17, INK, true);
    $base = 760;
    $max = max(1, max($runs), $c['goal'] ?? 0);
    $n = count($runs);
    $bw = min(110, intdiv(900, $n) - 14);
    $hh = $base - $top - 24;
    foreach ($runs as $i => $v) {
        $h = max(4, (int) ($hh * $v / $max));
        $x = 50 + $i * ($bw + 14);
        box($im, $x, $base - $h, $bw, $h, $i === $n - 1 ? GREEN : 'b8c4ce', 8);
        put_text($im, $x + intdiv($bw, 2), $base - $h - 8, (string) $v, 15, INK, true, 1);
        put_text($im, $x + intdiv($bw, 2), $base + 26, $i === $n - 1 ? 'сейчас' : dm($sl[count($sl) - $n + 1 + $i]), 13, MUTE, false, 1);
    }
    if ($c['goal']) { $gy = $base - (int) ($hh * $c['goal'] / $max); imagesetthickness($im, 2); imageline($im, 40, $gy, 960, $gy, col($im, AMBER)); put_text($im, 960, $gy - 8, 'цель ' . $c['goal'], 14, 'b7791f', true, 2); }
    return ['png' => png($im), 'cap' => '🗓 ' . $c['name']];
}

function chartCounters(int $now): array {
    $today = dayKey($now);
    $rows = [];
    foreach (cache()['counters'] as $c) if ($c['on']) $rows[] = ['n' => $c['name'], 's' => counterStats($c, slips($c, $today), $today), 'g' => $c['goal']];
    if (!$rows) throw new SpecError('Активных счётчиков нет');
    usort($rows, fn($a, $b) => $b['s']['streak'] <=> $a['s']['streak']);
    $im = canvas(1000, 170 + 82 * count($rows));
    head($im, 'Счётчики', 'Полная полоса — рекорд или цель, зелёным — текущий стрик');
    foreach ($rows as $i => $r) {
        $y = 140 + $i * 82;
        $max = max(1, $r['s']['record'], $r['g'] ?? 0, $r['s']['streak']);
        put_text($im, 40, $y + 18, cleanText($r['n'], 17, 600), 17);
        put_text($im, 960, $y + 18, daysN($r['s']['streak']) . ($max > $r['s']['streak'] ? ' из ' . $max : ''), 16, INK, true, 2);
        box($im, 40, $y + 30, 920, 22, GRID, 11);
        box($im, 40, $y + 30, max(22, (int) (920 * $r['s']['streak'] / $max)), 22, GREEN, 11);
    }
    return ['png' => png($im), 'cap' => '🗓 Счётчики'];
}

function chartPill(string $id, int $now): array {
    $p = item('pills', $id);
    $today = dayKey($now);
    $s = pillStats($p, $now);
    $from = heatFrom($p['start'] ?? $today, $today);
    $to = addDays($today, 28);
    $soft = mix(BLUE, 'ffffff', .78);
    $im = canvas(1000, 560);
    head($im, $p['name'], ($s['due'] ? 'Принято ' . $s['ok'] . ' из ' . $s['due'] . ' (' . round(100 * $s['ok'] / $s['due']) . '%)' : 'Отметок пока нет') . ' · ' . preg_replace('/^\S+ /u', '', phaseText($p, $now)));
    $y = heat($im, 40, 130, $from, $to, function ($d) use ($p, $s, $today, $soft) {
        $v = $s['days'][$d] ?? null;
        if ($v !== null && $d <= $today) return $v >= 1 ? GREEN : ($v > 0 ? AMBER : RED);
        if ($p['start'] && $d < $p['start']) return 'f0f2f5';
        if (phase($p, $d)['k'] === 'off') return 'd9d2e9';
        return $p['on'] && $d >= $today && slots($p, $d) ? $soft : 'f0f2f5';
    });
    legend($im, $y + 34, [[GREEN, 'принято'], [AMBER, 'частично'], [RED, 'пропуск'], ['d9d2e9', 'перерыв'], [$soft, 'впереди']]);
    return ['png' => png($im), 'cap' => '💊 ' . $p['name']];
}

function chartHabit(string $id, int $now): array {
    $h = item('habits', $id);
    $ts = array_values(array_filter(tasksOf($id), fn($t) => $t['at']));
    if (!$ts) throw new SpecError('Пока нет задач с датами');
    $s = habitStats(tasksOf($id), $now);
    $n = count($ts);
    $d0 = dayKey($ts[0]['at']);
    $d1 = max(dayKey(end($ts)['at']), dayKey($now));
    $span = max(1, diffDays($d0, $d1) + 1);
    $per = 25;
    $rows = (int) ceil(min($n, 150) / $per);
    $im = canvas(1000, 690 + $rows * 36);
    head($im, $h['name'], "Сделано {$s['done']} из {$s['all']}" . ($s['due'] ? " · по плану на сегодня {$s['due']}" : '') . " · лучшая серия {$s['best']}");
    [$x0, $x1, $y0, $y1] = [90, 950, 150, 500];
    $X = fn($i) => (int) ($x0 + ($x1 - $x0) * $i / $span);
    $Y = fn($v) => (int) ($y1 - ($y1 - $y0) * $v / $n);
    $step = max(1, (int) ceil($n / 5));
    imagesetthickness($im, 1);
    for ($v = 0; $v <= $n; $v += $step) { imageline($im, $x0, $Y($v), $x1, $Y($v), col($im, GRID)); put_text($im, $x0 - 12, $Y($v) + 6, (string) $v, 14, MUTE, false, 2); }
    $lab = max(1, (int) ceil($span / 7));
    for ($i = 0; $i <= $span; $i += $lab) put_text($im, $X($i), $y1 + 28, dm(addDays($d0, $i)), 13, MUTE, false, 1);
    $plan = $fact = [[0, 0]];
    $a = $b = 0;
    $today = diffDays($d0, dayKey($now));
    for ($i = 0; $i < $span; $i++) {
        $d = addDays($d0, $i);
        foreach ($ts as $t) if (dayKey($t['at']) === $d) { $a++; if (in_array($t['st'], DONE, true)) $b++; }
        $plan[] = [$i + 1, $a];
        if ($i <= $today) $fact[] = [$i + 1, $b];
    }
    if ($today >= 0 && $today < $span) { imagesetthickness($im, 2); imageline($im, $X($today + 1), $y0 - 10, $X($today + 1), $y1, col($im, 'cbd2d9')); put_text($im, $X($today + 1), $y0 - 18, 'сегодня', 13, MUTE, false, 1); }
    foreach ([[$plan, 'b8c4ce', 3], [$fact, GREEN, 6]] as [$pts, $c, $w]) {
        for ($i = 1; $i < count($pts); $i++) thick($im, $X($pts[$i - 1][0]), $Y($pts[$i - 1][1]), $X($pts[$i][0]), $Y($pts[$i][1]), $c, $w);
    }
    $e = end($fact);
    imagefilledellipse($im, $X($e[0]), $Y($e[1]), 16, 16, col($im, GREEN));
    legend($im, $y1 + 70, [[GREEN, 'сделано'], ['b8c4ce', 'план']]);
    put_text($im, 40, $y1 + 118, 'Повторения' . ($n > 150 ? ' (последние 150)' : ''), 17, INK, true);
    foreach (array_slice($ts, -150) as $i => $t) {
        $ok = in_array($t['st'], DONE, true);
        box($im, 40 + ($i % $per) * 37, $y1 + 136 + intdiv($i, $per) * 36, 31, 30, $ok ? GREEN : ($t['st'] === 'Undone' || (isOpen($t) && $t['at'] + 7200 <= $now) ? RED : GRID), 6);
    }
    return ['png' => png($im), 'cap' => '🔁 ' . $h['name']];
}

function thick($im, int $x1, int $y1, int $x2, int $y2, string $c, int $w): void {
    $k = col($im, $c);
    $len = max(1, hypot($x2 - $x1, $y2 - $y1));
    $dx = ($y2 - $y1) / $len * $w / 2;
    $dy = ($x2 - $x1) / $len * $w / 2;
    $pts = [(int) round($x1 - $dx), (int) round($y1 + $dy), (int) round($x2 - $dx), (int) round($y2 + $dy), (int) round($x2 + $dx), (int) round($y2 - $dy), (int) round($x1 + $dx), (int) round($y1 - $dy)];
    PHP_VERSION_ID >= 80000 ? imagefilledpolygon($im, $pts, $k) : imagefilledpolygon($im, $pts, 4, $k);
    imagefilledellipse($im, $x2, $y2, $w, $w, $k);
}

function chartBars(string $title, array $rows): array {
    $rows = array_values($rows);
    if (!$rows) throw new SpecError('Данных пока нет. Они появятся после первых отметок');
    $groups = count(array_unique(array_column($rows, 'k')));
    $im = canvas(1000, 150 + 70 * count($rows) + 56 * $groups);
    head($im, $title, 'Доля выполненного от запланированного');
    $y = 130;
    $g = '';
    foreach ($rows as $r) {
        if ($r['k'] !== $g) { $g = $r['k']; put_text($im, 40, $y + 30, $g, 18, INK, true); $y += 56; }
        $c = $r['p'] >= .8 ? GREEN : ($r['p'] >= .5 ? AMBER : RED);
        put_text($im, 40, $y + 14, cleanText($r['n'], 16, 640), 16);
        put_text($im, 960, $y + 14, round(100 * $r['p']) . '%  ' . $r['t'], 15, INK, true, 2);
        box($im, 40, $y + 24, 920, 20, GRID, 10);
        if ($r['p'] > 0) box($im, 40, $y + 24, max(20, (int) (920 * $r['p'])), 20, $c, 10);
        $y += 70;
    }
    return ['png' => png($im), 'cap' => '📊 ' . $title];
}

function sendChart(int $chat, array $c): void {
    $p = ['chat_id' => $chat, 'caption' => $c['cap'], 'reply_markup' => json_encode(kb([[btn('✖️ Закрыть', 'm:close')]]), JSON_UNESCAPED_UNICODE)];
    if (isset($GLOBALS['HTTP_MOCK'])) { $GLOBALS['HTTP_MOCK']('POST', 'https://api.telegram.org/bot/sendPhoto', $p + ['size' => strlen($c['png'])]); return; }
    $f = tempnam(sys_get_temp_dir(), 'chart');
    file_put_contents($f, $c['png']);
    $ch = curl_init('https://api.telegram.org/bot' . cfg()['BOT_TOKEN'] . '/sendPhoto');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_POSTFIELDS => $p + ['photo' => new CURLFile($f, 'image/png', 'chart.png')]]);
    $r = json_decode((string) curl_exec($ch), true);
    $e = curl_error($ch);
    unlink($f);
    if (empty($r['ok'])) throw new RuntimeException('Telegram sendPhoto: ' . ($r['description'] ?? $e));
}
