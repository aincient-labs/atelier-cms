import { expect, type Locator, type Page } from "@playwright/test";
import { CONSOLE } from "./env";

/**
 * The console page object.
 *
 * Locators bind, in order of preference, to:
 *   1. the shell's `data-testid` / `data-studio` / `data-room` anchors — the
 *      routing truth, stamped by the component that already knows it;
 *   2. ARIA roles + accessible names, which the console is scrupulous about;
 *   3. visible copy, only where nothing better exists.
 *
 * Nothing here asserts model-authored text.
 */

/** The console shell — present once the React island has hydrated. */
export function shell(page: Page): Locator {
  return page.getByTestId("console-shell");
}

/** The active studio's editor rail (absent in chat-only studios). */
export function rail(page: Page): Locator {
  return page.getByTestId("studio-rail");
}

/** The active studio's preview pane (absent in chat-only studios). */
export function preview(page: Page): Locator {
  return page.getByTestId("studio-preview");
}

/** The chat column (absent for an editor-only studio with no history). */
export function chatColumn(page: Page): Locator {
  return page.getByTestId("chat-column");
}

/** The section sidebar (thread list / page WIP list). */
export function sidebar(page: Page): Locator {
  return page.getByTestId("section-sidebar");
}

/** The composer's message box. */
export function composer(page: Page): Locator {
  return page.getByRole("textbox", { name: /how can i help you today/i });
}

/**
 * Open a console path and wait for the SPA to settle into a room.
 *
 * Waits on the shell's `data-studio` rather than a timeout: the island resolves
 * its room client-side after boot, so the URL alone does not mean it has landed.
 */
export async function openConsole(page: Page, path = ""): Promise<void> {
  await page.goto(`${CONSOLE}${path}`, { waitUntil: "domcontentloaded" });
  await expect(shell(page)).toBeVisible({ timeout: 30_000 });
  await expect(shell(page)).toHaveAttribute("data-studio", /.+/);
  if (path === "") {
    // data-studio is painted before the deep link is resolved. url-sync resolves
    // the bare /atelier to the boot room only once the thread list lands, and
    // canonicalises the address bar to /atelier/general when it is done — a
    // click that arrives earlier is overwritten by that resolution. The
    // canonical URL is the "boot finished" signal.
    await expect(page).toHaveURL(/\/atelier\/[a-z-]+$/);
  }
}

/** Assert which studio the console resolved into. */
export async function expectStudio(page: Page, key: string): Promise<void> {
  await expect(shell(page)).toHaveAttribute("data-studio", key);
}

/** Assert which room kind the console resolved into. */
export async function expectRoom(page: Page, kind: string): Promise<void> {
  await expect(shell(page)).toHaveAttribute("data-room", kind);
}

/** The studio's primary actions, portalled into the top bar. */
export function topbarAction(page: Page, name: string | RegExp): Locator {
  return page.locator("#ain-studio-actions").getByRole("button", { name });
}

/** A live-preview iframe by its stable title ("Page preview", "Brand preview", …). */
export function previewFrame(page: Page, title: string) {
  return page.frameLocator(`iframe[title="${title}"]`);
}

/**
 * Click something and wait for the console to land in `studio`, retrying the
 * click a few times.
 *
 * Not paranoia: the island paints its nav before React attaches handlers, so a
 * click that arrives in that window is swallowed silently. Retrying is honest
 * about the race; a bare `waitForTimeout` before every click would just hide it
 * behind a slower suite.
 */
export async function clickUntilStudio(target: Locator, page: Page, studio: string): Promise<void> {
  await expect(target).toBeVisible();
  for (let attempt = 0; attempt < 3; attempt++) {
    await target.click();
    try {
      await expect(shell(page)).toHaveAttribute("data-studio", studio, { timeout: 5_000 });
      return;
    } catch {
      /* handlers were not attached yet — try again */
    }
  }
  await expect(shell(page)).toHaveAttribute("data-studio", studio);
}

/** The studio a Tier-1 / Tier-2 nav entry leads to. */
const SECTION_STUDIO: Record<string, string> = {
  Pages: "content",
  Library: "media",
  Identity: "design_system",
  "Navigation & Pages": "globals",
  Settings: "settings",
  Components: "components",
  Checks: "checks",
};

/** Enter a top-level section from the header nav (Pages / Library). */
export async function enterSection(page: Page, name: string): Promise<void> {
  const nav = page.getByRole("navigation", { name: "Sections" });
  await clickUntilStudio(nav.getByRole("button", { name, exact: true }), page, SECTION_STUDIO[name]);
}

/**
 * Open a Tier-2 section (Identity / Navigation & Pages / Settings / Components)
 * behind the "Site" disclosure.
 *
 * The disclosure is a Radix dropdown menu: its entries are `menuitemradio`s and
 * exist in the DOM only while it is open. While open, Radix aria-hides the rest
 * of the page, so the trigger drops out of role queries — use
 * {@link siteTrigger} (CSS) to read its `aria-expanded`.
 */
export function siteMenu(page: Page): Locator {
  return page.getByRole("menu", { name: "Site" });
}

