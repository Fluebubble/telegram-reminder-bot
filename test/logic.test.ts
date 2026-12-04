import { describe, expect, it } from "vitest";
import { localParts, localToUtc, fmtHM, parseTimeList } from "../src/time";
import {
  ensureRandomToday,
  formatToday,
  generateRandomTimes,
  isDue,
  nextRun,
  parseToday,
} from "../src/schedule";
import { parseSpec, ParseError } from "../src/parse";
import { emptyReminder, materialize } from "../src/core";
import { parseNotionDate } from "../src/notion";
import type { Reminder } from "../src/types";

const TZ = "Europe/Berlin";
const at = (y: number, m: number, d: number, h: number, min = 0) => localToUtc({ y, m, d }, h * 60 + min, TZ);
const seeded = (seed = 42) => () => {
  seed = (seed * 1103515245 + 12345) % 2 ** 31;
  return seed / 2 ** 31;
};
const rem = (p: Partial<Reminder>): Reminder => ({ ...emptyReminder(at(2026, 12, 1, 0)), id: "x".repeat(32), ...p });

describe("time", () => {
  it("переводит локальное время в UTC зимой и летом", () => {
    expect(new Date(at(2026, 12, 4, 9)).toISOString()).toBe("2026-12-04T08:00:00.000Z");
    expect(new Date(at(2026, 7, 4, 9)).toISOString()).toBe("2026-07-04T07:00:00.000Z");
  });
  it("переход на летнее время (29.03.2026)", () => {
    expect(new Date(at(2026, 3, 29, 12)).toISOString()).toBe("2026-03-29T10:00:00.000Z");
    expect(localParts(at(2026, 3, 29, 12), TZ).minutes).toBe(12 * 60);
  });
  it("день недели", () => {
    expect(localParts(at(2026, 12, 4, 12), TZ).weekday).toBe(4); // пятница
  });
  it("список времён", () => {
    expect(parseTimeList("13:30, 9:00 18:00")).toEqual([540, 810, 1080]);
    expect(parseTimeList("25:00")).toBeNull();
  });
});

describe("случайные времена", () => {
  it("соблюдает окно и интервал", () => {
    for (let s = 1; s < 200; s++) {
      const t = generateRandomTimes(600, 1260, 4, 60, seeded(s));
      expect(t).toHaveLength(4);
      expect(t[0]!).toBeGreaterThanOrEqual(600);
      expect(t[3]!).toBeLessThanOrEqual(1260);
      for (let i = 1; i < t.length; i++) expect(t[i]! - t[i - 1]!).toBeGreaterThanOrEqual(60);
    }
  });
  it("ставит сколько влезает", () => {
    expect(generateRandomTimes(1200, 1260, 4, 60, seeded())).toHaveLength(2);
    expect(generateRandomTimes(1300, 1260, 4, 60, seeded())).toHaveLength(0);
  });
  it("создание посреди дня — только оставшаяся часть окна", () => {
    const now = at(2026, 12, 4, 15, 0);
    const r = rem({ kind: "random", windowFrom: 600, windowTo: 1260, count: 4, gap: 60 });
    const res = ensureRandomToday(r, now, TZ, seeded());
    expect(res.changed).toBe(true);
    expect(res.plan.times).toHaveLength(4);
    expect(Math.min(...res.plan.times)).toBeGreaterThan(15 * 60);
    expect(res.plan.day).toBe("2026-12-04");
  });
  it("не перегенерирует, пока настройки те же; перегенерирует при изменении", () => {
    const now = at(2026, 12, 4, 8, 0);
    const r = rem({ kind: "random", windowFrom: 600, windowTo: 1260, count: 3, gap: 60 });
    const first = ensureRandomToday(r, now, TZ, seeded());
    const r2 = { ...r, todayRaw: formatToday(first.plan) };
    expect(ensureRandomToday(r2, now + 3600e3, TZ, seeded(7)).changed).toBe(false);
    expect(ensureRandomToday({ ...r2, count: 5 }, now, TZ, seeded(7)).changed).toBe(true);
    expect(ensureRandomToday(r2, at(2026, 12, 5, 0, 5), TZ, seeded(7)).changed).toBe(true);
  });
  it("формат поля «Сегодня» читается обратно", () => {
    const p = { day: "2026-12-04", sig: "10:00-21:00×4/60", times: [683, 845] };
    expect(parseToday(formatToday(p))).toEqual(p);
  });
  it("ждёт окна, если в нерабочий день", () => {
    const now = at(2026, 12, 5, 8, 0); // суббота
    const r = rem({ kind: "random", windowFrom: 600, windowTo: 1260, count: 3, gap: 60, days: [0, 1, 2, 3, 4] });
    expect(ensureRandomToday(r, now, TZ, seeded()).plan.times).toEqual([]);
  });
});

