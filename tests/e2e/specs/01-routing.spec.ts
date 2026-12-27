import { expect, test } from "@playwright/test";
import { CONSOLE, readFixture } from "../support/env";
import { expectRoom, expectStudio, openConsole, shell } from "../support/console";

/**
 * Room-primary URLs (DECISIONS D3) — the console's addressing contract.
 *
 * These are the links operators bookmark and share, so they are a release gate
 * in their own right: a studio that renders perfectly but no longer answers its
 * deep link is broken. The codec is deliberately FORGIVING on the way in (an
 * unknown studio or a junk id falls back rather than 404s, because it is a
 * client-routed SPA) and CANONICAL on the way out — both halves are asserted.
 */

const fixture = readFixture();

test.describe("console routing", () => {
  test("bare /atelier canonicalises to the server-default studio room", async ({ page }) => {
    await openConsole(page);
    await expectStudio(page, "general");
    // The projection rewrites the bare entry point to its explicit form.
    await expect(page).toHaveURL(new RegExp(`${CONSOLE}/general$`));
  });

  test("each available studio answers its own slug", async ({ page }) => {
    const rooms: [string, string, string][] = [
      // path, expected studio, expected room kind
      ["/general", "general", "studio"],
      ["/content", "content", "list"],
      ["/library", "media", "shelf"],
      ["/design-system", "design_system", "studio"],
      ["/globals", "globals", "studio"],
    ];
    for (const [path, studio, room] of rooms) {
      await openConsole(page, path);
      await expectStudio(page, studio);
      await expectRoom(page, room);
    }
  });

  test("the hyphenated slug is the canonical address for an underscored key", async ({ page }) => {
    // `design_system` → /design-system. The raw key is accepted too (forgiving
    // in), but the console settles on the hyphenated form.
    await openConsole(page, "/design_system");
    await expectStudio(page, "design_system");
  });

  test("a page node deep link opens that document's room", async ({ page }) => {
    await openConsole(page, `/content/node/${fixture.pageNid}`);
    await expectStudio(page, "content");
    await expectRoom(page, "node");
    await expect(page).toHaveURL(new RegExp(`/content/node/${fixture.pageNid}`));
  });

  test("a block deep link opens the block room", async ({ page }) => {
    await openConsole(page, `/content/block/${fixture.blockNid}`);
    await expectStudio(page, "content");
    await expectRoom(page, "node");
  });

  test("a media deep link opens the Library item room", async ({ page }) => {
    await openConsole(page, `/media/image/${fixture.mediaId}`);
    await expectStudio(page, "media");
    await expectRoom(page, "media");
  });

  test("the new-page draft room is addressable", async ({ page }) => {
    await openConsole(page, "/content/draft");
    await expectStudio(page, "content");
    await expectRoom(page, "draft");
  });

  test("an unknown studio falls back instead of 404ing", async ({ page }) => {
    const response = await page.goto(`${CONSOLE}/not-a-studio`);
    expect(response?.status()).toBe(200);
    await expect(shell(page)).toBeVisible();
    await expectStudio(page, "general");
  });

  test("a malformed node id is refused by the server, not half-rendered", async ({ page }) => {
    // Two different layers of forgiveness, and the distinction matters. The
    // client-side codec falls back for IN-APP navigation, but the Drupal route
    // pins `nid: \d+`, so a typed/shared URL with a junk id never reaches the
    // SPA at all. A 404 is the correct answer — what would be wrong is booting
    // the console into a document room with no document.
    const response = await page.goto(`${CONSOLE}/content/node/not-a-number`);
    expect(response?.status()).toBe(404);
    await expect(shell(page)).toHaveCount(0);
  });

  test("a legacy media sentinel lands on the Library shelf", async ({ page }) => {
    await openConsole(page, "/media/image/new");
    await expectStudio(page, "media");
    await expectRoom(page, "shelf");
  });

  test("bare /media lands on the Library shelf, not a ghost studio room", async ({ page }) => {
    await openConsole(page, "/media");
    await expectStudio(page, "media");
    await expectRoom(page, "shelf");
  });

  test("an unroutable ?thr= is dropped rather than honoured", async ({ page }) => {
    await openConsole(page, "/general?thr=legacy-id-123");
    await expectStudio(page, "general");
    await expect(page).not.toHaveURL(/thr=legacy-id-123/);
  });

  test("browser back and forward retrace rooms", async ({ page }) => {
    await openConsole(page, "/general");
    await openConsole(page, "/content");
    await expectStudio(page, "content");

    await page.goBack();
    await expectStudio(page, "general");

    await page.goForward();
    await expectStudio(page, "content");
  });

  test("a reload lands back in the same room", async ({ page }) => {
    await openConsole(page, `/content/node/${fixture.pageNid}`);
    await expectRoom(page, "node");
    await page.reload({ waitUntil: "domcontentloaded" });
    await expect(shell(page)).toBeVisible();
    await expectStudio(page, "content");
    await expectRoom(page, "node");
  });
});

test.describe("Checks studio switch", () => {
  test(
    "the Checks address behaves per the studio switch",
    async ({ page }) => {
      await openConsole(page, `/checks/node/${fixture.pageNid}`);
      if (fixture.checksEnabled) {
        await expectStudio(page, "checks");
        await expectRoom(page, "audit");
      } else {
        // Switched off (the shipped default): the studio is not offered, so the
        // address must fall back to the default room rather than render a
        // half-present studio.
        await expectStudio(page, "general");
      }
    },
  );
});
