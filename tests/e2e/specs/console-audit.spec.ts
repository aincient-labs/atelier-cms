import { expect, test, type Page } from "@playwright/test";
import { existsSync, mkdirSync, readFileSync, writeFileSync } from "node:fs";
import { resolve } from "node:path";
import { auditProbe, type AuditResult } from "../support/audit-probe";
import { CONSOLE, E2E_ROOT, readFixture } from "../support/env";

/**
 * The console UI audit as a regression gate (plans/console-ui-audit.md M6).
 *
 * Every console state the 2026-11-12 audit walked, at four widths in light plus
 * the desktop width in dark, measured by {@link auditProbe}. Each check is one
 * of two kinds:
 *
 *  - **zero** — the milestone that fixes it has landed, so any finding fails
 *    (since M1: hidden focus, contrast, opacity dimming, sideways overflow;
 *    since M5: glyph icons and click targets under 24px);
 *  - **ratchet** — today's count per state is the baseline in
 *    `console-audit.baseline.json`; a state may only go down. As a milestone
 *    lands, lower its baseline (`AUDIT_UPDATE_BASELINE=1`) and, once a check is
 *    empty everywhere, move it to ZERO_CHECKS.
 *
 * The run writes `audit-report/<state>.json` + a screenshot per state (gitignored),
 * the input for re-publishing the audit page after each milestone.
 *
 * Its own Playwright project (`--project=audit`): ~200 page loads is too slow
 * for the studios gate, so a bare `ddev e2e` leaves it out. Run it with
 * `ddev e2e-audit` (the site as it is, no reinstall) before merging any console
 * UI change.
 */

// Zero since M1 (2026-11-12): N1 hidden focus, N2 contrast; dimming and
// sideways overflow were already clean everywhere. Zero since M5: N4 glyphs
// (kit SVG icons) and small targets (the last were the Page studio's facet).
const ZERO_CHECKS = ["hiddenFocus", "contrast", "dimmed", "overflowX", "glyphs", "small"] as const;
const RATCHET_CHECKS = ["rows", "depth"] as const;
/**
 * R1 (0516, audit M3; chat and onboarding since 0518): inside a pane, nothing
 * nests more than one box deep. Hard everywhere except the kit gallery, whose
 * specimens are plates holding controls.
 */
const MAX_DEPTH = 1;
const DEPTH_EXEMPT = /^kit\b/;
type Check = (typeof ZERO_CHECKS)[number] | (typeof RATCHET_CHECKS)[number];
type Counts = Partial<Record<Check, number>>;

const BASELINE_PATH = resolve(E2E_ROOT, "specs/console-audit.baseline.json");
const REPORT_DIR = resolve(E2E_ROOT, "audit-report");
const UPDATE = process.env.AUDIT_UPDATE_BASELINE === "1";

const VIEWPORTS = [
  { w: 1440, h: 900, theme: "light" },
  { w: 1024, h: 768, theme: "light" },
  { w: 768, h: 1024, theme: "light" },
  { w: 390, h: 844, theme: "light" },
  { w: 1440, h: 900, theme: "dark" },
] as const;

type Act = (page: Page) => Promise<void>;
type State = {
  id: string;
  path: (f: ReturnType<typeof readFixture>) => string;
  act?: Act;
  /** The state only exists from this width up (e.g. the Site disclosure folds into the crumb ≤ 768px). */
  minWidth?: number;
};

/** Click the first on-screen match; reveal the rail sheet first if needed. */
function onScreen(role: Parameters<Page["getByRole"]>[0], name: string | RegExp, exact = false): Act {
  return async (page) => {
    const find = async () => {
      const all = page.getByRole(role, { name, exact });
      const n = await all.count();
      for (let i = 0; i < n; i++) {
        const el = all.nth(i);
        if (!(await el.isVisible())) continue;
        // Below the fold is fine (scroll to it); off-canvas sideways is not.
        await el.scrollIntoViewIfNeeded({ timeout: 1000 }).catch(() => {});
        const box = await el.boundingBox();
        const vp = page.viewportSize()!;
        if (box && box.x >= 0 && box.x < vp.width && box.y >= 0 && box.y < vp.height && (await el.isVisible())) return el;
      }
      return null;
    };
    let el = await find();
    const toggle = page.locator(".ain-topbar__edittoggle");
    if (!el && (await toggle.isVisible().catch(() => false))) {
      await toggle.click();
      await page.waitForTimeout(400);
      el = await find();
    }
    if (!el) throw new Error(`no on-screen ${role} "${name}"`);
    await el.click({ timeout: 4000 });
    await page.waitForTimeout(500);
  };
}
const seq =
  (...acts: Act[]): Act =>
  async (page) => {
    for (const a of acts) await a(page);
  };
