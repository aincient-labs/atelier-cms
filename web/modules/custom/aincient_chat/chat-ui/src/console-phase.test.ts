// @vitest-environment jsdom
import { beforeEach, expect, it, vi } from "vitest";

/** One phase for the whole console, read off the stores that own it (0647). */
let nav: typeof import("./console-nav");
let store: typeof import("./page-state");
let phase: typeof import("./console-phase");
let code: string;
let codeChanged: () => void;
let seen: string[];
let answer: (r: Response) => void;

const tick = () => new Promise((r) => setTimeout(r, 20));
const page = () => new Response(JSON.stringify({ node_id: 5, schema: { type: "landing", title: "T", sections: [] } }), { status: 200 });

beforeEach(async () => {
  vi.resetModules();
  code = "ready";
  vi.doMock("./studio-loader", async (original) => ({
    ...(await original<typeof import("./studio-loader")>()),
    studioLoader: { status: () => code, subscribe: (cb: () => void) => ((codeChanged = cb), () => undefined) },
  }));
  vi.stubGlobal("fetch", vi.fn((url: string) =>
    /\/schema/.test(String(url)) ? new Promise<Response>((r) => (answer = r)) : Promise.resolve(new Response("{}", { status: 200 }))));
  nav = await import("./console-nav");
  store = await import("./page-state");
  phase = await import("./console-phase");
  nav.bindRuntime({
    activeThread: () => ({ id: "new", status: "new" }),
    switchToThread: () => undefined,
    switchToNewThread: () => undefined,
  } as never);
  nav.consoleNav.enterRoom({ kind: "list" });
  await tick();
  seen = [phase.consolePhase()];
  phase.subscribePhase(() => {
    if (seen[seen.length - 1] !== phase.consolePhase()) seen.push(phase.consolePhase());
  });
});

it.each(["page", "block"] as const)("opening a %s goes leaving, loading, ready", async (doc) => {
  nav.consoleNav.enterRoom({ kind: "node", doc, nid: 5, langcode: null });
  expect(phase.consolePhase()).toBe("leaving");
  await tick();
  expect(phase.consolePhase()).toBe("loading");
  answer(page());
  await tick();
  expect(seen).toEqual(["ready", "leaving", "loading", "ready"]);
});

it.each(["page", "block"] as const)("a %s read again, with no navigation, is loading too", async (doc) => {
  const read = doc === "page" ? store.loadPageIntoStudio("5") : store.loadBlockIntoStudio("5");
  expect(phase.consolePhase()).toBe("loading");
  answer(page());
  await read;
  expect(phase.consolePhase()).toBe("ready");
});

it("a read that fails does not stay loading", async () => {
  const read = store.loadBlockIntoStudio("5").catch(() => undefined);
  answer(new Response("{}", { status: 500 }));
  await read;
  expect(phase.consolePhase()).toBe("ready");
});

it("a page that is gone is missing, and leaving it is leaving", async () => {
  nav.consoleNav.enterRoom({ kind: "node", doc: "page", nid: 5, langcode: null });
  await tick();
  answer(new Response("{}", { status: 404 }));
  await tick();
  expect(phase.consolePhase()).toBe("missing");
  nav.consoleNav.enterRoom({ kind: "list" });
  expect(phase.consolePhase()).toBe("leaving");
  await tick();
  expect(phase.consolePhase()).toBe("ready");
});

it("the question about unsaved changes is not leaving yet", async () => {
  nav.consoleNav.setDirty(true);
  nav.consoleNav.enterRoom({ kind: "studio", studio: "brand" });
  expect([phase.consolePhase(), phase.nextStudio()]).toEqual(["ready", undefined]);
  nav.consoleNav.discard();
  expect([phase.consolePhase(), phase.nextStudio()]).toEqual(["leaving", "brand"]);
  await tick();
  expect([phase.consolePhase(), phase.nextStudio()]).toEqual(["ready", undefined]);
});

it("a studio whose code is on its way is entering, and one that failed is missing", () => {
  code = "loading";
  codeChanged();
  code = "failed";
  codeChanged();
  expect(seen).toEqual(["ready", "entering", "missing"]);
});

it.each(["page", "block"] as const)("a %s nobody waits for any more is not loading, in the list or in another studio", async (doc) => {
  for (const room of [{ kind: "list" }, { kind: "studio", studio: "brand" }] as const) {
    nav.consoleNav.enterRoom({ kind: "node", doc, nid: 5, langcode: null });
    await tick();
    expect(phase.consolePhase()).toBe("loading");
    nav.consoleNav.enterRoom(room);
    await tick();
    expect(phase.consolePhase()).toBe("ready");
  }
});

it("the open page kept in Checks ends the loading of what was on its way", () => {
  void store.loadPageIntoStudio("5");
  store.keepOpenDoc();
  expect(phase.consolePhase()).toBe("ready");
});

it("the late end of a dropped read leaves the next one loading", async () => {
  void store.loadPageIntoStudio("5");
  const first = answer;
  void store.loadPageIntoStudio("6");
  first(page());
  await tick();
  expect(phase.consolePhase()).toBe("loading");
});

it("a page that is there is ready while its shared draft is still opening", async () => {
  vi.stubGlobal("fetch", vi.fn((url: string) =>
    /\/schema/.test(String(url))
      ? Promise.resolve(new Response(JSON.stringify({ node_id: 5, schema: { type: "landing", title: "T", sections: [] }, can_edit: true, moderation: { can_edit: true } }), { status: 200 }))
      : new Promise<Response>(() => undefined)));
  nav.consoleNav.enterRoom({ kind: "node", doc: "page", nid: 5, langcode: null });
  await tick();
  expect([store.getPageNode(), nav.consoleNav.inNav("loadingDoc"), phase.consolePhase()]).toEqual(["5", true, "ready"]);
});
