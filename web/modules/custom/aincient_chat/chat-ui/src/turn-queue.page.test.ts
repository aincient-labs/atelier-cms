// @vitest-environment jsdom
import { afterEach, beforeEach, expect, it, vi } from "vitest";

/**
 * The queue with the REAL open document and the real message body: which page a
 * message is about, and whether that page holds what it should when it leaves.
 */
vi.mock("./thread-sync", () => ({ pendingChoiceOf: () => undefined }));
vi.stubGlobal("aincientChat", { defaultStudio: "content", studios: { content: { default: "a", agents: [{ id: "a", label: "Pages" }] } } });

let slow: Record<string, Promise<unknown>>;
let q: typeof import("./turn-queue");
let store: typeof import("./page-state");
let turns: typeof import("./turns");
let home: typeof import("./thread-working-node");
let edits: typeof import("./pending-edits");
let bodyOf: typeof import("./turn-body");
let open: { id: string; remoteId?: string; status: string };
let sent: { conversation: string; text: string; body: any }[];
let off: () => void;

const wait = (ms = 0) => new Promise((r) => setTimeout(r, ms));
const why = () => q.getQueue().map((e) => `${e.text}:${q.getReasons().get(e.number)?.why ?? "-"}`);
const answer = async (how: "done" | "failed" = "done") => {
  const id = open.remoteId!;
  const run = turns.followed({ async *run() { turns.turnSaid(id, how); yield {}; } } as never, async () => id, "cut");
  for await (const _ of run.run({ abortSignal: new AbortController().signal } as never) as AsyncIterable<unknown>);
};

beforeEach(async () => {
  vi.resetModules();
  sessionStorage.clear();
  slow = {};
  sent = [];
  open = { id: "a", remoteId: "a", status: "regular" };
  vi.stubGlobal("fetch", vi.fn(async (url: string) => {
    const id = /\/(\d+)\/schema/.exec(url)?.[1];
    await slow[id ?? ""];
    if (!id) return new Response("{}", { status: 200 });
    return new Response(JSON.stringify({ node_id: id, schema: { type: "landing", title: `Page ${id}`, sections: [{ id: "s", component: "hero", props: {} }] }, base_vid: 1, can_edit: false }), { status: 200 });
  }));
  [q, store, turns, home, edits, bodyOf] = await Promise.all([import("./turn-queue"), import("./page-state"), import("./turns"), import("./thread-working-node"), import("./pending-edits"), import("./turn-body")]);
  const thread = {
    append: (m: any) => sent.push({ conversation: open.remoteId!, text: m.content[0].text, body: bodyOf.takeReady(m.metadata.custom.turn)!.body }),
    getState: () => ({ isRunning: false, isLoading: false, messages: [{ role: "assistant", content: [] }] }),
  };
  off = q.bindQueue({ chat: { activeThread: () => open, claimThread: async () => (open.remoteId ??= "new"), subscribe: () => () => undefined }, thread } as never);
});
afterEach(() => off());

it("a message sent while the next page is loading is about that page", async () => {
  await store.loadPageIntoStudio("5");
  let arrive!: () => void;
  slow["6"] = new Promise<void>((r) => (arrive = r));
  open = { id: "b", remoteId: "b", status: "regular" };
  const loading = store.loadPageIntoStudio("6");
  q.sendTurn("Shorten the title");
  await wait(20);
  expect([sent, why()]).toEqual([[], ["Shorten the title:page"]]);
  arrive();
  await loading;
  await vi.waitFor(() => expect(sent).toHaveLength(1));
  expect(sent[0].body.working_node.nid).toBe("6");
  expect(sent[0].body.page_context.schema.title).toBe("Page 6");
});

it("the page that was to open did not: the message does not go out about the old one", async () => {
  await store.loadPageIntoStudio("5");
  vi.stubGlobal("fetch", vi.fn(async () => new Response("no", { status: 500 })));
  open = { id: "b", remoteId: "b", status: "regular" };
  home.rememberThreadWorkingNode("b", { nid: 6, langcode: null });
  const loading = store.loadPageIntoStudio("6").catch(() => undefined);
  q.sendTurn("Shorten the title");
  await loading;
  await wait(20);
  expect([sent, why()]).toEqual([[], ["Shorten the title:elsewhere"]]);
});

it("the edits of the answer before it are on the page first", async () => {
  store.startNewPage();
  q.sendTurn("Add a hero");
  await vi.waitFor(() => expect(sent).toHaveLength(1));
  q.sendTurn("Make it shorter");
  edits.expectEdits("page_preview-1", "a");
  await answer();
  await wait(20);
  expect([sent.length, why()]).toEqual([1, ["Make it shorter:edits"]]);
  store.setPageDraft({ type: "landing", title: "", sections: [{ id: "h", component: "hero", props: {} }] } as never);
  edits.editsLanded("page_preview-1");
  await vi.waitFor(() => expect(sent).toHaveLength(2));
  expect(sent[1].body.page_context.schema.sections[0].component).toBe("hero");
});

