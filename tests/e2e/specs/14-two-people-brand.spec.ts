import { expect, test, type Page } from "@playwright/test";
import { BASE_URL, drush } from "../support/env";
import { expectStudio, openConsole, rail, topbarAction } from "../support/console";

/**
 * Two people in the Brand studio at the same time, each in an own browser: one
 * draft, both see the other's change without a reload, a change to one thing
 * leaves the other alone, and one Publish puts both live.
 */
const SECOND = "e2e_second_brand";
const DENSITY = /^(Compact|Default|Large)$/;

async function tagline(page: Page) {
  const card = rail(page).getByRole("button", { name: /^Identity/ });
  if ((await card.getAttribute("aria-expanded")) !== "true") await card.click();
  return rail(page).getByLabel("Tagline", { exact: true });
}

const pressed = (page: Page) => rail(page).locator('button[aria-pressed="true"]').filter({ hasText: DENSITY }).first();

async function open(page: Page) {
  await openConsole(page, "/design-system");
  await expectStudio(page, "design_system");
}

/**
 * Open it for the first time. Whoever comes within five minutes of somebody
 * else's change is asked before they join the draft (0626): here that depends
 * on how fast the tests before this one ran, so wait for the answer.
 */
async function enter(page: Page) {
  const progress = page.waitForResponse((r) => new URL(r.url()).pathname.endsWith("/progress") && r.status() === 200);
  await open(page);
  if (!((await (await progress).json()) as { ask: boolean }).ask) return;
  const question = page.getByRole("dialog").filter({ has: page.getByRole("button", { name: "Open the draft" }) });
  await question.getByRole("button", { name: "Open the draft" }).click();
  await expect(question).toHaveCount(0);
}

async function publish(page: Page, lines: number) {
  await expect(topbarAction(page, "Publish")).toBeEnabled();
  await topbarAction(page, "Publish").click();
  const list = page.getByRole("dialog", { name: /^Publish/ });
  const changes = list.getByRole("list", { name: "Changes" });
  await expect(changes).toBeVisible();
  expect(await changes.getByRole("listitem").count()).toBeGreaterThanOrEqual(lines);
  await list.getByRole("button", { name: /^Publish/ }).click();
  await expect(list).toHaveCount(0);
}

test("two people change the brand together and one Publish takes both", async ({ page: anna, browser }) => {
  test.setTimeout(180_000);
  drush(["php:eval", `$s = \\Drupal::entityTypeManager()->getStorage("user"); if (!$s->loadByProperties(["name" => "${SECOND}"])) { $s->create(["name" => "${SECOND}", "mail" => "second@example.com", "status" => 1, "roles" => ["administrator"]])->save(); }`]);
  const context = await browser.newContext({ baseURL: BASE_URL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
  const ben = await context.newPage();
  await ben.goto(drush(["uli", `--name=${SECOND}`, "--no-browser", `--uri=${BASE_URL}`]).trim().split("\n").pop()!);

  await enter(anna);
  await enter(ben);
  const text = `Together ${Date.now()}`;
  const annas = await tagline(anna);
  const bens = await tagline(ben);
  const oldText = await annas.inputValue();
  const oldDensity = (await pressed(anna).innerText()).trim();
  const newDensity = oldDensity === "Large" ? "Compact" : "Large";

  // At the same moment, two different things.
  await Promise.all([
    annas.fill(text).then(() => annas.blur()),
    rail(ben).getByRole("button", { name: newDensity, exact: true }).click(),
  ]);

  // Each sees the other's change, and keeps the own one.
  await expect(bens).toHaveValue(text, { timeout: 30_000 });
  await expect(pressed(anna)).toHaveText(newDensity, { timeout: 30_000 });
  await expect(annas).toHaveValue(text);
  await expect(pressed(ben)).toHaveText(newDensity);

  // A reload brings both back: the server has them, not the tab.
  await open(anna);
  await expect(await tagline(anna)).toHaveValue(text);
  await expect(pressed(anna)).toHaveText(newDensity);

  await publish(ben, 2);
  for (const page of [anna, ben]) {
    await expect(topbarAction(page, "Publish")).toBeDisabled({ timeout: 30_000 });
    await expect(await tagline(page)).toHaveValue(text);
    await expect(pressed(page)).toHaveText(newDensity);
  }

  // As it was.
  const back = await tagline(anna);
  await back.fill(oldText);
  await back.blur();
  await rail(anna).getByRole("button", { name: oldDensity, exact: true }).click();
  await publish(anna, 2);
  await expect(bens).toHaveValue(oldText, { timeout: 30_000 });
  await context.close();
});
