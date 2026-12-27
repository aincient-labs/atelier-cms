import { expect, test, type Page } from "@playwright/test";
import {
  clickUntilStudio,
  expectStudio,
  openConsole,
  preview,
  previewFrame,
  rail,
  topbarAction,
} from "../support/console";

/**
 * Design System (the Brand studio) — Foundations tokens over a live preview.
 *
 * The loop under test is the one an operator actually runs: change a token in
 * the rail → the preview repaints → the draft is dirty → Discard restores the
 * saved brand. Publish is exercised in its own test and then reverted, because
 * a published brand is site-wide state the later specs render against.
 */

const STATUS = ".ain-studio__status";

/**
 * A studio that has just written is "clean" but not necessarily back to its
 * resting copy — Publish leaves a transient "published" note in the same
 * slot. Dirtiness is the durable signal, so assert THAT plus a disabled Publish
 * rather than pinning the status line's wording.
 */
async function expectBrandClean(page: Page): Promise<void> {
  await expect(rail(page).locator(STATUS)).not.toHaveAttribute("data-dirty", "true");
  await expect(topbarAction(page, "Publish")).toBeDisabled();
}

/** Publish shows what goes live first; the write is the yes to that list. */
async function publishBrand(page: Page): Promise<void> {
  await expect(topbarAction(page, "Publish")).toBeEnabled();
  await topbarAction(page, "Publish").click();
  const list = page.getByRole("dialog", { name: /^Publish/ });
  await expect(list.getByRole("list", { name: "Changes" })).toBeVisible();
  await list.getByRole("button", { name: /^Publish/ }).click();
  await expect(list).toHaveCount(0);
  await expectBrandClean(page);
}

/** Drop the working draft and wait for the studio to settle back to clean. */
async function discardBrandDraft(page: Page): Promise<void> {
  const discard = topbarAction(page, "Discard");
  if (!(await discard.isEnabled().catch(() => false))) return;
  await discard.click();
  const confirm = page.getByRole("button", { name: "Confirm discard" });
  if (await confirm.isVisible().catch(() => false)) await confirm.click();
  await expect(rail(page).locator(STATUS)).toHaveText(/matches the saved identity/i);
}

/**
 * The tagline field, by its accessible name — in the Identity card, which is
 * collapsed until opened (the old Globals "Brand identity" section moved here
 * with the 0372 split). Locating by label keeps the label→control association
 * honest: if it regresses, this fails.
 */
async function openTagline(page: Page) {
  const card = rail(page).getByRole("button", { name: /^Identity/ });
  if ((await card.getAttribute("aria-expanded")) !== "true") await card.click();
  const field = rail(page).getByLabel("Tagline", { exact: true });
  await expect(field).toBeVisible();
  return field;
}

