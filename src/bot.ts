// Команды и кнопки Telegram-бота.
import { Bot, InlineKeyboard, type Context } from "grammy";
import type { Env, Reminder } from "./types";
import { Notion, type ReminderPatch } from "./notion";
import { ParseError, parseSpec, type ParsedSpec } from "./parse";
import {
  describe,
  displayTitle,
  emptyReminder,
  esc,
  materialize,
  summary,
  tgClient,
} from "./core";
import { occurrencesOnDay } from "./schedule";
import { addDays, dayKey, fmtHM, humanWhen, localParts, localToUtc } from "./time";

const HELP = `<b>Как создать напоминание</b>
Просто напиши сообщение (или /add …):

<code>09:00 Принять витамины</code> — каждый день
<code>09:00, 13:30, 18:00 Размяться</code> — несколько раз в день
<code>пн-пт 09:00 Проверить почту</code> — по будням
<code>пн,ср,пт 19:00 Спортзал</code> — по дням
<code>завтра 10:30 Позвонить в Jobcenter</code> — разово
<code>05.12 14:00 Отправить документы</code> — разово по дате
<code>через 20м Достать бельё</code> — через N минут/часов
<code>4x 10:00-21:00 60м Выпить воды</code> — 4 раза в случайное время, не чаще раза в 60 мин

<b>Команды</b>
/list — все напоминания (там же пауза, удаление, изменение)
/today — что придёт сегодня
/help — эта подсказка

Изменить напоминание: открой его в /list и <b>ответь</b> на сообщение новым расписанием и/или текстом.
Всё то же самое можно править прямо в Notion — бот подхватит изменения в течение минуты.`;

export function createBot(env: Env): Bot {
  const bot = new Bot(env.BOT_TOKEN, { client: tgClient });
  const tz = env.TIMEZONE;
  const notion = new Notion(env);

  // Доступ только для владельца
  bot.use(async (ctx, next) => {
    const chatId = String(ctx.chat?.id ?? ctx.from?.id ?? "");
    if (!env.ALLOWED_CHAT_ID) {
      if (ctx.message?.text?.startsWith("/start")) {
        await ctx.reply(
          `Твой chat id: <code>${chatId}</code>\nДобавь его как секрет ALLOWED_CHAT_ID (см. README), после этого бот заработает.`,
          { parse_mode: "HTML" },
        );
      }
      return;
    }
    if (chatId !== env.ALLOWED_CHAT_ID) return;
    await next();
  });

  bot.command(["start", "help"], (ctx) => ctx.reply(HELP, { parse_mode: "HTML" }));

  bot.command("list", async (ctx) => {
    const { text, kb } = await renderList(notion, tz);
    await ctx.reply(text, { parse_mode: "HTML", reply_markup: kb });
  });

  bot.command("today", async (ctx) => {
    await ctx.reply(await renderToday(notion, tz), { parse_mode: "HTML" });
  });

  bot.command("add", async (ctx) => {
    await createFromText(ctx, notion, tz, ctx.match);
  });

  // ---------- Кнопки ----------

  bot.callbackQuery("ls", async (ctx) => {
    const { text, kb } = await renderList(notion, tz);
    await ctx.editMessageText(text, { parse_mode: "HTML", reply_markup: kb });
    await ctx.answerCallbackQuery();
  });

  bot.callbackQuery(/^v:(\w{32})$/, async (ctx) => {
    const r = await notion.get(ctx.match[1]!);
    await ctx.editMessageText(detailText(r, tz), { parse_mode: "HTML", reply_markup: detailKb(r) });
    await ctx.answerCallbackQuery();
  });

  bot.callbackQuery(/^tg:(\w{32})$/, async (ctx) => {
    const r = await notion.get(ctx.match[1]!);
    const now = Date.now();
    const m = materialize(r, { active: !r.active }, now, tz, Math.random);
    const updated = await notion.update(r.id, m.patch);
    await ctx.editMessageText(detailText(updated, tz), { parse_mode: "HTML", reply_markup: detailKb(updated) });
    await ctx.answerCallbackQuery(updated.active ? "Включено" : "На паузе");
  });

  bot.callbackQuery(/^dl:(\w{32})$/, async (ctx) => {
    const id = ctx.match[1]!;
    await ctx.editMessageReplyMarkup({
      reply_markup: new InlineKeyboard().text("🗑 Да, удалить", `dy:${id}`).text("Отмена", `v:${id}`),
    });
    await ctx.answerCallbackQuery("Точно удалить?");
  });

  bot.callbackQuery(/^dy:(\w{32})$/, async (ctx) => {
    await notion.trash(ctx.match[1]!);
    await ctx.editMessageText("🗑 Удалено (лежит в корзине Notion)", {
      reply_markup: new InlineKeyboard().text("« К списку", "ls"),
    });
    await ctx.answerCallbackQuery();
  });

  bot.callbackQuery(/^ok:(\w{32})$/, async (ctx) => {
    const text = ctx.callbackQuery.message?.text ?? "";
    await ctx.editMessageText(`${esc(text)}\n\n✅ Готово`, { parse_mode: "HTML" });
    await ctx.answerCallbackQuery("👍");
  });

  bot.callbackQuery(/^sz:(10|60|t):(\w{32})$/, async (ctx) => {
    const now = Date.now();
    let until: number;
    if (ctx.match[1] === "t") {
      until = localToUtc(addDays(localParts(now, tz), 1), 9 * 60, tz);
    } else {
      until = Math.floor(now / 60000) * 60000 + Number(ctx.match[1]) * 60000;
    }
    const r = await notion.get(ctx.match[2]!);
    const m = materialize(r, { snoozedUntil: until }, now, tz, Math.random);
    await notion.update(r.id, m.patch);
    const text = ctx.callbackQuery.message?.text ?? "";
    await ctx.editMessageText(`${esc(text)}\n\n⏰ Отложено до ${humanWhen(until, now, tz)}`, { parse_mode: "HTML" });
    await ctx.answerCallbackQuery("Отложено");
  });

  // ---------- Текст: редактирование (ответ на карточку) или создание ----------

  bot.on("message:text", async (ctx) => {
    const text = ctx.message.text;
    if (text.startsWith("/")) {
      await ctx.reply("Не знаю такую команду. /help — подсказка.");
      return;
    }
    const replied = ctx.message.reply_to_message?.text ?? "";
    const idMatch = /ID: ([0-9a-f]{32})/.exec(replied);
    if (idMatch) {
      await editFromText(ctx, notion, tz, idMatch[1]!, text);
    } else {
      await createFromText(ctx, notion, tz, text);
    }
  });

  bot.catch(async (err) => {
    console.error(err.error);
    try {
      await err.ctx.reply("😵 Что-то пошло не так. Подробности в логах Cloudflare.");
    } catch {}
  });

  return bot;
}

