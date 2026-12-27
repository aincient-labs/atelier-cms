// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from "vitest";

/** A page nobody saved lives in its conversation; the two stay together. */
let nav: typeof import("./console-nav");
let store: typeof import("./page-state");
let homes: typeof import("./thread-working-node");
let active: string | undefined;
let calls: { url: string; body: any }[];

beforeEach(async () => {
  vi.resetModules();
  calls = [];
  active = undefined;
  vi.stubGlobal("fetch", vi.fn(async (url: string, init?: RequestInit) => {
    calls.push({ url, body: init?.body ? JSON.parse(String(init.body)) : null });
    return new Response(JSON.stringify(url.includes("/save") ? { node_id: 9, base_vid: 1 } : {}), { status: 200 });
  }));
  nav = await import("./console-nav");
  store = await import("./page-state");
  homes = await import("./thread-working-node");
  nav.bindRuntime({
    activeThread: () => ({ id: active ?? "new", remoteId: active, status: active ? "regular" : "new" }),
    switchToThread: (id: string) => void (active = id),
    switchToNewThread: () => void (active = undefined),
  } as never);
});
const settle = () => new Promise((r) => setTimeout(r, 5));
const open = async (thread: string) => {
  nav.consoleNav.enterRoom({ kind: "draft", thread }, thread);
  await settle();
};
const build = (id: string) => store.setPageDraft({ type: "landing", title: id, sections: [...(store.getPageDraft()?.sections ?? []), { id, component: "hero", props: {} }] } as never);
const sections = () => store.getPageDraft()!.sections!.map((s) => s.id);

it("another conversation starts from an empty page", async () => {
  await open("thr_x");
  build("xxxx");
  await open("thr_y");
  expect(sections()).toEqual([]);
  build("yyyy");
  expect(sections()).toEqual(["yyyy"]);
});

it("the page stays when its own new conversation gets its name", async () => {
  nav.consoleNav.enterRoom({ kind: "draft" });
  await settle();
  build("xxxx");
  active = "thr_x";
  await open("thr_x");
  expect(sections()).toEqual(["xxxx"]);
});

it("the first save tells the conversation which page it made", async () => {
  await open("thr_x");
  build("xxxx");
  await store.saveDraft(store.getPageDraft()!, "page", null, null);
  await settle();
  expect(homes.threadWorkingNode("thr_x")).toMatchObject({ nid: 9, title: "xxxx" });
  expect(calls.find((c) => c.url.endsWith("/chat/thread/thr_x/home"))?.body).toEqual({ nid: 9, langcode: null });
});

it("also when the person went on to another conversation meanwhile", async () => {
  await open("thr_x");
  build("xxxx");
  const saving = store.saveDraft(store.getPageDraft()!, "page", null, null);
  await open("thr_y");
  await saving;
  expect(homes.threadWorkingNode("thr_x")).toMatchObject({ nid: 9 });
  expect(homes.threadWorkingNode("thr_y")).toBeUndefined();
});

/* A new conversation in the same room (New chat, another assistant, a finished
   or deleted conversation): the unsaved page belongs to the one left behind. */
it.each([
  ["New chat", () => nav.consoleNav.newThread()],
  ["finishing the conversation", () => nav.consoleNav.seal()],
])("%s starts an empty page, which a save ties to the new conversation", async (_, go) => {
  await open("thr_x");
  build("xxxx");
  go();
  await settle();
  expect([sections(), nav.consoleNav.room()]).toEqual([[], { kind: "draft" }]);
  expect(store.composingDoc()).not.toBeNull();
  build("yyyy");
  active = "thr_y";
  await store.saveDraft(store.getPageDraft()!, "page", null, null);
  await settle();
  expect(homes.threadWorkingNode("thr_x")).toBeUndefined();
  expect(homes.threadWorkingNode("thr_y")).toMatchObject({ nid: 9 });
});

it("New chat before anything was said keeps the page", async () => {
  nav.consoleNav.enterRoom({ kind: "draft" });
  await settle();
  build("xxxx");
  nav.consoleNav.newThread();
  await settle();
  expect(sections()).toEqual(["xxxx"]);
});

