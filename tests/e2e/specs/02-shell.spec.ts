import { expect, test } from "@playwright/test";
import {
  chatColumn,
  clickUntilStudio,
  enterSection,
  enterSiteSection,
  expectRoom,
  expectStudio,
  openConsole,
  shell,
  sidebar,
  siteMenu,
  siteTrigger,
} from "../support/console";

/**
 * The console chrome that is common to every studio: the section nav, the
 * sidebar and the account menu.
 *
 * The nav is tiered — Tier-1 sections (Pages, Library) sit in the header, and
 * the site-level studios (Identity, Navigation & Pages, Settings, Components) live
 * behind a "Site" disclosure. That tiering is a deliberate IA decision, so it is
 * asserted rather than worked around.
 */

test.describe("console shell", () => {
  test("the header offers the Tier-1 sections", async ({ page }) => {
    await openConsole(page);
    const nav = page.getByRole("navigation", { name: "Sections" });
    await expect(nav.getByRole("button", { name: "Pages", exact: true })).toBeVisible();
    await expect(nav.getByRole("button", { name: "Library", exact: true })).toBeVisible();
    await expect(nav.getByRole("button", { name: "Site", exact: true })).toBeVisible();
  });

  test("the Site disclosure reveals the site-level studios", async ({ page }) => {
    await openConsole(page);
    const nav = page.getByRole("navigation", { name: "Sections" });
    const trigger = nav.getByRole("button", { name: "Site", exact: true });

    // Collapsed by default — the whole point of the tier. The menu's options
    // only exist in the DOM while it is open.
    await expect(trigger).toHaveAttribute("aria-expanded", "false");
    await expect(siteMenu(page)).toHaveCount(0);

    await trigger.click();
    // While open Radix aria-hides the page behind the menu, so the trigger is
    // read by CSS rather than role.
    await expect(siteTrigger(page)).toHaveAttribute("aria-expanded", "true");
    for (const name of ["Identity", "Navigation & Pages", "Settings", "Components"]) {
      await expect(siteMenu(page).getByRole("menuitemradio", { name, exact: true })).toBeVisible();
    }
  });

  test("section nav navigates and updates the URL", async ({ page }) => {
    await openConsole(page);

    await enterSection(page, "Pages");
    await expectStudio(page, "content");
    await expect(page).toHaveURL(/\/atelier\/content$/);

    await enterSection(page, "Library");
    await expectStudio(page, "media");
    await expect(page).toHaveURL(/\/atelier\/library$/);

    await enterSiteSection(page, "Identity");
    await expectStudio(page, "design_system");
    await expect(page).toHaveURL(/\/atelier\/design-system$/);

    await enterSiteSection(page, "Navigation & Pages");
    await expectStudio(page, "globals");
    await expect(page).toHaveURL(/\/atelier\/globals$/);
  });

  test("the home button returns to the operator chat", async ({ page }) => {
    await openConsole(page, "/design-system");
    await expectStudio(page, "design_system");
    await clickUntilStudio(
      page.getByRole("button", { name: "Home — operator chat" }),
      page,
      "general",
    );
  });

  test("the sidebar is present and scoped to the section", async ({ page }) => {
    await openConsole(page, "/general");
    await expect(sidebar(page)).toBeAttached();

    // Content pins its own two entry points above the WIP list. `exact` matters:
    // thread titles like "Create artist landing page · New page" would otherwise
    // match too.
    await openConsole(page, "/content");
    await expect(sidebar(page).getByRole("button", { name: "New page", exact: true })).toBeVisible();
    await expect(sidebar(page).getByRole("button", { name: "Browse pages", exact: true })).toBeVisible();
  });

  test("the account menu offers the operator's own actions", async ({ page }) => {
    await openConsole(page);
    await page.getByRole("button", { name: /^Account:/ }).click();
    // The menu mixes buttons (in-console panes) and links (Drupal admin, logout);
    // `menuitem` is what they have in common.
    for (const item of ["Manage account", "System", "Set up AI providers", "Log out"]) {
      await expect(page.getByRole("menuitem", { name: item })).toBeVisible();
    }
  });

  test("View site links out to the front end", async ({ page }) => {
    await openConsole(page);
    await expect(page.getByRole("button", { name: "View site" })).toBeVisible();
  });

  test("the general studio is chat-only — no editor rail, no preview", async ({ page }) => {
    await openConsole(page, "/general");
    await expectStudio(page, "general");
    await expectRoom(page, "studio");
    await expect(chatColumn(page)).toBeVisible();
    await expect(page.getByTestId("studio-rail")).toHaveCount(0);
    await expect(page.getByTestId("studio-preview")).toHaveCount(0);
  });
});
