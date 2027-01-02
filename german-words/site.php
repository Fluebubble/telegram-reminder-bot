<?php
// Подробности слова с сайта verbformen: уровень, формы, значения, предлоги, примеры.
declare(strict_types=1);

const SITE = 'https://ru.verbformen.net/?w=';

/** Страница сайта. null — такой страницы нет. */
function siteHtml(string $url): ?string {
    if (isset($GLOBALS['HTTP_MOCK'])) {
        [$code, $r] = $GLOBALS['HTTP_MOCK']('HTML', $url, null);
        $raw = $r['html'] ?? '';
    } else {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 4, CURLOPT_ENCODING => '',
            CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 20,
            CURLOPT_USERAGENT => 'GermanWordsBot/2.0 (persoenlicher Lernbot, max. 1 Seite pro Minute)',
        ]);
        $raw = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    }
    if ($code === 404) return null;
    if ($code !== 200) throw new RuntimeException("verbformen: $code", $code);
    return $raw;
}

/** Как искать слово на сайте: «sich er·holen (von)» → erholen, «der Aufzug» → Aufzug. null для фраз. */
function siteWord(string $w): ?string {
    $w = clean((string) preg_replace('/\(.*?\)|[·|]/u', '', $w));
    $w = clean((string) preg_replace('/^(der|die|das|sich) /u', '', explode(',', explode('/', $w)[0])[0]));
    return $w === '' || strpos($w, ' ') !== false ? null : $w;
}

function parseSite(string $html, string $word): ?array {
    $d = new DOMDocument();
    if ($html === '' || !@$d->loadHTML('<?xml encoding="UTF-8">' . $html)) return null;
    $x = new DOMXPath($d);
    $cls = function (string $c): string { return "contains(concat(' ', normalize-space(@class), ' '), ' $c ')"; };
    $txt = function ($n): string { return $n ? clean((string) preg_replace('/[⁰¹²³⁴-⁹]/u', '', $n->textContent)) : ''; };
    $tidy = function (string $s): string { return clean((string) preg_replace('/\s+([.,!?;:])/u', '$1', $s)); };
    $sec = function (string $h) use ($x, $txt) {
        foreach ($x->query('//section[.//h2]') as $s) if (strpos($txt($x->query('.//h2', $s)->item(0)), $h) === 0) return $s;
        return null;
    };
    $o = ['level' => '', 'ru' => [], 'defs' => [], 'prep' => [], 'forms' => [], 'ex' => []];
    $seen = [];
    foreach ($x->query('//dd[@lang="ru"]') as $dd) {
        $t = '';
        foreach ($dd->childNodes as $n) if (!($n instanceof DOMElement && strpos(' ' . $n->getAttribute('class') . ' ', ' vLng ') !== false)) $t .= $n->textContent;
        foreach (preg_split('/\s*[,;]\s*/u', clean($t)) ?: [] as $m) {
            $k = meanings($m)[0] ?? '';
            if ($k !== '' && !isset($seen[$k])) { $seen[$k] = 1; $o['ru'][] = $m; }
        }
    }
    $split = function ($li) use ($tidy): string { // немецкая часть и перевод после <br>
        $a = $b = '';
        $after = false;
        foreach ($li->childNodes as $n) {
            if ($n->nodeName === 'br') { $after = true; continue; }
            if ($after) $b .= $n->textContent; else $a .= $n->textContent;
        }
        return $tidy($a) . ($tidy($b) !== '' ? ' — ' . $tidy($b) : '');
    };
    if ($o['ru'] || $sec('Значения')) {
        $o['level'] = $txt($x->query('//*[' . $cls('bZrt') . ']')->item(0));
        if ($s = $sec('Значения')) foreach ($x->query('.//li', $s) as $li) if (count($o['defs']) < 4) $o['defs'][] = $tidy($txt($li));
        if ($s = $sec('Предлоги')) foreach ($x->query('.//li', $s) as $li) if (count($o['prep']) < 4) $o['prep'][] = $tidy($txt($li));
        if ($s = $sec('Примеры')) foreach ($x->query('.//li', $s) as $li) if (count($o['ex']) < 5 && $split($li) !== '') $o['ex'][] = $split($li);
        foreach ($x->query('//div[' . $cls('vTbl') . ']') as $t) {
            $h = $txt($x->query('.//h2|.//h3', $t)->item(0));
            if (isset($o['forms'][$h]) || !in_array($h, ['Презенс', 'Претеритум', 'Перфект', 'Императив', 'Конъюнктив II', 'Единственное число', 'Множественное число'], true)) continue;
            $rows = [];
            foreach ($x->query('.//tr', $t) as $tr) {
                $c = [];
                foreach ($x->query('./td|./th', $tr) as $td) if ($txt($td) !== '') $c[] = $txt($td);
                if ($c) $rows[] = implode(' ', $c);
            }
            if ($rows) $o['forms'][$h] = $rows;
        }
    } else { // список: для наречий, союзов и частиц отдельной страницы нет
        foreach ($x->query('//*[' . $cls('bTrf') . ']') as $it) {
            $n = clean((string) preg_replace('/<.*?>|[·|]/u', '', $txt($x->query('.//*[' . $cls('rU6px') . ']', $it)->item(0))));
            if (mb_strtolower(explode(',', $n)[0]) !== mb_strtolower($word)) continue;
            $o['level'] = $txt($x->query('.//*[' . $cls('bZrt') . ']', $it)->item(0));
            foreach ($x->query('.//p[' . $cls('rU3px') . ']', $it) as $p) {
                $t = $tidy($txt($p));
                if (strpos($t, '» ') === 0) $o['ex'][] = mb_substr($t, 2);
                elseif (strpos(' ' . $p->getAttribute('class') . ' ', ' rNt ') !== false && $t !== '') $o['defs'][] = $t;
            }
            break;
        }
    }
    if (!preg_match('/^[ABC][12]$/', $o['level'])) $o['level'] = '';
    $o['defs'] = array_values(array_filter($o['defs'], 'strlen'));
    $o['prep'] = array_values(array_filter($o['prep'], 'strlen'));
    return $o['ru'] || $o['defs'] || $o['forms'] || $o['ex'] ? $o : null;
}

