import { afterEach, describe, expect, it, vi } from "vitest";
import { runTick } from "../src/core";
import { createBot } from "../src/bot";
import { localToUtc } from "../src/time";
import type { Env } from "../src/types";

const TZ = "Europe/Berlin";
const env: Env = {
  BOT_TOKEN: "123:abc",
  NOTION_TOKEN: "secret",
  NOTION_DATA_SOURCE_ID: "ds",
  WEBHOOK_SECRET: "w",
  ALLOWED_CHAT_ID: "777",
  TIMEZONE: TZ,
};
const at = (h: number, m = 0) => localToUtc({ y: 2026, m: 12, d: 4 }, h * 60 + m, TZ);
const txt = (s: string) => ({ rich_text: s ? [{ plain_text: s }] : [] });

function page(id: string, props: Record<string, any>) {
  return {
    id,
    url: `https://notion.so/${id}`,
    created_time: "2026-12-01T00:00:00.000Z",
    properties: {
      Название: { title: [{ plain_text: props.title ?? "T" }] },
      Текст: txt(props.text ?? ""),
      Тип: { select: props.kind ? { name: props.kind } : null },
      Дата: { date: props.date ?? null },
      Время: txt(props.times ?? ""),
      Дни: { multi_select: (props.days ?? []).map((n: string) => ({ name: n })) },
      "Окно с": txt(props.from ?? ""),
      "Окно до": txt(props.to ?? ""),
      "Сколько раз": { number: props.count ?? null },
      "Интервал, мин": { number: props.gap ?? null },
      Активно: { checkbox: props.active ?? true },
      Теги: { multi_select: [] },
      "Следующий запуск": { date: null },
      Сегодня: txt(props.today ?? ""),
      "Последняя отправка": { date: null },
      "Отложено до": { date: null },
    },
  };
}

function mockFetch(pages: any[]) {
  const calls: { url: string; method: string; body: any }[] = [];
  const fn = vi.fn(async (input: any, init?: any) => {
    const url = typeof input === "string" ? input : input.url;
    const method = init?.method ?? "GET";
    const body = init?.body ? JSON.parse(init.body) : undefined;
    calls.push({ url, method, body });
    if (url.includes("/query")) return Response.json({ results: pages, has_more: false, next_cursor: null });
    if (url.includes("api.notion.com/v1/pages")) {
      const id = url.split("/pages/")[1] ?? "newpage-0000-0000-0000-000000000000";
      return Response.json(page(id.padEnd(32, "0"), { title: "New" }));
    }
    if (url.includes("api.telegram.org")) {
      return Response.json({ ok: true, result: { message_id: 1, date: 0, chat: { id: 777, type: "private" } } });
    }
    throw new Error("unexpected " + url);
  });
  vi.stubGlobal("fetch", fn);
  return calls;
}

afterEach(() => vi.unstubAllGlobals());

describe("runTick", () => {
  it("отправляет повтор в нужное время и записывает отправку", async () => {
    const calls = mockFetch([page("a".repeat(32), { kind: "Повтор", times: "09:00, 14:00", title: "Почта" })]);
    await runTick(env, at(9, 0));
    const tg = calls.filter((c) => c.url.includes("sendMessage"));
    expect(tg).toHaveLength(1);
    expect(tg[0]!.body.chat_id).toBe("777");
    expect(tg[0]!.body.text).toContain("Почта");
    const upd = calls.find((c) => c.method === "PATCH")!;
    expect(upd.body.properties["Последняя отправка"].date.start).toBe(new Date(at(9)).toISOString());
    expect(upd.body.properties["Следующий запуск"].date.start).toBe("2026-12-04T14:00:00");
  });

  it("ничего не шлёт не вовремя", async () => {
    const calls = mockFetch([page("a".repeat(32), { kind: "Повтор", times: "09:00" })]);
    await runTick(env, at(10, 0));
    expect(calls.filter((c) => c.url.includes("sendMessage"))).toHaveLength(0);
  });

  it("разовое: шлёт и выключает", async () => {
    const calls = mockFetch([
      page("b".repeat(32), { kind: "Разово", date: { start: "2026-12-04T12:00:00.000+01:00" } }),
    ]);
    await runTick(env, at(12, 0));
    expect(calls.filter((c) => c.url.includes("sendMessage"))).toHaveLength(1);
    const upd = calls.find((c) => c.method === "PATCH")!;
    expect(upd.body.properties["Активно"].checkbox).toBe(false);
  });

  it("случайное: генерирует план на сегодня и пишет его в Notion", async () => {
    const calls = mockFetch([page("c".repeat(32), { kind: "Случайно", from: "10:00", to: "21:00", count: 4, gap: 60 })]);
    await runTick(env, at(8, 0));
    const upd = calls.find((c) => c.method === "PATCH")!;
    expect(upd.body.properties["Сегодня"].rich_text[0].text.content).toMatch(/^2026-12-04 \[10:00-21:00×4\/60\]: \d\d:\d\d, /);
  });
});

describe("bot", () => {
  const update = (text: string, chatId = 777) => ({
    update_id: 1,
    message: {
      message_id: 5,
      date: 0,
      text,
      chat: { id: chatId, type: "private" },
      from: { id: chatId, is_bot: false, first_name: "A" },
      ...(text.startsWith("/") ? { entities: [{ type: "bot_command", offset: 0, length: text.split(" ")[0]!.length }] } : {}),
    },
  });
  const botInfo = {
    id: 1, is_bot: true as const, first_name: "B", username: "b_bot", can_join_groups: true,
    can_read_all_group_messages: false, supports_inline_queries: false, can_connect_to_business: false,
    has_main_web_app: false,
  };

  it("создаёт напоминание из обычного текста", async () => {
    const calls = mockFetch([]);
    const bot = createBot(env);
    bot.botInfo = botInfo as any;
    await bot.handleUpdate(update("пн-пт 09:00, 14:00 Проверить почту") as any);
    const create = calls.find((c) => c.method === "POST" && c.url.endsWith("/v1/pages"))!;
    expect(create.body.parent).toEqual({ type: "data_source_id", data_source_id: "ds" });
    expect(create.body.properties["Время"].rich_text[0].text.content).toBe("09:00, 14:00");
    expect(create.body.properties["Дни"].multi_select.map((o: any) => o.name)).toEqual(["Пн", "Вт", "Ср", "Чт", "Пт"]);
    const reply = calls.find((c) => c.url.includes("sendMessage"))!;
    expect(reply.body.text).toContain("Создано");
  });

  it("игнорирует чужих", async () => {
    const calls = mockFetch([]);
    const bot = createBot(env);
    bot.botInfo = botInfo as any;
    await bot.handleUpdate(update("09:00 Тест", 999) as any);
    expect(calls).toHaveLength(0);
  });

  it("/list показывает напоминания", async () => {
    const calls = mockFetch([page("a".repeat(32), { kind: "Повтор", times: "09:00", title: "Почта" })]);
    const bot = createBot(env);
    bot.botInfo = botInfo as any;
    await bot.handleUpdate(update("/list") as any);
    const reply = calls.find((c) => c.url.includes("sendMessage"))!;
    expect(reply.body.text).toContain("Почта");
    expect(reply.body.text).toContain("09:00 · каждый день");
  });
});
