// Работа с часовыми поясами без внешних библиотек.
// «Локальное» время = время в поясе TIMEZONE (по умолчанию Europe/Berlin).

export interface LocalDay {
  y: number;
  m: number; // 1-12
  d: number;
}

export interface LocalParts extends LocalDay {
  minutes: number; // минуты от начала суток, 0..1439
  weekday: number; // 0 = Пн ... 6 = Вс
}

export const WEEKDAYS = ["Пн", "Вт", "Ср", "Чт", "Пт", "Сб", "Вс"] as const;
export type Weekday = (typeof WEEKDAYS)[number];

const formatters = new Map<string, Intl.DateTimeFormat>();

function formatter(tz: string): Intl.DateTimeFormat {
  let f = formatters.get(tz);
  if (!f) {
    f = new Intl.DateTimeFormat("en-US", {
      timeZone: tz,
      year: "numeric",
      month: "2-digit",
      day: "2-digit",
      hour: "2-digit",
      minute: "2-digit",
      weekday: "short",
      hourCycle: "h23",
    });
    formatters.set(tz, f);
  }
  return f;
}

const WD_EN = ["Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"];

// Кэш: Intl медленный, а у бесплатного Worker всего 10 мс CPU на вызов
const partsCache = new Map<string, LocalParts>();

export function localParts(ms: number, tz: string): LocalParts {
  const key = `${tz}|${Math.floor(ms / 60000)}`;
  const hit = partsCache.get(key);
  if (hit) return { ...hit };
  if (partsCache.size > 5000) partsCache.clear();
  const res = computeParts(ms, tz);
  partsCache.set(key, res);
  return { ...res };
}

function computeParts(ms: number, tz: string): LocalParts {
  const parts = formatter(tz).formatToParts(new Date(ms));
  const get = (t: string) => parts.find((p) => p.type === t)?.value ?? "0";
  const hh = Number(get("hour")) % 24;
  return {
    y: Number(get("year")),
    m: Number(get("month")),
    d: Number(get("day")),
    minutes: hh * 60 + Number(get("minute")),
    weekday: WD_EN.indexOf(get("weekday")),
  };
}

/** Смещение пояса относительно UTC в минутах в момент ms. */
function offsetMinutes(ms: number, tz: string): number {
  const p = localParts(ms, tz);
  const asUtc = Date.UTC(p.y, p.m - 1, p.d, 0, p.minutes);
  const floored = Math.floor(ms / 60000) * 60000;
  return Math.round((asUtc - floored) / 60000);
}

/** Локальные дата + минуты → момент времени (ms UTC). */
export function localToUtc(day: LocalDay, minutes: number, tz: string): number {
  const guess = Date.UTC(day.y, day.m - 1, day.d, 0, minutes);
  let result = guess - offsetMinutes(guess, tz) * 60000;
  // Повторная проверка — на случай перехода на летнее/зимнее время
  const off2 = offsetMinutes(result, tz);
  result = guess - off2 * 60000;
  return result;
}

export function addDays(day: LocalDay, n: number): LocalDay {
  const dt = new Date(Date.UTC(day.y, day.m - 1, day.d + n));
  return { y: dt.getUTCFullYear(), m: dt.getUTCMonth() + 1, d: dt.getUTCDate() };
}

export function weekdayOf(day: LocalDay): number {
  const js = new Date(Date.UTC(day.y, day.m - 1, day.d)).getUTCDay(); // 0 = Вс
  return (js + 6) % 7;
}

const pad = (n: number) => String(n).padStart(2, "0");

export function dayKey(day: LocalDay): string {
  return `${day.y}-${pad(day.m)}-${pad(day.d)}`;
}

export function parseDayKey(s: string): LocalDay | null {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(s.trim());
  if (!m) return null;
  return { y: Number(m[1]), m: Number(m[2]), d: Number(m[3]) };
}

export function fmtHM(minutes: number): string {
  return `${pad(Math.floor(minutes / 60))}:${pad(minutes % 60)}`;
}

/** "9:05", "09:05", "9.05", "9" → минуты; иначе null */
export function parseHM(s: string): number | null {
  const m = /^\s*(\d{1,2})(?:[:.](\d{2}))?\s*$/.exec(s);
  if (!m) return null;
  const h = Number(m[1]);
  const min = m[2] ? Number(m[2]) : 0;
  if (h > 23 || min > 59) return null;
  return h * 60 + min;
}

/** Список времён "09:00, 13:30 18:00" → отсортированные уникальные минуты */
export function parseTimeList(s: string): number[] | null {
  const items = s.split(/[,;\s]+/).filter(Boolean);
  if (items.length === 0) return null;
  const out: number[] = [];
  for (const it of items) {
    const v = parseHM(it);
    if (v === null) return null;
    out.push(v);
  }
  return [...new Set(out)].sort((a, b) => a - b);
}

/** Локальное ISO без смещения, для поля даты Notion с time_zone */
export function localIso(ms: number, tz: string): string {
  const p = localParts(ms, tz);
  return `${dayKey(p)}T${fmtHM(p.minutes)}:00`;
}

/** Человеческое представление момента: "сегодня 14:05", "завтра 09:00", "06.12 09:00" */
export function humanWhen(ms: number, nowMs: number, tz: string): string {
  const p = localParts(ms, tz);
  const n = localParts(nowMs, tz);
  const hm = fmtHM(p.minutes);
  if (dayKey(p) === dayKey(n)) return `сегодня ${hm}`;
  if (dayKey(p) === dayKey(addDays(n, 1))) return `завтра ${hm}`;
  return `${pad(p.d)}.${pad(p.m)} ${hm}`;
}