/** The "Site" trigger by CSS, which still resolves while Radix aria-hides it. */
export function siteTrigger(page: Page): Locator {
  return page.locator('nav[aria-label="Sections"] button[aria-label="Site"]');
}

export async function enterSiteSection(page: Page, name: string): Promise<void> {
  const trigger = siteTrigger(page);
  const option = siteMenu(page).getByRole("menuitemradio", { name, exact: true });
  // A menu that is closing is still visible for a moment: what counts is whether
  // the trigger says it is open, and a click on an entry that is going away is
  // tried again from the start.
  await expect(async () => {
    if ((await trigger.getAttribute("aria-expanded")) !== "true") {
      await expect(siteMenu(page)).toHaveCount(0, { timeout: 2_000 });
      await trigger.click({ timeout: 2_000 });
    }
    await option.click({ timeout: 2_000 });
    await expect(shell(page)).toHaveAttribute("data-studio", SECTION_STUDIO[name], { timeout: 5_000 });
  }).toPass({ timeout: 40_000 });
}

/**
 * Send one message and wait for the agent turn to finish.
 *
 * The completion signal is structural: assistant-ui swaps Send for Stop while a
 * run is in flight, so the turn is over when Stop is gone and Send is back. We
 * never wait on text, which the model owns.
 */
export async function sendChat(page: Page, text: string, timeout = 240_000): Promise<void> {
  const box = composer(page);
  await expect(box).toBeEditable();
  await box.fill(text);
  await page.getByRole("button", { name: "Send", exact: true }).click();

  const stop = page.getByRole("button", { name: "Stop", exact: true });
  // The run may be short enough that Stop never paints; either way, what we
  // need is for no run to be in flight by the end.
  await stop.waitFor({ state: "visible", timeout: 30_000 }).catch(() => {});
  await expect(stop).toBeHidden({ timeout });
}

/** The assistant messages currently in the thread. */
export function assistantMessages(page: Page): Locator {
  return page.locator(".ain-msg--assistant, [data-role='assistant'], .aui-assistant-message-root");
}

/**
 * Open a saved page and wait for its shared draft.
 *
 * The rail paints before the draft has answered, and what the draft holds then
 * takes the place of the saved page: typing waits for it.
 */
export async function openNodeRoom(page: Page, nid: number): Promise<void> {
  const opened = page.waitForResponse((r) => r.url().includes("/drafts/open"), { timeout: 30_000 }).catch(() => null);
  await openConsole(page, `/content/node/${nid}`);
  await expectRoom(page, "node");
  await opened;
}

/**
 * Click something and wait for the console to land in `room`.
 *
 * Same hydration race as {@link clickUntilStudio}, for the controls that move
 * between rooms within one studio (New page → the draft room).
 */
export async function clickUntilRoom(target: Locator, page: Page, room: string): Promise<void> {
  await expect(target).toBeVisible();
  for (let attempt = 0; attempt < 3; attempt++) {
    await target.click();
    try {
      await expect(shell(page)).toHaveAttribute("data-room", room, { timeout: 5_000 });
      return;
    } catch {
      /* handlers were not attached yet — try again */
    }
  }
  await expect(shell(page)).toHaveAttribute("data-room", room);
}

/**
 * Make sure the section sidebar is expanded.
 *
 * Entering an editor studio collapses it to give the split pane room, so a test
 * that needs a sidebar control has to ask for it back rather than assume.
 */
export async function openSidebar(page: Page): Promise<void> {
  const bar = sidebar(page);
  if ((await bar.getAttribute("class"))?.includes("ain-sidebar--closed")) {
    await page.getByRole("button", { name: "Conversations" }).click();
    await expect(bar).not.toHaveClass(/ain-sidebar--closed/);
  }
}

/**
 * Click a control that the shelf/directory only arms on row hover.
 *
 * These buttons ship `pointer-events: none` until their row is hovered, so a
 * direct click never lands. Hovering the row first is exactly what an operator
 * does.
 */
export async function clickOnHover(row: Locator, control: Locator): Promise<void> {
  await row.hover();
  await expect(control).toBeVisible();
  await control.click();
}

/**
 * Dismiss whatever transient overlay is on screen (dirty guard, preview-link
 * notice) so a test can leave a studio it dirtied.
 */
export async function discardIfDirty(page: Page): Promise<void> {
  const discard = topbarAction(page, /^Discard$/);
  if (await discard.isVisible().catch(() => false)) {
    if (await discard.isEnabled().catch(() => false)) {
      await discard.click();
      // The studio may ask the server first whose work is in the draft, so the
      // question comes a moment later, or not at all: then the button goes.
      const confirm = page.locator('[role="dialog"], [role="alertdialog"]').getByRole("button", { name: /^Discard/ });
      await expect(async () => {
        if (await confirm.isVisible()) await confirm.click({ timeout: 1000 });
        await expect(discard).toBeHidden({ timeout: 500 }).catch(() => expect(discard).toBeDisabled({ timeout: 100 }));
        await expect(confirm).toBeHidden({ timeout: 500 });
      }).toPass({ timeout: 15000 });
    }
  }
}