test.describe("design system studio", () => {
  test.beforeEach(async ({ page }) => {
    await openConsole(page, "/design-system");
    await expectStudio(page, "design_system");
  });

  test("the rail and the live preview both mount", async ({ page }) => {
    await expect(rail(page)).toHaveAttribute("data-studio", "design_system");
    await expect(preview(page)).toHaveAttribute("data-studio", "design_system");
    await expect(page.locator('iframe[title="Brand preview"]')).toBeVisible();
  });

  test("the preview iframe actually renders the branded site", async ({ page }) => {
    // A blank iframe is the classic silent failure here — assert real content.
    const frame = previewFrame(page, "Brand preview");
    await expect(frame.locator("body")).not.toBeEmpty();
  });

  test("the foundations cards are present", async ({ page }) => {
    for (const heading of ["Color", "Typography"]) {
      await expect(rail(page).getByText(heading, { exact: true }).first()).toBeVisible();
    }
  });

  test("a clean studio offers nothing to discard or publish", async ({ page }) => {
    await expect(rail(page).locator(STATUS)).toHaveText(/matches the saved identity/i);
    await expect(topbarAction(page, "Discard")).toBeDisabled();
    await expect(topbarAction(page, "Publish")).toBeDisabled();
  });

  test("the brand stage is a three-way choice with one active", async ({ page }) => {
    const stages = rail(page).getByRole("group", { name: "Brand stage" });
    await expect(stages.getByRole("button")).toHaveCount(3);
    await expect(stages.locator('button[aria-pressed="true"]')).toHaveCount(1);
  });

  test("changing a typography pairing dirties the draft, and Discard restores it", async ({ page }) => {
    const pairing = rail(page).getByRole("button", { name: /Editorial/ }).first();
    await expect(pairing).toBeVisible();
    await pairing.click();

    // Dirty is announced in three places; all three must agree.
    await expect(rail(page).locator(STATUS)).toHaveAttribute("data-dirty", "true");
    await expect(rail(page).locator(STATUS)).not.toHaveText(/matches the saved identity/i);
    await expect(topbarAction(page, "Discard")).toBeEnabled();
    await expect(topbarAction(page, "Publish")).toBeEnabled();

    await discardBrandDraft(page);
    await expect(topbarAction(page, "Publish")).toBeDisabled();
  });

  test("Compare is offered only once there is a draft to compare against", async ({ page }) => {
    const compare = page.getByRole("button", { name: "Compare", exact: true });
    // Clean studio: nothing to wipe between, and the control says so.
    await expect(compare).toBeDisabled();
    await expect(compare).toHaveAttribute("title", /no unsaved changes/i);

    await rail(page).getByRole("button", { name: /Editorial/ }).first().click();
    await expect(compare).toBeEnabled();

    await compare.click();
    await expect(
      page.locator('[aria-label="Compare divider: drag to wipe between saved and draft"]'),
    ).toBeVisible();

    await compare.click();
    await discardBrandDraft(page);
  });

  test("publishing a token change persists it, and it can be put back", async ({ page }) => {
    const frame = previewFrame(page, "Brand preview");
    await expect(frame.locator("body")).not.toBeEmpty();

    // Density is a single, safely reversible token with a named control.
    const before = rail(page).locator('button[aria-pressed="true"]').filter({
      hasText: /^(Compact|Default|Large)$/,
    });
    const original = (await before.first().innerText().catch(() => "Default")).trim() || "Default";
    const target = original === "Large" ? "Compact" : "Large";

    await rail(page).getByRole("button", { name: target, exact: true }).click();
    await publishBrand(page);

    // Restore, so later specs render against the brand the fixture installed.
    await rail(page).getByRole("button", { name: original, exact: true }).click();
    await publishBrand(page);
  });

  test("editing the tagline dirties the draft, and Discard restores it", async ({ page }) => {
    const field = await openTagline(page);
    const original = await field.inputValue();

    await field.fill("E2E tagline under test");
    await field.blur();

    await expect(rail(page).locator(STATUS)).toHaveAttribute("data-dirty", "true");
    await expect(topbarAction(page, "Discard")).toBeEnabled();
    await expect(topbarAction(page, "Publish")).toBeEnabled();

    await discardBrandDraft(page);
    await expect(field).toHaveValue(original);
  });

  test("publishing the tagline persists, and the original is restored", async ({ page }) => {
    const field = await openTagline(page);
    const original = await field.inputValue();
    const probe = "E2E published tagline";

    await field.fill(probe);
    await field.blur();
    await publishBrand(page);

    // It survives a reload — i.e. it really was written, not just staged.
    await openConsole(page, "/design-system");
    await expect(await openTagline(page)).toHaveValue(probe);

    // Put it back.
    const again = await openTagline(page);
    await again.fill(original);
    await again.blur();
    await publishBrand(page);
  });

  test("leaving the studio returns to a chat-only room", async ({ page }) => {
    await clickUntilStudio(page.getByRole("button", { name: "Close Identity" }), page, "general");
    await expect(page.getByTestId("studio-rail")).toHaveCount(0);
  });
});
