import { expect, test } from "@playwright/test";
import { readFixture } from "../support/env";
import { discardIfDirty, expectRoom, expectStudio, openConsole, preview, rail } from "../support/console";

/**
 * Checks — the fix loop: the findings rail over the SAME live preview Content
 * uses (it reads the shared page-state draft).
 *
 * The studio ships OFF (`aincient_chat.settings:disabled_studios`, DECISIONS
 * 0440). Global setup switches it ON for the run; `ATELIER_E2E_CHECKS=0` runs the
 * other arm. Both arms are asserted honestly: switched off, the studio is
 * genuinely absent (not half-present); switched on, the audit room works.
 * Whichever arm does not apply is SKIPPED with a visible reason — never
 * silently passed.
 */

const fixture = readFixture();

test.describe("checks — studio off", () => {
  test.skip(fixture.checksEnabled, "Checks is switched ON for this run (ATELIER_E2E_CHECKS=0 covers this arm)");

  test("a page room has no Checks row", async ({ page }) => {
    await openConsole(page, `/content/node/${fixture.pageNid}`);
    await expectRoom(page, "node");
    await expect(rail(page)).toBeVisible();
    await expect(page.getByTestId("checks-row")).toHaveCount(0);
  });

  test("its deep link falls back instead of rendering a partial studio", async ({ page }) => {
    await openConsole(page, `/checks/node/${fixture.pageNid}`);
    await expectStudio(page, "general");
    await expect(page.getByTestId("studio-rail")).toHaveCount(0);
  });
});

test.describe("checks — studio on", () => {
  test.skip(!fixture.checksEnabled, "Checks is switched OFF for this run (ATELIER_E2E_CHECKS=0)");

  // Checks has no nav entry: a page room hands over to it (nav-model.ts) from
  // the rail's Checks row — not the top bar, which holds only the page's
  // lifecycle (DECISIONS 0454).
  test("a saved page room's Checks row opens its audit room", async ({ page }) => {
    await openConsole(page, `/content/node/${fixture.pageNid}`);
    await expectRoom(page, "node");
    await expect(page.locator("#ain-studio-actions").getByRole("button", { name: /checks/i })).toHaveCount(0);
    await page.getByTestId("checks-row").getByRole("button", { name: /Open Checks/ }).click();
    await expectStudio(page, "checks");
    await expectRoom(page, "audit");
  });

  test("an audit room opens over the shared page preview", async ({ page }) => {
    await openConsole(page, `/checks/node/${fixture.pageNid}`);
    await expectStudio(page, "checks");
    await expectRoom(page, "audit");
    await expect(rail(page)).toHaveAttribute("data-studio", "checks");
    // Checks reuses Content's PagePreview, so the pane reports itself as content.
    await expect(preview(page)).toHaveAttribute("data-studio", "content");
    await expect(page.locator('iframe[title="Page preview"]')).toBeVisible();
  });

  // The same lifecycle bar as Content (0454); Re-run is Checks' own verb, in the rail.
  test("an audit room shares Content's lifecycle bar and keeps Re-run in the rail", async ({ page }) => {
    await openConsole(page, `/checks/node/${fixture.pageNid}`);
    await expect(page.locator("#ain-studio-actions").getByTestId("page-lifecycle")).toBeVisible();
    await expect(page.locator("#ain-studio-actions").getByRole("button", { name: /Re-run/ })).toHaveCount(0);
    await expect(rail(page).getByRole("button", { name: /Re-run/ })).toBeVisible();
  });

  // A field fixed in the draft stays hand-editable: Edit is for any field with
  // an inline editor, not only for what still fails.
  test("a row fixed in the draft keeps its Edit", async ({ page }) => {
    await openConsole(page, `/checks/node/${fixture.pageNid}`);
    // Rows stay closed (status, title, value) until selected; the actions open with it.
    // The seeded page's description is too short, so this row always has something
    // to fix (the title's row depends on how long the site's name is).
    const row = rail(page)
      .locator("li[data-finding]")
      .filter({ has: page.locator(".ain-checks-audit__finding-title", { hasText: /^Meta description/ }) });
    await row.locator(".ain-checks-audit__rowhead").click();
    await row.getByRole("button", { name: "Edit" }).click();
    await row.getByRole("textbox").fill(
      "A stable page for the studio gate, with a description that is long enough for a search result and short enough to be shown whole.",
    );
    await row.getByRole("button", { name: "Apply" }).click();
    await expect(row).toHaveAttribute("data-severity", "fixed");
    await expect(row.getByRole("button", { name: "Edit" })).toBeVisible();
    await expect(row.getByRole("button", { name: "Fix with AI" })).toHaveCount(0);
    await discardIfDirty(page);
  });

  test("the findings rail renders a report rather than an empty shell", async ({ page }) => {
    await openConsole(page, `/checks/node/${fixture.pageNid}`);
    await expect(rail(page)).not.toBeEmpty();
  });

  // The lens seam (DECISIONS 0453, S3): Checks adds Search result + Share card
  // to the shared preview; a lens paints over the page frame, which stays mounted.
  test("the preview offers the Search result and Share card lenses", async ({ page }) => {
    await openConsole(page, `/checks/node/${fixture.pageNid}`);
    const lenses = preview(page).getByRole("group", { name: "Preview lens" });
    await expect(lenses.getByRole("button")).toHaveText([/^Page$/, /^Search result/, /^Share card/]);
    await lenses.getByRole("button", { name: /^Share card/ }).click();
    await expect(preview(page).locator('[data-lens="share"] .ain-social')).toBeVisible();
    await expect(page.locator('iframe[title="Page preview"]')).toHaveCount(1);
    await lenses.getByRole("button", { name: "Page" }).click();
    await expect(preview(page).locator("[data-lens]")).toHaveCount(0);
  });
});
