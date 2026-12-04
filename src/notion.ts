// Минимальный клиент Notion API (без SDK — меньше кода в Worker).
import type { Env, Kind, Reminder } from "./types";
import { KIND_LABEL } from "./types";
import { WEEKDAYS, localIso, localToUtc, parseHM, parseTimeList } from "./time";

const API = "https://api.notion.com/v1";
const VERSION = "2025-09-03";

export const P = {
  title: "Название",
  text: "Текст",
  kind: "Тип",
  date: "Дата",
  times: "Время",
  days: "Дни",
  windowFrom: "Окно с",
  windowTo: "Окно до",
  count: "Сколько раз",
  gap: "Интервал, мин",
  active: "Активно",
  tags: "Теги",
  nextRun: "Следующий запуск",
  today: "Сегодня",
  lastSent: "Последняя отправка",
  snoozed: "Отложено до",
} as const;

/** Считает обращения к внешним API: у бесплатного тарифа лимит 50 на вызов. */
export class Budget {
  used = 0;
  constructor(public readonly limit = 45) {}
  get left(): number {
    return this.limit - this.used;
  }
}

export class Notion {
  constructor(
    private env: Env,
    public readonly budget: Budget = new Budget(),
  ) {}

  private async call<T>(method: string, path: string, body?: unknown): Promise<T> {
    this.budget.used++;
    const res = await fetch(`${API}${path}`, {
      method,
      headers: {
        Authorization: `Bearer ${this.env.NOTION_TOKEN}`,
        "Notion-Version": VERSION,
        "Content-Type": "application/json",
      },
      body: body === undefined ? undefined : JSON.stringify(body),
    });
    if (!res.ok) {
      throw new Error(`Notion ${method} ${path}: ${res.status} ${await res.text()}`);
    }
    return (await res.json()) as T;
  }

  async listAll(onlyActive = false): Promise<Reminder[]> {
    const out: Reminder[] = [];
    let cursor: string | undefined;
    for (let page = 0; page < 3; page++) {
      const body: Record<string, unknown> = {
        page_size: 100,
        sorts: [{ timestamp: "created_time", direction: "ascending" }],
      };
      if (onlyActive) {
        body.filter = {
          or: [
            { property: P.active, checkbox: { equals: true } },
            { property: P.snoozed, date: { is_not_empty: true } },
          ],
        };
      }
      if (cursor) body.start_cursor = cursor;
      const res = await this.call<{ results: NotionPage[]; has_more: boolean; next_cursor: string | null }>(
        "POST",
        `/data_sources/${this.env.NOTION_DATA_SOURCE_ID}/query`,
        body,
      );
      for (const p of res.results) out.push(toReminder(p, this.env.TIMEZONE));
      if (!res.has_more || !res.next_cursor) break;
      cursor = res.next_cursor;
    }
    return out;
  }

  async get(id: string): Promise<Reminder> {
    const p = await this.call<NotionPage>("GET", `/pages/${id}`);
    return toReminder(p, this.env.TIMEZONE);
  }

  async update(id: string, patch: ReminderPatch): Promise<Reminder> {
    const p = await this.call<NotionPage>("PATCH", `/pages/${id}`, {
      properties: patchToProps(patch, this.env.TIMEZONE),
    });
    return toReminder(p, this.env.TIMEZONE);
  }

  async create(patch: ReminderPatch): Promise<Reminder> {
    const p = await this.call<NotionPage>("POST", "/pages", {
      parent: { type: "data_source_id", data_source_id: this.env.NOTION_DATA_SOURCE_ID },
      properties: patchToProps(patch, this.env.TIMEZONE),
    });
    return toReminder(p, this.env.TIMEZONE);
  }

  async trash(id: string): Promise<void> {
    await this.call("PATCH", `/pages/${id}`, { in_trash: true });
  }
}

// ---------- Преобразование страниц Notion ----------

interface NotionPage {
  id: string;
  url: string;
  created_time: string;
  properties: Record<string, any>;
}

function plain(prop: any): string {
  const arr = prop?.title ?? prop?.rich_text ?? [];
  return arr.map((t: any) => t.plain_text ?? "").join("").trim();
}

/** Дата из Notion → ms. Без времени — 09:00; без смещения — в поясе time_zone/по умолчанию. */
export function parseNotionDate(date: any, tz: string): number | null {
  const start: string | undefined = date?.start;
  if (!start) return null;
  const dOnly = /^(\d{4})-(\d{2})-(\d{2})$/.exec(start);
  if (dOnly) {
    return localToUtc({ y: +dOnly[1]!, m: +dOnly[2]!, d: +dOnly[3]! }, 9 * 60, date.time_zone ?? tz);
  }
  if (/[zZ]$|[+-]\d{2}:\d{2}$/.test(start)) return Date.parse(start);
  const m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/.exec(start);
  if (!m) return null;
  return localToUtc({ y: +m[1]!, m: +m[2]!, d: +m[3]! }, +m[4]! * 60 + +m[5]!, date.time_zone ?? tz);
}