it("a new block stays a block in a new conversation", async () => {
  await open("thr_x");
  store.startNewBlock();
  build("xxxx");
  nav.consoleNav.newThread();
  await settle();
  expect([store.getPageKind(), sections()]).toEqual(["block", []]);
});

it("New chat on a saved page keeps the page", async () => {
  await open("thr_x");
  build("xxxx");
  await store.saveDraft(store.getPageDraft()!, "page", null, null);
  nav.consoleNav.adoptRoom({ kind: "node", doc: "page", nid: 9, langcode: null });
  nav.consoleNav.newThread();
  await settle();
  expect([store.getPageNode(), sections()]).toEqual(["9", ["xxxx"]]);
});

/* What is still being built when it is left. */
it.each([
  ["New chat", () => nav.consoleNav.newThread()],
  ["going to the list", () => nav.consoleNav.enterRoom({ kind: "list" })],
])("%s before the first edit of a rebuild is in: it is not wanted any more", async (_, go) => {
  await open("thr_x");
  const [here, doc] = [store.watchOpenDoc(), store.composingDoc()];
  go();
  await settle();
  expect([here(), store.composingDoc() === doc]).toEqual([false, false]);
});

it("a page with only a title is a page too", async () => {
  await open("thr_x");
  store.setPageDraft({ type: "landing", title: "Only this", sections: [] } as never);
  expect(store.isComposingDraft()).toBe(true);
  nav.consoleNav.newThread();
  await settle();
  expect(store.getPageDraft()!.title).not.toBe("Only this");
});

it("New chat while a saved page is loading lets it load", async () => {
  await open("thr_x");
  build("xxxx");
  let answer!: () => void;
  const wait = new Promise<void>((r) => (answer = r));
  vi.stubGlobal("fetch", vi.fn(async (url: string) => {
    if (url.includes("/schema")) await wait;
    return new Response(JSON.stringify({ node_id: 5, schema: { type: "landing", title: "Five", sections: [] }, base_vid: 1, can_edit: false }), { status: 200 });
  }));
  nav.consoleNav.enterRoom({ kind: "node", doc: "page", nid: 5, langcode: null }, "thr_y");
  await settle();
  nav.consoleNav.newThread();
  answer();
  await settle();
  expect([store.getPageNode(), store.getPageDraft()!.title]).toEqual(["5", "Five"]);
});

it("a saved page that cannot be read does not leave the unsaved one in its room", async () => {
  await open("thr_x");
  build("xxxx");
  vi.stubGlobal("fetch", vi.fn(async () => new Response("{}", { status: 500 })));
  nav.consoleNav.enterRoom({ kind: "node", doc: "page", nid: 5, langcode: null }, "thr_y");
  await settle();
  expect([sections(), store.isComposingDraft()]).toEqual([[], false]);
});

it("after a block was open, a conversation's page is a page", async () => {
  store.startNewBlock();
  nav.consoleNav.adoptRoom({ kind: "draft" });
  nav.consoleNav.enterRoom({ kind: "list" });
  await settle();
  await open("thr_x");
  expect(store.getPageKind()).toBe("page");
});

it.each([
  ["New chat", () => nav.consoleNav.newThread()],
  ["finishing", () => nav.consoleNav.seal()],
])("%s while Checks is loading its page lets it load", async (_, go) => {
  let answer!: () => void;
  const wait = new Promise<void>((r) => (answer = r));
  vi.stubGlobal("fetch", vi.fn(async (url: string) => {
    if (url.includes("/schema")) await wait;
    return new Response(JSON.stringify({ node_id: 5, schema: { type: "landing", title: "Five", sections: [] }, base_vid: 1, can_edit: false }), { status: 200 });
  }));
  nav.consoleNav.enterRoom({ kind: "audit", nid: 5 }, "thr_x");
  await settle();
  void store.loadPageIntoStudio("5", null, "checks");
  go();
  answer();
  await settle();
  expect(store.getPageNode()).toBe("5");
});

