import { expect, test, type APIRequestContext } from "@playwright/test";
import { BASE_URL, drush, readFixture } from "../support/env";
import { openConsole } from "../support/console";

/**
 * The live site under a publish: visitors read while the menu, the front page
 * and the brand are published, and never get an error, neither then nor
 * afterwards. A menu published at the wrong moment once left every page
 * answering 500 until the next publish (review 2026-12-26, B1-04).
 *
 * Each address gets its own number, so Drupal answers and not a page cache.
 */
const VISITORS = 4;
const ROUNDS = 4;

type Link = { id?: number; title: string; url: string; enabled: boolean; children?: Link[] };
type Manifest = {
  menus: { main: Link[] };
  menu_versions: Record<string, string>;
  identity: { site: { front: string } };
};

let n = 0;
const read = async (visitor: APIRequestContext, path: string): Promise<number> => (await visitor.get(`${path}?visit=${++n}`)).status();

test("visitors never see an error while the site is published", async ({ page, playwright }) => {
  test.setTimeout(180_000);
  const { pageNid, otherPageNid } = readFixture();
  const paths = ["/", `/node/${pageNid}`, `/node/${otherPageNid}`];
  const visitor = await playwright.request.newContext({ baseURL: BASE_URL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
  for (const path of paths) expect(await read(visitor, path), `${path} before`).toBe(200);

  await openConsole(page, "/globals");
  const manifest = (): Promise<Manifest> => page.evaluate(() => fetch("/atelier/chrome/manifest").then((r) => r.json()));
  // The console's own way to publish: its fetch carries the token.
  const publish = async (slice: (now: Manifest) => object): Promise<Manifest> => {
    const now = await manifest();
    const answer = await page.evaluate(
      async (body) => {
        const r = await fetch("/atelier/chrome/save", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });
        return { status: r.status, body: await r.json() };
      },
      { ...slice(now), versions: now.menu_versions, from: { site: now.identity.site } },
    );
    expect(answer.status, JSON.stringify(answer.body).slice(0, 300)).toBe(200);
    return answer.body as Manifest;
  };

  const before = await manifest();
  const surface = drush(["config:get", "aincient_pages.brand", "tokens.neutral_surface", "--format=string"], { quiet: true }).trim();
  const seen: Record<string, number> = {};
  let reading = true;
  const visitors = Array.from({ length: VISITORS }, async (_, i) => {
    for (let k = i; reading; k++) {
      const path = paths[k % paths.length];
      const key = `${await read(visitor, path)} ${path}`;
      seen[key] = (seen[key] ?? 0) + 1;
    }
  });
  try {
    const links = Array.from({ length: 8 }, (_, i): Link => ({ title: `Read while ${i}`, url: `/node/${pageNid}`, enabled: true }));
    for (let round = 0; round < ROUNDS; round++) {
      await publish((now) => ({ menus: { main: [...now.menus.main, ...links] } }));
      await publish((now) => ({ menus: { main: now.menus.main.slice(0, -1) } }));
      await publish(() => ({ identity: { site: { front: `entity:node:${round % 2 ? pageNid : otherPageNid}` } } }));
      drush(["config:set", "aincient_pages.brand", "tokens.neutral_surface", round % 2 ? "#fafafa" : "#f0f0f0", "--yes"], { quiet: true });
      await publish((now) => ({ menus: { main: now.menus.main.filter((link) => !link.title.startsWith("Read while")) } }));
    }
  } finally {
    reading = false;
    await Promise.all(visitors);
    drush(["config:set", "aincient_pages.brand", "tokens.neutral_surface", surface, "--yes"], { quiet: true });
    await publish((now) => ({
      menus: { main: now.menus.main.filter((link) => !link.title.startsWith("Read while")) },
      identity: { site: { front: before.identity.site.front } },
    }));
  }

  expect(Object.keys(seen).filter((key) => !key.startsWith("200")), JSON.stringify(seen)).toEqual([]);
  // The fault stayed after the publish: once more, calmly.
  for (const path of paths) expect(await read(visitor, path), `${path} afterwards`).toBe(200);
  expect((await manifest()).menus.main.map((link) => link.title)).toEqual(before.menus.main.map((link) => link.title));
  await visitor.dispose();
});
