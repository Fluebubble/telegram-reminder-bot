// Чистая логика расписания: без сети, легко тестируется.
import type { Reminder } from "./types";
import {
  addDays,
  dayKey,
  fmtHM,
  localParts,
  localToUtc,
  type LocalDay,
} from "./time";

/** Сколько минут после запланированного времени напоминание ещё можно отправить
 *  (если cron пропустил минуту или Worker перезапускался). */
export const GRACE_MIN = 15;
/** Разовое напоминание отправим с опозданием не больше чем на сутки. */
export const ONCE_GRACE_MIN = 24 * 60;
export const DEFAULT_GAP = 30;

export type Rng = () => number;

// ---------- Случайные напоминания ----------

export function randomSignature(r: Pick<Reminder, "windowFrom" | "windowTo" | "count" | "gap">): string {
  return `${fmtHM(r.windowFrom ?? 0)}-${fmtHM(r.windowTo ?? 0)}×${r.count ?? 0}/${r.gap ?? DEFAULT_GAP}`;
}

export interface TodayPlan {
  day: string;
  sig: string;
  times: number[];
}

/** Формат поля «Сегодня»: "2026-12-04 [10:00-21:00×4/60]: 11:23, 14:05" */
export function formatToday(p: TodayPlan): string {
  const list = p.times.length ? p.times.map(fmtHM).join(", ") : "—";
  return `${p.day} [${p.sig}]: ${list}`;
}

export function parseToday(raw: string): TodayPlan | null {
  const m = /^(\d{4}-\d{2}-\d{2}) \[([^\]]*)\]: (.*)$/.exec(raw.trim());
  if (!m) return null;
  const times: number[] = [];
  for (const t of m[3]!.split(",")) {
    const mm = /^\s*(\d{2}):(\d{2})\s*$/.exec(t);
    if (mm) times.push(Number(mm[1]) * 60 + Number(mm[2]));
  }
  return { day: m[1]!, sig: m[2]!, times };
}

/**
 * Случайно выбирает до `count` времён в [start, to] с минимальным интервалом `gap`.
 * Распределение равномерное: берём k точек в укороченном отрезке и «раздвигаем» их.
 */
export function generateRandomTimes(
  start: number,
  to: number,
  count: number,
  gap: number,
  rng: Rng,
): number[] {
  if (count <= 0 || to < start) return [];
  const len = to - start;
  const fit = gap > 0 ? Math.floor(len / gap) + 1 : len + 1;
  const k = Math.min(count, fit);
  const free = len - (k - 1) * gap;
  const pts: number[] = [];
  for (let i = 0; i < k; i++) pts.push(Math.floor(rng() * (free + 1)));
  pts.sort((a, b) => a - b);
  return pts.map((p, i) => start + p + i * gap);
}

function dayAllowed(r: Reminder, weekday: number): boolean {
  return r.days.length === 0 || r.days.includes(weekday);
}

export interface RandomResult {
  plan: TodayPlan;
  /** Нужно записать новое значение поля «Сегодня» */
  changed: boolean;
  /** Сколько времён не поместилось в оставшееся окно */
  missing: number;
}

/**
 * Возвращает случайные времена на сегодня. Если плана на сегодня нет или настройки
 * изменились — генерирует новый на ОСТАВШУЮСЯ часть окна (можно создавать в любой момент).
 */
export function ensureRandomToday(r: Reminder, now: number, tz: string, rng: Rng): RandomResult {
  const p = localParts(now, tz);
  const day = dayKey(p);
  const sig = randomSignature(r);
  const existing = parseToday(r.todayRaw);
  if (existing && existing.day === day && existing.sig === sig) {
    return { plan: existing, changed: false, missing: 0 };
  }
  let times: number[] = [];
  let missing = 0;
  if (r.windowFrom !== null && r.windowTo !== null && r.count && dayAllowed(r, p.weekday)) {
    const start = Math.max(r.windowFrom, p.minutes + 1);
    times = generateRandomTimes(start, r.windowTo, r.count, r.gap ?? DEFAULT_GAP, rng);
    missing = start <= r.windowTo ? r.count - times.length : 0;
  }
  return { plan: { day, sig, times }, changed: true, missing };
}

// ---------- Общее ----------

/** Все запланированные моменты на указанный локальный день (без учёта «отложено»). */
export function occurrencesOnDay(
  r: Reminder,
  day: LocalDay,
  tz: string,
  randomPlan: TodayPlan | null,
): number[] {
  const wd = (new Date(Date.UTC(day.y, day.m - 1, day.d)).getUTCDay() + 6) % 7;
  if (r.kind === "once") {
    if (r.date === null) return [];
    return dayKey(localParts(r.date, tz)) === dayKey(day) ? [r.date] : [];
  }
  if (r.kind === "repeat") {
    if (!dayAllowed(r, wd)) return [];
    return r.times.map((t) => localToUtc(day, t, tz));
  }
  if (r.kind === "random") {
    if (!randomPlan || randomPlan.day !== dayKey(day)) return [];
    return randomPlan.times.map((t) => localToUtc(day, t, tz));
  }
  return [];
}

export interface DueResult {
  schedule: boolean;
  snooze: boolean;
}

export function isDue(r: Reminder, now: number, tz: string, randomPlan: TodayPlan | null): DueResult {
  const snooze = r.snoozedUntil !== null && r.snoozedUntil <= now;
  if (!r.active || !r.kind) return { schedule: false, snooze };

  if (r.kind === "once") {
    const d = r.date;
    const schedule =
      d !== null &&
      d <= now &&
      now - d <= ONCE_GRACE_MIN * 60000 &&
      (r.lastSent === null || r.lastSent < d);
    return { schedule, snooze };
  }

  const today = localParts(now, tz);
  // Учитываем и вчерашний день — на случай напоминания в 23:59 и проверки в 00:01
  const candidates = [
    ...occurrencesOnDay(r, addDays(today, -1), tz, randomPlan),
    ...occurrencesOnDay(r, today, tz, randomPlan),
  ];
  const floor = Math.max(r.lastSent ?? -Infinity, r.createdTime - 60000);
  const schedule = candidates.some((t) => t <= now && now - t <= GRACE_MIN * 60000 && t > floor);
  return { schedule, snooze };
}

/** Ближайший будущий запуск (для поля «Следующий запуск»). */
export function nextRun(r: Reminder, now: number, tz: string, randomPlan: TodayPlan | null): number | null {
  const options: number[] = [];
  if (r.snoozedUntil !== null && r.snoozedUntil > now) options.push(r.snoozedUntil);

  if (r.active && r.kind) {
    if (r.kind === "once") {
      if (r.date !== null && r.date > now) options.push(r.date);
    } else {
      const today = localParts(now, tz);
      const limit = r.kind === "random" ? 1 : 8; // для случайных известно только «сегодня»
      for (let i = 0; i < limit; i++) {
        const day = addDays(today, i);
        const next = occurrencesOnDay(r, day, tz, randomPlan).filter((t) => t > now);
        if (next.length) {
          options.push(Math.min(...next));
          break;
        }
      }
    }
  }
  return options.length ? Math.min(...options) : null;
}

export function sameMinute(a: number | null, b: number | null): boolean {
  if (a === null || b === null) return a === b;
  return Math.floor(a / 60000) === Math.floor(b / 60000);
}
