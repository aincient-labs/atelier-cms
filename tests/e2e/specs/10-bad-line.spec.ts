import { expect, test, type Page } from "@playwright/test";
import { drush, readFixture } from "../support/env";
import { openConsole, openNodeRoom, preview, rail, shell } from "../support/console";
import { badLine, type Fault } from "../support/faults";

/**
 * Everything that makes something, over a line that fails at the worst moment:
 * it is made once, the console goes on by itself, and nothing typed is lost
 * (docs/requests.md). The server is the real one.
 */
const fixture = readFixture();
const count = (sql: string): number => Number(drush(["sql:query", sql], { quiet: true }).trim());
const FAULTS: Fault[] = ["answer lost", "never arrived", "down"];
const PNG = Buffer.from(
  "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWP4z8AAAAMBAQCc479ZAAAAAElFTkSuQmCC",
  "base64",
);
let n = Date.now();

// An account may open 30 edit channels an hour, one per tab; the specs before
// this one have used most of them.
test.beforeAll(() => {
  drush(["sql:query", "delete from flood where event = 'aincient_core.shared_drafts.channel'"], { quiet: true });
});

for (const fault of FAULTS) {
  test.describe(fault, () => {
    test("a new page is made once and opens", async ({ page }) => {
      const title = `Bad line ${++n}`;
      await openConsole(page, "/content");
      const line = await badLine(page, fault, /\/page\/save$/);
      await preview(page).getByRole("button", { name: "New page" }).click();
      const form = page.getByRole("dialog", { name: "New page" });
      await form.getByRole("textbox").first().fill(title);
      await form.getByRole("button", { name: /^Create/ }).click();
      await expect(shell(page)).toHaveAttribute("data-room", "node", { timeout: 30_000 });
      expect(line.hit()).toBe(1);
      expect(count(`select count(*) from node_field_data where title = '${title}'`)).toBe(1);
    });

    test("a picture is uploaded once", async ({ page }) => {
      const name = `bad-line-${++n}`;
      await openConsole(page, "/library");
      const line = await badLine(page, fault, /\/media\/upload$/);
      const chosen = page.waitForEvent("filechooser");
      await preview(page).getByRole("button", { name: "Upload" }).click();
      await (await chosen).setFiles({ name: `${name}.png`, mimeType: "image/png", buffer: PNG });
      await expect.poll(() => count(`select count(*) from media_field_data where name like '${name}%'`), { timeout: 30_000 }).toBe(1);
      await expect(preview(page).getByRole("option", { name: new RegExp(`^${name}`) })).toHaveCount(1, { timeout: 30_000 });
      expect(line.hit()).toBe(1);
      expect(count(`select count(*) from media_field_data where name like '${name}%'`)).toBe(1);
    });

    test("a redirect is added once", async ({ page }) => {
      const from = `/bad-line-${++n}`;
      await openConsole(page, "/redirects");
      const line = await badLine(page, fault, /\/redirects$/);
      await page.getByRole("button", { name: "Add redirect" }).click();
      const form = page.getByRole("form", { name: "Add redirect" });
      await form.getByLabel("Old address").fill(from);
      await form.getByRole("combobox").first().fill(`/node/${fixture.pageNid}`);
      await form.getByRole("button", { name: "Add redirect" }).click();
      await expect(page.getByRole("list", { name: "Redirects" }).getByText(from, { exact: true })).toBeVisible({ timeout: 30_000 });
      expect(line.hit()).toBe(1);
      expect(count(`select count(*) from redirect where redirect_source__path = '${from.slice(1)}'`)).toBe(1);
    });

    test("words typed into a page arrive, once", async ({ page }) => {
      await openNodeRoom(page, fixture.otherPageNid);
      const title = rail(page).getByLabel("Title", { exact: true }).first();
      const before = await title.inputValue();
      const line = await badLine(page, fault, /\/drafts\/push$/, 2);
      await title.fill(`Typed on a bad line ${++n}`);
      await title.blur();
      await expect.poll(() => line.hit(), { timeout: 30_000 }).toBeGreaterThan(0);
      const typed = await title.inputValue();
      await expect(title).toHaveValue(typed);
      // As a colleague, or the same person tomorrow, sees it.
      await page.waitForTimeout(3000);
      const other = await page.context().newPage();
      await openNodeRoom(other, fixture.otherPageNid);
      await expect(rail(other).getByLabel("Title", { exact: true }).first()).toHaveValue(typed, { timeout: 30_000 });
      await other.close();
      await expect(title).toHaveValue(typed);
      await title.fill(before);
      await title.blur();
    });
  });
}

test.describe("what cannot be loaded says so, and has a way on", () => {
  const failed = (page: Page) => page.getByRole("button", { name: "Try again" });

  test("a page", async ({ page }) => {
    await badLine(page, "down", /\/page\/\d+\/schema$/);
    await openConsole(page, `/content/node/${fixture.pageNid}`);
    await expect(page.getByText("This could not be opened")).toBeVisible();
    await failed(page).click();
    await expect(rail(page).getByLabel("Title", { exact: true }).first()).toHaveValue(/E2E Fixture Page/);
  });

  for (const [room, path, what] of [
    ["globals", /\/chrome\/manifest$/, "Navigation"],
    ["settings", /\/chrome\/manifest$/, "Settings"],
    ["library", /\/reference\/search$/, "the Library"],
    ["components", /\/constraint\/manifest$/, "Components"],
  ] as const) {
    test(what, async ({ page }) => {
      const line = await badLine(page, "down", path, 1);
      await openConsole(page, `/${room}`);
      await expect(failed(page).first()).toBeVisible();
      expect(line.hit()).toBe(1);
      await expect(page.getByText(/Matches the saved|Nothing here yet/)).toHaveCount(0);
      await failed(page).first().click();
      await expect(failed(page)).toHaveCount(0);
    });
  }
});

test("signed out while typing: said once for the console, and the words are still there after signing in", async ({ page, context }) => {
  await openNodeRoom(page, fixture.otherPageNid);
  const title = rail(page).getByLabel("Title", { exact: true }).first();
  const before = await title.inputValue();
  const jar = await context.cookies();
  await context.clearCookies();
  const typed = `Typed meanwhile ${++n}`;
  await title.fill(typed);
  await title.blur();
  await expect(page.getByText(/signed out/i).first()).toBeVisible({ timeout: 40_000 });
  await expect(title).toHaveValue(typed);
  // Signed in again in another tab, and back here.
  await context.addCookies(jar);
  await page.evaluate(() => window.dispatchEvent(new Event("focus")));
  await expect(page.getByText("You are signed out. Nothing can be saved")).toHaveCount(0, { timeout: 30_000 });
  await page.getByRole("button", { name: "Try again" }).click();
  await expect(page.getByText(/signed out/i)).toHaveCount(0, { timeout: 60_000 });
  await expect(title).toHaveValue(typed);
  await title.fill(before);
  await title.blur();
});
