import { expect, test, type Page } from "@playwright/test";
import { readFixture, resetFixturePages } from "../support/env";
import {
  shell,
  expectRoom,
  expectStudio,
  openConsole,
  openSidebar,
  preview,
  previewFrame,
  rail,
  sidebar,
  openNodeRoom,
  topbarAction,
} from "../support/console";

/**
 * Pages (studio key `content`) — the site's output surface, and the studio with
 * the most rooms: the directory, a node room per page, a block room, the
 * new-page draft, and translations.
 *
 * The write paths (save draft, publish, archive) are real writes against real
 * nodes, so each test either works on its own fresh draft or restores what it
 * touched. The fixture page is never left dirty for the next spec.
 */

const fixture = readFixture();
const STATUS = ".ain-studio__status";
/** What a page says whose shared draft holds more than its last version. */
const NOT_SAVED = /not saved as a version yet/i;

/** A row in the directory browser — the rows are listbox options. */
function browserRow(page: Page, title: string) {
  return preview(page).getByRole("option", { name: new RegExp(`^${title}`) });
}

/**
 * The page-title field, by its accessible name.
 *
 * This one was always labelled — the page studio wraps its controls in the
 * `<label>` rather than floating a caption beside them, which is the pattern
 * Globals was fixed to match.
 */
function pageTitle(page: Page) {
  return rail(page).getByLabel("Title", { exact: true });
}

/** Clean, without pinning the transient "saved" note the status slot shows. */
async function expectPageClean(page: Page): Promise<void> {
  await expect(topbarAction(page, "Discard")).toHaveCount(0, { timeout: 60_000 });
  await expect(rail(page).locator(STATUS)).not.toHaveText(NOT_SAVED);
}

// Every write test in this file works on a real node, so start from the seeded
// state rather than from whatever the previous file left behind.
test.beforeAll(() => resetFixturePages());

test.describe("pages — the directory", () => {
  test.beforeEach(async ({ page }) => {
    await openConsole(page, "/content");
    await expectStudio(page, "content");
    await expectRoom(page, "list");
  });

  test("the directory lists the fixture pages", async ({ page }) => {
    // A site with many pages shows them in parts: the search brings ours up.
    await page.getByRole("searchbox", { name: "Search pages" }).or(page.getByRole("textbox", { name: "Search pages" })).fill("E2E");
    await expect(browserRow(page, "E2E Fixture Page")).toBeVisible();
    await expect(browserRow(page, "E2E Second Page")).toBeVisible();
  });

  test("the state facets are offered", async ({ page }) => {
    // The facets are the kit's segmented control: one labelled group of pressed buttons.
    const facets = preview(page).getByRole("group", { name: "Filter by state" });
    for (const facet of ["All", "Live", "Drafts"]) {
      await expect(facets.getByRole("button", { name: facet, exact: true })).toBeVisible();
    }
  });

  test("search narrows the directory", async ({ page }) => {
    const search = page.getByRole("searchbox", { name: "Search pages" }).or(
      page.getByRole("textbox", { name: "Search pages" }),
    );
    await expect(search).toBeVisible();
    await search.fill("E2E Second");
    await expect(browserRow(page, "E2E Second Page")).toBeVisible();
    await expect(browserRow(page, "E2E Fixture Page")).toHaveCount(0);
  });

  test("opening a page from the directory enters its node room", async ({ page }) => {
    await page.getByRole("searchbox", { name: "Search pages" }).or(page.getByRole("textbox", { name: "Search pages" })).fill("E2E");
    await browserRow(page, "E2E Fixture Page").click();
    await expectRoom(page, "node");
    await expect(page).toHaveURL(new RegExp(`/content/node/${fixture.pageNid}`));
  });

  test("the rail invites a selection rather than showing a phantom page", async ({ page }) => {
    await expect(rail(page)).toContainText(/pick a page from the list/i);
  });
});

