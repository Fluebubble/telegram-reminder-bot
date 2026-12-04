// Общая логика: пересчёт плана, отправка по расписанию, описание напоминаний.
import { Api, InlineKeyboard, type ApiClientOptions } from "grammy";
import type { Env, Reminder } from "./types";
import { Notion, applyPatch, type ReminderPatch } from "./notion";
import {
  ensureRandomToday,
  formatToday,
  isDue,
  nextRun,
  parseToday,
  sameMinute,
  type Rng,
  type TodayPlan,
} from "./schedule";
import { WEEKDAYS, fmtHM, humanWhen, localParts } from "./time";

/** Клиент Telegram всегда использует глобальный fetch */
export const tgClient: ApiClientOptions = {
  fetch: ((input: any, init?: any) => fetch(input, init)) as unknown as ApiClientOptions["fetch"],
};

export interface Materialized {
  patch: ReminderPatch;
  reminder: Reminder;
  plan: TodayPlan | null;
  missing: number;
  next: number | null;
}

/**
 * Применяет изменения и досчитывает служебные поля: случайные времена на сегодня
 * и «Следующий запуск». Возвращает полный патч для записи в Notion.
 */
export function materialize(base: Reminder, change: ReminderPatch, now: number, tz: string, rng: Rng): Materialized {
  const patch: ReminderPatch = { ...change };
  let r = applyPatch(base, patch);
  let plan: TodayPlan | null = null;
  let missing = 0;
  if (r.kind === "random" && r.active) {
    const res = ensureRandomToday(r, now, tz, rng);
    plan = res.plan;
    missing = res.missing;
    if (res.changed) patch.todayRaw = formatToday(res.plan);
  } else if (r.kind === "random") {
    plan = parseToday(r.todayRaw);
  }
  r = applyPatch(base, patch);
  const next = nextRun(r, now, tz, plan);
  if (!sameMinute(next, base.nextRun)) patch.nextRun = next;
  r = applyPatch(base, patch);
  return { patch, reminder: r, plan, missing, next };
}

export function emptyReminder(now: number): Reminder {
  return {
    id: "",
    url: "",
    title: "",
    text: "",
    kind: null,
    date: null,
    times: [],
    days: [],
    windowFrom: null,
    windowTo: null,
    count: null,
    gap: null,
    active: true,
    tags: [],
    nextRun: null,
    todayRaw: "",
    lastSent: null,
    snoozedUntil: null,
    createdTime: now,
  };
}

// ---------- Описание ----------

export function esc(s: string): string {
  return s.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;");
}

export function describeDays(days: number[]): string {
  if (days.length === 0 || days.length === 7) return "каждый день";
  const k = days.join(",");
  if (k === "0,1,2,3,4") return "по будням";
  if (k === "5,6") return "по выходным";
  return days.map((d) => WEEKDAYS[d]).join(", ");
}

export function describe(r: Reminder, tz: string): string {
  switch (r.kind) {
    case "once": {
      if (r.date === null) return "⚠️ разово, но дата не указана";
      const p = localParts(r.date, tz);
      return `разово ${String(p.d).padStart(2, "0")}.${String(p.m).padStart(2, "0")}.${p.y} в ${fmtHM(p.minutes)}`;
    }
    case "repeat":
      if (!r.times.length) return "⚠️ повтор, но время не указано";
      return `${r.times.map(fmtHM).join(", ")} · ${describeDays(r.days)}`;
    case "random":
      if (r.windowFrom === null || r.windowTo === null || !r.count) return "⚠️ случайно, но окно/количество не указаны";
      return `${r.count}× случайно ${fmtHM(r.windowFrom)}–${fmtHM(r.windowTo)}, интервал ≥${r.gap ?? 30} мин · ${describeDays(r.days)}`;
    default:
      return "⚠️ тип не выбран";
  }
}

export function displayTitle(r: Reminder): string {
  return r.title || r.text || "Без названия";
}

export function reminderKeyboard(id: string): InlineKeyboard {
  return new InlineKeyboard()
    .text("✅ Готово", `ok:${id}`)
    .row()
    .text("⏰ 10 мин", `sz:10:${id}`)
    .text("1 час", `sz:60:${id}`)
    .text("Завтра", `sz:t:${id}`);
}

export function reminderMessage(r: Reminder): string {
  const title = displayTitle(r);
  if (r.text && r.title && r.text !== r.title) return `🔔 <b>${esc(r.title)}</b>\n${esc(r.text)}`;
  return `🔔 <b>${esc(title)}</b>`;
}

/** Текст «что создано/изменено» для ответа пользователю */
export function summary(m: Materialized, now: number, tz: string): string {
  const r = m.reminder;
  const lines = [`<b>${esc(displayTitle(r))}</b>`, describe(r, tz)];
  if (r.kind === "random" && m.plan) {
    lines.push(
      m.plan.times.length
        ? `Сегодня придёт в: ${m.plan.times.map(fmtHM).join(", ")}`
        : "Сегодня больше не придёт — начну с завтрашнего дня",
    );
    if (m.missing > 0 && m.plan.times.length > 0) {
      lines.push(`⚠️ В оставшееся окно сегодня влезло только ${m.plan.times.length} из ${r.count}`);
    }
  }
  if (!r.active) lines.push("⏸ на паузе");
  else if (m.next !== null) lines.push(`Следующий раз: ${humanWhen(m.next, now, tz)}`);
  return lines.join("\n");
}

// ---------- Отправка по расписанию (cron раз в минуту) ----------

export async function runTick(env: Env, now = Date.now(), rng: Rng = Math.random): Promise<void> {
  if (!env.ALLOWED_CHAT_ID) {
    console.log("ALLOWED_CHAT_ID не задан — отправлять некуда");
    return;
  }
  const tz = env.TIMEZONE;
  const notion = new Notion(env);
  const api = new Api(env.BOT_TOKEN, tgClient);
  const reminders = await notion.listAll(true);

  for (const r of reminders) {
    try {
      const m0 = materialize(r, {}, now, tz, rng);
      const due = isDue(m0.reminder, now, tz, m0.plan);
      const change: ReminderPatch = { ...m0.patch };

      if ((due.schedule || due.snooze) && notion.budget.left >= 2) {
        await api.sendMessage(env.ALLOWED_CHAT_ID, reminderMessage(r), {
          parse_mode: "HTML",
          reply_markup: reminderKeyboard(r.id),
        });
        notion.budget.used++;
        change.lastSent = now;
        if (due.snooze) change.snoozedUntil = null;
        if (due.schedule && r.kind === "once") change.active = false;
      }

      const m = materialize(r, change, now, tz, rng);
      if (Object.keys(m.patch).length && notion.budget.left >= 1) {
        await notion.update(r.id, m.patch);
      }
    } catch (e) {
      console.error(`Ошибка с напоминанием ${r.id}:`, e);
    }
  }
}