it("a block nobody saved is a block again when its conversation is opened", async () => {
  await open("thr_x");
  store.startNewBlock();
  build("xxxx");
  nav.consoleNav.enterRoom({ kind: "list" });
  await settle();
  await open("thr_y");
  expect(store.getPageKind()).toBe("page");
  await open("thr_x");
  expect([store.getPageKind(), sections(), store.composingDoc() !== null]).toEqual(["block", [], true]);
});

it("the first save of a block tells its conversation, which opens the block from then on", async () => {
  const { roomOfThread } = await import("./rooms");
  vi.stubGlobal("aincientChat", { defaultStudio: "content", studios: { content: { agents: [] } } });
  await open("thr_x");
  store.startNewBlock();
  build("xxxx");
  await store.saveDraft(store.getPageDraft()!, "block", null, null);
  await settle();
  expect(calls.find((c) => c.url.endsWith("/chat/thread/thr_x/home"))?.body).toEqual({ nid: 9, langcode: null, doc: "block" });
  expect(homes.threadWorkingNode("thr_x")).toMatchObject({ nid: 9, doc: "block" });
  expect(roomOfThread("thr_x")).toMatchObject({ kind: "node", doc: "block", nid: 9 });
  vi.stubGlobal("aincientChat", undefined);
});

it("after a reload the server says which conversation composes a block", async () => {
  store.rememberComposedKind("thr_x", "block");
  await open("thr_x");
  expect([store.getPageKind(), store.composingDoc() !== null]).toEqual(["block", true]);
  // What this tab saw since counts more than the list, which may be older.
  store.startNewPage();
  build("xxxx");
  store.rememberComposedKind("thr_x", "block");
  await open("thr_y");
  await open("thr_x");
  expect(store.getPageKind()).toBe("page");
});

it.each([403, 404])("behind a %i pane no page is open: nothing goes into the one left unseen", async (status) => {
  const page = { node_id: 5, schema: { type: "landing", title: "Five", sections: [] }, base_vid: 1, can_edit: false };
  let answer!: () => void;
  const wait = new Promise<void>((r) => (answer = r));
  vi.stubGlobal("fetch", vi.fn(async (url: string) => {
    if (!url.includes("/page/6/")) return new Response(JSON.stringify(page), { status: 200 });
    await wait;
    return new Response("{}", { status });
  }));
  nav.consoleNav.enterRoom({ kind: "node", doc: "page", nid: 5, langcode: null }, "thr_x");
  await settle();
  const here = store.watchOpenDoc();
  nav.consoleNav.enterRoom({ kind: "node", doc: "page", nid: 6, langcode: null }, "thr_y");
  await settle();
  store.setPageDraft({ ...store.getPageDraft()!, title: "Typed late" });
  answer();
  await settle();
  expect(nav.consoleNav.inNav("deadEnd")).toBe(true);
  expect([store.getPageNode(), here(), store.isComposingDraft()]).toEqual([null, false, false]);
  expect(store.getDraftRefusals()).toMatchObject([{ text: ["Typed late"], page: "Five" }]);
});

