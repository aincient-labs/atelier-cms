import { expect, test } from "@playwright/test";
import { script } from "../support/env";
import { openConsole, openNodeRoom, preview, rail, topbarAction } from "../support/console";

/**
 * A very long page over a slow line: it opens, takes words and goes live, and
 * nothing gives up halfway (every wait in the console has an end, docs/requests.md).
 */
const SECTIONS = 100;
const run = (...args: string[]) => script("long-page.php", { quiet: true, args }).trim();

test("a page of 100 sections over a slow line", async ({ page, context }) => {
  test.setTimeout(240_000);
  const title = `Long-${Date.now()}`;
  const nid = Number(run("make", title));
  try {
    await openConsole(page, "/content");
    const line = await context.newCDPSession(page);
    await line.send("Network.enable");
    // A weak phone connection: 400 ms there and back, 60 KB a second.
    await line.send("Network.emulateNetworkConditions", { offline: false, latency: 400, downloadThroughput: 60_000, uploadThroughput: 60_000 });

    await openNodeRoom(page, nid);
    const field = rail(page).getByLabel("Title", { exact: true }).first();
    await expect(field).toHaveValue(title, { timeout: 60_000 });
    await expect(rail(page).locator(".ain-content-section__head")).toHaveCount(SECTIONS);
    await expect(preview(page).locator("iframe").first().contentFrame().getByText(`Part ${SECTIONS}`, { exact: true })).toBeAttached({ timeout: 60_000 });

    // Longer than what a browser sends along with a closing tab (64 KB).
    const words = `${"Words that a person pasted in. ".repeat(3_000)}The end.`;
    await rail(page).locator(".ain-content-section__head").last().click();
    const body = rail(page).locator("textarea").last();
    await body.fill(words);
    await field.fill(`${title}, changed`);
    await field.blur();
    await topbarAction(page, "Publish").click();
    await page.getByRole("dialog").getByRole("button", { name: /^Publish/ }).click();
    await expect.poll(() => run("live", String(nid)), { timeout: 90_000, intervals: [3_000] }).toBe(`${title}, changed|${SECTIONS}|${words.length}`);
    await expect(page.getByText(/could not be|did not answer|not saved/i)).toHaveCount(0);
  } finally {
    run("delete", String(nid));
  }
});

test("a link name the site tidies up is nobody else's change", async ({ page }) => {
  const nid = Number(run("make", `Long-${Date.now()}`));
  try {
    await openNodeRoom(page, nid);
    await rail(page).locator(".ain-content-section__head").first().click();
    const name = rail(page).getByLabel(/^Link name/).first();
    await name.fill("Unsere schönen Fotos");
    await name.blur();
    await topbarAction(page, "Publish").click();
    await page.getByRole("dialog").getByRole("button", { name: /^Publish/ }).click();
    await expect(topbarAction(page, "Publish")).toHaveCount(0, { timeout: 30_000 });
    await page.waitForTimeout(2_000);
    await expect(page.getByText(/replaced text you wrote/)).toHaveCount(0);
  } finally {
    run("delete", String(nid));
  }
});
