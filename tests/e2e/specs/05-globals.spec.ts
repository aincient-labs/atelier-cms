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
 * Navigation & Pages (the `globals` studio) — the site chrome: header, footer
 * and special-page routing.
 *
 * Same edit → dirty → discard loop as Identity, over a different store (the
 * chrome repository rather than the brand tokens). The brand identity fields
 * (name, tagline, …) left this studio in the 0372 split and are covered in
 * 04-design-system. The arrangement knobs are plain selects, which makes this
 * the cleanest place to prove the dirty-tracking and preview-repaint contract
 * without touching site-wide colour.
 */

const STATUS = ".ain-studio__status";

/**
 * The first arrangement select of "Header and footer", by its accessible name.
 *
 * Which knob is first is the registry's business, so the test reads whatever it
 * is called and changes it to a different option; the label→control association
 * (`LayoutControl` wires `htmlFor`) is what makes a named combobox reachable.
 */
function headerKnob(page: Page) {
  return rail(page).getByRole("combobox").first();
}

/** The room opens on Structure; the arrangement and the menus are the second tab. */
async function openChrome(page: Page): Promise<void> {
  const tab = rail(page)
    .getByRole("tablist", { name: "Navigation & Pages sections" })
    .getByRole("tab", { name: "Header and footer", exact: true });
  await expect(tab).toBeVisible({ timeout: 30_000 });
  await tab.click();
  await expect(tab).toHaveAttribute("aria-selected", "true");
}

/** Pick an option of the select that is not its current one; return both values. */
async function changeKnob(page: Page): Promise<{ original: string; changed: string }> {
  await openChrome(page);
  const knob = headerKnob(page);
  await expect(knob).toBeVisible();
  const original = await knob.inputValue();
  const options = await knob.locator("option").evaluateAll((os) => os.map((o) => (o as HTMLOptionElement).value));
  const changed = options.find((v) => v !== original);
  expect(changed, "the knob offers an alternative value").toBeTruthy();
  await knob.selectOption(changed as string);
  return { original, changed: changed as string };
}

/** Clean, without pinning the transient "published" note in the status slot. */
async function expectChromeClean(page: Page): Promise<void> {
  await expect(rail(page).locator(STATUS)).not.toHaveAttribute("data-dirty", "true");
  await expect(topbarAction(page, "Publish")).toBeDisabled();
}

test.describe("navigation & pages studio (globals)", () => {
  test.beforeEach(async ({ page }) => {
    await openConsole(page, "/globals");
    await expectStudio(page, "globals");
  });

  test("the rail and the live preview both mount", async ({ page }) => {
    await expect(rail(page)).toHaveAttribute("data-studio", "globals");
    await expect(preview(page)).toHaveAttribute("data-studio", "globals");
    // Structure, the first tab, takes the whole width; the preview stands beside the chrome.
    await openChrome(page);
    await expect(page.locator('iframe[title="Navigation & Pages preview"]').last()).toBeVisible();
  });

  test("the preview renders the real chrome", async ({ page }) => {
    await expect(previewFrame(page, "Navigation & Pages preview").locator("body")).not.toBeEmpty();
  });

  test("the chrome sections are offered", async ({ page }) => {
    const sections = rail(page).getByRole("tablist", { name: "Navigation & Pages sections" });
    for (const name of ["Structure", "Header and footer", "Special pages"]) {
      await expect(sections.getByRole("tab", { name, exact: true })).toBeVisible();
    }
    await expect(sections.getByRole("tab", { selected: true })).toHaveCount(1);
  });

  test("a clean studio offers nothing to discard or publish", async ({ page }) => {
    await expect(rail(page).locator(STATUS)).toHaveText(/matches the saved chrome/i);
    await expect(topbarAction(page, "Discard")).toBeDisabled();
    await expect(topbarAction(page, "Publish")).toBeDisabled();
  });

  test("changing a header arrangement dirties the draft, and Discard restores it", async ({ page }) => {
    const { original } = await changeKnob(page);

    await expect(rail(page).locator(STATUS)).toHaveAttribute("data-dirty", "true");
    await expect(topbarAction(page, "Discard")).toBeEnabled();
    await expect(topbarAction(page, "Publish")).toBeEnabled();

    await topbarAction(page, "Discard").click();
    const confirm = page.getByRole("button", { name: "Confirm discard" });
    if (await confirm.isVisible().catch(() => false)) await confirm.click();

    await expect(rail(page).locator(STATUS)).toHaveText(/matches the saved chrome/i);
    await expect(headerKnob(page)).toHaveValue(original);
  });

  test("publishing the chrome persists, and the original is restored", async ({ page }) => {
    const { original, changed } = await changeKnob(page);
    await expect(topbarAction(page, "Publish")).toBeEnabled();
    await topbarAction(page, "Publish").click();
    await expectChromeClean(page);

    // It survives a reload — i.e. it really was written, not just staged.
    await openConsole(page, "/globals");
    await openChrome(page);
    await expect(headerKnob(page)).toHaveValue(changed);

    // Put it back.
    await headerKnob(page).selectOption(original);
    await topbarAction(page, "Publish").click();
    await expectChromeClean(page);
  });

  test("menu links reorder by drag and nest from the keyboard; Discard restores them", async ({ page }) => {
    await openChrome(page);
    // The header's main-menu editor, at its top level.
    const menu = rail(page).locator(".ain-globals-menu").first();
    const rows = menu.locator(".ain-globals-menu__list > .ain-globals-menu__row");
    const labels = () =>
      rows.evaluateAll((lis) =>
        lis.map((li) => (li.querySelector('input[aria-label="Link label"]') as HTMLInputElement).value),
      );
    await expect(menu).toBeVisible();
    const original = await labels();
    const n = original.length;

    // Two links of our own at the end, so the moves never depend on the seed menu.
    for (const title of ["E2E alpha", "E2E beta"]) {
      await menu.getByRole("button", { name: "Add header link" }).click();
      await rows.last().getByRole("textbox", { name: "Link label" }).fill(title);
    }
    await expect.poll(labels).toEqual([...original, "E2E alpha", "E2E beta"]);

    // Drag beta's grip onto the upper half of alpha's row → beta lands before alpha.
    await rows.nth(n + 1).locator(".ain-globals-menu__grip").dragTo(rows.nth(n), { targetPosition: { x: 40, y: 4 } });
    await expect.poll(labels).toEqual([...original, "E2E beta", "E2E alpha"]);
    await expect(rail(page).locator(STATUS)).toHaveAttribute("data-dirty", "true");
    await expect(topbarAction(page, "Discard")).toBeEnabled();

    // Keyboard nest: alpha becomes beta's (last) child and leaves this level.
    await rows.nth(n + 1).getByRole("button", { name: "Nest under previous link" }).click();
    await expect.poll(labels).toEqual([...original, "E2E beta"]);
    await expect(rows.nth(n).getByRole("button", { name: "Edit submenu (1)" })).toBeVisible();

    // Never publish: Discard puts the saved menu back.
    await topbarAction(page, "Discard").click();
    const confirm = page.getByRole("button", { name: "Confirm discard" });
    if (await confirm.isVisible().catch(() => false)) await confirm.click();
    await expect(rail(page).locator(STATUS)).toHaveText(/matches the saved chrome/i);
    await expect.poll(labels).toEqual(original);
  });

  test("leaving the studio drops the split pane", async ({ page }) => {
    await clickUntilStudio(
      page.getByRole("button", { name: "Close Navigation & Pages" }),
      page,
      "general",
    );
    await expect(page.getByTestId("studio-rail")).toHaveCount(0);
  });
});