describe("isDue / nextRun", () => {
  const repeat = rem({ kind: "repeat", times: [540, 840], days: [0, 1, 2, 3, 4] });
  it("срабатывает в нужную минуту и не дублирует", () => {
    const t = at(2026, 12, 4, 9, 0);
    expect(isDue(repeat, t, TZ, null).schedule).toBe(true);
    expect(isDue({ ...repeat, lastSent: t }, t + 60e3, TZ, null).schedule).toBe(false);
    expect(isDue(repeat, at(2026, 12, 4, 8, 59), TZ, null).schedule).toBe(false);
  });
  it("догоняет пропущенную минуту, но не старьё", () => {
    expect(isDue(repeat, at(2026, 12, 4, 9, 10), TZ, null).schedule).toBe(true);
    expect(isDue(repeat, at(2026, 12, 4, 9, 30), TZ, null).schedule).toBe(false);
  });
  it("не срабатывает в выходной", () => {
    expect(isDue(repeat, at(2026, 12, 5, 9, 0), TZ, null).schedule).toBe(false);
  });
  it("следующий запуск: в пятницу вечером → понедельник 09:00", () => {
    expect(nextRun(repeat, at(2026, 12, 4, 15, 0), TZ, null)).toBe(at(2026, 12, 7, 9, 0));
    expect(nextRun(repeat, at(2026, 12, 4, 10, 0), TZ, null)).toBe(at(2026, 12, 4, 14, 0));
  });
  it("разовое", () => {
    const once = rem({ kind: "once", date: at(2026, 12, 5, 12) });
    expect(isDue(once, at(2026, 12, 5, 11, 59), TZ, null).schedule).toBe(false);
    expect(isDue(once, at(2026, 12, 5, 12), TZ, null).schedule).toBe(true);
    expect(isDue({ ...once, lastSent: at(2026, 12, 5, 12) }, at(2026, 12, 5, 12, 1), TZ, null).schedule).toBe(false);
  });
  it("на паузе не шлёт, но отложенное — шлёт", () => {
    const paused = { ...repeat, active: false, snoozedUntil: at(2026, 12, 4, 9) };
    const d = isDue(paused, at(2026, 12, 4, 9), TZ, null);
    expect(d).toEqual({ schedule: false, snooze: true });
  });
  it("повтор, созданный после времени срабатывания, не шлёт сразу", () => {
    const r = { ...repeat, createdTime: at(2026, 12, 4, 9, 5) };
    expect(isDue(r, at(2026, 12, 4, 9, 6), TZ, null).schedule).toBe(false);
  });
});

describe("materialize", () => {
  it("генерирует план и следующий запуск для нового случайного", () => {
    const now = at(2026, 12, 4, 19, 59);
    const m = materialize(
      emptyReminder(now),
      { kind: "random", windowFrom: 600, windowTo: 1260, count: 4, gap: 60, title: "Вода" },
      now,
      TZ,
      seeded(),
    );
    expect(m.plan!.times.length).toBe(2); // 20:00–21:00 вмещает 2 раза по 60 мин
    expect(m.missing).toBe(2);
    expect(m.patch.todayRaw).toMatch(/^2026-12-04 \[10:00-21:00×4\/60\]: /);
    expect(m.next).toBe(localToUtc({ y: 2026, m: 12, d: 4 }, m.plan!.times[0]!, TZ));
  });
});