const KIND_BY_LABEL: Record<string, Kind> = { Разово: "once", Повтор: "repeat", Случайно: "random" };

export function toReminder(p: NotionPage, tz: string): Reminder {
  const pr = p.properties;
  const days: number[] = (pr[P.days]?.multi_select ?? [])
    .map((o: any) => WEEKDAYS.indexOf(o.name))
    .filter((i: number) => i >= 0);
  return {
    id: p.id.replace(/-/g, ""),
    url: p.url,
    title: plain(pr[P.title]),
    text: plain(pr[P.text]),
    kind: KIND_BY_LABEL[pr[P.kind]?.select?.name ?? ""] ?? null,
    date: parseNotionDate(pr[P.date]?.date, tz),
    times: parseTimeList(plain(pr[P.times])) ?? [],
    days: days.sort((a, b) => a - b),
    windowFrom: parseHM(plain(pr[P.windowFrom])),
    windowTo: parseHM(plain(pr[P.windowTo])),
    count: pr[P.count]?.number ?? null,
    gap: pr[P.gap]?.number ?? null,
    active: pr[P.active]?.checkbox ?? false,
    tags: (pr[P.tags]?.multi_select ?? []).map((o: any) => o.name),
    nextRun: parseNotionDate(pr[P.nextRun]?.date, tz),
    todayRaw: plain(pr[P.today]),
    lastSent: parseNotionDate(pr[P.lastSent]?.date, tz),
    snoozedUntil: parseNotionDate(pr[P.snoozed]?.date, tz),
    createdTime: Date.parse(p.created_time),
  };
}

// ---------- Запись ----------

export interface ReminderPatch {
  title?: string;
  text?: string;
  kind?: Kind | null;
  date?: number | null;
  times?: number[];
  days?: number[];
  windowFrom?: number | null;
  windowTo?: number | null;
  count?: number | null;
  gap?: number | null;
  active?: boolean;
  nextRun?: number | null;
  todayRaw?: string;
  lastSent?: number | null;
  snoozedUntil?: number | null;
}

const rt = (s: string) => ({ rich_text: s ? [{ text: { content: s.slice(0, 2000) } }] : [] });
const hm = (m: number | null | undefined) =>
  m === null || m === undefined ? "" : `${String(Math.floor(m / 60)).padStart(2, "0")}:${String(m % 60).padStart(2, "0")}`;
const localDate = (ms: number | null, tz: string) =>
  ms === null ? { date: null } : { date: { start: localIso(ms, tz), time_zone: tz } };

export function patchToProps(p: ReminderPatch, tz: string): Record<string, unknown> {
  const o: Record<string, unknown> = {};
  if (p.title !== undefined) o[P.title] = { title: [{ text: { content: p.title.slice(0, 200) } }] };
  if (p.text !== undefined) o[P.text] = rt(p.text);
  if (p.kind !== undefined) o[P.kind] = { select: p.kind ? { name: KIND_LABEL[p.kind] } : null };
  if (p.date !== undefined) o[P.date] = localDate(p.date, tz);
  if (p.times !== undefined) o[P.times] = rt(p.times.map(hm).join(", "));
  if (p.days !== undefined) o[P.days] = { multi_select: p.days.map((d) => ({ name: WEEKDAYS[d] })) };
  if (p.windowFrom !== undefined) o[P.windowFrom] = rt(hm(p.windowFrom));
  if (p.windowTo !== undefined) o[P.windowTo] = rt(hm(p.windowTo));
  if (p.count !== undefined) o[P.count] = { number: p.count };
  if (p.gap !== undefined) o[P.gap] = { number: p.gap };
  if (p.active !== undefined) o[P.active] = { checkbox: p.active };
  if (p.nextRun !== undefined) o[P.nextRun] = localDate(p.nextRun, tz);
  if (p.todayRaw !== undefined) o[P.today] = rt(p.todayRaw);
  if (p.lastSent !== undefined)
    o[P.lastSent] = p.lastSent === null ? { date: null } : { date: { start: new Date(p.lastSent).toISOString() } };
  if (p.snoozedUntil !== undefined) o[P.snoozed] = localDate(p.snoozedUntil, tz);
  return o;
}

/** Применяет патч к объекту в памяти (чтобы не перечитывать страницу). */
export function applyPatch(r: Reminder, p: ReminderPatch): Reminder {
  const out = { ...r };
  for (const [k, v] of Object.entries(p)) {
    if (v !== undefined) (out as any)[k] = v;
  }
  return out;
}

