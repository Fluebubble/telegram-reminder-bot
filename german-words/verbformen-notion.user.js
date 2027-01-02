// ==UserScript==
// @name         Verbformen → Notion («Немецкие слова»)
// @namespace    trots.stream
// @version      1.1
// @description  Переносит слова из коллекции «new» в Notion и перекладывает их в «Saved in Notion»
// @match        https://*.verbformen.net/*
// @match        https://*.verbformen.ru/*
// @match        https://*.verbformen.com/*
// @match        https://*.verbformen.de/*
// @grant        GM_xmlhttpRequest
// @grant        GM_getValue
// @grant        GM_setValue
// @grant        GM_deleteValue
// @grant        GM_registerMenuCommand
// @connect      api.notion.com
// @run-at       document-idle
// @noframes
// ==/UserScript==
(function () {
  'use strict';
  const DS = '1f4c3817-e630-80de-be49-000b97b32315'; // база «Немецкие слова»
  const FROM = 'new', TO = 'Saved in Notion';        // названия коллекций на сайте
  const RUN = 'vn-run';                              // «перенос идёт» между перезагрузками страницы
  const wait = ms => new Promise(r => setTimeout(r, ms));
  const text = e => (e ? e.textContent : '').replace(/[\s\u00a0]+/g, ' ').trim();
  const strip = s => s.replace(/[⁰¹²³⁴-⁹]/g, '');

  // ---------- Notion ----------
  function askKey() {
    const k = prompt('Ключ интеграции Notion. Хранится только в Tampermonkey на этом компьютере:');
    if (k && k.trim()) { GM_setValue('key', k.trim()); GM_deleteValue('index'); return k.trim(); }
    return '';
  }
  function notion(method, path, body) {
    return new Promise((ok, bad) => GM_xmlhttpRequest({
      method, url: 'https://api.notion.com/v1' + path, timeout: 30000,
      headers: { Authorization: 'Bearer ' + GM_getValue('key', ''), 'Notion-Version': '2025-09-03', 'Content-Type': 'application/json' },
      data: body ? JSON.stringify(body) : undefined,
      onload: r => {
        let j = {};
        try { j = JSON.parse(r.responseText); } catch (e) { /* не JSON */ }
        if (r.status >= 200 && r.status < 300) return ok(j);
        const hint = r.status === 401 ? 'Notion не принял ключ' : r.status === 404 ? 'у интеграции нет доступа к базе «Немецкие слова»' : (j.message || 'Notion: ошибка ' + r.status);
        bad(Object.assign(new Error(hint), { fatal: r.status === 401 || r.status === 404 }));
      },
      onerror: () => bad(new Error('нет связи с Notion')), ontimeout: () => bad(new Error('Notion не ответил')),
    }));
  }

  // «sich er·holen (von)» → er·holen; артикль остаётся: der See ≠ die See
  const norm = s => s.normalize('NFC').replace(/[\s\u00a0]+/g, ' ').replace(/\(.*?\)|<.*?>/g, '').replace(/(^|\s)sich(\s|$)/g, ' ').replace(/\s+/g, ' ').trim();
  const bare = s => s.replace(/^(der|die|das) /, '');
  const noDot = s => s.replace(/[·|]/g, '');
  /** Есть ли слово в Notion. Записи без точки или без артикля считаем тем же словом. */
  function has(index, word) {
    const w = norm(word);
    return index.includes(w) || index.includes(noDot(w)) || index.includes(bare(w)) || index.includes(noDot(bare(w)));
  }
  async function loadIndex() {
    const c = GM_getValue('index', null);
    if (c && Date.now() - c.at < 10 * 60000) return c.list;
    const list = [];
    let cursor;
    do {
      const r = await notion('POST', `/data_sources/${DS}/query`, Object.assign({ page_size: 100 }, cursor ? { start_cursor: cursor } : {}));
      for (const p of r.results) list.push(norm(((p.properties.Word || {}).title || []).map(t => t.plain_text).join('')));
      cursor = r.has_more ? r.next_cursor : null;
    } while (cursor);
    GM_setValue('index', { at: Date.now(), list });
    return list;
  }

  // ---------- Сайт ----------
  const items = () => [...document.querySelectorAll('.bTrf')].filter(e => e.querySelector('.rU6px') && link(e));
  const link = it => { const a = [...it.querySelectorAll('a[href]')].find(a => /\.html?$/.test(a.pathname) && !/\/(info|poisk|treffer|suche|search)\//.test(a.pathname)); return a ? location.origin + a.pathname : ''; };
  const byLink = u => items().find(it => link(it) === u);

  function readItem(it) {
    let w = text(it.querySelector('.rU6px')).replace(/<.*?>/g, '').trim();
    const m = w.match(/^(.+?),\s*(der|die|das|sich)\b.*$/);
    if (m) w = m[2] + ' ' + m[1];
    const info = text(it.querySelector('p.rKln'));
    const forms = [...it.querySelectorAll('p.rU3px')].map(text).find(t => t !== info && / · /.test(t) && !/^[\/(\[»]/.test(t)) || '';
    const type = [];
    if (/глагол|\bverb\b/i.test(info)) { type.push('das Verb'); if (/(^|· )(отделяемый|trennbar|separable)/i.test(info)) type.push('das T-Verb'); }
    else if (/существительное|substantiv|noun/i.test(info)) type.push('das Substantiv');
    else if (/прилагательное|adjekti/i.test(info)) type.push('das Adjektiv');
    else if (/наречие|adverb/i.test(info)) type.push('das Adverb');
    else if (/частица|partikel|particle/i.test(info)) type.push('die Partikel');
    return { word: w, forms: strip(forms).replace(/ \([^)]*\)/g, ''), type, url: link(it) };
  }

  async function readPage(url) {
    const r = await fetch(url, { credentials: 'same-origin' });
    if (r.status === 404) return { ru: '', ex: [] }; // у наречий и союзов отдельной страницы нет
    if (!r.ok) throw new Error('страница слова: ошибка ' + r.status);
    const d = new DOMParser().parseFromString(await r.text(), 'text/html');
    const seen = new Set();
    const ru = [];
    for (const dd of d.querySelectorAll('dd[lang=ru]')) {
      const c = dd.cloneNode(true);
      c.querySelectorAll('.vLng').forEach(e => e.remove());
      for (const t of text(c).split(/\s*[,;]\s*/)) {
        const k = t.normalize('NFC').replace(/\u0301/g, '').toLowerCase(); // «ли́фт» и «лифт» — одно значение
        if (k && !seen.has(k)) { seen.add(k); ru.push(t); }
      }
    }
    const sec = [...d.querySelectorAll('section')].find(s => /^\s*(Примеры|Beispiele|Examples)/.test(s.textContent));
    const ex = [];
    for (const li of sec ? sec.querySelectorAll('li') : []) {
      const c = li.cloneNode(true);
      const br = c.querySelector('br');
      let tr = '';
      if (br) { while (br.nextSibling) { tr += br.nextSibling.textContent; br.nextSibling.remove(); } }
      const tidy = s => s.replace(/[\s\u00a0]+/g, ' ').replace(/\s+([.,!?;:])/g, '$1').trim();
      const de = tidy(c.textContent);
      if (de) ex.push(de + (tidy(tr) ? ' — ' + tidy(tr) : ''));
      if (ex.length === 3) break;
    }
    return { ru: ru.join(', '), ex };
  }

  function pageBody(x, p) {
    const rt = s => ({ rich_text: s ? [{ text: { content: s.slice(0, 1900) } }] : [] });
    const d = new Date(Date.now() - 2 * 86400000);
    const day = [d.getFullYear(), String(d.getMonth() + 1).padStart(2, '0'), String(d.getDate()).padStart(2, '0')].join('-');
    const body = {
      parent: { type: 'data_source_id', data_source_id: DS },
      properties: {
        'Word': { title: [{ text: { content: x.word } }] }, 'Translate': rt(p.ru), 'Другие времена': rt(x.forms),
        'VebformenLink': { url: x.url }, 'Type': { multi_select: x.type.map(name => ({ name })) },
        'Через сколько повторить?': { number: 1 }, 'Repeated date': { date: { start: day } }, // сразу попадёт в повторение
      },
    };
    if (p.ex.length) body.children = [
      { type: 'heading_3', heading_3: rt('Примеры использования:') },
      ...p.ex.map(t => ({ type: 'bulleted_list_item', bulleted_list_item: rt(t) })),
    ];
    return body;
  }

  async function until(f, ms) { for (let t = 0; t < ms; t += 200) { const v = f(); if (v) return v; await wait(200); } return null; }

  /** Перекладывает слово из «new» в «Saved in Notion» через меню самого сайта. */
  async function move(url) {
    const sel = () => { const it = byLink(url); return it && it.querySelector('select[name$="nutzer.collection"]'); };
    const opt = name => { const s = sel(); return s && [...s.options].find(o => o.textContent.replace(/^[^\p{L}]+/u, '').trim() === name); };
    if (!sel()) { const b = byLink(url).querySelector('.rRechts'); if (b) b.click(); }
    if (!await until(sel, 8000)) throw new Error('в Notion записано, но меню коллекций не открылось');
    if (!opt(TO)) throw new Error(`в Notion записано, но на сайте нет коллекции «${TO}»`);
    // Число в списке: положительное — добавить, отрицательное — убрать
    const set = async (name, want) => {
      const o = opt(name);
      if (!o || (Number(o.value) < 0) === want) return;
      const s = sel();
      s.value = o.value;
      s.dispatchEvent(new Event('change', { bubbles: true }));
      if (!await until(() => { const n = opt(name); return n && (Number(n.value) < 0) === want; }, 8000)) throw new Error(`в Notion записано, но коллекция «${name}» не изменилась`);
    };
    await set(TO, true);
    await set(FROM, false);
  }

  // ---------- Перенос ----------
  async function transfer(it, index, manual) {
    const x = readItem(it);
    let status = 'уже было в Notion';
    if (!has(index, x.word)) {
      const p = await readPage(x.url);
      if (!p.ru && manual) p.ru = (prompt(`На сайте нет русского перевода для «${x.word}». Впиши свой:`) || '').trim();
      if (!p.ru) throw new Error('на сайте нет русского перевода, нажми «→ Notion» у этого слова и впиши свой');
      await notion('POST', '/pages', pageBody(x, p));
      index.push(norm(x.word));
      GM_setValue('index', { at: Date.now(), list: index });
      status = 'добавлено';
    }
    await move(x.url);
    return status;
  }

  function mark(it, msg, good) {
    const b = it && it.querySelector('.vn-one');
    if (b) { b.textContent = msg; b.style.background = good === undefined ? '#777' : good ? '#2e7d32' : '#c62828'; }
  }
  async function one(it, index, manual) {
    const url = link(it);
    mark(it, '…');
    try {
      const s = await transfer(it, index, manual);
      draw(); // после переноса сайт рисует карточку заново
      mark(byLink(url), '✓ ' + s, true);
      return s;
    } catch (e) {
      mark(byLink(url), '✕ ' + e.message, false);
      throw e;
    }
  }

  let busy = false;
  async function guard(f) {
    if (busy || !(GM_getValue('key', '') || askKey())) return;
    busy = true;
    try { await f(); } catch (e) { say('Остановлено: ' + e.message); sessionStorage.removeItem(RUN); }
    busy = false;
  }

  /** Вся коллекция: страница за страницей, пока в «new» не останется только то, что не получилось. */
  async function all() {
    const run = JSON.parse(sessionStorage.getItem(RUN) || 'null') || { add: 0, was: 0, bad: [] };
    sessionStorage.setItem(RUN, JSON.stringify(run));
    say('Читаю список слов из Notion…');
    const index = await loadIndex();
    const list = items().map(link).filter(u => !run.bad.some(b => b[0] === u));
    for (const [i, u] of list.entries()) {
      if (!sessionStorage.getItem(RUN)) { say(`Остановлено. Добавлено ${run.add}, уже было ${run.was}.`); return; }
      const it = byLink(u);
      if (!it) continue;
      say(`${i + 1} из ${list.length} на этой странице: ${readItem(it).word}`, true);
      try { if (await one(it, index) === 'добавлено') run.add++; else run.was++; } catch (e) {
        if (e.fatal) throw e;
        run.bad.push([u, readItem(byLink(u) || it).word + ': ' + e.message]);
      }
      if (sessionStorage.getItem(RUN)) sessionStorage.setItem(RUN, JSON.stringify(run));
      await wait(800); // не торопим сайт
    }
    if (list.length && sessionStorage.getItem(RUN)) { location.href = collectionUrl(); return; } // оставшиеся слова сдвинулись на первую страницу
    sessionStorage.removeItem(RUN);
    say(`Готово. Добавлено ${run.add}, уже было ${run.was}.` + (run.bad.length ? '\nНе получилось:\n' + run.bad.map(b => b[1]).join('\n') : ''));
  }
  const collectionUrl = () => { const u = new URL(location.href); u.searchParams.delete('p'); return u.href; };

  // ---------- Кнопки ----------
  let box;
  function say(msg, stop) {
    box.querySelector('.vn-msg').textContent = msg;
    box.querySelector('.vn-stop').style.display = stop ? '' : 'none';
    box.querySelector('.vn-all').style.display = stop ? 'none' : '';
  }
  function button(cls, label, click) {
    const b = document.createElement('button');
    b.type = 'button';
    b.className = cls;
    b.textContent = label;
    b.style.cssText = 'background:#1565c0;color:#fff;border:0;border-radius:6px;padding:5px 10px;margin:4px 6px 0 0;font:14px sans-serif;cursor:pointer';
    b.addEventListener('click', e => { e.preventDefault(); e.stopPropagation(); click(); });
    return b;
  }
  /** Открыта именно коллекция «new»? Название берём из фильтра страницы, номер — из адреса. */
  function isNewCollection() {
    const c = new URL(location.href).searchParams.get('c');
    if (!c) return false;
    const o = [...document.querySelectorAll('select option')].find(o => Math.abs(Number(o.value)) === Number(c) && /new$/.test(o.textContent.trim()));
    const a = [...document.querySelectorAll('a[href]')].find(a => new URL(a.href).searchParams.get('c') === c && /new$/.test(text(a)));
    return !!(o || a);
  }
  function draw() {
    for (const it of items()) if (!it.querySelector('.vn-one')) it.prepend(button('vn-one', '→ Notion', () => guard(async () => one(it, await loadIndex(), true))));
    if (box || !items().length || !isNewCollection()) return;
    box = document.createElement('div');
    box.style.cssText = 'position:fixed;right:16px;bottom:16px;z-index:99999;max-width:340px;background:#fff;color:#222;border:1px solid #bbb;border-radius:10px;padding:12px;box-shadow:0 4px 16px #0004;font:14px sans-serif';
    const msg = document.createElement('div');
    msg.className = 'vn-msg';
    msg.style.whiteSpace = 'pre-wrap';
    box.append(msg, button('vn-all', 'Перенести «new» в Notion', () => guard(all)), button('vn-stop', 'Стоп', () => sessionStorage.removeItem(RUN)));
    document.body.append(box);
    say(`Слов на странице: ${items().length}`);
    if (sessionStorage.getItem(RUN)) guard(all);
  }

  GM_registerMenuCommand('Ввести ключ Notion', askKey);
  GM_registerMenuCommand('Забыть ключ Notion', () => { GM_deleteValue('key'); GM_deleteValue('index'); });
  if (typeof VN_TEST !== 'undefined') Object.assign(VN_TEST, { items, readItem, readPage, pageBody, move, has, norm, isNewCollection, draw, byLink, link, transfer });
  draw();
  setInterval(draw, 1500); // сайт перерисовывает карточки
})();