const takeOver: Act = async (page) => {
  await onScreen("button", "Take over")(page).catch(() => {});
};
const accountItem =
  (item: string): Act =>
  async (page) => {
    await onScreen("button", "Account")(page);
    await page.getByRole("menuitem", { name: item }).click();
    await page.waitForTimeout(1000);
  };

/** The name-invite row, injected (it only shows on a first claim). Marked so colour checks skip it. */
const INVITE = `<div class="ain-nameinvite" role="group" data-audit-injected><div class="ain-nameinvite__say"><span class="ain-nameinvite__lead">That’s yours.</span> <span class="ain-nameinvite__ask">What should we call you?</span></div><div class="ain-nameinvite__row"><input class="ain-nameinvite__input" type="text" placeholder="Your name"><button class="ain-btn ain-topbtn ain-topbtn--sm" disabled>Save</button><button type="button" class="ain-btn ain-nameinvite__dismiss" aria-label="Dismiss"></button></div></div>`;

const STATES: State[] = [
  { id: "chat", path: () => "/general" },
  {
    id: "chat · thread menu",
    path: () => "/general",
    act: async (page) => {
      await onScreen("button", "Conversations")(page);
      const row = page.locator(".ain-tli").first();
      await row.hover();
      await row.getByRole("button", { name: "Thread options" }).click({ timeout: 4000 });
      await expect(page.getByRole("menu").first()).toBeVisible();
    },
  },
  { id: "chat · site menu", path: () => "/general", act: onScreen("button", "Site", true), minWidth: 1024 },
  { id: "chat · account menu", path: () => "/general", act: onScreen("button", "Account") },
  { id: "chat · conversations", path: () => "/general", act: onScreen("button", "Conversations") },
  {
    id: "chat · name invite",
    path: () => "/general",
    act: async (page) => {
      await page.evaluate((h) => {
        const d = document.querySelector(".ain-composer-dock");
        if (!d) throw new Error("no composer dock");
        const t = document.createElement("div");
        t.innerHTML = h;
        d.insertBefore(t.firstElementChild!, d.children[1] ?? null);
      }, INVITE);
    },
  },
  {
    id: "chat · long draft",
    path: () => "/general",
    act: async (page) => {
      await page
        .getByRole("textbox", { name: /how can i help/i })
        .fill("Make the hero warmer, swap the second image for the fox, and tighten the FAQ copy.\nAlso check the footer links.\nAnd the menu.");
    },
  },
  { id: "pages list", path: () => "/content" },
  { id: "pages · new page", path: () => "/content", act: onScreen("button", "New page") },
  { id: "page studio", path: (f) => `/content/node/${f.pageNid}` },
  { id: "page studio · section open", path: (f) => `/content/node/${f.pageNid}`, act: seq(takeOver, onScreen("button", /^Hero/)) },
  { id: "page studio · presence", path: (f) => `/content/node/${f.pageNid}`, act: onScreen("button", "Presence") },
  { id: "page studio · workflow menu", path: (f) => `/content/node/${f.pageNid}`, act: onScreen("button", "More workflow actions") },
  { id: "page studio · add to menu", path: (f) => `/content/node/${f.pageNid}`, act: onScreen("button", "Add to menu") },
  { id: "page studio · add section", path: (f) => `/content/node/${f.pageNid}`, act: seq(takeOver, onScreen("button", "Add section")) },
  { id: "library", path: () => "/library" },
  { id: "library · image", path: (f) => `/media/image/${f.mediaId}` },
  { id: "library · block", path: (f) => `/library/block/${f.blockNid}` },
  { id: "identity", path: () => "/design-system" },
  { id: "identity · identity group", path: () => "/design-system", act: onScreen("button", /^Identity Name/) },
  { id: "identity · color popover", path: () => "/design-system", act: onScreen("button", /^Edit Brand primary/) },
  { id: "identity · shape group", path: () => "/design-system", act: onScreen("button", /^Shape & depth/) },
  { id: "identity · components group", path: () => "/design-system", act: onScreen("button", /^Components Override/) },
  { id: "navigation · header", path: () => "/globals" },
  { id: "navigation · footer", path: () => "/globals", act: onScreen("tab", "Footer") },
  { id: "navigation · pages", path: () => "/globals", act: onScreen("tab", "Pages") },
  { id: "settings", path: () => "/settings" },
  { id: "components", path: () => "/components" },
  { id: "components · hero open", path: () => "/components", act: onScreen("button", /^Hero/) },
  { id: "components · packs", path: () => "/components", act: onScreen("button", "Packs") },
  { id: "checks", path: (f) => `/checks/node/${f.pageNid}` },
  { id: "account · manage", path: () => "/general", act: accountItem("Manage account") },
  { id: "account · system", path: () => "/general", act: accountItem("System") },
  { id: "account · ai providers", path: () => "/general", act: accountItem("Set up AI providers") },
  { id: "site menu · open", path: () => "/content", act: onScreen("button", "Site", true), minWidth: 1024 },
  { id: "kit", path: () => "/dev/kit" },
  { id: "kit · popover", path: () => "/dev/kit", act: onScreen("button", "Open popover") },
  { id: "kit · menu", path: () => "/dev/kit", act: onScreen("button", "More actions") },
  { id: "kit · listbox", path: () => "/dev/kit", act: async (page) => void (await page.locator("[aria-haspopup=listbox]").first().click()) },
  { id: "kit · dialog", path: () => "/dev/kit", act: onScreen("button", "Open a form dialog") },
];

