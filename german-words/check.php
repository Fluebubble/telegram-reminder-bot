<?php
// Проверка ответов, написанных текстом.
declare(strict_types=1);

function lev(string $a, string $b): int { // levenshtein() считает байты, а нужны буквы
    $a = preg_split('//u', $a, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $b = preg_split('//u', $b, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $p = range(0, count($b));
    foreach ($a as $i => $x) {
        $c = [$i + 1];
        foreach ($b as $j => $y) $c[] = min($p[$j + 1] + 1, $c[$j] + 1, $p[$j] + ($x === $y ? 0 : 1));
        $p = $c;
    }
    return $p[count($b)];
}

function typoOk(string $a, string $b): bool {
    $n = mb_strlen($b);
    return $n >= 5 && lev($a, $b) <= ($n >= 10 ? 2 : 1);
}

/** «Ämter» = «aemter»: с телефона без умлаутов тоже можно. */
function foldDe(string $s): string {
    return strtr(mb_strtolower(clean((string) preg_replace('/\(.*?\)|[·|.!?,;:"„“»«]/u', '', $s))), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
}
function foldRu(string $s): string {
    return clean((string) preg_replace('/\(.*?\)|[.!?"«»]/u', '', strtr(meanings(str_replace([',', ';', '/'], ' ', $s))[0] ?? '', ['ё' => 'е'])));
}

/** Ответ по-немецки: ok — верно, near — то самое слово, но с ошибкой (ИИ спрашивать незачем), note — пояснение. */
function checkDe(string $in, array $w, array $items): array {
    $art = function (string $s): array { return preg_match('/^(der|die|das) (.+)$/u', $s, $m) ? [$m[1], $m[2]] : ['', $s]; };
    $sich = function (string $s): string { return clean((string) preg_replace('/(^| )sich( |$)/u', ' ', $s)); };
    $i = foldDe($in);
    [$ia, $ib] = $art($sich($i));
    foreach (explode('/', $w['w']) as $one) {
        $t = foldDe($one);
        [$ta, $tb] = $art($sich($t));
        $same = $ib === $tb;
        if (!$same) {
            if (!typoOk($ib, $tb)) continue;
            foreach ($items as $o) if ($art($sich(foldDe($o['w'])))[1] === $ib) continue 2; // это другое слово из базы: legen ≠ liegen
        }
        if ($ta !== $ia) return ['ok' => false, 'near' => true, 'note' => $ia === '' ? "Слово верное, но нужен артикль: <b>$ta</b>" : "Слово верное, но артикль <b>$ta</b>, а не $ia"];
        $note = $same ? '' : 'Есть опечатка, посмотри, как пишется.';
        if ($same && strpos($t, 'sich ') !== false && strpos(" $i ", ' sich ') === false) $note = 'Не забывай sich.';
        if ($same && $ta !== '' && preg_match('/(^| )\p{Ll}\S*$/u', clean($in))) $note = 'Существительные пишутся с большой буквы.';
        return ['ok' => true, 'near' => true, 'note' => $note];
    }
    return ['ok' => false, 'near' => false, 'note' => ''];
}

function checkRu(string $in, array $w): array {
    $ok = array_map('foldRu', array_merge(meanings($w['full']), meanings($w['tr'])));
    foreach (meanings($in) as $m) {
        $m = foldRu($m);
        if ($m === '') continue;
        if (in_array($m, $ok, true)) return ['ok' => true, 'near' => true, 'note' => ''];
        foreach ($ok as $t) if (typoOk($m, $t)) return ['ok' => true, 'near' => true, 'note' => 'Засчитано с опечаткой.'];
    }
    return ['ok' => false, 'near' => false, 'note' => ''];
}

/** Одинаковы ли предложения без учёта знаков, регистра и записи умлаутов. */
function sameSentence(string $a, string $b): bool {
    $f = function (string $s): string { return clean((string) preg_replace('/[^\p{L}\p{N} ]/u', '', foldDe($s))); };
    return $f($a) === $f($b);
}

/** Уровень слова 1–5: от выбора из вариантов до своих предложений. 6 — выучено. */
function wordLevel(array $w): int {
    if ($w['done']) return 6;
    $d = $w['d']['int'] ?? 0;
    $r = $w['r']['int'] ?? 0;
    if ($w['r']['date'] !== null || $d >= OPEN_RU) return $r >= 14 ? 5 : ($r >= 3 ? 4 : 3);
    return $d >= 3 ? 2 : 1;
}
const LEVELS = ['', 'узнаю среди вариантов', 'пишу перевод', 'узнаю немецкое слово', 'пишу по-немецки', 'использую в предложениях', 'выучено'];
function bar(int $n, int $of): string { return str_repeat('▰', min($n, $of)) . str_repeat('▱', max(0, $of - $n)); }
