export type Kind = "once" | "repeat" | "random";

export const KIND_LABEL: Record<Kind, string> = {
  once: "Разово",
  repeat: "Повтор",
  random: "Случайно",
};

export interface Reminder {
  id: string; // без дефисов, 32 символа
  url: string;
  title: string;
  text: string;
  kind: Kind | null;
  /** Разово: момент срабатывания (ms UTC) */
  date: number | null;
  /** Повтор: времена в минутах от начала суток */
  times: number[];
  /** Дни недели 0=Пн..6=Вс; пусто = каждый день */
  days: number[];
  windowFrom: number | null;
  windowTo: number | null;
  count: number | null;
  gap: number | null;
  active: boolean;
  tags: string[];
  nextRun: number | null;
  todayRaw: string;
  lastSent: number | null;
  snoozedUntil: number | null;
  createdTime: number;
}

export interface Env {
  BOT_TOKEN: string;
  NOTION_TOKEN: string;
  NOTION_DATA_SOURCE_ID: string;
  WEBHOOK_SECRET: string;
  ALLOWED_CHAT_ID?: string;
  TIMEZONE: string;
}
