import { Api, webhookCallback } from "grammy";
import { createBot } from "./bot";
import { runTick, tgClient } from "./core";
import type { Env } from "./types";

export default {
  async fetch(request: Request, env: Env): Promise<Response> {
    const url = new URL(request.url);

    // Telegram присылает сюда обновления
    if (request.method === "POST" && url.pathname === "/webhook") {
      const bot = createBot(env);
      return webhookCallback(bot, "cloudflare-mod", { secretToken: env.WEBHOOK_SECRET })(request);
    }

    // Одноразовая настройка: открой https://<worker>/setup?key=<WEBHOOK_SECRET>
    if (url.pathname === "/setup") {
      if (url.searchParams.get("key") !== env.WEBHOOK_SECRET) {
        return new Response("Неверный ключ", { status: 403 });
      }
      const api = new Api(env.BOT_TOKEN, tgClient);
      await api.setWebhook(`${url.origin}/webhook`, {
        secret_token: env.WEBHOOK_SECRET,
        allowed_updates: ["message", "callback_query"],
        drop_pending_updates: true,
      });
      await api.setMyCommands([
        { command: "list", description: "Все напоминания" },
        { command: "today", description: "Что придёт сегодня" },
        { command: "add", description: "Создать: /add 09:00 Текст" },
        { command: "help", description: "Подсказка" },
      ]);
      return new Response("Готово! Webhook установлен. Напиши боту /start", {
        headers: { "content-type": "text/plain; charset=utf-8" },
      });
    }

    return new Response("Reminder bot is running", { status: 200 });
  },

  async scheduled(_event: ScheduledController, env: Env, ctx: ExecutionContext): Promise<void> {
    ctx.waitUntil(runTick(env));
  },
} satisfies ExportedHandler<Env>;
