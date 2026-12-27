import { expect, test, type Page } from "@playwright/test";
import { readFixture } from "../support/env";
import { composer, openConsole } from "../support/console";
import { standInAssistant } from "../support/faults";

/**
 * What a person said, over every fault of the line: it is said once, its answer is
 * shown, and what did not go out waits where it can be seen (docs/chat-turns.md).
 * The rows are those of the protocol: Q the queue, L the line, T two tabs.
 */
const say = async (page: Page, text: string) => {
  await composer(page).fill(text);
  await composer(page).press("Enter");
};
const queue = (page: Page) => page.getByRole("list", { name: "Messages not sent yet" });
// In the conversation: the phone's one line repeats it.
const answer = (page: Page, to: string) => page.getByRole("paragraph").filter({ hasText: new RegExp(`^Answer to ${to}$`) });
const offline = async (page: Page, server: { offline: boolean }, off: boolean) => {
  server.offline = off;
  await page.evaluate((e) => window.dispatchEvent(new Event(e)), off ? "offline" : "online");
};

test("Q4: messages sent while it works wait in a list, can be removed, and go out in order", async ({ page, context }) => {
  const server = await standInAssistant(context);
  server.ms = 2500;
  await openConsole(page, "/general");
  await say(page, "one");
  await say(page, "two");
  await say(page, "three");
  await say(page, "four");
  await expect(queue(page).getByRole("listitem")).toHaveCount(3);
  await queue(page).getByRole("listitem").filter({ hasText: "three" }).getByRole("button", { name: /Remove/ }).click();
  server.ms = 200;
  await expect(answer(page, "four")).toBeVisible({ timeout: 20_000 });
  expect(server.arrived).toEqual(["one", "two", "four"]);
  await expect(queue(page)).toHaveCount(0);
});

test("L5: a line that breaks in the middle still ends in the whole answer", async ({ page, context }) => {
  const server = await standInAssistant(context);
  Object.assign(server, { cut: true, ms: 1500 });
  await openConsole(page, "/general");
  await say(page, "one");
  await expect(answer(page, "one")).toBeVisible({ timeout: 20_000 });
  await expect(page.getByText("Answ", { exact: true })).toHaveCount(0);
  expect(server.arrived).toEqual(["one"]);
});

test("L5: loaded again in the middle, the answer is there when it is done", async ({ page, context }) => {
  const server = await standInAssistant(context);
  await openConsole(page, "/general");
  await say(page, "first");
  await expect(answer(page, "first")).toBeVisible();
  server.ms = 4000;
  await say(page, "long");
  await expect.poll(() => server.arrived.length).toBe(2);
  await page.reload();
  await expect(answer(page, "long")).toBeVisible({ timeout: 25_000 });
  expect(server.arrived).toEqual(["first", "long"]);
});

test("Q9: what waited before a reload asks, and is not sent by itself", async ({ page, context }) => {
  const server = await standInAssistant(context);
  await openConsole(page, "/general");
  await say(page, "first");
  await expect(answer(page, "first")).toBeVisible();
  server.ms = 3000;
  await say(page, "long");
  await say(page, "waits");
  await expect(queue(page).getByRole("listitem")).toHaveCount(1);
  page.once("dialog", (d) => void d.accept());
  await page.reload();
  await expect(answer(page, "long")).toBeVisible({ timeout: 25_000 });
  const entry = queue(page).getByRole("listitem").filter({ hasText: "waits" });
  await expect(entry).toBeVisible();
  expect(server.arrived).toEqual(["first", "long"]);
  server.ms = 100;
  await entry.getByRole("button", { name: /Send/ }).click();
  await expect(answer(page, "waits")).toBeVisible();
});

test("L3, L4: said without a connection it comes back with its words, or goes out, never twice", async ({ page, context }) => {
  test.setTimeout(120_000);
  const server = await standInAssistant(context);
  await openConsole(page, "/general");
  await say(page, "first");
  await expect(answer(page, "first")).toBeVisible();
  await offline(page, server, true);
  await say(page, "into nothing");
  await expect(page.getByText(/don.t know yet if your message arrived/i).first()).toBeVisible({ timeout: 60_000 });
  await offline(page, server, false);
  const entry = queue(page).getByRole("listitem").filter({ hasText: "into nothing" });
  await expect(entry).toBeVisible({ timeout: 30_000 });
  await entry.getByRole("button", { name: /Send/ }).click();
  await expect(answer(page, "into nothing")).toBeVisible();
  expect(server.arrived).toEqual(["first", "into nothing"]);
});

test("Stop ends the answer, and a correction goes out by itself", async ({ page, context }) => {
  const server = await standInAssistant(context);
  server.ms = 30_000;
  await openConsole(page, "/general");
  await say(page, "wrong");
  await expect.poll(() => server.arrived.length).toBe(1);
  await page.getByRole("button", { name: "Stop", exact: true }).click();
  server.ms = 100;
  await say(page, "right");
  await expect(answer(page, "right")).toBeVisible({ timeout: 20_000 });
  expect(server.arrived).toEqual(["wrong", "right"]);
});

test("T1, T2: a second tab shows the turn of the first, and its own message waits", async ({ page, context }) => {
  const server = await standInAssistant(context);
  await openConsole(page, "/general");
  await say(page, "first");
  await expect(answer(page, "first")).toBeVisible();
  const second = await context.newPage();
  await second.goto(page.url());
  await expect(answer(second, "first")).toBeVisible({ timeout: 20_000 });
  server.ms = 4000;
  await say(page, "from one");
  await expect.poll(() => server.arrived.length).toBe(2);
  await say(second, "from two");
  await expect(answer(second, "from two")).toBeVisible({ timeout: 40_000 });
  await expect(answer(second, "from one")).toBeVisible();
  await expect(answer(page, "from one")).toBeVisible();
  expect([...server.turns.values()].map((t) => t.message)).toEqual(["first", "from one", "from two"]);
});

test("on a phone the answer is seen while the conversation is closed", async ({ page, context }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  const server = await standInAssistant(context);
  server.ms = 3000;
  await openConsole(page, `/content/node/${readFixture().pageNid}`);
  const box = composer(page);
  const peek = page.getByRole("button", { name: /Answer to one/ });
  if (!(await box.isVisible())) await page.getByRole("button", { name: /^(Chat|Conversation)/ }).first().click();
  await say(page, "one");
  await expect.poll(() => server.arrived.length).toBe(1);
  await page.keyboard.press("Escape");
  await expect(peek).toBeVisible({ timeout: 20_000 });
  await peek.click();
  await expect(answer(page, "one")).toBeVisible();
  const wide = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(wide).toBeLessThanOrEqual(0);
});