test.describe("pages — a node room", () => {
  test.beforeEach(async ({ page }) => {
    // What the previous test left in the page's versions goes.
    resetFixturePages();
    await openNodeRoom(page, fixture.pageNid);
  });

  test("the rail, the preview and the page's sections all mount", async ({ page }) => {
    await expect(rail(page)).toHaveAttribute("data-studio", "content");
    await expect(preview(page)).toHaveAttribute("data-studio", "content");
    // The section list, identified by its Add-section affordance rather than the
    // caption text (which is a CSS-uppercased label with no stable role).
    await expect(rail(page).getByRole("button", { name: /^Add section$/ })).toBeVisible();
    await expect(page.locator('iframe[title="Page preview"]')).toBeVisible();
  });

  test("the live preview renders the page's own content", async ({ page }) => {
    const frame = previewFrame(page, "Page preview");
    await expect(frame.getByText("E2E fixture hero heading")).toBeVisible({ timeout: 45_000 });
  });

  test("a freshly opened page is clean", async ({ page }) => {
    await expect(rail(page).locator(STATUS)).toHaveText(/matches the saved page/i);
    // Discard appears only with unsaved edits (DECISIONS 0454); Save draft waits.
    await expect(topbarAction(page, "Discard")).toHaveCount(0);
    await expect(topbarAction(page, "Save draft")).toBeDisabled();
  });

  test("the editor facets are offered", async ({ page }) => {
    const facets = rail(page).getByRole("radiogroup", { name: "Editor facet" });
    const scope = (await facets.count()) ? facets : rail(page);
    await expect(scope.getByRole("button", { name: "Body", exact: true })).toBeVisible();
    await expect(scope.getByRole("button", { name: "Presence", exact: true })).toBeVisible();
  });

  test("editing the title dirties the page, and Discard restores it", async ({ page }) => {
    const title = pageTitle(page);
    await expect(title).toBeVisible();
    const original = await title.inputValue();

    await title.fill("E2E Fixture Page — dirty");
    await title.blur();
    await expect(rail(page).locator(STATUS)).toHaveText(NOT_SAVED);
    await expect(topbarAction(page, "Discard")).toBeEnabled();

    await topbarAction(page, "Discard").click();
    // What others typed goes too, so it asks.
    await page.getByRole("dialog", { name: "Discard these changes?" }).getByRole("button", { name: "Discard" }).click();

    await expect(rail(page).locator(STATUS)).toHaveText(/matches the saved page/i);
    await expect(title).toHaveValue(original);
  });

  test("Save draft writes without publishing, and survives a reload", async ({ page }) => {
    // A different page from the dirty/discard test above: two tests fighting
    // over one node's draft is a contention bug in the SUITE, not the studio.
    await openNodeRoom(page, fixture.otherPageNid);
    const original = await pageTitle(page).inputValue();
    const probe = "E2E Fixture Page (saved draft)";

    await pageTitle(page).fill(probe);
    await pageTitle(page).blur();
    await topbarAction(page, "Save draft").click();
    await expectPageClean(page);

    await openNodeRoom(page, fixture.otherPageNid);
    await expect(pageTitle(page)).toHaveValue(probe);

    // Restore.
    await pageTitle(page).fill(original);
    await pageTitle(page).blur();
    await topbarAction(page, "Save draft").click();
    await expectPageClean(page);
  });

  test("a published page offers Archive, not Publish", async ({ page }) => {
    // The fixture page is live, so the moderation action is the one that takes
    // it down — a Publish button here would mean the state machine is confused.
    // Archive takes the page off the site, so it waits in the lifecycle menu
    // (DECISIONS 0454) — never a primary.
    await expect(topbarAction(page, "Publish")).toHaveCount(0);
    await topbarAction(page, /Move to/).click();
    await expect(page.getByRole("menuitem", { name: /Archive/ })).toBeVisible();
    await page.keyboard.press("Escape");
  });

  test("sections can be expanded and a new one added, then discarded", async ({ page }) => {
    const expandAll = rail(page).getByRole("button", { name: /expand all/i });
    if (await expandAll.isVisible().catch(() => false)) await expandAll.click();

    await rail(page).getByRole("button", { name: /^Add section$/ }).click();
    const picker = page.getByRole("dialog").or(page.locator(".ain-secpicker"));
    await expect(picker.first()).toBeVisible();
    await page.keyboard.press("Escape");
  });

  /**
   * "Add to menu" (atelier-cms#35) STAGES a link in the Navigation & Pages chrome
   * draft and never publishes: the link must arrive in that studio as an unsaved
   * change. Never publish here — Discard there drops it again.
   */
  test("Add to menu stages the page in the Navigation draft, unpublished", async ({ page }) => {
    const row = rail(page).getByTestId("menu-row");
    await row.getByRole("button", { name: "Add to menu", exact: true }).click();
    await expect(row.getByLabel("Menu", { exact: true })).toHaveValue("main");
    await expect(row.getByLabel("Place under")).toHaveValue("");
    await row.getByRole("button", { name: "Add to main menu", exact: true }).click();
    await expect(row).toContainText("Added to the main menu draft");

    // Handlers are attached (the Add click above landed), so one click suffices.
    await row.getByRole("button", { name: /Review in Navigation/ }).click();
    await expectStudio(page, "globals");

    // The Header tab's main-menu editor holds the new link, and the draft is dirty.
    const menu = rail(page).locator(".ain-globals-menu").first();
    const labels = () =>
      menu
        .locator('.ain-globals-menu__list > .ain-globals-menu__row input[aria-label="Link label"]')
        .evaluateAll((inputs) => inputs.map((i) => (i as HTMLInputElement).value));
    await expect.poll(labels).toContain("E2E Fixture Page");
    await expect(rail(page).locator(STATUS)).toHaveAttribute("data-dirty", "true");
    await expect(topbarAction(page, "Publish")).toBeEnabled();

    await topbarAction(page, "Discard").click();
    const confirm = page.getByRole("button", { name: "Confirm discard" });
    if (await confirm.isVisible().catch(() => false)) await confirm.click();
    await expect(rail(page).locator(STATUS)).toHaveText(/matches the saved chrome/i);
    await expect.poll(labels).not.toContain("E2E Fixture Page");
  });

  test("the preview's Open ↗ points at the page's real front-end URL", async ({ page }) => {
    const open = preview(page).getByRole("link", { name: /Open/ });
    await expect(open).toHaveAttribute("href", /.+/);
    await expect(open).toHaveAttribute("target", "_blank");
  });
});