it("a page nobody saved is the same one when its conversation is opened again", async () => {
  store.startNewPage();
  q.sendTurn("one");
  await vi.waitFor(() => expect(sent).toHaveLength(1));
  q.sendTurn("two");
  open = { id: "b", remoteId: "b", status: "regular" };
  store.startUnsavedDocOver(true);
  await answer();
  open = { id: "a", remoteId: "a", status: "regular" };
  store.startUnsavedDocOver(true);
  await answer();
  await vi.waitFor(() => expect(sent.map((s) => s.text)).toEqual(["one", "two"]));
});

it("it does not leave before that page is built again", async () => {
  store.startNewPage();
  q.sendTurn("one");
  await vi.waitFor(() => expect(sent).toHaveLength(1));
  q.sendTurn("Make it shorter");
  open = { id: "b", remoteId: "b", status: "regular" };
  store.startUnsavedDocOver(true);
  open = { id: "a", remoteId: "a", status: "regular" };
  store.startUnsavedDocOver(true);
  // Its history is read: the cards that build the page are on their way.
  vi.stubGlobal("fetch", vi.fn(async () => new Response(JSON.stringify({ turns: [{ id: 3, role: "assistant", text: "", widgets: [{ widget: "page_preview", payload: { ops: [] } }] }] }))));
  await (await import("./threads-api")).fetchThreadPage("a", { wholeWith: "page_preview" });
  await answer();
  await wait(20);
  expect([sent.length, why()]).toEqual([1, ["Make it shorter:edits"]]);
  store.setPageDraft({ type: "landing", title: "", sections: [{ id: "h", component: "hero", props: {} }] } as never);
  edits.editsLanded("page_preview-3-0");
  await vi.waitFor(() => expect(sent).toHaveLength(2));
  expect(sent[1].body.page_context.schema.sections[0].component).toBe("hero");
});

it("edits in another conversation hold up nothing here", async () => {
  await store.loadPageIntoStudio("5");
  edits.expectEdits("page_preview-1", "b");
  q.sendTurn("Shorten");
  await vi.waitFor(() => expect(sent).toHaveLength(1));
});

it("a page that did not open is still the one a message is about, with or without a conversation of its own", async () => {
  await store.loadPageIntoStudio("5");
  const works = fetch;
  vi.stubGlobal("fetch", vi.fn(async () => new Response("no", { status: 500 })));
  const loading = store.loadPageIntoStudio("6", "de").catch(() => undefined);
  q.sendTurn("While it loads");
  await loading;
  q.sendTurn("After it failed");
  await wait(20);
  expect([sent, why()]).toEqual([[], ["While it loads:elsewhere", "After it failed:elsewhere"]]);
  vi.stubGlobal("fetch", works);
  await store.loadPageIntoStudio("6", "de");
  await vi.waitFor(() => expect(sent).toHaveLength(1));
  expect(sent[0].body.working_node).toMatchObject({ nid: "6", langcode: "de" });
});

it("a page that is gone takes its messages out of the way, not onto an empty one", async () => {
  await store.loadPageIntoStudio("5");
  vi.stubGlobal("fetch", vi.fn(async () => new Response("no", { status: 404 })));
  const left = store.leftDoc();
  const loading = store.loadPageIntoStudio("6").catch(() => store.closeDocToListing(left));
  q.sendTurn("Shorten");
  await loading;
  await wait(20);
  expect([sent, why()]).toEqual([[], ["Shorten:elsewhere"]]);
});

it("nor another one when it was saved meanwhile and opened again", async () => {
  store.startNewPage();
  q.sendTurn("one");
  await vi.waitFor(() => expect(sent).toHaveLength(1));
  q.sendTurn("two");
  home.rememberThreadWorkingNode("a", { nid: 7, langcode: null });
  await store.loadPageIntoStudio("5");
  await answer();
  await wait(20);
  expect(why()).toEqual(["two:elsewhere"]);
  await store.loadPageIntoStudio("7");
  await vi.waitFor(() => expect(sent.map((s) => s.text)).toEqual(["one", "two"]));
  expect(sent[1].body.working_node.nid).toBe("7");
});

it("a language that did not open leaves the page as it is", async () => {
  await store.loadPageIntoStudio("5");
  const works = fetch;
  vi.stubGlobal("fetch", vi.fn(async () => new Response("no", { status: 500 })));
  // As the page studio does.
  await store.loadPageIntoStudio("5", "de").catch(() => store.keepOpenDoc());
  vi.stubGlobal("fetch", works);
  q.sendTurn("Shorten");
  await vi.waitFor(() => expect(sent).toHaveLength(1));
  expect(sent[0].body.working_node.nid).toBe("5");
});

it("one about a page that is not open does not hold up the others", async () => {
  await store.loadPageIntoStudio("5");
  turns.leaving("a");
  q.sendTurn("About 5");
  await store.loadPageIntoStudio("6");
  await answer();
  q.sendTurn("About 6");
  await vi.waitFor(() => expect(sent.map((s) => s.text)).toEqual(["About 6"]));
  expect(why()[0]).toMatch(/^About 5/);
});

it("files and the words typed last are in the body", async () => {
  await store.loadPageIntoStudio("5");
  const ready = await bodyOf.readyTurn({ message: "Hi", about: { workflow: "a" }, refs: ["context:1"] }, "a", "now");
  expect(ready().body).toMatchObject({ message: "Hi", thread_id: "a", context_refs: ["context:1"] });
});
