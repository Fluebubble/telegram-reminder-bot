import { it, expect } from "vitest";
import { emptyReminder, materialize } from "../src/core";
import { isDue } from "../src/schedule";

function run(now: number) {
  for (let i = 0; i < 20; i++) {
    const kind = (["repeat", "random", "once"] as const)[i % 3]!;
    const r = { ...emptyReminder(now), id: String(i), kind, times: [540, 840, 1080], days: [0, 2, 4],
      windowFrom: 600, windowTo: 1260, count: 4, gap: 60, date: now + 86400e3 * i };
    const m = materialize(r, {}, now, "Europe/Berlin", Math.random);
    isDue(m.reminder, now, "Europe/Berlin", m.plan);
  }
}

it("20 напоминаний укладываются в лимит CPU", () => {
  const t0 = performance.now();
  new Intl.DateTimeFormat("en-US", { timeZone: "Europe/Berlin" });
  const t1 = performance.now();
  run(Date.UTC(2026, 11, 4, 12, 0));
  const t2 = performance.now();
  run(Date.UTC(2026, 11, 5, 12, 0)); // другие минуты — без кэша, но JIT уже прогрет
  const t3 = performance.now();
  console.log(`intl init ${(t1 - t0).toFixed(1)}ms, cold ${(t2 - t1).toFixed(1)}ms, warm ${(t3 - t2).toFixed(1)}ms`);
  expect(t3 - t2).toBeLessThan(10);
});