function lookup(string $w): ?array {
    $s = siteWord($w);
    if ($s === null) return null;
    $h = siteHtml(SITE . rawurlencode($s));
    return $h === null ? null : parseSite($h, $s);
}

function details(?callable $change = null): array { return jsonFile('details.json', $change); }

/** Раз в минуту догружает подробности одного слова, сначала для тех, что уже учатся. */
function enrichJob(int $now): void {
    if ((state()['siteOff'] ?? 0) > $now) return;
    $have = details();
    $best = null;
    foreach (words()['items'] ?? [] as $id => $w) {
        $d = $have[$id] ?? null;
        if (!usable($w) || ($d && (empty($d['none']) || $d['at'] > $now - 30 * 86400)) || siteWord($w['w']) === null) continue;
        $best = (string) $id;
        if (!isNew($w)) break;
    }
    if ($best === null) return;
    loadDetails($best, words()['items'][$best]['w'], $now);
}

function loadDetails(string $id, string $word, int $now): ?array {
    try {
        $d = lookup($word);
    } catch (RuntimeException $e) { // сайт просит притормозить или недоступен: не настаиваем
        state(function ($s) use ($now) { $s['siteOff'] = $now + 6 * 3600; return $s; });
        throw $e;
    }
    $d = ($d ?: ['none' => 1]) + ['at' => $now];
    details(function ($a) use ($id, $d) { $a[$id] = $d + array_intersect_key($a[$id] ?? [], ['ai' => 1]); return $a; });
    return $d;
}