describe("parseSpec", () => {
  const now = at(2026, 12, 4, 20, 30); // пятница
  it("ежедневно", () => {
    const s = parseSpec("09:00 Принять витамины", now, TZ);
    expect(s).toMatchObject({ kind: "repeat", times: [540], text: "Принять витамины" });
  });
  it("несколько времён и дни", () => {
    const s = parseSpec("пн-пт 09:00, 14:00 Проверить почту", now, TZ);
    expect(s).toMatchObject({ kind: "repeat", times: [540, 840], days: [0, 1, 2, 3, 4], text: "Проверить почту" });
    expect(parseSpec("пн,ср,пт 19:00 Спорт", now, TZ).days).toEqual([0, 2, 4]);
    expect(parseSpec("сб-пн 10:00 X", now, TZ).days).toEqual([0, 5, 6]);
  });
  it("разово", () => {
    expect(parseSpec("завтра 10:30 Позвонить", now, TZ)).toMatchObject({
      kind: "once",
      onceDay: { y: 2026, m: 12, d: 5 },
      onceMinutes: 630,
    });
    expect(parseSpec("05.01 14:00 Документы", now, TZ).onceDay).toEqual({ y: 2027, m: 1, d: 5 });
    expect(parseSpec("через 20м Бельё", now, TZ).onceAt).toBe(now + 20 * 60e3);
    expect(parseSpec("через 2ч Бельё", now, TZ).onceAt).toBe(now + 120 * 60e3);
  });
  it("случайно", () => {
    expect(parseSpec("4x 10:00-21:00 60м Выпить воды", now, TZ)).toMatchObject({
      kind: "random",
      count: 4,
      windowFrom: 600,
      windowTo: 1260,
      gap: 60,
      text: "Выпить воды",
    });
    expect(parseSpec("3х 10:00 - 18:00 Размяться", now, TZ)).toMatchObject({ count: 3, gap: 30, text: "Размяться" });
  });
  it("число в тексте не путается со временем", () => {
    expect(parseSpec("09:00 Выпить 2 таблетки", now, TZ).text).toBe("Выпить 2 таблетки");
  });
  it("ошибки", () => {
    expect(() => parseSpec("Просто текст", now, TZ)).toThrow(ParseError);
    expect(() => parseSpec("09:00", now, TZ)).toThrow(ParseError);
    expect(() => parseSpec("4x Вода", now, TZ)).toThrow(ParseError);
    expect(() => parseSpec("4x 21:00-10:00 Вода", now, TZ)).toThrow(ParseError);
  });
  it("при редактировании можно без текста или только текст", () => {
    expect(parseSpec("пн-пт 08:30", now, TZ, false)).toMatchObject({ kind: "repeat", text: "" });
    expect(parseSpec("Новый текст", now, TZ, false)).toMatchObject({ kind: null, text: "Новый текст" });
  });
});

describe("даты Notion", () => {
  it("разные форматы", () => {
    expect(parseNotionDate({ start: "2026-12-05T12:00:00.000+01:00" }, TZ)).toBe(at(2026, 12, 5, 12));
    expect(parseNotionDate({ start: "2026-12-05T12:00:00", time_zone: TZ }, TZ)).toBe(at(2026, 12, 5, 12));
    expect(parseNotionDate({ start: "2026-12-05" }, TZ)).toBe(at(2026, 12, 5, 9));
    expect(parseNotionDate(null, TZ)).toBeNull();
  });
  it("fmtHM", () => expect(fmtHM(545)).toBe("09:05"));
});
