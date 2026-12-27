<?php
// Бот событий Кёльна для группы: сбор афиши, отбор, оформление (PHP 7.4+, нужны curl, mbstring, dom, json).
declare(strict_types=1);

const MVP = 'https://www.mvp.de';
const STADT = 'https://www.stadt-koeln.de/externe-dienste/open-data/events-od.php?ndays=';
const SECTIONS = ['music', 'stage', 'expo', 'free'];
const WD = ['', 'пн', 'вт', 'ср', 'чт', 'пт', 'сб', 'вс'];
const MON = ['', 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
const MON_DE = ['', 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
// Экскурсии, курсы, абонементы, отменённое, детское и рутина библиотек
const SKIP_CAT = '/Tour|Führung|Seminar|Sportveranstaltung|Kinderfreundlich/u';
const SKIP_TITLE = '/abgesagt|verschoben|Dauerkarte|Geschenkticket|Gutschein|Tagesflex|Weekend Pass|Stadtführung|Führung für Schul|Familienführung|Brauhaustour|Kinder|Bilderbuch|Vorlese|LeseWelten|Bücherbab|Krabbel|Sprechstunde|Strickmams/iu';

// ---------- Сеть ----------

function fetchUrl(string $url, ?array $post = null): string {
    if (isset($GLOBALS['HTTP_MOCK'])) return $GLOBALS['HTTP_MOCK']($url, $post);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_ENCODING => '',
        CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 30,
        CURLOPT_USERAGENT => 'KoelnDigest/1.0 (persoenlicher Bot, 1x taeglich)',
    ]);
    if ($post !== null) curl_setopt_array($ch, [
        CURLOPT_POSTFIELDS => json_encode($post, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    ]);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $host = parse_url($url, PHP_URL_HOST); // сам URL не пишем в лог: в нём может быть токен
    if ($raw === false) throw new RuntimeException("$host: " . curl_error($ch));
    if ($code !== 200) throw new RuntimeException("$host: HTTP $code" . ($post !== null ? ' ' . mb_substr((string) $raw, 0, 200) : ''));
    return (string) $raw;
}

/** Вид события по-русски: [значок, подпись]. */
function kind(string $cat, string $title, string $sec): array {
    foreach ([
        ['/Klassik/u', '🎻', preg_match('/\boper\b/iu', $title . ' ' . $cat) ? 'опера' : 'классика'],
        ['/Metal/u', '🎸', 'рок, метал'], ['/Hip-Hop/u', '🎤', 'хип-хоп'], ['/Jazz/u', '🎷', 'джаз, блюз'],
        ['/Rock/u', '🎸', 'рок, поп'], ['/Electro/u', '🎧', 'электроника'], ['/Konzert/u', '🎵', 'концерт'],
        ['/Ballett/u', '🩰', 'балет, танец'], ['/Zirkus/u', '🎪', 'цирк'],
    ] as [$re, $ic, $n]) if (preg_match($re, $cat)) return [$ic, $n];
    if (preg_match('/salsa|bachata|latin/iu', $title)) return ['💃', 'танцы'];
    if (preg_match('/silvester/iu', $title) && $sec === 'music') return ['🥂', 'новогодняя вечеринка'];
    if ($sec === 'music' && preg_match('/concert|konzert|live/iu', $title)) return ['🎵', 'концерт'];
    if ($sec === 'music' && preg_match('/kölnarena|sitzung/iu', $title)) return ['🎭', 'карнавал'];
    if ($sec === 'music') return ['🪩', 'вечеринка'];
    if ($sec === 'expo') return ['🖼', 'выставка'];
    if ($sec === 'stage') return preg_match('/comedy|stand.?up|kabarett|satir/iu', $title) ? ['😂', 'комедия'] : ['🎭', 'театр, шоу'];
    if (preg_match('/Kulinarik/u', $cat)) return ['🍷', 'еда и вино'];
    if (preg_match('/markt/iu', $title)) return ['🛍', 'ярмарка'];
    return ['✨', $cat === 'stadt' ? 'городское событие' : 'событие'];
}

function pause(): void { if (!isset($GLOBALS['HTTP_MOCK'])) usleep(700000); }

// ---------- Источники ----------
// Событие: title, cat, place, day (Y-m-d), time, price, free, url, long (идёт дольше 2 недель)

function clean(string $s): string { return trim((string) preg_replace('/[\s\x{00a0}]+/u', ' ', $s)); }

function section(string $cat): string {
    if (preg_match('/Kunst|Ausstellung/u', $cat)) return 'expo';
    if (preg_match('/Konzert|Electro/u', $cat)) return 'music';
    if (preg_match('/Party|Disco/u', $cat) && !preg_match('/Theater/u', $cat)) return 'music';
    if (preg_match('/Theater|Ballett|Zirkus|Comedy|Lesung|Erlebnisshow/u', $cat)) return 'stage';
    return 'free';
}

/** Последняя дата вида «31. März 2027» в тексте. */
function lastDate(string $s): ?string {
    if (!preg_match_all('/(\d{1,2})\. (\p{L}+) (\d{4})/u', $s, $m, PREG_SET_ORDER)) return null;
    $max = null;
    foreach ($m as $x) {
        $mon = array_search($x[2], MON_DE, true);
        if ($mon) $max = max($max ?? '', sprintf('%04d-%02d-%02d', $x[3], $mon, $x[1]));
    }
    return $max;
}

/** Возвращает [события, самая ранняя дата на странице, число карточек]. */
function parseMvp(string $html, string $today, string $cities): array {
    $d = new DOMDocument();
    @$d->loadHTML('<?xml encoding="UTF-8">' . $html);
    $x = new DOMXPath($d);
    $cls = function (string $c): string { return "contains(concat(' ', normalize-space(@class), ' '), ' $c ')"; };
    $out = [];
    $min = null;
    $cards = $x->query('//div[' . $cls('abl-entry-wrapper') . ']');
    foreach ($cards as $c) {
        $q = function (string $p) use ($x, $c): string { return clean((string) $x->evaluate("string($p)", $c)); };
        $day = $q('.//*[' . $cls('date-hint-js') . ']/@data-start');
        $title = $q('.//h2//a');
        $href = $q('.//h2//a/@href');
        if ($day === '' || $title === '' || $href === '') continue;
        $min = min($min ?? $day, $day);
        $cat = $q('.//*[' . $cls('category') . ']//span');
        $loc = $q('.//*[' . $cls('location') . ']//span');
        $parts = array_map('trim', explode(',', $loc));
        $town = (string) array_pop($parts);
        if (preg_match(SKIP_CAT, $cat) || preg_match(SKIP_TITLE, $title) || !preg_match($cities, $town)) continue;
        $end = $q('.//*[' . $cls('date-hint-js') . ']/@data-end');
        $sec = section($cat);
        if ($sec !== 'expo' && $day < $today) continue; // ближайшая дата уже прошла, следующая неизвестна
        if (max($day, $end) < $today) continue;
        $dates = explode(' - ', $q('.//*[' . $cls('description') . ']'))[0];
        $last = strpos($dates, ' und ') !== false ? $day : max($end, lastDate($dates) ?? '');
        if ($sec === 'free' && preg_match('/party|silvester|bachata|salsa|tanz|in concert|kölnarena|sitzung/iu', $title)) $sec = 'music';
        elseif ($sec === 'free' && preg_match('/comedy|kabarett|show/iu', $title)) $sec = 'stage';
        $price = $q('.//*[' . $cls('abl-card-price-value') . ']');
        $start = max($day, $today);
        $out[] = [
            'title' => $title, 'sec' => $sec, 'place' => implode(', ', $parts), 'day' => $start, 'time' => '',
            'price' => $price === '' ? '' : 'от ' . str_replace(',00', '', $price), 'free' => false,
            'url' => strpos($href, 'http') === 0 ? $href : MVP . $href,
            'kind' => kind($cat, $title, $sec), 'town' => $town,
            'long' => $last > addDays($start, 14), 'until' => $sec === 'expo' ? $last : '',
        ];
    }
    return [$out, $min, $cards->length];
}

function fetchMvp(string $today, string $to, string $cities): array {
    $all = [];
    for ($from = 0; $from < 800; $from += 40) {
        if ($from) pause();
        [$ev, $min, $n] = parseMvp(fetchUrl(MVP . '/koeln/veranstaltungen/' . ($from ? "?from=$from" : '')), $today, $cities);
        if (!$from && !$n) throw new RuntimeException('mvp.de: на странице нет карточек, похоже, изменилась вёрстка');
        foreach ($ev as $e) if ($e['day'] <= $to) $all[] = $e;
        if ($n < 40 || $min > $to) break; // лента отсортирована по датам
    }
    return $all;
}

function parseStadt(string $json, string $today, string $to): array {
    $j = json_decode($json, true);
    if (!is_array($j) || !isset($j['items'])) throw new RuntimeException('stadt-koeln.de: неожиданный ответ');
    $out = [];
    foreach ($j['items'] as $i) {
        $title = clean(html_entity_decode((string) $i['title'], ENT_QUOTES, 'UTF-8'));
        $start = max((string) $i['beginndatum'], $today);
        if ($title === '' || $start > $to || (string) $i['endedatum'] < $today) continue;
        if (preg_match(SKIP_TITLE, $title . ' ' . mb_substr((string) $i['description'], 0, 60))) continue;
        $hours = trim(str_replace([' bis ', ' Uhr'], ['–', ''], clean((string) $i['uhrzeit'])));
        if (preg_match('/^jede/iu', $hours)) continue; // «каждое первое воскресенье»: точная дата неизвестна
        $hours = str_ireplace(['montags', 'dienstags', 'mittwochs', 'donnerstags', 'freitags', 'samstags', 'sonntags', 'täglich', ': '], ['пн', 'вт', 'ср', 'чт', 'пт', 'сб', 'вс', 'ежедневно', ' '], $hours);
        $multi = (string) $i['endedatum'] > $start || (string) $i['beginndatum'] < $today;
        $price = (string) $i['preis'];
        // «Eintritt in den Park ist frei. Führungen: 8 Euro» бесплатным не считаем
        $free = (bool) preg_match('/kostenlos|kostenfrei|frei\b/iu', $price) && !preg_match('/\d+ ?(Euro|€)/u', $price);
        $out[] = [
            'title' => $title, 'sec' => 'free', 'place' => clean((string) $i['veranstaltungsort']), 'day' => $start,
            'time' => $multi ? '' : $hours, 'until' => $multi ? (string) $i['endedatum'] : '', 'hours' => $multi ? $hours : '',
            'kind' => kind('stadt', $title, 'free'),
            'price' => $free ? 'бесплатно' : '', 'free' => $free,
            'url' => preg_replace('/^http:/', 'https:', (string) $i['link']),
            'long' => (string) $i['endedatum'] > addDays($start, 14),
        ];
    }
    return $out;
}

/** Время начала со страницы события; при любой ошибке просто остаёмся без него. */
function startTime(string $html, string $day): string {
    // точнее всего разметка schema.org: там отдельная дата на каждый показ
    if (preg_match('/"startDate"\s*:\s*"' . $day . 'T(\d{2}:\d{2})/', $html, $x) && $x[1] !== '00:00') return $x[1];
    [$y, $m, $d] = array_map('intval', explode('-', $day));
    $re = '/\b' . $d . '\. ' . MON_DE[$m] . ' ' . $y . ',? (\d{1,2}:\d{2}) Uhr/u';
    $txt = clean(html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8'));
    return preg_match($re, $txt, $x) ? $x[1] : '';
}

// ---------- Отбор ----------

function addDays(string $day, int $n): string { return (new DateTimeImmutable($day, new DateTimeZone('UTC')))->modify("+$n days")->format('Y-m-d'); }

/** Ключ для склейки дублей: начало названия без города, дат и знаков. */
function eventKey(array $e): string {
    $t = preg_split('/ [-–|] |: /u', mb_strtolower($e['title']))[0];
    $k = trim((string) preg_replace('/[^\p{L}]+/u', ' ', $t));
    return $k !== '' ? $k : mb_strtolower($e['title']);
}

function priceNum(array $e): float { return (float) preg_replace('/[^\d]+.*$/u', '', str_replace(['от ', '.'], '', $e['price'])); }

/** Подходит ли событие под настройки: раздел включён, город и цена в пределах. Событие без цены пропускаем. */
function allowed(array $e, array $cfg): bool {
    return empty($cfg['OFF'][$e['sec']]) && (empty($cfg['MAX_PRICE']) || priceNum($e) <= $cfg['MAX_PRICE'])
        && preg_match($cfg['CITIES'], $e['town'] ?? 'Köln');
}

/** Ближайшие пятница и воскресенье. */
function weekendDays(string $today): array {
    $d = (12 - (int) (new DateTimeImmutable($today))->format('N')) % 7;
    return [addDays($today, $d), addDays($today, $d + 2)];
}

/** Уже закончилось сегодня? Известно только для событий со временем. */
function isOver(array $e, string $today, int $nowMin): bool {
    if ($e['day'] !== $today || $e['long'] || !preg_match('/^(\d{1,2})(?:[:.](\d{2}))?(?:–(\d{1,2})(?:[:.](\d{2}))?)?$/u', $e['time'], $m)) return false;
    $h = isset($m[3]) ? (int) $m[3] * 60 + (int) ($m[4] ?? 0) : (int) $m[1] * 60 + (int) ($m[2] ?? 0);
    return $h <= $nowMin;
}

/** Сначала то, что ещё не показывали, разовое и ближайшее; сначала по одному на день и 1 на площадку, пока есть выбор. */
function pick(array $events, int $limit, array $shown, string $today): array {
    $uniq = [];
    foreach ($events as $e) {
        $k = eventKey($e);
        if (!isset($uniq[$k])) $uniq[$k] = $e + ['key' => $k];
    }
    $score = function (array $e) use ($shown, $today): int {
        $age = (int) ((strtotime($e['day']) - strtotime($today)) / 86400);
        return ($shown[$e['key']]['n'] ?? 0) * 100 + ($e['long'] ? 40 : 0) + $age
            + (priceNum($e) > 120 ? 20 : 0);
    };
    $list = array_values($uniq);
    $order = array_keys($list);
    usort($order, function ($a, $b) use ($list, $score) { return [$score($list[$a]), $a] <=> [$score($list[$b]), $b]; });
    $res = [];
    foreach ([[1, 1], [2, 1], [3, 1], [99, 99]] as [$perDay, $perPlace]) {
        foreach ($order as $i) {
            if (count($res) >= $limit) break 2;
            if (isset($res[$i])) continue;
            $e = $list[$i];
            $d = $p = 0;
            foreach ($res as $r) {
                if ($r['day'] === $e['day']) $d++;
                if ($e['place'] !== '' && $r['place'] === $e['place']) $p++;
            }
            if ($d < $perDay && $p < $perPlace) $res[$i] = $e;
        }
    }
    $res = array_values($res);
    usort($res, function ($a, $b) { return [$a['day'], $a['time']] <=> [$b['day'], $b['time']]; });
    return $res;
}

// ---------- Сообщение ----------

function esc(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

function cut(string $s, int $n): string { return mb_strlen($s) > $n ? rtrim(mb_substr($s, 0, $n - 1)) . '…' : $s; }

function dayLabel(string $day, string $today): string {
    if ($day === $today) return 'сегодня';
    if ($day === addDays($today, 1)) return 'завтра';
    $d = new DateTimeImmutable($day);
    return WD[(int) $d->format('N')] . ' ' . $d->format('d.m');
}

function shortTitle(array $e, int $n = 75): string {
    return cut((string) preg_replace('/( [-–] (Köln|KÖLN|\d{1,2}\.\d{1,2}\.\d{4}))+$/u', '', $e['title']), $n);
}

function whenText(array $e, string $today): string {
    if (($e['until'] ?? '') !== '') return 'до ' . (new DateTimeImmutable($e['until']))->format('d.m') . (($e['hours'] ?? '') !== '' ? ', ' . cut($e['hours'], 40) : '');
    return dayLabel($e['day'], $today) . ($e['time'] !== '' ? ', ' . $e['time'] : '');
}

function details(array $e, string $today): string {
    return implode(' · ', array_map('esc', array_filter([$e['kind'][1], whenText($e, $today), cut($e['place'], 40), $e['price']])));
}

function eventBlock(int $n, array $e, string $today): string {
    $go = count(array_filter($e['who'] ?? [], function ($w) { return $w[1] === 'g'; }));
    return "<b>$n.</b> {$e['kind'][0]} <b>" . esc(shortTitle($e)) . "</b>\n" . details($e, $today)
        . "\n<a href=\"" . esc($e['url']) . '">Подробнее' . ($e['free'] || $e['price'] === '' ? '' : ' и билеты') . '</a>'
        . ($go ? " · ✅ идут: $go" : '');
}

function dateText(string $day): string { $d = new DateTimeImmutable($day); return $d->format('j') . ' ' . MON[(int) $d->format('n')]; }

/** Одно сообщение дайджеста. Первым идёт выбор дня, его картинку Telegram берёт со страницы события. */
function render(array $events, bool $weekend, ?array $place, array $problems, string $today): string {
    $b = [$weekend
        ? '<b>🔥 Куда пойти на выходных, ' . dateText(weekendDays($today)[0]) . ' – ' . dateText(weekendDays($today)[1]) . '</b>'
        : '<b>Кёльн на ближайшие дни</b>'];
    foreach (array_values($events) as $i => $e) $b[] = ($i === 0 ? "⭐️ <b>Выбор дня</b>\n" : '') . eventBlock($i + 1, $e, $today);
    if ($place) $b[] = '📍 <b>Просто погулять: ' . esc($place[0]) . "</b>\n" . esc($place[1])
        . "\n<a href=\"https://www.google.com/maps/search/?api=1&amp;query=" . rawurlencode($place[2]) . '">На карте</a>';
    if ($problems) $b[] = '⚠️ Не ответил источник: ' . esc(implode(', ', $problems)) . '. Подборка неполная.';
    $b[] = '👇 Хочешь пойти? Нажми номер, соберём компанию.';
    return implode("\n\n", $b);
}

/** Закреплённая афиша: сверху то, куда уже собираются, потом по дням, в конце то, что идёт долго. */
function renderBoard(array $events, ?array $place, string $today): string {
    $b = ['<b>📌 Куда сходить в Кёльне</b>'];
    $prev = '';
    foreach (array_values($events) as $i => $e) {
        $h = $e['grp'] === 0 ? '🙌 Уже собираемся' : ($e['until'] !== '' ? '🗓 Идёт сейчас' : [$today => 'Сегодня', addDays($today, 1) => 'Завтра'][$e['day']] ?? 'Ближайшие дни');
        $b[] = ($h !== $prev ? "<b>— $h —</b>\n\n" : '') . eventBlock($i + 1, $e, $today);
        $prev = $h;
    }
    if (!$events) $b[] = 'Скоро появятся новые события.';
    if ($place) $b[] = '📍 <b>Просто погулять: ' . esc($place[0]) . "</b>\n" . esc($place[1])
        . "\n<a href=\"https://www.google.com/maps/search/?api=1&amp;query=" . rawurlencode($place[2]) . '">На карте</a>';
    $b[] = '👇 Хочешь пойти? Нажми номер, соберём компанию.';
    return implode("\n\n", $b);
}

/** Собирает подборку. Возвращает [события, место, сбои, тексты ошибок, показанные ключи]. */
function build(array $cfg, array $st, DateTimeImmutable $now, bool $weekend): array {
    $today = $now->format('Y-m-d');
    [$from, $to] = $weekend ? weekendDays($today) : [$today, addDays($today, $cfg['DAYS'] - 1)];
    $nowMin = (int) $now->format('G') * 60 + (int) $now->format('i');
    $events = $problems = $errors = [];
    foreach (['stadt-koeln.de', 'mvp.de'] as $src) {
        try {
            $events = array_merge($events, $src === 'mvp.de'
                ? fetchMvp($today, $to, $cfg['CITIES'])
                : parseStadt(fetchUrl(STADT . $cfg['DAYS']), $today, $to));
        } catch (Throwable $e) { $problems[] = $src; $errors[] = $e->getMessage(); }
    }
    $events = array_filter($events, function ($e) use ($today, $nowMin, $from, $cfg) {
        return allowed($e, $cfg) && !isOver($e, $today, $nowMin) && ($e['day'] >= $from || $e['until'] >= $from);
    });
    if (!$events) throw new RuntimeException('Нет подходящих событий. ' . implode('; ', $errors));

    $limits = $cfg[$weekend ? 'WEEKEND_LIMITS' : 'LIMITS'];
    $shown = $st['shown'] ?? [];
    $list = [];
    foreach (SECTIONS as $k) {
        foreach (pick(array_filter($events, function ($e) use ($k) { return $e['sec'] === $k; }), $limits[$k] ?? 0, $shown, $today) as $e) {
            $shown[$e['key']] = ['n' => ($shown[$e['key']]['n'] ?? 0) + 1, 'd' => $today];
            if ($e['time'] === '' && $e['until'] === '' && strpos($e['url'], MVP) === 0) {
                pause();
                try { $e['time'] = startTime(fetchUrl($e['url']), $e['day']); } catch (Throwable $x) { /* без времени */ }
            }
            if (strlen($e['time']) === 4 && $e['time'][1] === ':') $e['time'] = '0' . $e['time'];
            if (!isOver($e, $today, $nowMin)) $list[] = $e;
        }
    }
    usort($list, function ($a, $b) { return [$a['until'] !== '', $a['day'], $a['time']] <=> [$b['until'] !== '', $b['day'], $b['time']]; });
    // Выбор дня: разделы чередуются, чтобы сверху не был всегда концерт
    $order = [['music', 'stage', 'free'], ['stage', 'music', 'free'], ['free', 'music', 'stage']][(int) $now->format('z') % 3];
    foreach ($order as $k) foreach ($list as $i => $e) if ($e['sec'] === $k && $e['until'] === '') {
        array_splice($list, $i, 1);
        array_unshift($list, $e);
        break 2;
    }
    $old = $now->modify('-30 days')->format('Y-m-d'); // через месяц событие можно предложить снова
    $shown = array_filter($shown, function ($s) use ($old) { return $s['d'] >= $old; });
    $places = require __DIR__ . '/places.php';
    return [$list, $places[(int) ($st['place'] ?? 0) % count($places)], $problems, $errors, $shown];
}
