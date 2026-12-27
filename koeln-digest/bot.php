<?php
// Группа: кнопки, карточки «кто идёт», опрос, напоминания.
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

function cfg(?array $set = null): array {
    static $c = null;
    if ($set !== null) $c = $set;
    if ($c === null) $c = require __DIR__ . '/config.php';
    return $c;
}

/** Читает state.json и, если передана функция, меняет его под блокировкой. */
function state(?callable $change = null): array {
    $fh = fopen(cfg()['STATE_FILE'] ?? __DIR__ . '/state.json', 'c+');
    if (!$fh) throw new RuntimeException('Не открывается state.json');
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

/** Настройки: файл config.php, поверх него то, что владелец выбрал в /settings. */
function opt(): array { return (state()['set'] ?? []) + cfg(); }

/** Действия с карточками идут строго по очереди: так не бывает двух карточек и потерянных имён. */
function serial(callable $f) {
    $l = fopen((cfg()['STATE_FILE'] ?? __DIR__ . '/state.json') . '.cards', 'c');
    flock($l, LOCK_EX);
    try { return $f(); } finally { fclose($l); }
}

function tg(string $method, array $params = []) {
    try {
        $r = json_decode(fetchUrl('https://api.telegram.org/bot' . cfg()['BOT_TOKEN'] . '/' . $method, $params ?: ['_' => 0]), true);
    } catch (RuntimeException $e) {
        if (strpos($e->getMessage(), 'message is not modified') !== false) return [];
        throw new RuntimeException("$method: " . $e->getMessage());
    }
    if (empty($r['ok'])) throw new RuntimeException("Telegram $method: ошибка");
    return $r['result'];
}

function logErr(Throwable $e): void {
    file_put_contents(__DIR__ . '/error.log', date('Y-m-d H:i ') . $e->getMessage() . "\n", FILE_APPEND);
}

/** Сообщение в группу (и в нужную тему, если группа с темами). */
function post(string $text, array $extra = []): array {
    $s = state();
    $p = ['chat_id' => $s['chat'], 'text' => $text, 'parse_mode' => 'HTML', 'link_preview_options' => ['is_disabled' => true]];
    if (!empty($s['thread'])) $p['message_thread_id'] = $s['thread'];
    return tg('sendMessage', $extra + $p);
}

// ---------- Карточка ----------

function evId(array $e): string { return substr(md5($e['key'] . '|' . ($e['until'] ?: $e['day'])), 0, 10); }

function people(array $who, string $v, bool $tag = false): array {
    $out = [];
    foreach ($who as $id => [$name, $vote]) if ($vote === $v) $out[] = $tag ? "<a href=\"tg://user?id=$id\">" . esc($name) . '</a>' : esc($name);
    return $out;
}

function cardText(array $e, string $today): string {
    $go = people($e['who'] ?? [], 'g');
    $may = people($e['who'] ?? [], 'm');
    $t = (!empty($e['win']) ? "🏆 Выбор группы, голосов: {$e['win']}\n" : '') . $e['kind'][0] . ' <b>' . esc(shortTitle($e, 120)) . "</b>\n" . details($e, $today) . "\n\n";
    $t .= $go ? '✅ <b>Идут (' . count($go) . '):</b> ' . implode(', ', $go) : 'Пока никто не записался. Будешь первым?';
    if ($may) $t .= "\n🤔 <b>Думают (" . count($may) . '):</b> ' . implode(', ', $may);
    if ($e['until'] !== '') $t .= "\n\nТочной даты нет: о дне договоритесь в чате.";
    return $t;
}

function cardKb(string $id, array $e): array {
    return ['inline_keyboard' => [
        [['text' => '✅ Иду', 'callback_data' => "g:$id"], ['text' => '🤔 Думаю', 'callback_data' => "m:$id"], ['text' => '❌ Не могу', 'callback_data' => "n:$id"]],
        [['text' => '🔗 Страница события', 'url' => $e['url']]],
    ]];
}

/** Публикует карточку, если её ещё нет. */
function openCard(string $id, string $today): bool {
    $e = state()['ev'][$id] ?? null;
    if (!$e || !empty($e['msg'])) return false;
    $m = post(cardText($e, $today), ['reply_markup' => cardKb($id, $e), 'disable_notification' => true,
        'link_preview_options' => ['url' => $e['url'], 'prefer_small_media' => true]]);
    state(function ($s) use ($id, $m) { $s['ev'][$id]['msg'] = $m['message_id']; return $s; });
    return true;
}

function redraw(string $id, string $today): void {
    $s = state();
    $e = $s['ev'][$id] ?? null;
    if (!$e || empty($e['msg'])) return;
    tg('editMessageText', ['chat_id' => $s['chat'], 'message_id' => $e['msg'], 'text' => cardText($e, $today), 'parse_mode' => 'HTML',
        'reply_markup' => cardKb($id, $e), 'link_preview_options' => ['url' => $e['url'], 'prefer_small_media' => true]]);
}

function onButton(array $cb, DateTimeImmutable $now): void {
    $say = function (string $t, bool $alert = false) use ($cb): void { tg('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => $t, 'show_alert' => $alert]); };
    $s = state();
    if (strpos($cb['data'] ?? '', 's:') === 0) {
        $own = (string) ($s['owner'] ?? '-');
        if ((string) $cb['from']['id'] !== $own || (string) ($cb['message']['chat']['id'] ?? '') !== $own) { $say('Настройки доступны только владельцу'); return; }
        $note = applySetting(substr($cb['data'], 2));
        $say($note);
        [$t, $kb] = settingsView();
        tg('editMessageText', ['chat_id' => $own, 'message_id' => $cb['message']['message_id'], 'text' => $t, 'parse_mode' => 'HTML', 'reply_markup' => $kb]);
        return;
    }
    if ((string) ($cb['message']['chat']['id'] ?? '') !== (string) ($s['chat'] ?? '-')) { $say('Кнопки работают только в группе'); return; }
    [$act, $id] = explode(':', ($cb['data'] ?? '') . ':');
    $today = $now->format('Y-m-d');
    if (!isset($s['ev'][$id])) { $say('Это событие уже прошло'); return; }
    if ($act === 'c') {
        if (serial(function () use ($id, $today) { return openCard($id, $today); })) { $say('Карточка ниже: отметься'); return; }
        $go = count(people($s['ev'][$id]['who'] ?? [], 'g'));
        $say("Карточка этого события уже есть в чате.\nИдут: $go", true);
        return;
    }
    if (!in_array($act, ['g', 'm', 'n'], true)) { $say(''); return; }
    $uid = (string) $cb['from']['id'];
    $name = cut(clean((string) ($cb['from']['first_name'] ?? 'Без имени')), 30);
    serial(function () use ($id, $act, $uid, $name, $today) {
        state(function ($s) use ($id, $act, $uid, $name) {
            if (!isset($s['ev'][$id])) return $s;
            if ($act === 'n') unset($s['ev'][$id]['who'][$uid]);
            else $s['ev'][$id]['who'][$uid] = [$name, $act];
            return $s;
        });
        redraw($id, $today);
    });
    $say(['g' => 'Записал! Напомню перед встречей', 'm' => 'Отметил', 'n' => 'Хорошо, в другой раз'][$act]);
}

// ---------- Настройки в личном чате ----------

const DAYS_RU = [3 => 'среда', 4 => 'четверг', 5 => 'пятница'];
const SEC_RU = ['music' => 'Концерты, вечеринки', 'stage' => 'Театр, комедия', 'expo' => 'Выставки', 'free' => 'Бесплатное, ярмарки'];
const PRICES = [0, 20, 50, 100];
const CITY_SETS = [
    ['Кёльн', '/^(köln|cologne)/iu'],
    ['Кёльн и Леверкузен', '/^(köln|cologne|leverkusen)/iu'],
    ['Кёльн и окрестности', '/./u'],
];

function cityIndex(string $re): int { foreach (CITY_SETS as $i => $c) if ($c[1] === $re) return $i; return 0; }

function settingsView(): array {
    $o = opt();
    $s = state();
    $b = function (string $t, string $d): array { return ['text' => $t, 'callback_data' => "s:$d"]; };
    $on = function ($v): string { return $v ? '✅ ' : '▫️ '; };
    $sec = [];
    foreach (SEC_RU as $k => $n) $sec[] = $b($on(empty($o['OFF'][$k])) . $n, "sec:$k");
    $rows = [
        [$b('−30 мин', 'at:-30'), $b("🕐 {$o['SEND_AT']}", 'x'), $b('+30 мин', 'at:30')],
        [$b('−1', 'size:-1'), $b("📌 Событий: {$o['BOARD_SIZE']}", 'x'), $b('+1', 'size:1')],
        [$sec[0], $sec[1]],
        [$sec[2], $sec[3]],
        [$b('💶 Цена: ' . ($o['MAX_PRICE'] ? "до {$o['MAX_PRICE']} €" : 'любая'), 'price')],
        [$b('📍 ' . CITY_SETS[cityIndex($o['CITIES'])][0], 'city')],
        [$b($on($o['POLL']) . 'Подборка и опрос', 'poll'), $b('📅 ' . DAYS_RU[$o['POLL_DAY']], 'day')],
        [$b($on($o['REMIND_EVE']) . 'Напомнить накануне', 'eve'), $b($on($o['REMIND_SOON']) . 'За 3 часа', 'soon')],
        [$b('−1', 'min:-1'), $b("👥 Напоминать от {$o['MIN_GO']} чел.", 'x'), $b('+1', 'min:1')],
        [$b($on($o['DAILY_POST']) . 'Ещё и сообщение каждый день', 'daily')],
        [$b('👁 Показать мне', 'preview'), $b('🔄 Обновить афишу', 'now')],
        [$b(empty($o['PAUSE']) ? '⏸ Поставить бота на паузу' : '▶️ Снять с паузы', 'pause')],
    ];
    $t = "<b>⚙️ Настройки</b>\n\n"
        . (empty($s['chat']) ? "⚠️ Группа ещё не подключена: добавь меня туда администратором.\n" : '')
        . (!empty($o['PAUSE']) ? "⏸ Бот на паузе: в группу ничего не пишет и афишу не меняет.\n" : '')
        . "🕐 время ежедневного обновления афиши\n📌 сколько событий в ней держать\n\nНажимай на кнопки, всё сохраняется сразу. Афиша в группе изменится за пару минут.";
    return [$t, ['inline_keyboard' => $rows]];
}

/** Меняет одну настройку. Возвращает текст всплывающей подсказки. */
function applySetting(string $cmd): string {
    [$k, $v] = explode(':', "$cmd:");
    if ($k === 'x') return '';
    $note = 'Сохранено';
    state(function ($s) use ($k, $v, &$note) {
        $o = ($s['set'] ?? []) + cfg();
        $set = [];
        $redo = false; // нужно ли пересобрать афишу
        switch ($k) {
            case 'at':
                [$h, $m] = array_map('intval', explode(':', $o['SEND_AT']));
                $n = max(8 * 60, min(21 * 60, $h * 60 + $m + ((int) $v < 0 ? -30 : 30)));
                $set['SEND_AT'] = sprintf('%02d:%02d', intdiv($n, 60), $n % 60);
                break;
            case 'size': $set['BOARD_SIZE'] = max(3, min(15, $o['BOARD_SIZE'] + ((int) $v < 0 ? -1 : 1))); $redo = true; break;
            case 'min': $set['MIN_GO'] = max(1, min(10, $o['MIN_GO'] + ((int) $v < 0 ? -1 : 1))); break;
            case 'sec':
                if (!in_array($v, SECTIONS, true)) return $s;
                $off = $o['OFF'] ?? [];
                if (empty($off[$v])) $off[$v] = 1; else unset($off[$v]);
                if (count($off) === count(SECTIONS)) { $note = 'Хотя бы один раздел должен остаться'; return $s; }
                $set['OFF'] = $off;
                $redo = true;
                break;
            case 'price': $set['MAX_PRICE'] = PRICES[((int) array_search($o['MAX_PRICE'], PRICES) + 1) % count(PRICES)]; $redo = true; break;
            case 'city': $set['CITIES'] = CITY_SETS[(cityIndex($o['CITIES']) + 1) % count(CITY_SETS)][1]; $redo = true; break;
            case 'day': $set['POLL_DAY'] = $o['POLL_DAY'] >= 5 ? 3 : $o['POLL_DAY'] + 1; break;
            case 'poll': $set['POLL'] = !$o['POLL']; break;
            case 'eve': $set['REMIND_EVE'] = !$o['REMIND_EVE']; break;
            case 'soon': $set['REMIND_SOON'] = !$o['REMIND_SOON']; break;
            case 'daily': $set['DAILY_POST'] = !$o['DAILY_POST']; break;
            case 'pause':
                $set['PAUSE'] = empty($o['PAUSE']);
                $redo = !$set['PAUSE'];
                $note = $set['PAUSE'] ? 'Бот на паузе' : 'Бот снова работает';
                break;
            case 'preview': $s['ask'] = 'preview'; $note = 'Пришлю сюда за пару минут'; return $s;
            case 'now':
                if (empty($s['chat'])) { $note = 'Сначала добавь меня в группу'; return $s; }
                if (!empty($o['PAUSE'])) { $note = 'Сначала сними бота с паузы'; return $s; }
                $s['ask'] = 'now';
                $note = 'Обновлю за пару минут';
                return $s;
            default: return $s;
        }
        $s['set'] = $set + ($s['set'] ?? []);
        if ($redo && !empty($s['chat'])) $s['ask'] = $s['ask'] ?? 'now';
        return $s;
    });
    return $note;
}

function preview(DateTimeImmutable $now): void {
    $owner = state()['owner'];
    try { sendDigest($now, $owner); }
    catch (RuntimeException $e) {
        tg('sendMessage', ['chat_id' => $owner, 'text' => 'Не получилось собрать подборку: ' . $e->getMessage()]);
        throw $e;
    }
}

// ---------- Входящие сообщения ----------

function bind(array $chat, ?int $thread): void {
    state(function ($s) use ($chat, $thread) { $s['chat'] = (string) $chat['id']; $s['thread'] = $thread; return $s; });
    state(function ($s) { unset($s['board']['msg']); $s['ask'] = 'now'; return $s; }); // афиша появится через пару минут
}

/** Подключает замеченную группу, если владелец в ней администратор. Порядок «/start» и «добавил в группу» не важен. */
function tryBind(): void {
    $s = state();
    if (!empty($s['chat']) || empty($s['owner']) || empty($s['seen'])) return;
    $m = tg('getChatMember', ['chat_id' => $s['seen'], 'user_id' => (int) $s['owner']]);
    if (in_array($m['status'] ?? '', ['creator', 'administrator'], true)) bind(['id' => $s['seen']], null);
}

function handleUpdate(array $u, DateTimeImmutable $now): void {
    if (isset($u['callback_query'])) { onButton($u['callback_query'], $now); return; }
    if (isset($u['poll_answer'])) {
        $a = $u['poll_answer'];
        if (isset($a['user'])) state(function ($s) use ($a) {
            if (($s['poll']['id'] ?? '') === $a['poll_id']) $s['poll']['votes'][(string) $a['user']['id']] = [cut(clean((string) $a['user']['first_name']), 30), $a['option_ids']];
            return $s;
        });
        return;
    }
    $owner = (string) (state()['owner'] ?? '');
    if (isset($u['my_chat_member'])) { // бота добавили, повысили или удалили
        $m = $u['my_chat_member'];
        $id = (string) $m['chat']['id'];
        $in = in_array($m['new_chat_member']['status'] ?? '', ['member', 'administrator'], true);
        $mine = $owner !== '' && (string) $m['from']['id'] === $owner;
        if ($m['chat']['type'] === 'channel') {
            if ($in && $mine) tg('sendMessage', ['chat_id' => $owner, 'text' => 'Это канал, а мне нужна группа: в каналах не работают списки «кто идёт» и опрос.']);
            return;
        }
        if (!in_array($m['chat']['type'], ['group', 'supergroup'], true)) return;
        if (!$in) {
            state(function ($s) use ($id) {
                if (($s['chat'] ?? '') === $id) unset($s['chat'], $s['thread'], $s['board']['msg']);
                if (($s['seen'] ?? '') === $id) unset($s['seen']);
                return $s;
            });
            return;
        }
        if (!empty(state()['chat'])) return;
        if ($mine) { bind($m['chat'], null); return; }
        state(function ($s) use ($id) { $s['seen'] = $id; return $s; });
        tryBind();
        return;
    }
    $m = $u['message'] ?? null;
    if (!$m) return;
    if (isset($m['migrate_to_chat_id'])) { // группа стала супергруппой, и её номер сменился
        state(function ($s) use ($m) { if (($s['chat'] ?? '') === (string) $m['chat']['id']) $s['chat'] = (string) $m['migrate_to_chat_id']; return $s; });
        return;
    }
    $cmd = strtolower(explode('@', explode(' ', trim($m['text'] ?? ''))[0])[0]);
    $from = (string) ($m['from']['id'] ?? '');
    if ($m['chat']['type'] !== 'private') {
        $id = (string) $m['chat']['id'];
        if ($cmd === '/here' && $owner !== '') {
            $ok = $from === $owner;
            if (!$ok && (string) ($m['sender_chat']['id'] ?? '') === $id) { // админ пишет анонимно: проверяем, что владелец здесь админ
                $a = tg('getChatMember', ['chat_id' => $id, 'user_id' => (int) $owner]);
                $ok = in_array($a['status'] ?? '', ['creator', 'administrator'], true);
            }
            if ($ok) bind($m['chat'], !empty($m['is_topic_message']) ? (int) $m['message_thread_id'] : null);
            return;
        }
        $s = state();
        if (empty($s['chat']) && ($s['seen'] ?? '') !== $id) { // группа ещё не подключена, а бот в ней уже есть
            state(function ($s) use ($id) { $s['seen'] = $id; return $s; });
            tryBind();
        }
        return;
    }
    if ($cmd === '/start' && $owner === '') { // первый становится владельцем
        $owner = $from;
        state(function ($s) use ($from) { $s['owner'] = $s['owner'] ?? $from; return $s; });
    }
    if ($from !== $owner) return;
    try { tryBind(); } catch (RuntimeException $e) { logErr($e); }
    if ($cmd === '/start') tg('setMyCommands', ['scope' => ['type' => 'chat', 'chat_id' => $from], 'commands' => [
        ['command' => 'settings', 'description' => 'Настройки'],
        ['command' => 'preview', 'description' => 'Подборка только мне'],
        ['command' => 'now', 'description' => 'Обновить афишу в группе'],
    ]]);
    if ($cmd === '/settings') {
        [$t, $kb] = settingsView();
        tg('sendMessage', ['chat_id' => $from, 'text' => $t, 'parse_mode' => 'HTML', 'reply_markup' => $kb]);
        return;
    }
    if ($cmd === '/preview' || $cmd === '/now') {
        if ($cmd === '/now' && empty(state()['chat'])) { tg('sendMessage', ['chat_id' => $from, 'text' => 'Сначала добавь меня в группу.']); return; }
        state(function ($s) use ($cmd) { $s['ask'] = substr($cmd, 1); return $s; }); // собирает cron: это дольше, чем ждёт Telegram
        tg('sendMessage', ['chat_id' => $from, 'text' => $cmd === '/now' ? 'Обновлю афишу в группе за пару минут.' : 'Собираю, пришлю сюда за пару минут.']);
        return;
    }
    tg('sendMessage', ['chat_id' => $from, 'text' => "Ты мой владелец.\n\n1. Добавь меня в группу и дай права администратора: «Закрепление сообщений».\n2. Через пару минут там появится афиша. Если её нет или нужна другая тема, напиши там /here.\n\n/settings — настройки\n/preview — прислать подборку только тебе\n/now — обновить афишу в группе сейчас"]);
}

// ---------- Расписание ----------

function ensureWebhook(): void {
    $c = cfg();
    $key = md5($c['BOT_TOKEN'] . $c['WEBHOOK_URL']);
    $s = state();
    if (($s['hook'] ?? '') === $key) return;
    $secret = $s['secret'] ?? bin2hex(random_bytes(24));
    state(function ($s) use ($secret) { $s['secret'] = $secret; return $s; });
    tg('setWebhook', ['url' => $c['WEBHOOK_URL'], 'secret_token' => $secret, 'allowed_updates' => ['message', 'callback_query', 'my_chat_member', 'poll_answer']]);
    state(function ($s) use ($key) { $s['hook'] = $key; return $s; });
}

function sendDigest(DateTimeImmutable $now, string $previewTo = '', bool $partialOk = true): void {
    $c = opt();
    $today = $now->format('Y-m-d');
    $weekend = $c['POLL'] && (int) $now->format('N') === $c['POLL_DAY'];
    [$list, $place, $problems, $errors, $shown] = build($c, state(), $now, $weekend);
    if ($errors) {
        if (!$partialOk) throw new RuntimeException(implode('; ', $errors));
        foreach ($errors as $e) logErr(new RuntimeException($e));
    }
    if (!$list) throw new RuntimeException('Подборка пуста');
    $text = render($list, $weekend, $place, $problems, $today);
    $view = ['link_preview_options' => ['url' => $list[0]['url'], 'prefer_large_media' => true, 'show_above_text' => true]];
    if ($previewTo !== '') { tg('sendMessage', $view + ['chat_id' => $previewTo, 'text' => $text, 'parse_mode' => 'HTML']); return; }

    $ids = [];
    state(function ($s) use ($list, &$ids) { // события должны быть в базе раньше, чем появятся кнопки
        foreach ($list as $e) {
            $ids[] = $id = evId($e);
            $s['ev'][$id] = $e + ($s['ev'][$id] ?? []);
        }
        return $s;
    });
    $btn = [];
    foreach ($ids as $i => $id) $btn[] = ['text' => (string) ($i + 1), 'callback_data' => "c:$id"];
    post($text, $view + ['reply_markup' => ['inline_keyboard' => array_chunk($btn, 5)], 'disable_notification' => true]);
    state(function ($s) use ($today, $shown) { $s['posted'] = $today; $s['shown'] = $shown; return $s; });
    if ($weekend) sendPoll($list, $ids, $today);
}

// ---------- Закреплённая афиша ----------

function gone(array $e, DateTimeImmutable $now): bool {
    $today = $now->format('Y-m-d');
    return ($e['until'] ?: $e['day']) < $today || ($e['until'] === '' && isOver(['long' => false] + $e, $today, (int) $now->format('G') * 60 + (int) $now->format('i')));
}

/** Раз в день: прошедшее уходит, свободные места занимают новые события. */
function refreshBoard(DateTimeImmutable $now, bool $partialOk = true): void {
    $today = $now->format('Y-m-d');
    $c = opt();
    // места в афише делим между включёнными разделами, с небольшим запасом
    $lim = array_diff_key($c['LIMITS'], $c['OFF'] ?? []);
    foreach ($lim as $k => $n) $c['LIMITS'][$k] = (int) ceil($n * $c['BOARD_SIZE'] / max(1, array_sum($lim))) + 2;
    try {
        [$list, $place, , $errors, $shown] = build($c, state(), $now, false);
    } catch (RuntimeException $e) { // сеть работает, но под настройки ничего не подошло
        if (substr($e->getMessage(), -9) !== 'событий. ') throw $e;
        [$list, $place, $errors, $shown] = [[], state()['board']['place'] ?? null, [], state()['shown'] ?? []];
    }
    if ($errors) {
        if (!$partialOk) throw new RuntimeException(implode('; ', $errors));
        foreach ($errors as $e) logErr(new RuntimeException($e));
    }
    state(function ($s) use ($list, $place, $shown, $now, $today, $c) {
        $week = $now->modify('-7 days')->format('Y-m-d');
        $keep = [];
        $keys = [];
        foreach ($s['board']['ids'] ?? [] as $id => $added) {
            $e = $s['ev'][$id] ?? null;
            if (!$e || gone($e, $now) || ($e['until'] !== '' && $added < $week)) continue; // выставки меняем раз в неделю
            if (!allowed($e, $c) || count($keep) >= $c['BOARD_SIZE']) continue; // настройки изменились
            $keep[$id] = $added;
            $keys[$e['key']] = 1;
        }
        // сначала по одному новому из каждого раздела, чтобы афиша была разной
        $by = [];
        foreach ($list as $e) $by[$e['sec']][] = $e;
        for ($i = 0; $i < 10; $i++) foreach (SECTIONS as $k) {
            $e = $by[$k][$i] ?? null;
            if (!$e || isset($keys[$e['key']]) || count($keep) >= $c['BOARD_SIZE']) continue;
            $id = evId($e);
            $s['ev'][$id] = $e + ($s['ev'][$id] ?? []);
            $keep[$id] = $today;
            $keys[$e['key']] = 1;
            $s['shown'][$e['key']] = $shown[$e['key']];
        }
        $s['shown'] = array_intersect_key($s['shown'] ?? [], $shown);
        $s['board']['ids'] = $keep;
        $s['board']['place'] = $place;
        return $s;
    });
}

/** Каждый запуск: правит закреплённое сообщение, только если что-то изменилось. */
function drawBoard(DateTimeImmutable $now): void {
    $s = state();
    if (!isset($s['board']['ids'])) return;
    $list = [];
    foreach ($s['ev'] ?? [] as $id => $e) {
        $go = (bool) people($e['who'] ?? [], 'g');
        if (gone($e, $now) || (!$go && !isset($s['board']['ids'][$id]))) continue;
        $list[$id] = $e + ['grp' => $go ? 0 : 1];
    }
    uasort($list, function ($a, $b) { return [$a['grp'], $a['until'] !== '', $a['day'], $a['time']] <=> [$b['grp'], $b['until'] !== '', $b['day'], $b['time']]; });
    $list = array_slice($list, 0, max(15, opt()['BOARD_SIZE']), true); // запас до лимита Telegram
    $btn = [];
    foreach (array_keys($list) as $i => $id) $btn[] = ['text' => (string) ($i + 1), 'callback_data' => "c:$id"];
    $text = renderBoard($list, $s['board']['place'] ?? null, $now->format('Y-m-d'));
    $hash = md5($text . json_encode($btn));
    if (!empty($s['board']['msg']) && ($s['board']['hash'] ?? '') === $hash) return;
    $kb = ['reply_markup' => ['inline_keyboard' => array_chunk($btn, 5)]];
    if (!empty($s['board']['msg'])) {
        try {
            tg('editMessageText', $kb + ['chat_id' => $s['chat'], 'message_id' => $s['board']['msg'], 'text' => $text, 'parse_mode' => 'HTML', 'link_preview_options' => ['is_disabled' => true]]);
            state(function ($s) use ($hash) { $s['board']['hash'] = $hash; return $s; });
            return;
        } catch (RuntimeException $e) {
            if (!preg_match('/not found|can.t be edited|MESSAGE_ID_INVALID/i', $e->getMessage())) throw $e; // удалили: ниже создаём заново
        }
    }
    $m = post($text, $kb + ['disable_notification' => true]);
    state(function ($s) use ($m, $hash) { $s['board']['msg'] = $m['message_id']; $s['board']['hash'] = $hash; return $s; });
    try {
        tg('pinChatMessage', ['chat_id' => $s['chat'], 'message_id' => $m['message_id'], 'disable_notification' => true]);
    } catch (RuntimeException $e) {
        logErr($e);
        tg('sendMessage', ['chat_id' => $s['owner'], 'text' => 'Афиша в группе есть, но закрепить её не получилось. Закрепи её сам или дай мне право «Закрепление сообщений», удали афишу, и я создам и закреплю её заново.']);
    }
}

function sendPoll(array $list, array $ids, string $today): void {
    $opt = $map = [];
    foreach ($list as $i => $e) {
        if (count($opt) >= 6) break;
        $opt[] = ['text' => cut($e['kind'][0] . ' ' . shortTitle($e, 60) . ' (' . ($e['until'] !== '' ? 'любой день' : whenText($e, $today)) . ')', 100)];
        $map[] = $ids[$i];
    }
    if (count($opt) < 2) return;
    $opt[] = ['text' => 'Есть идея получше, напишу в чат'];
    $s = state();
    $p = ['chat_id' => $s['chat'], 'question' => 'Куда идём на выходных? Можно выбрать несколько', 'options' => $opt,
        'is_anonymous' => false, 'allows_multiple_answers' => true, 'disable_notification' => true];
    if (!empty($s['thread'])) $p['message_thread_id'] = $s['thread'];
    $m = tg('sendPoll', $p);
    state(function ($s) use ($m, $map, $today) { $s['poll'] = ['id' => $m['poll']['id'], 'msg' => $m['message_id'], 'map' => $map, 'day' => $today, 'votes' => []]; return $s; });
}

/** На следующий день после опроса: карточка победителя, проголосовавшие уже в списке «думают». */
function closePoll(DateTimeImmutable $now): void {
    $s = state();
    $p = $s['poll'] ?? null;
    if (!$p || $now->format('Y-m-d') <= $p['day'] || $now->format('H:i') < '11:00') return;
    state(function ($s) { unset($s['poll']); return $s; });
    $n = [];
    foreach ($p['votes'] as [$name, $o]) foreach ($o as $i) if (isset($p['map'][$i])) $n[$i] = ($n[$i] ?? 0) + 1;
    if (!$n || max($n) < 2) return;
    $win = array_search(max($n), $n, true);
    $id = $p['map'][$win];
    $e = $s['ev'][$id] ?? null;
    if (!$e || ($e['until'] === '' && $e['day'] < $now->format('Y-m-d'))) return;
    serial(function () use ($p, $win, $id, $n, $now) {
        state(function ($s) use ($p, $win, $id, $n) {
            $s['ev'][$id]['win'] = max($n);
            foreach ($p['votes'] as $uid => [$name, $o]) if (in_array($win, $o, true) && !isset($s['ev'][$id]['who'][$uid])) $s['ev'][$id]['who'][$uid] = [$name, 'm'];
            return $s;
        });
        if (!openCard($id, $now->format('Y-m-d'))) redraw($id, $now->format('Y-m-d'));
    });
}

function isCancelled(string $html): bool {
    return (bool) preg_match('~schema\.org\\\\?/Event(Cancelled|Postponed)|<h1[^>]*>[^<]*(abgesagt|verschoben)~iu', $html);
}

/** Накануне в 18:00 и за 3 часа до начала, если идут хотя бы MIN_GO человек. */
function remind(DateTimeImmutable $now): void {
    $o = opt();
    $today = $now->format('Y-m-d');
    foreach (state()['ev'] ?? [] as $id => $e) {
        $go = people($e['who'] ?? [], 'g', true);
        if (count($go) < $o['MIN_GO'] || $e['until'] !== '') continue;
        $h = $now->format('H:i');
        $which = '';
        if ($e['day'] === addDays($today, 1) && $h >= '18:00' && $h < '21:00') $which = 'eve';
        elseif ($e['day'] === $today && preg_match('/^\d{1,2}(:\d{2})?/', $e['time'], $m)) {
            $start = new DateTimeImmutable("$today " . (strpos($m[0], ':') ? $m[0] : $m[0] . ':00'), $now->getTimezone());
            $left = ($start->getTimestamp() - $now->getTimestamp()) / 60;
            if ($left <= 180 && $left > 45) $which = 'soon';
        }
        if ($which === '' || !empty($e['rem'][$which]) || !$o[$which === 'eve' ? 'REMIND_EVE' : 'REMIND_SOON']) continue;
        state(function ($s) use ($id, $which) { $s['ev'][$id]['rem'][$which] = 1; return $s; });
        $off = false;
        try { $off = isCancelled(fetchUrl($e['url'])); } catch (Throwable $x) { /* не проверили, напоминаем как есть */ }
        $ex = !empty($e['msg']) ? ['reply_parameters' => ['message_id' => $e['msg'], 'allow_sending_without_reply' => true]] : [];
        $title = '<a href="' . esc($e['url']) . '">' . esc(shortTitle($e)) . '</a>';
        if ($off) post("⚠️ Похоже, событие отменили или перенесли: $title\nПроверьте страницу, прежде чем ехать.\n" . implode(', ', $go), $ex);
        else post(($which === 'eve' ? '⏰ <b>Завтра идём!</b>' : '🚀 <b>Уже сегодня!</b>') . "\n$title\n" . details($e, $today) . "\n\nИдут: " . implode(', ', $go) . "\nГде и во сколько встречаемся?", $ex);
    }
}

function tick(DateTimeImmutable $now): void {
    ensureWebhook();
    $s = state();
    $today = $now->format('Y-m-d');
    $jobs = [];
    if (!empty($s['ask'])) {
        state(function ($s) { unset($s['ask']); return $s; });
        $jobs[] = function () use ($s, $now) { $s['ask'] === 'preview' ? preview($now) : refreshBoard($now); };
    }
    $live = !empty($s['chat']) && empty(opt()['PAUSE']);
    if ($live) {
        $jobs[] = function () use ($now) { remind($now); };
        $jobs[] = function () use ($now) { closePoll($now); };
        $jobs[] = function () use ($now, $today) {
            $c = opt();
            if ($now->format('H:i') < $c['SEND_AT']) return;
            // Если источник не ответил, полчаса пробуем ещё, потом берём, что есть
            $late = strtotime('2000-01-01 ' . $now->format('H:i')) - strtotime('2000-01-01 ' . $c['SEND_AT']) >= 1800;
            if ((state()['sent'] ?? '') !== $today) {
                refreshBoard($now, $late);
                state(function ($s) use ($today) { $s['sent'] = $today; $s['place'] = ($s['place'] ?? 0) + 1; return $s; });
            }
            if ((state()['posted'] ?? '') !== $today && ($c['DAILY_POST'] || $c['POLL'] && (int) $now->format('N') === $c['POLL_DAY'])) sendDigest($now, '', $late);
        };
    }
    if ($live) $jobs[] = function () use ($now) { drawBoard($now); };
    foreach ($jobs as $j) try { $j(); } catch (Throwable $e) { logErr($e); }
    if (($s['clean'] ?? '') !== $today) state(function ($s) use ($today) { // прошедшее удаляем вместе с именами
        $s['clean'] = $today;
        $y = (new DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
        $s['ev'] = array_filter($s['ev'] ?? [], function ($e) use ($y) { return ($e['until'] ?: $e['day']) >= $y; });
        return $s;
    });
}
