// @vitest-environment jsdom
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { cleanup, renderHook } from "@testing-library/react";

/** The browser's own ways off a page with unsaved changes: Back, Forward, and
 *  closing or reloading the tab. They ask like every link in the console. */
let nav: typeof import("./console-nav");
let store: typeof import("./page-state");
let dirty: typeof import("./page-dirty");
let active: string | undefined;
/** The question on screen: run it to answer "Discard". */
let asked: (() => void) | null;

const tick = (ms = 60) => new Promise((r) => setTimeout(r, ms));
const path = () => window.location.pathname;
const back = async () => {
  window.history.back();
  await tick();
};
const build = () => store.setPageDraft({ type: "landing", title: "x", sections: [{ id: "xxxx", component: "hero", props: {} }] } as never);
const sections = () => (store.getPageDraft()?.sections ?? []).map((s) => s.id);

beforeEach(async () => {
  vi.resetModules();
  active = undefined;
  asked = null;
  vi.stubGlobal("fetch", vi.fn(async () => new Response("{}", { status: 200 })));
  nav = await import("./console-nav");
  store = await import("./page-state");
  dirty = await import("./page-dirty");
  const { useConsoleUrl } = await import("./url-sync");
  const chat = {
    activeThread: () => ({ id: active ?? "new", remoteId: active, status: active ? "regular" : "new", title: undefined }),
    threadList: () => ({ ids: ["thr_x", "thr_y"], archivedIds: [], activeId: "", isLoading: false }),
    threadById: () => undefined,
    subscribe: () => () => undefined,
    listLoaded: async () => undefined,
    switchToThread: (id: string) => void (active = id),
    switchToNewThread: () => void (active = undefined),
  } as never;
  window.history.pushState(null, "", "/atelier/content");
  nav.bindRuntime(chat);
  const guard = (go: () => void) => (dirty.isPageDirty() ? void (asked = go) : go());
  renderHook(() => useConsoleUrl(chat, guard));
  await tick();
});
afterEach(() => {
  dirty.setPageDirty(false);
  cleanup();
});

/** From the list to a new page with something typed on it. */
const typeOnNewPage = async () => {
  nav.consoleNav.enterRoom({ kind: "draft", thread: "thr_x" }, "thr_x");
  await tick();
  build();
  dirty.setPageDirty(true);
  expect(path()).toBe("/atelier/content/draft/thr_x");
};

it("Back asks first, and staying keeps the page, its text and its address", async () => {
  await typeOnNewPage();
  await back();
  expect(asked).not.toBeNull();
  expect([path(), nav.consoleNav.room().kind, sections()]).toEqual(["/atelier/content/draft/thr_x", "draft", ["xxxx"]]);
  // And it asks again the next time.
  asked = null;
  await back();
  expect(asked).not.toBeNull();
  expect(sections()).toEqual(["xxxx"]);
});

it("Discard goes where Back was going", async () => {
  await typeOnNewPage();
  await back();
  asked!();
  await tick();
  expect([path(), nav.consoleNav.room().kind, sections()]).toEqual(["/atelier/content", "list", []]);
});

it("Forward asks too, and Discard goes forward", async () => {
  nav.consoleNav.enterRoom({ kind: "draft", thread: "thr_x" }, "thr_x");
  await tick();
  nav.consoleNav.enterRoom({ kind: "studio", studio: "general" });
  await tick();
  const ahead = path();
  await back();
  build();
  dirty.setPageDirty(true);
  window.history.forward();
  await tick();
  expect([path(), sections()]).toEqual(["/atelier/content/draft/thr_x", ["xxxx"]]);
  asked!();
  await tick();
  expect([path(), nav.consoleNav.room().kind]).toEqual([ahead, "studio"]);
});

it("nothing unsaved: Back just goes", async () => {
  await typeOnNewPage();
  dirty.setPageDirty(false);
  await back();
  expect([asked, path()]).toEqual([null, "/atelier/content"]);
});

it("a new page getting its conversation is one step in the history, not two", async () => {
  store.startNewPage();
  nav.consoleNav.enterRoom({ kind: "draft" });
  await tick();
  build();
  active = "thr_x";
  nav.consoleNav.adoptRoom({ kind: "draft", thread: "thr_x" });
  await tick();
  expect(path()).toBe("/atelier/content/draft/thr_x");
  await back();
  expect(path()).toBe("/atelier/content");
});