function counts(r: AuditResult): Counts {
  return {
    hiddenFocus: r.hiddenFocus.length,
    contrast: r.contrast.length,
    dimmed: r.dimmed.length,
    glyphs: r.glyphs.length,
    rows: r.rows.length,
    overflowX: r.overflowX > 0 ? 1 : 0,
    small: r.small.length,
    depth: r.depth.max,
  };
}

function readBaseline(): Record<string, Counts> {
  return existsSync(BASELINE_PATH) ? JSON.parse(readFileSync(BASELINE_PATH, "utf8")) : {};
}

const slug = (s: string) => s.replace(/[^a-z0-9]+/gi, "_").replace(/^_|_$/g, "");

for (const vp of VIEWPORTS) {
  const tag = `${vp.w}${vp.theme === "dark" ? "-dark" : ""}`;
  test.describe(`console audit @ ${tag}`, () => {
    test.use({ viewport: { width: vp.w, height: vp.h }, colorScheme: vp.theme });
    if (vp.theme === "dark") {
      test.beforeEach(async ({ context }) => {
        await context.addInitScript(() => {
          try {
            localStorage.setItem("aincient-theme", "dark");
          } catch {
            /* storage blocked: the colour scheme still applies */
          }
        });
      });
    }

    for (const state of STATES) {
      test(state.id, async ({ page }) => {
        test.skip(vp.w < (state.minWidth ?? 0), `no such state below ${state.minWidth}px`);
        const fixture = readFixture();
        const key = `${state.id} @ ${tag}`;
        await page.goto(`${CONSOLE}${state.path(fixture)}`, { waitUntil: "domcontentloaded" });
        // The kit gallery is its own island, not the console shell.
        await expect(page.locator('[data-testid="console-shell"], .ain-kitgallery__specimen').first()).toBeVisible({
          timeout: 30_000,
        });
        // Let lazy studio chunks, previews and fonts settle before measuring.
        await page.waitForLoadState("networkidle").catch(() => {});
        await page.waitForTimeout(800);
        if (state.act) {
          try {
            await state.act(page);
          } catch (e) {
            test.skip(true, `state not reachable on this fixture: ${(e as Error).message.split("\n")[0]}`);
          }
        }
        // Park the pointer so a hover fill from the last click isn't measured as a box.
        await page.mouse.move(0, 0);
        await page.waitForTimeout(300);

        const result = await page.evaluate(auditProbe);
        const got = counts(result);
        mkdirSync(resolve(REPORT_DIR, "shots"), { recursive: true });
        const file = `${slug(state.id)}-${tag}`;
        await page.screenshot({ path: resolve(REPORT_DIR, "shots", `${file}.jpg`), type: "jpeg", quality: 72 });
        writeFileSync(
          resolve(REPORT_DIR, `${file}.json`),
          JSON.stringify({ id: state.id, w: vp.w, theme: vp.theme, url: page.url(), counts: got, ...result }, null, 1),
        );

        if (UPDATE) {
          const base = readBaseline();
          base[key] = Object.fromEntries(RATCHET_CHECKS.map((c) => [c, got[c]])) as Counts;
          const sorted = Object.fromEntries(Object.entries(base).sort(([a], [b]) => a.localeCompare(b)));
          writeFileSync(BASELINE_PATH, JSON.stringify(sorted, null, 1) + "\n");
        }

        for (const c of ZERO_CHECKS) {
          expect.soft(got[c], `${c} @ ${key}: ${JSON.stringify(result[c]).slice(0, 600)}`).toBe(0);
        }
        const base = readBaseline()[key];
        if (!base) {
          expect.soft(false, `no baseline for "${key}" — run with AUDIT_UPDATE_BASELINE=1`).toBe(true);
          return;
        }
        if (!DEPTH_EXEMPT.test(state.id)) {
          expect
            .soft(got.depth!, `boxes nest deeper than ${MAX_DEPTH} @ ${key} (R1): ${JSON.stringify(result.depth.deepest).slice(0, 600)}`)
            .toBeLessThanOrEqual(MAX_DEPTH);
        }
        for (const c of RATCHET_CHECKS) {
          const detail = c === "depth" ? result.depth.deepest : result[c];
          expect
            .soft(got[c]!, `${c} rose above its baseline @ ${key}: ${JSON.stringify(detail).slice(0, 600)}`)
            .toBeLessThanOrEqual(base[c] ?? 0);
        }
      });
    }
  });
}
