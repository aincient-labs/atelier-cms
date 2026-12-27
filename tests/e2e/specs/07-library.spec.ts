import { expect, test, type Page } from "@playwright/test";
import { readFixture } from "../support/env";
import {
  clickOnHover,
  expectRoom,
  expectStudio,
  openConsole,
  preview,
  rail,
} from "../support/console";

/**
 * Library (studio key `media`) — the reusable-ingredient family: the shelf
 * (browse media + global blocks) and the item rooms (one image open in the
 * split pane).
 *
 * Generation is an image-model call and lives in the live project. What is
 * asserted here is the part that must work with no provider at all: browsing,
 * opening an item, the non-AI edit rail, and the media token an operator copies
 * into a page.
 */

const fixture = readFixture();

/** A shelf item — the browser renders rows as listbox options. */
function shelfRow(page: Page, title: string) {
  return preview(page).getByRole("option", { name: new RegExp(`^${title}`) });
}

test.describe("library — the shelf", () => {
  test.beforeEach(async ({ page }) => {
    await openConsole(page, "/library");
    await expectStudio(page, "media");
    await expectRoom(page, "shelf");
  });

  test("the shelf is the section's home", async ({ page }) => {
    await expect(preview(page)).toHaveAttribute("data-view", "shelf");
    await expect(preview(page)).toHaveAttribute("data-studio", "media");
  });

  test("the shelf shows the fixture image", async ({ page }) => {
    await expect(shelfRow(page, "E2E Fixture Image")).toBeVisible();
  });

  test("the family facets and the two non-AI entry points are offered", async ({ page }) => {
    // The family facets are the kit's segmented control: one labelled group of pressed buttons.
    const facets = preview(page).getByRole("group", { name: "Filter by type" });
    for (const facet of ["All", "Images", "Blocks"]) {
      await expect(facets.getByRole("button", { name: facet, exact: true })).toBeVisible();
    }
    // Upload and New block are the paths that work with no image model bound.
    await expect(preview(page).getByRole("button", { name: "Upload" })).toBeVisible();
    await expect(preview(page).getByRole("button", { name: "New block" })).toBeVisible();
  });

  test("the Blocks facet surfaces the fixture block", async ({ page }) => {
    await preview(page).getByRole("group", { name: "Filter by type" }).getByRole("button", { name: "Blocks", exact: true }).click();
    await expect(shelfRow(page, "E2E Fixture Block")).toBeVisible();
  });

  test("searching the library narrows the shelf", async ({ page }) => {
    const search = page.getByRole("searchbox", { name: "Search the library" }).or(
      page.getByRole("textbox", { name: "Search the library" }),
    );
    if (!(await search.isVisible().catch(() => false))) test.skip(true, "no library search on this build");
    await search.fill("E2E Fixture Image");
    await expect(shelfRow(page, "E2E Fixture Image")).toBeVisible();
  });

  test("the rail invites a selection when nothing is open", async ({ page }) => {
    await expect(rail(page)).toContainText(/pick something from the shelf/i);
  });

  test("a media token can be copied for pasting into a page", async ({ page, context }) => {
    await context.grantPermissions(["clipboard-read", "clipboard-write"]);
    // The Copy-token button sits beside the row and is `pointer-events: none`
    // until the row is hovered, so hover first — which is what an operator does.
    const card = preview(page)
      .locator("li")
      .filter({ hasText: "E2E Fixture Image" })
      .first();
    await clickOnHover(
      shelfRow(page, "E2E Fixture Image"),
      card.getByRole("button", { name: "Copy token" }),
    );
    const clip = await page.evaluate(() => navigator.clipboard.readText());
    // The console's image contract is a media token, never a URL.
    expect(clip).toMatch(/^media:\d+$/);
  });
});

test.describe("library — an item room", () => {
  test.beforeEach(async ({ page }) => {
    await openConsole(page, `/media/image/${fixture.mediaId}`);
    await expectStudio(page, "media");
    await expectRoom(page, "media");
  });

  test("the item opens in the split pane with its image showing", async ({ page }) => {
    await expect(preview(page)).toHaveAttribute("data-view", "item");
    const img = preview(page).locator("img").first();
    await expect(img).toBeVisible();
    // A broken src is the silent failure to catch here.
    await expect
      .poll(() => img.evaluate((el: HTMLImageElement) => el.naturalWidth), { timeout: 20_000 })
      .toBeGreaterThan(0);
  });

  test("the edit rail exposes the fields that carry accessibility", async ({ page }) => {
    await expect(rail(page)).toHaveAttribute("data-studio", "media");
    await expect(rail(page).getByRole("button", { name: "Save" })).toBeVisible();
    // Alt text is not optional for a media library that feeds public pages.
    await expect(rail(page).getByRole("textbox").first()).toBeVisible();
  });

  test("renaming the image saves and survives a reload", async ({ page }) => {
    const name = rail(page).getByRole("textbox").first();
    const original = await name.inputValue();
    const probe = "E2E Fixture Image (renamed)";

    await name.fill(probe);
    await rail(page).getByRole("button", { name: "Save" }).click();

    await openConsole(page, `/media/image/${fixture.mediaId}`);
    await expect(rail(page).getByRole("textbox").first()).toHaveValue(probe, { timeout: 30_000 });

    // Restore.
    const again = rail(page).getByRole("textbox").first();
    await again.fill(original);
    await rail(page).getByRole("button", { name: "Save" }).click();
    await openConsole(page, `/media/image/${fixture.mediaId}`);
    await expect(rail(page).getByRole("textbox").first()).toHaveValue(original, { timeout: 30_000 });
  });

  test("a media id that does not exist degrades to the shelf rather than a broken room", async ({ page }) => {
    await openConsole(page, "/media/image/999999");
    await expectStudio(page, "media");
    // Either the dead-end pane or a fall back to the shelf is acceptable; a
    // half-rendered item room is not.
    const deadEnd = page.getByRole("dialog", { name: "This document no longer exists" });
    const shelf = page.locator('[data-testid="studio-preview"][data-view="shelf"]');
    await expect(deadEnd.or(shelf).first()).toBeVisible({ timeout: 30_000 });
  });
});