/* A picture that is there only after the person went on. */
describe("a late picture", () => {
  let media: typeof import("./media-state");
  let answer: Record<string, () => void>;
  beforeEach(async () => {
    media = await import("./media-state");
    answer = {};
    vi.stubGlobal("fetch", vi.fn(async (url: string) => {
      const id = /\/media\/(\d+)\/schema/.exec(url)?.[1];
      if (id) await new Promise<void>((r) => (answer[id] = r));
      return new Response(JSON.stringify(id ? { id, token: `media:${id}`, name: "x" } : { node_id: 5, schema: { type: "landing", title: "Five", sections: [] }, base_vid: 1, can_edit: false }), { status: 200 });
    }));
    nav.consoleNav.enterRoom({ kind: "shelf" }, "thr_x");
    await settle();
  });
  const PAGE = { kind: "node", doc: "page", nid: 5, langcode: null } as const;
  const { activeStudioKey } = { activeStudioKey: async () => (await import("./flow")).activeStudioKey() };

  it("opens where it was asked for", async () => {
    const opened = nav.openMedia("8");
    answer["8"]();
    expect(await opened).toBe(true);
    expect([nav.consoleNav.room(), media.getMediaId(), await activeStudioKey()]).toEqual([{ kind: "media", id: 8 }, "8", "media"]);
  });

  it.each([
    ["a page", () => nav.consoleNav.enterRoom(PAGE, "thr_y")],
    ["another conversation in the Library", () => nav.consoleNav.switchThread("thr_y")],
    ["New chat", () => nav.consoleNav.newThread()],
  ])("does not take the place of %s opened since", async (_, go) => {
    const opened = nav.openMedia("8");
    go();
    await settle();
    const room = nav.consoleNav.room();
    answer["8"]();
    expect(await opened).toBe(false);
    expect([nav.consoleNav.room(), media.getMediaId(), await activeStudioKey()]).toEqual([room, null, room.kind === "node" ? "content" : "media"]);
  });

  it("nor of a new block, started before or after it is ready", async () => {
    const { openBlock } = await import("./block-nav");
    const opened = nav.openMedia("8", { unasked: true });
    openBlock("new");
    answer["8"]();
    expect(await opened).toBe(false);
    expect(await nav.openMedia("8", { unasked: true })).toBe(false);
    expect([nav.consoleNav.room().kind, store.getPageKind(), media.getMediaId()]).toEqual(["draft", "block", null]);
  });

  it("opens for the button even while a page is loading: that was asked for last", async () => {
    nav.consoleNav.enterRoom(PAGE, "thr_y");
    const opened = nav.openMedia("8");
    await settle();
    answer["8"]();
    expect(await opened).toBe(true);
    expect([nav.consoleNav.room(), media.getMediaId()]).toEqual([{ kind: "media", id: 8 }, "8"]);
  });

  it("the picture left is closed behind the pane of one that is gone", async () => {
    nav.consoleNav.enterRoom({ kind: "media", id: 8 });
    await settle();
    answer["8"]();
    await settle();
    expect(media.getMediaId()).toBe("8");
    vi.stubGlobal("fetch", vi.fn(async () => new Response("{}", { status: 404 })));
    nav.consoleNav.enterRoom({ kind: "media", id: 9 });
    await settle();
    expect([nav.consoleNav.inNav("deadEnd"), media.getMediaId()]).toEqual([true, null]);
  });

  it("nor of a custom studio with unsaved changes, there before or since", async () => {
    const { setPageDirty } = await import("./page-dirty");
    const opened = nav.openMedia("8", { unasked: true });
    setPageDirty(true, "The Leads studio");
    answer["8"]();
    expect(await opened).toBe(false);
    expect(await nav.openMedia("8", { unasked: true })).toBe(false);
    expect(media.getMediaId()).toBeNull();
    setPageDirty(false);
  });

  it("nor of a page that is still loading when the picture is ready", async () => {
    nav.consoleNav.enterRoom(PAGE, "thr_y");
    const opened = nav.openMedia("8", { unasked: true });
    await settle();
    answer["8"]?.();
    expect(await opened).toBe(false);
    expect([nav.consoleNav.room(), media.getMediaId()]).toMatchObject([{ nid: 5 }, null]);
  });

  it("one opened from the Library and left again does not come back", async () => {
    nav.consoleNav.enterRoom({ kind: "media", id: 8 });
    await settle();
    nav.consoleNav.enterRoom({ kind: "list" });
    await settle();
    answer["8"]();
    await settle();
    expect([nav.consoleNav.room(), media.getMediaId(), await activeStudioKey()]).toEqual([{ kind: "list" }, null, "content"]);
  });
});

it.each([["new" as const], [{ id: "7" }]])("opening a block (%o) asks before unsaved text goes", async (target) => {
  const dirty = await import("./page-dirty");
  const { openBlock } = await import("./block-nav");
  let asked: (() => void) | null = null;
  dirty.setLeaveGuard((go) => void (asked = go));
  await open("thr_x");
  build("xxxx");
  openBlock(target);
  await settle();
  expect(sections()).toEqual(["xxxx"]);
  asked!();
  await settle();
  expect(sections()).toEqual([]);
});
