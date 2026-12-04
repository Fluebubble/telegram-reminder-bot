// Разбор короткой записи расписания, например:
//   09:00 Принять витамины
//   пн-пт 09:00, 14:00 Проверить почту
//   завтра 10:30 Позвонить в Jobcenter
//   05.12 14:00 Отправить документы
//   через 20м Достать бельё
//   4x 10:00-21:00 60м Выпить воды
import type { Kind } from "./types";
import { addDays, localParts, parseHM, type LocalDay } from "./time";
import { DEFAULT_GAP } from "./schedule";

export interface ParsedSpec {
  kind: Kind | null; // null = расписание не указано (только текст)
  /** Разово: локальная дата + время, либо абсолютный момент (для «через N») */
  onceDay?: LocalDay;
  onceMinutes?: number;
  onceAt?: number;
  times?: number[];
  days?: number[];
  windowFrom?: number;
  windowTo?: number;
  count?: number;
  gap?: number;
  text: string;
}

export class ParseError extends Error {}

const DAY_PREFIX = ["пн", "вт", "ср", "чт", "пт", "сб", "вс"];

function dayIndex(s: string): number {
  return DAY_PREFIX.indexOf(s.toLowerCase().slice(0, 2));
}

function parseDays(tok: string): number[] | null {
  const t = tok.toLowerCase();
  if (t === "будни") return [0, 1, 2, 3, 4];
  if (t === "выходные") return [5, 6];
  if (t === "ежедневно") return [];
  const out = new Set<number>();
  for (const part of t.split(",").filter(Boolean)) {
    const range = /^([а-я]{2})-([а-я]{2})$/.exec(part);
    if (range) {
      const a = dayIndex(range[1]!);
      const b = dayIndex(range[2]!);
      if (a < 0 || b < 0) return null;
      for (let i = a; ; i = (i + 1) % 7) {
        out.add(i);
        if (i === b) break;
      }
      continue;
    }
    if (!/^[а-я]{2}$/.test(part)) return null;
    const i = dayIndex(part);
    if (i < 0) return null;
    out.add(i);
  }
  return out.size ? [...out].sort((a, b) => a - b) : null;
}

function parseDuration(tok: string): number | null {
  const m = /^(\d+)\s*(м|мин|min|m|ч|h)$/i.exec(tok);
  if (!m) return null;
  const n = Number(m[1]);
  return /^(ч|h)$/i.test(m[2]!) ? n * 60 : n;
}

function parseDate(tok: string, today: LocalDay): LocalDay | null {
  const t = tok.toLowerCase();
  if (t === "сегодня") return today;
  if (t === "завтра") return addDays(today, 1);
  if (t === "послезавтра") return addDays(today, 2);
  const m = /^(\d{1,2})\.(\d{1,2})(?:\.(\d{2,4}))?$/.exec(t);
  if (!m) return null;
  const d = Number(m[1]);
  const mo = Number(m[2]);
  if (d < 1 || d > 31 || mo < 1 || mo > 12) return null;
  let y = m[3] ? Number(m[3]) : today.y;
  if (y < 100) y += 2000;
  // Без года и дата уже прошла — значит следующий год
  if (!m[3] && (mo < today.m || (mo === today.m && d < today.d))) y += 1;
  return { y, m: mo, d };
}

/**
 * @param input  строка после /add (или ответ при редактировании)
 * @param now    текущее время, ms
 * @param requireText  требовать ли текст напоминания
 */
export function parseSpec(input: string, now: number, tz: string, requireText = true): ParsedSpec {
  const today = localParts(now, tz);
  // "09:00, 13:30" → "09:00" "13:30"; "10:00 - 21:00" → "10:00-21:00"
  const normalized = input.trim().replace(/\s*-\s*(?=\d)/g, "-");
  const tokens = normalized.split(/\s+/).filter(Boolean);

  const spec: ParsedSpec = { kind: null, text: "" };
  let date: LocalDay | null = null;
  let afterMinutes: number | null = null;
  const times: number[] = [];
  let i = 0;

  for (; i < tokens.length; i++) {
    const raw = tokens[i]!;
    const tok = raw.replace(/,+$/, "");
    const lower = tok.toLowerCase();

    if (lower === "через" && i + 1 < tokens.length) {
      const dur = parseDuration(tokens[i + 1]!.replace(/,+$/, ""));
      if (dur !== null) {
        afterMinutes = dur;
        i++;
        continue;
      }
      break;
    }
    const cnt = /^(?:(\d+)\s*[xх]|[xх]\s*(\d+))$/i.exec(tok);
    if (cnt) {
      spec.count = Number(cnt[1] ?? cnt[2]);
      continue;
    }
    const win = /^(\d{1,2}[:.]\d{2})-(\d{1,2}[:.]\d{2})$/.exec(tok);
    if (win) {
      const a = parseHM(win[1]!);
      const b = parseHM(win[2]!);
      if (a === null || b === null) throw new ParseError(`Не понял окно «${tok}»`);
      if (b <= a) throw new ParseError("Окно должно быть в пределах одного дня, например 10:00-21:00");
      spec.windowFrom = a;
      spec.windowTo = b;
      continue;
    }
    // время: только с двоеточием/точкой, чтобы «4» в тексте не стало временем
    if (/^\d{1,2}:\d{2}$/.test(tok)) {
      const v = parseHM(tok);
      if (v === null) throw new ParseError(`Не понял время «${tok}»`);
      times.push(v);
      continue;
    }
    const dur = parseDuration(tok);
    if (dur !== null && (spec.count !== undefined || spec.windowFrom !== undefined)) {
      spec.gap = dur;
      continue;
    }
    const d = parseDate(tok, today);
    if (d) {
      date = d;
      continue;
    }
    const days = parseDays(tok);
    if (days) {
      spec.days = days;
      continue;
    }
    break; // дальше — текст
  }

  spec.text = tokens.slice(i).join(" ").trim();

  const isRandom = spec.count !== undefined || spec.windowFrom !== undefined;
  if (afterMinutes !== null) {
    spec.kind = "once";
    spec.onceAt = Math.floor(now / 60000) * 60000 + afterMinutes * 60000;
  } else if (isRandom) {
    if (spec.count === undefined) throw new ParseError("Укажи, сколько раз, например 4x");
    if (spec.windowFrom === undefined) throw new ParseError("Укажи окно, например 10:00-21:00");
    if (spec.count < 1 || spec.count > 50) throw new ParseError("Количество раз — от 1 до 50");
    spec.kind = "random";
    spec.gap ??= DEFAULT_GAP;
  } else if (date) {
    if (times.length > 1) throw new ParseError("Для разового напоминания укажи одно время");
    spec.kind = "once";
    spec.onceDay = date;
    spec.onceMinutes = times[0] ?? 9 * 60;
  } else if (times.length) {
    spec.kind = "repeat";
    spec.times = [...new Set(times)].sort((a, b) => a - b);
  } else if (spec.days) {
    throw new ParseError("Укажи время, например «пн-пт 09:00»");
  }

  if (requireText && !spec.text) throw new ParseError("Не хватает текста напоминания");
  if (requireText && spec.kind === null) throw new ParseError("Не хватает времени. Пример: «09:00 Принять витамины»");
  return spec;
}
