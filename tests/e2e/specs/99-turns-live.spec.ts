import { expect, test, type Page } from "@playwright/test";
import { ddev, readFixture } from "../support/env";
import { assistantMessages, chatColumn, composer, openConsole, rail, sendChat } from "../support/console";

/**
 * What the stand-in assistant of 11-conversation-line cannot show: the same
 * promises with a real model behind them, which answers in its own time and in
 * its own steps. Costs money (`--project=live`); says nothing about its wording
 * beyond what a person asked it to say.
 */
const fixture = readFixture();
const LONG = "Write about 700 words on how a small bakery could plan its week. Plain text, no questions. End with the words: the oven is off.";

const stop = (page: Page) => page.getByRole("button", { name: "Stop", exact: true });
const words = async (page: Page) => (await assistantMessages(page).allInnerTexts()).map((t) => t.replace(/\s+/g, " ").trim());

/** Send without waiting for the end. */
async function begin(page: Page, text: string) {
  await composer(page).fill(text);
  await page.getByRole("button", { name: "Send", exact: true }).click();
  await expect(stop(page)).toBeVisible({ timeout: 30_000 });
}

/** What was said is there again after a reload, once each. */
async function staysAfterReload(page: Page, mine: string[]) {
  const before = await words(page);
  await page.reload();
  await expect(composer(page)).toBeEditable();
  await expect.poll(async () => (await words(page)).length, { timeout: 30_000 }).toBe(before.length);
  for (const text of mine) await expect(chatColumn(page).getByText(text, { exact: true })).toHaveCount(1);
  return before;
}

test.describe.configure({ mode: "serial" });

test.describe("real turns", () => {
  test.skip(!fixture.textModelBound, "no text model role bound");

  test("a long answer arrives whole and stays", async ({ page }) => {
    await openConsole(page, "/general");
    await sendChat(page, LONG);
    await expect(assistantMessages(page).last()).toContainText(/the oven is off/i);
    await staysAfterReload(page, [LONG]);
    await expect(assistantMessages(page).last()).toContainText(/the oven is off/i);
  });

  test("loaded again in the middle, the answer still comes", async ({ page }) => {
    await openConsole(page, "/general");
    await begin(page, LONG);
    await page.waitForTimeout(4000);
    await page.reload();
    await expect(assistantMessages(page).last()).toContainText(/the oven is off/i, { timeout: 180_000 });
    await expect(chatColumn(page).getByText(LONG, { exact: true })).toHaveCount(1);
  });

  test("a turn of many steps builds a page", async ({ page }) => {
    await openConsole(page, "/content");
    await sendChat(page, "Start a new page called 'Bakery week' with six sections: a hero, a text, three cards, a quote, questions and answers, and a call to action. Invent the words. Don't publish it and don't ask me anything.", 280_000);
    await expect(rail(page)).toBeVisible();
    await expect(page.getByText(/something went wrong/i)).toHaveCount(0);
  });

  test("it sees a picture", async ({ page, context }) => {
    const paper = await context.newPage();
    await paper.setContent('<body style="margin:0;background:#fff"><h1 style="font:700 120px sans-serif;padding:80px">HERON 4172</h1></body>');
    const picture = await paper.screenshot({ clip: { x: 0, y: 0, width: 1000, height: 320 } });
    await paper.close();
    await openConsole(page, "/general");
    await chatColumn(page).locator('input[type="file"]').setInputFiles({ name: "sign.png", mimeType: "image/png", buffer: picture });
    await sendChat(page, "Which word and number are on this picture? Answer with only those.");
    await expect(assistantMessages(page).last()).toContainText("4172");
  });

  test("stopped in the middle, it says so and goes on", async ({ page }) => {
    await openConsole(page, "/general");
    await begin(page, LONG);
    await page.waitForTimeout(3000);
    await stop(page).click();
    // The model writes its step to the end; the turn ends there.
    const since = Date.now();
    await expect(assistantMessages(page).last()).toContainText(/stopped\. nothing was changed/i, { timeout: 90_000 });
    console.log(`stopped after ${Math.round((Date.now() - since) / 1000)} s`);
    await expect(assistantMessages(page).last()).not.toContainText(/the oven is off/i);
    await sendChat(page, "Answer with only the word heron.");
    await expect(assistantMessages(page).last()).toContainText(/heron/i);
    await staysAfterReload(page, [LONG, "Answer with only the word heron."]);
  });

  test("its process is killed: it says so, nothing starts again, and it goes on", async ({ page }) => {
    await openConsole(page, "/general");
    await begin(page, LONG);
    await page.waitForTimeout(5000);
    // The brackets keep the pattern from finding its own shell.
    ddev(["exec", "pkill -9 -f '[p]hp-fpm: pool'"]);
    await expect(stop(page)).toBeHidden({ timeout: 120_000 });
    await expect(chatColumn(page).getByText(/this answer was interrupted/i).first()).toBeVisible({ timeout: 30_000 });
    await expect(chatColumn(page).getByText(/the oven is off\.?$/i)).toHaveCount(1);
    await sendChat(page, "Answer with only the word heron.");
    await expect(assistantMessages(page).last()).toContainText(/heron/i);
    await staysAfterReload(page, ["Answer with only the word heron."]);
  });
});