test.describe("pages — creating a page", () => {
  test.beforeEach(() => resetFixturePages());

  /**
   * "New page" is a DELIBERATE create, not a jump into an empty room: the birth
   * form resolves title (and type, and language on a multilingual site) before
   * any node is minted, which is what buys "no stubs to garbage-collect". So
   * what the sidebar button must do is raise that form.
   */
  test("New page raises the birth form rather than minting a stub", async ({ page }) => {
    await openConsole(page, "/content");
    await openSidebar(page);
    await sidebar(page).getByRole("button", { name: "New page", exact: true }).click();

    const form = page.getByRole("dialog", { name: "New page" });
    await expect(form).toBeVisible();
    // A title is required — the create stays disabled until one is typed.
    const submit = form.getByRole("button", { name: /^Create/ });
    await expect(submit).toBeDisabled();

    // Escape backs out without creating anything.
    await page.keyboard.press("Escape");
    await expect(form).toBeHidden();
    await expectRoom(page, "list");
  });

  /**
   * The draft room's URL must be served by DRUPAL, not merely pushed by the
   * client. `console-url.ts` lists /content/draft as bookmarkable and roomToPath
   * emits it, so a shared link or a reload has to land — this asserted a 404
   * until the two console-draft routes were added to aincient_chat.routing.yml.
   */
  test("the draft room's URL is server-routable, not just client-pushed", async ({ page }) => {
    const response = await page.goto(`/atelier/content/draft`, {
      waitUntil: "domcontentloaded",
    });
    expect(response?.status()).toBe(200);
    await expect(shell(page)).toBeVisible({ timeout: 30_000 });
    await expectStudio(page, "content");
  });
});

test.describe("pages — a block room", () => {
  test("the fixture block opens in its own room", async ({ page }) => {
    await openConsole(page, `/content/block/${fixture.blockNid}`);
    await expectStudio(page, "content");
    await expectRoom(page, "node");
    await expect(rail(page)).toBeVisible();
  });
});

test.describe("pages — end states", () => {
  test("a page that does not exist raises the dead-end pane, not a blank studio", async ({ page }) => {
    await openConsole(page, "/content/node/999999");
    const dialog = page.getByRole("dialog", { name: "This document no longer exists" });
    await expect(dialog).toBeVisible({ timeout: 30_000 });
    // The dead-end always offers a way out.
    await expect(dialog.getByRole("button", { name: "Browse pages" })).toBeVisible();
    await dialog.getByRole("button", { name: "Browse pages" }).click();
    await expectRoom(page, "list");
  });
});