// ---------- Создание и редактирование ----------

function specToPatch(spec: ParsedSpec, now: number, tz: string): ReminderPatch {
  const patch: ReminderPatch = {};
  if (spec.text) {
    patch.title = spec.text.slice(0, 100);
    patch.text = spec.text;
  }
  if (spec.kind === null) return patch;

  // Сбрасываем поля других типов, чтобы в Notion не оставался мусор
  Object.assign(patch, {
    kind: spec.kind,
    date: null,
    times: [],
    days: spec.days ?? [],
    windowFrom: null,
    windowTo: null,
    count: null,
    gap: null,
    todayRaw: "",
    active: true,
  } satisfies ReminderPatch);

  if (spec.kind === "once") {
    const at = spec.onceAt ?? localToUtc(spec.onceDay!, spec.onceMinutes!, tz);
    if (at <= now) throw new ParseError("Это время уже прошло");
    patch.date = at;
    patch.days = [];
  } else if (spec.kind === "repeat") {
    patch.times = spec.times!;
  } else {
    patch.windowFrom = spec.windowFrom!;
    patch.windowTo = spec.windowTo!;
    patch.count = spec.count!;
    patch.gap = spec.gap!;
  }
  return patch;
}

async function createFromText(ctx: Context, notion: Notion, tz: string, input: string): Promise<void> {
  const now = Date.now();
  try {
    const spec = parseSpec(input, now, tz, true);
    const m = materialize(emptyReminder(now), specToPatch(spec, now, tz), now, tz, Math.random);
    const created = await notion.create(m.patch);
    await ctx.reply(`✅ Создано\n${summary({ ...m, reminder: created }, now, tz)}`, {
      parse_mode: "HTML",
      reply_markup: new InlineKeyboard().text("Открыть", `v:${created.id}`).url("Notion", created.url),
    });
  } catch (e) {
    if (e instanceof ParseError) {
      await ctx.reply(`🤔 ${esc(e.message)}\n\nПримеры — в /help`, { parse_mode: "HTML" });
      return;
    }
    throw e;
  }
}