it("Back to the address of a new page opens an empty one, not another conversation's", async () => {
  nav.consoleNav.enterRoom({ kind: "draft" });
  await tick();
  await typeOnNewPage();
  dirty.setPageDirty(false);
  await back();
  expect([path(), active, sections()]).toEqual(["/atelier/content/draft", undefined, []]);
});

it("closing the tab asks while something is unsaved, and only then", () => {
  const close = () => {
    const e = new Event("beforeunload", { cancelable: true });
    window.dispatchEvent(e);
    return e.defaultPrevented;
  };
  expect(close()).toBe(false);
  dirty.setPageDirty(true);
  expect(close()).toBe(true);
  dirty.setPageDirty(false);
});

it("closing the tab asks for unsaved changes in Navigation as well", async () => {
  const chrome = await import("./chrome-saved");
  const { getChromeDraft, setChromeDraft } = await import("./globals-state");
  chrome.takeSavedChrome({ chrome: { header: {}, footer: {} }, identity: {}, menus: { main: [], footer: [] } } as never);
  const close = () => {
    const e = new Event("beforeunload", { cancelable: true });
    window.dispatchEvent(e);
    return e.defaultPrevented;
  };
  expect(close()).toBe(false);
  setChromeDraft({ ...getChromeDraft()!, menus: { main: [{ title: "New", url: "/new", enabled: true }], footer: [] } });
  expect(close()).toBe(true);
});

/** A saved page open in the editor, with something typed on it. */
const typeOnSavedPage = async (doc: "page" | "block" = "page") => {
  vi.stubGlobal("fetch", vi.fn(async () => new Response(JSON.stringify({ node_id: 5, schema: { type: "landing", title: "Five", sections: [] }, base_vid: 1, can_edit: false }), { status: 200 })));
  nav.consoleNav.enterRoom({ kind: "audit", nid: 5, langcode: null });
  await tick();
  nav.consoleNav.enterRoom({ kind: "node", doc, nid: 5, langcode: null });
  await tick();
  expect(store.getPageNode()).toBe("5");
  build();
  dirty.setPageDirty(true);
};

it("Back to Checks of the same page does not ask: the text stays", async () => {
  await typeOnSavedPage();
  await back();
  expect([asked, nav.consoleNav.room().kind, sections()]).toEqual([null, "audit", ["xxxx"]]);
});

it("a page link in the chat asks, except to Checks of the page that is open", async () => {
  const { openPageInPlace } = await import("./url-sync");
  dirty.setLeaveGuard((go) => void (asked = go));
  await typeOnSavedPage();
  openPageInPlace("content", "6");
  expect(asked).not.toBeNull();
  expect(nav.consoleNav.room()).toMatchObject({ kind: "node", nid: 5 });
  asked = null;
  openPageInPlace("checks", "5");
  await tick();
  expect([asked, nav.consoleNav.room().kind, sections()]).toEqual([null, "audit", ["xxxx"]]);
});

it("a block with the number of the page in Checks is not that page: it asks", async () => {
  await typeOnSavedPage("block");
  await back();
  expect(asked).not.toBeNull();
  expect(nav.consoleNav.room()).toMatchObject({ kind: "node", doc: "block" });
});

it("a page still on its way does not replace the one that stays open", async () => {
  await typeOnSavedPage();
  let answer!: (r: Response) => void;
  vi.stubGlobal("fetch", vi.fn(() => new Promise<Response>((r) => (answer = r))));
  const late = store.loadPageIntoStudio("6");
  store.keepOpenDoc();
  answer(new Response(JSON.stringify({ node_id: 6, schema: { type: "landing", title: "Six", sections: [] } }), { status: 200 }));
  await late;
  expect([store.getPageNode(), sections()]).toEqual(["5", ["xxxx"]]);
});

it("a changed layout arrives in the studio the person is in by then", async () => {
  await typeOnSavedPage();
  let answer!: (r: Response) => void;
  vi.stubGlobal("fetch", vi.fn((url: string) =>
    String(url).includes("/converge") ? new Promise<Response>((r) => (answer = r)) : Promise.resolve(new Response(JSON.stringify({ node_id: 5, schema: { type: "landing", title: "Again", sections: [] }, base_vid: 2 }), { status: 200 }))));
  const { activeStudioKey } = await import("./flow");
  const change = store.setTranslationMode("5", null as never, "symmetric");
  nav.consoleNav.enterRoom({ kind: "audit", nid: 5, langcode: null });
  await tick();
  answer(new Response("{}", { status: 200 }));
  await change;
  expect([store.getPageDraft()?.title, activeStudioKey(), nav.consoleNav.room().kind]).toEqual(["Again", "checks", "audit"]);
});