async function editFromText(ctx: Context, notion: Notion, tz: string, id: string, input: string): Promise<void> {
  const now = Date.now();
  try {
    const spec = parseSpec(input, now, tz, false);
    if (spec.kind === null && !spec.text) throw new ParseError("Не понял, что изменить");
    const r = await notion.get(id);
    const m = materialize(r, specToPatch(spec, now, tz), now, tz, Math.random);
    const updated = await notion.update(id, m.patch);
    await ctx.reply(`✏️ Изменено\n${summary({ ...m, reminder: updated }, now, tz)}`, {
      parse_mode: "HTML",
      reply_markup: new InlineKeyboard().text("Открыть", `v:${id}`),
    });
  } catch (e) {
    if (e instanceof ParseError) {
      await ctx.reply(`🤔 ${esc(e.message)}`, { parse_mode: "HTML" });
      return;
    }
    throw e;
  }
}

// ---------- Отображение ----------

async function renderList(notion: Notion, tz: string): Promise<{ text: string; kb: InlineKeyboard }> {
  const all = (await notion.listAll(false)).slice(0, 30);
  const now = Date.now();
  if (!all.length) {
    return { text: "Напоминаний пока нет. Напиши, например: <code>09:00 Принять витамины</code>", kb: new InlineKeyboard() };
  }
  const lines = all.map((r, i) => {
    const icon = r.active ? "🟢" : "⏸";
    const next = r.active && r.nextRun && r.nextRun > now ? ` · ${humanWhen(r.nextRun, now, tz)}` : "";
    return `${i + 1}. ${icon} <b>${esc(displayTitle(r))}</b>\n     ${esc(describe(r, tz))}${next}`;
  });
  const kb = new InlineKeyboard();
  all.forEach((r, i) => {
    kb.text(String(i + 1), `v:${r.id}`);
    if ((i + 1) % 6 === 0) kb.row();
  });
  return { text: `<b>Напоминания</b> (нажми номер, чтобы открыть)\n\n${lines.join("\n")}`, kb };
}

function detailText(r: Reminder, tz: string): string {
  const now = Date.now();
  const lines = [
    `<b>${esc(displayTitle(r))}</b>`,
    r.text && r.text !== r.title ? esc(r.text) : "",
    "",
    `🕒 ${esc(describe(r, tz))}`,
    r.active ? "🟢 активно" : "⏸ на паузе",
    r.nextRun && r.nextRun > now ? `➡️ следующий раз: ${humanWhen(r.nextRun, now, tz)}` : "",
    r.snoozedUntil ? `⏰ отложено до ${humanWhen(r.snoozedUntil, now, tz)}` : "",
    r.tags.length ? `🏷 ${esc(r.tags.join(", "))}` : "",
    "",
    "✏️ Чтобы изменить — <b>ответь на это сообщение</b>: новым расписанием и/или текстом, например <code>пн-пт 08:30</code> или <code>3x 12:00-20:00 Новый текст</code>",
    "",
    `<i>ID: ${r.id}</i>`,
  ];
  return lines.filter((l, i, a) => l !== "" || (a[i - 1] !== "" && i > 0)).join("\n");
}

function detailKb(r: Reminder): InlineKeyboard {
  return new InlineKeyboard()
    .text(r.active ? "⏸ Пауза" : "▶️ Включить", `tg:${r.id}`)
    .text("🗑 Удалить", `dl:${r.id}`)
    .row()
    .url("🔗 Открыть в Notion", r.url)
    .text("« К списку", "ls");
}

async function renderToday(notion: Notion, tz: string): Promise<string> {
  const now = Date.now();
  const today = localParts(now, tz);
  const items: { at: number; title: string }[] = [];
  for (const r of await notion.listAll(true)) {
    const m = materialize(r, {}, now, tz, Math.random);
    if (m.patch.todayRaw !== undefined || m.patch.nextRun !== undefined) {
      await notion.update(r.id, m.patch);
    }
    const title = displayTitle(r);
    if (r.active) {
      for (const at of occurrencesOnDay(m.reminder, today, tz, m.plan)) items.push({ at, title });
    }
    if (r.snoozedUntil && dayKey(localParts(r.snoozedUntil, tz)) === dayKey(today)) {
      items.push({ at: r.snoozedUntil, title: `${title} (отложено)` });
    }
  }
  if (!items.length) return "На сегодня ничего не запланировано 🙂";
  items.sort((a, b) => a.at - b.at);
  const lines = items.map(({ at, title }) => {
    const hm = fmtHM(localParts(at, tz).minutes);
    return at <= now ? `<s>${hm}</s> ✓ ${esc(title)}` : `<b>${hm}</b> ${esc(title)}`;
  });
  return `<b>Сегодня</b>\n\n${lines.join("\n")}`;
}