it("Back to Checks while the same page is being read again stays in Checks, with what is typed there", async () => {
  await typeOnSavedPage();
  dirty.setPageDirty(false);
  const { activeStudioKey } = await import("./flow");
  let answer!: (r: Response) => void;
  vi.stubGlobal("fetch", vi.fn(() => new Promise<Response>((r) => (answer = r))));
  const late = store.loadPageIntoStudio("5");
  await back();
  store.keepOpenDoc();
  answer(new Response(JSON.stringify({ node_id: 5, schema: { type: "landing", title: "Again", sections: [] } }), { status: 200 }));
  await late;
  expect([activeStudioKey(), nav.consoleNav.room().kind, sections()]).toEqual(["checks", "audit", ["xxxx"]]);
});

/** The console opened at `address`, with a list that comes only on `listed()`. */
const openAt = async (address: string, items: { id: string; remoteId?: string }[] = [{ id: "thr_x" }]) => {
  cleanup();
  let listed!: () => void;
  const loaded = new Promise<void>((r) => (listed = r));
  let here = false;
  void loaded.then(() => (here = true));
  const { useConsoleUrl } = await import("./url-sync");
  const chat = {
    activeThread: () => ({ id: active ?? "new", remoteId: active, status: active ? "regular" : "new", title: undefined }),
    threadList: () => ({ ids: here ? items.map((i) => i.id) : [], archivedIds: [], activeId: "", isLoading: !here }),
    threadById: (id: string) => items.find((i) => i.id === id),
    subscribe: () => () => undefined,
    listLoaded: () => loaded,
    switchToThread: (id: string) => void (active = id),
    switchToNewThread: () => void (active = undefined),
  } as never;
  active = undefined;
  window.history.pushState(null, "", address);
  nav.bindRuntime(chat);
  renderHook(() => useConsoleUrl(chat, (go) => go()));
  await tick();
  return async () => {
    listed();
    await tick();
  };
};

it("A2-06: a link opens its room at once, and its conversation when the list is there", async () => {
  const listed = await openAt("/atelier/content/node/7?thr=thr_x");
  expect([nav.consoleNav.room(), active, path() + location.search]).toEqual([expect.objectContaining({ kind: "node", nid: 7 }), undefined, "/atelier/content/node/7?thr=thr_x"]);
  await listed();
  expect([nav.consoleNav.room(), active, path() + location.search]).toEqual([expect.objectContaining({ nid: 7 }), "thr_x", "/atelier/content/node/7?thr=thr_x"]);
});

it("A2-06: a late list never takes the person out of the page opened meanwhile", async () => {
  const listed = await openAt("/atelier/content/node/7?thr=thr_x");
  nav.consoleNav.enterRoom({ kind: "node", doc: "page", nid: 8, langcode: null });
  await tick();
  await listed();
  expect([nav.consoleNav.room(), active, path() + location.search]).toEqual([expect.objectContaining({ nid: 8 }), undefined, "/atelier/content/node/8"]);
});

it("A2-06: a page that is gone stays told when the conversation arrives", async () => {
  const { getDocEnd } = await import("./doc-end-state");
  vi.stubGlobal("fetch", vi.fn(async () => new Response("{}", { status: 404 })));
  const listed = await openAt("/atelier/content/node/7?thr=thr_x");
  await vi.waitFor(() => expect(getDocEnd()?.kind).toBe("gone"));
  await listed();
  expect([getDocEnd()?.kind, active]).toEqual(["gone", "thr_x"]);
});

it("A2-06: a conversation nobody knows leaves the address when the list is there", async () => {
  const listed = await openAt("/atelier/content/node/7?thr=thr_gone");
  await listed();
  expect([active, path() + location.search]).toEqual([undefined, "/atelier/content/node/7"]);
});

it("A1-13: Back returns to the conversation begun in this visit, which the list knows under a local id", async () => {
  const listed = await openAt("/atelier/content/node/7", [{ id: "__LOCALID_1", remoteId: "thr_new" }]);
  await listed();
  active = "thr_new";
  nav.consoleNav.adoptRoom({ kind: "node", doc: "page", nid: 7, langcode: null });
  await tick();
  expect(location.search).toBe("?thr=thr_new");
  nav.consoleNav.enterRoom({ kind: "shelf" });
  await tick();
  expect(active).toBeUndefined();
  await back();
  expect([path() + location.search, active]).toEqual(["/atelier/content/node/7?thr=thr_new", "thr_new"]);
});
