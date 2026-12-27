// @vitest-environment jsdom
import { afterEach, beforeEach, expect, it, vi } from "vitest";

type Msg = { role: string; content: unknown[]; metadata?: { custom?: Record<string, unknown> } };
type Open = { id: string; remoteId?: string; status: string };

/** The console around the queue. */
const at = vi.hoisted(() => ({
  open: { id: "l1", remoteId: "a", status: "regular" } as { id: string; remoteId?: string; status: string },
  messages: {} as Record<string, unknown[]>,
  running: false,
  loading: false,
  followed: 0,
  mock: false,
  doc: "page:5:",
  sealed: new Set<string>(),
  agents: [1] as unknown[],
  /** What making a message ready does. */
  ready: (async () => undefined) as (patience: string) => Promise<unknown>,
  subs: [] as (() => void)[],
  files: {} as Record<string, unknown[]>,
  onFile: (_f: unknown): void => undefined,
}));
const sub = (cb: () => void) => (at.subs.push(cb), () => undefined);

vi.mock("./aui", () => ({ MessageRepository: { fromArray: (m: unknown[]) => m }, useConsoleChat: () => null }));
vi.mock("./page-state", () => ({
  docKey: () => at.doc,
  isPageLoading: () => false,
  watchOpenDoc: () => {
    const key = at.doc;
    return () => at.doc === key;
  },
  subscribePageNode: sub,
  subscribeModeration: sub,
  subscribeSharedDraft: sub,
}));
vi.mock("./brand-shared", () => ({ brandRoom: { subscribeSharedDraft: sub } }));
vi.mock("./adapter", () => ({ base: () => "/api", isMock: () => at.mock, settings: () => ({ viewer: { email: "me" } }) }));
vi.mock("./flow", () => ({ activeStudioKey: () => "content" }));
vi.mock("./studios", () => ({ agentsForStudio: () => at.agents }));
vi.mock("./thread-seal", () => ({ isThreadSealed: (id: string) => at.sealed.has(id) }));
vi.mock("./thread-sync", () => ({ pendingChoiceOf: (m: { ask?: boolean }[]) => (m[m.length - 1]?.ask ? {} : undefined) }));
vi.mock("./attachment-state", () => ({
  takeAttachments: (c: string) => {
    const files = at.files[c] ?? [];
    delete at.files[c];
    return files;
  },
  returnAttachments: (c: string, files: unknown[]) => void (at.files[c] = files),
  onFile: (cb: (f: unknown) => void) => ((at.onFile = cb), () => undefined),
  forgetFile: () => undefined,
  upload: async () => "",
}));
vi.mock("./turn-body", () => ({
  aboutNow: () => ({ workflow: "page", doc: at.doc }),
  handOver: () => undefined,
  readyTurn: async (_turn: unknown, _id: string, patience: string) => {
    await at.ready(patience);
    return () => ({ body: { doc: at.doc }, left: () => undefined });
  },
}));

let q: typeof import("./turn-queue");
let turns: typeof import("./turns");
let wait: typeof import("./wait");
let off: () => void;

const thread = {
  append: (m: Msg) => void (at.messages[at.open.remoteId ?? at.open.id] ??= []).push(m),
  getState: () => ({ isRunning: at.running, isLoading: at.loading, messages: at.messages[at.open.remoteId ?? at.open.id] ?? [] }),
  import: (all: unknown[]) => void (at.messages[at.open.remoteId ?? at.open.id] = all),
  messages: () => at.messages[at.open.remoteId ?? at.open.id] ?? [],
  follow: () => void (at.followed += 1),
};
const chat = {
  activeThread: () => at.open,
  claimThread: async () => (at.open.remoteId ??= `srv-${at.open.id}`),
  subscribe: sub,
};
const nudge = async (ms = 0) => {
  for (const cb of at.subs) cb();
  await vi.advanceTimersByTimeAsync(ms + 1);
};
const sent = (conversation = "a") => ((at.messages[conversation] ?? []) as Msg[]).filter((m) => m.role === "user").map((m) => (m.content[0] as { text: string }).text);
const why = () => q.getQueue().map((e) => `${e.text}:${q.getReasons().get(e.number)?.why ?? "-"}`);
const number = (text: string) => q.getQueue().find((e) => e.text === text)!.number;
/** The answer to what was sent last ends. */
const answered = async (how: "done" | "failed" = "done", conversation = "a") => {
  const last = ((at.messages[conversation] ?? []) as Msg[]).filter((m) => m.role === "user").pop();
  const run = turns.followed({ async *run() { turns.went(String(last?.metadata?.custom?.turn), conversation, "stored"); turns.turnSaid(conversation, how); yield {}; } } as never, async () => conversation, "cut");
  for await (const _ of run.run({ abortSignal: new AbortController().signal } as never) as AsyncIterable<unknown>);
  await nudge();
};
const go = (open: Open) => ((at.open = open), nudge());

async function load(copied = false): Promise<void> {
  if (!copied) off?.();
  vi.resetModules();
  at.subs = [];
  q = await import("./turn-queue");
  turns = await import("./turns");
  wait = await import("./wait");
  off = q.bindQueue({ chat, thread } as never);
  // A copied tab would have answered by then.
  await vi.advanceTimersByTimeAsync(200);
}
beforeEach(async () => {
  vi.useFakeTimers();
  sessionStorage.clear();
  Object.assign(at, { open: { id: "l1", remoteId: "a", status: "regular" }, messages: {}, running: false, loading: false, mock: false, doc: "page:5:", sealed: new Set(), agents: [1], ready: async () => undefined, files: {} });
  await load();
});
afterEach(() => {
  off();
  vi.useRealTimers();
});

it("with nothing in the way a message leaves at once", async () => {
  const n = q.sendTurn("Hello")!;
  expect(q.whereIs(n)).toBe("waiting");
  await nudge();
  expect([sent(), q.getQueue(), q.whereIs(n)]).toEqual([["Hello"], [], "sent"]);
  expect((at.messages.a[0] as Msg).metadata?.custom?.turn).toBe(n);
  expect(q.sendTurn("   ")).toBeNull();
});

it("one at a time, in order, each after the answer before it", async () => {
  for (const text of ["one", "two", "three"]) q.sendTurn(text);
  await nudge();
  expect([sent(), why()]).toEqual([["one"], ["two:busy", "three:behind"]]);
  await answered();
  expect([sent(), why()]).toEqual([["one", "two"], ["three:busy"]]);
  await answered();
  expect(sent()).toEqual(["one", "two", "three"]);
});

it("the first message of a new conversation gives it its id", async () => {
  await go({ id: "l2", status: "new" });
  q.sendTurn("First");
  await nudge();
  expect(sent("srv-l2")).toEqual(["First"]);
});

it("waits while the draft is saved, says so when that is slow, and goes on by itself", async () => {
  let saved!: () => void;
  at.ready = () => new Promise<void>((r) => (saved = r));
  q.sendTurn("Shorter");
  await nudge();
  expect(why()).toEqual(["Shorter:draft"]);
  at.ready = async () => {
    throw new wait.NotYetError();
  };
  q.editEntry(number("Shorter"), false, "Shorter please");
  saved();
  await nudge(1);
  expect([sent(), why()]).toEqual([[], ["Shorter please:slow"]]);
  at.ready = async () => undefined;
  await nudge(1500);
  expect(sent()).toEqual(["Shorter please"]);
});

it("removed while it is made ready, it never leaves", async () => {
  let saved!: () => void;
  at.ready = () => new Promise<void>((r) => (saved = r));
  const n = q.sendTurn("Oops")!;
  await nudge();
  q.removeEntry(n);
  saved();
  await nudge(2000);
  expect([sent(), q.whereIs(n)]).toEqual([[], "removed"]);
});

it("another page opened while it is made ready: it stays with its own", async () => {
  let saved!: () => void;
  at.ready = () => new Promise<void>((r) => (saved = r));
  q.sendTurn("About page 5");
  await nudge();
  at.ready = async () => undefined;
  at.doc = "page:6:";
  await go({ id: "l2", remoteId: "b", status: "regular" });
  saved();
  q.sendTurn("About page 6");
  await nudge(10);
  expect([sent("a"), sent("b")]).toEqual([[], ["About page 6"]]);
  // Back in its conversation it waits for its page as well.
  await go({ id: "l1", remoteId: "a", status: "regular" });
  expect([sent("a"), why()]).toEqual([[], ["About page 5:elsewhere"]]);
  at.doc = "page:5:";
  await nudge();
  expect(sent("a")).toEqual(["About page 5"]);
});

it("words held back for good ask the person; Send anyway goes without them", async () => {
  at.ready = async (patience) => {
    if (patience === "ask") throw new wait.HeldBackError("Ben is writing.");
  };
  q.sendTurn("Go");
  await nudge();
  expect(q.getReasons().get(number("Go"))).toEqual({ why: "held", reason: "Ben is writing." });
  q.sendAnyway(number("Go"));
  await nudge();
  expect(sent()).toEqual(["Go"]);
});

it("Send anyway does not wait for a draft that hangs", async () => {
  at.ready = (patience) => (patience === "now" ? Promise.resolve() : new Promise(() => undefined));
  q.sendTurn("Go");
  await nudge();
  q.sendAnyway(number("Go"));
  await nudge();
  expect(sent()).toEqual(["Go"]);
});

it("after an answer that failed, what was said before asks; what is said then goes out", async () => {
  q.sendTurn("one");
  await nudge();
  q.sendTurn("two");
  await answered("failed");
  expect([sent(), why()]).toEqual([["one"], ["two:ended"]]);
  await vi.advanceTimersByTimeAsync(5);
  // One that asks does not hold up what is said after it.
  q.sendTurn("three");
  await nudge();
  expect([sent(), why()]).toEqual([["one", "three"], ["two:ended"]]);
  await answered();
  q.sendNow(number("two"));
  await nudge();
  expect(sent()).toEqual(["one", "three", "two"]);
});

it("a correction typed after Stop goes out by itself, what was there before asks", async () => {
  vi.stubGlobal("fetch", vi.fn(async () => new Response('{"stopping":true}')));
  q.sendTurn("one");
  await nudge();
  q.sendTurn("before");
  await vi.advanceTimersByTimeAsync(10);
  void turns.stopTurn("a", () => undefined);
  await vi.advanceTimersByTimeAsync(10);
  q.sendTurn("after");
  await nudge();
  expect(why()).toEqual(["before:stopping", "after:behind"]);
  await answered();
  vi.unstubAllGlobals();
  expect([sent(), why()]).toEqual([["one", "after"], ["before:ended"]]);
});

it("a card that waits for an answer comes first, or is replaced on purpose", async () => {
  at.messages.a = [{ role: "assistant", content: [], ask: true }];
  q.sendTurn("Never mind");
  await nudge();
  expect([sent(), why()]).toEqual([[], ["Never mind:card"]]);
  q.sendInstead(number("Never mind"));
  await nudge();
  expect(sent()).toEqual(["Never mind"]);
});

it("while it is edited it keeps its place and does not leave", async () => {
  at.running = true;
  q.sendTurn("one");
  q.sendTurn("two");
  q.editEntry(number("one"), true);
  at.running = false;
  await nudge();
  expect(sent()).toEqual([]);
  q.editEntry(number("one"), false, "ONE");
  await nudge();
  expect(sent()).toEqual(["ONE"]);
});

it("files go with their message, which waits for them; one that failed asks", async () => {
  at.files.a = [{ id: "f", state: "uploading", ref: "", filename: "x.png" }];
  at.files.b = [{ id: "g", state: "ready", ref: "context:9", filename: "y.png" }];
  q.sendTurn("From a card");
  await nudge();
  expect(at.files.a).toHaveLength(1);
  await answered();
  q.sendTurn("With this", { made: "typed" });
  await nudge();
  expect([why(), at.files.a, at.files.b.length]).toEqual([["With this:upload"], undefined, 1]);
  at.onFile({ id: "f", state: "failed", ref: "", filename: "x.png" });
  await nudge();
  expect(why()).toEqual(["With this:file"]);
  q.dropFile(number("With this"), "f");
  await nudge();
  expect(sent()).toEqual(["From a card", "With this"]);
});

it("after a reload it is still there, and asks", async () => {
  at.messages.a = [{ role: "assistant", content: [] }];
  at.running = true;
  q.sendTurn("Kept");
  await nudge();
  off();
  at.running = false;
  await load();
  await nudge();
  expect([sent(), why()]).toEqual([[], ["Kept:reload"]]);
  q.sendNow(number("Kept"));
  await nudge();
  expect(sent()).toEqual(["Kept"]);
  await answered();
  expect(sessionStorage.getItem("ain_chat_queue")).toBeNull();
});

it("bound again while it is still looked for, it is there once", async () => {
  at.messages.a = [{ role: "assistant", content: [] }];
  at.running = true;
  q.sendTurn("Kept");
  await nudge();
  off();
  at.running = false;
  vi.resetModules();
  q = await import("./turn-queue");
  // As the shell does while it starts: its chat changes its identity.
  for (let n = 0; n < 3; n++) {
    off = q.bindQueue({ chat, thread } as never);
    if (n < 2) off();
  }
  await vi.advanceTimersByTimeAsync(400);
  expect(q.getQueue().map((e) => e.text)).toEqual(["Kept"]);
});

it("the first message of a conversation nobody else knows comes back in the new one", async () => {
  await go({ id: "l2", status: "new" });
  at.ready = () => new Promise(() => undefined);
  q.sendTurn("First");
  await nudge();
  off();
  at.ready = async () => undefined;
  at.open = { id: "l9", status: "new" };
  await load();
  await nudge();
  expect(why()).toEqual(["First:reload"]);
  q.sendNow(number("First"));
  await nudge();
  expect(sent("srv-l9")).toEqual(["First"]);
});

it("somebody else signed in on this tab does not get it", async () => {
  sessionStorage.setItem("ain_chat_queue", JSON.stringify({ who: "someone else", entries: [{ number: "1", thread: "a", conversation: "a", text: "Private", files: [], about: {}, made: "typed", at: 0 }] }));
  off();
  await load();
  expect(q.getQueue()).toEqual([]);
});

it("in a finished conversation nothing leaves; it can be taken to a new one, where it asks", async () => {
  at.running = true;
  q.sendTurn("Too late");
  at.running = false;
  at.sealed.add("a");
  await nudge();
  expect(why()).toEqual(["Too late:closed"]);
  q.moveEntry(number("Too late"));
  await go({ id: "l3", status: "new" });
  expect(why()).toEqual(["Too late:moved"]);
  q.sendNow(number("Too late"));
  await nudge();
  expect([sent("a"), sent("srv-l3")]).toEqual([[], ["Too late"]]);
});

it("waits until the conversation's own messages are there: a card may be among them", async () => {
  at.loading = true;
  q.sendTurn("Quick");
  await nudge();
  expect(sent()).toEqual([]);
  at.loading = false;
  await nudge();
  expect(sent()).toEqual(["Quick"]);
});

it("nothing leaves in an archived conversation or without an assistant", async () => {
  at.open.status = "archived";
  q.sendTurn("one");
  await nudge();
  expect([sent(), why()]).toEqual([[], ["one:closed"]]);
  at.open.status = "regular";
  at.agents = [];
  await nudge();
  expect([sent(), why()]).toEqual([[], ["one:no-assistant"]]);
  at.agents = [1];
  await nudge();
  expect(sent()).toEqual(["one"]);
});

it("finishing a conversation takes along what waits, closing it for good removes it", async () => {
  at.running = true;
  q.sendTurn("one");
  q.takeAlong("a");
  at.running = false;
  await go({ id: "l5", status: "new" });
  expect([sent("srv-l5"), why()]).toEqual([[], ["one:moved"]]);
  await go({ id: "l1", remoteId: "a", status: "regular" });
  at.running = true;
  q.sendTurn("two");
  expect(q.countIn("a")).toBe(1);
  q.removeQueue("a");
  expect(q.getQueue().map((e) => e.text)).toEqual(["one"]);
  at.running = false;
  q.bringHere(number("one"));
  await nudge();
  expect([sent(), why()]).toEqual([[], ["one:moved"]]);
});

it("an upload that a reload cut off asks", async () => {
  at.messages.a = [{ role: "assistant", content: [] }];
  at.files.a = [{ id: "f", state: "uploading", ref: "", filename: "x.png" }];
  q.sendTurn("With this", { made: "typed" });
  await nudge();
  off();
  await load();
  q.sendNow(number("With this"));
  await nudge();
  expect([sent(), why()]).toEqual([[], ["With this:file"]]);
});

/* ------------------------------------------- what became of one that left */

/** The server beside the line: what it knows of a number. */
const server = (answer: (what: string, number: string) => unknown) => {
  const calls: string[] = [];
  vi.stubGlobal("fetch", vi.fn(async (url: string) => {
    const [, n, what = "ask"] = /\/turn\/([^/]+)(?:\/(\w+))?$/.exec(url) ?? [];
    if (n === undefined) return new Response(JSON.stringify({ turns: [], has_more: false }));
    calls.push(what);
    const said = answer(what, n);
    if (said === null) throw new TypeError("offline");
    return new Response(JSON.stringify(said));
  }));
  return calls;
};
afterEach(() => vi.unstubAllGlobals());
const back = (why: string, conversation = "a", reason?: string) => {
  const last = (at.messages[conversation] as Msg[]).filter((m) => m.role === "user").pop()!;
  const n = String(last.metadata!.custom!.turn);
  turns.went(n, conversation, { why, reason } as never);
  return n;
};
const endLine = async (how: "done" | "failed" | "cut") => {
  const run = turns.followed({ async *run() { if (how !== "cut") turns.turnSaid("a", how); yield {}; } } as never, async () => "a", "cut");
  for await (const _ of run.run({ abortSignal: new AbortController().signal } as never) as AsyncIterable<unknown>);
  await nudge();
};

it("L3: one that never got there comes back with its words, asks, and its bubble goes", async () => {
  const first = q.sendTurn("Hello")!;
  await nudge();
  back("unsent");
  await endLine("failed");
  expect([why(), at.messages.a]).toEqual([["Hello:unsent"], []]);
  expect([number("Hello") !== first, q.whereIs(first)]).toEqual([true, "waiting"]);
  q.sendNow(number("Hello"));
  await nudge();
  expect([sent(), why(), q.whereIs(first)]).toEqual([["Hello"], [], "sent"]);
});

it("T2: when the assistant is busy it goes out again by itself, later each time", async () => {
  server(() => ({}));
  q.sendTurn("Hello");
  await nudge();
  back("busy");
  await endLine("done");
  await nudge();
  expect([sent(), why()]).toEqual([[], ["Hello:busy"]]);
  await vi.advanceTimersByTimeAsync(2100);
  expect(sent()).toEqual(["Hello"]);
  back("busy");
  await endLine("done");
  await vi.advanceTimersByTimeAsync(2100);
  expect(sent()).toEqual([]);
  await vi.advanceTimersByTimeAsync(2100);
  expect(sent()).toEqual(["Hello"]);
});

it("other words get another number: an earlier try may still arrive", async () => {
  server(() => ({}));
  q.sendTurn("Hello");
  await nudge();
  back("busy");
  await endLine("done");
  await nudge();
  const old = number("Hello");
  q.editEntry(old, true);
  q.editEntry(old, false, "Hello");
  expect(number("Hello")).toBe(old);
  q.editEntry(old, false, "Goodbye");
  expect(number("Goodbye")).not.toBe(old);
  expect([q.numberNow(old), q.whereIs(old)]).toEqual([number("Goodbye"), "waiting"]);
});

it("S9: a card this screen did not know is loaded, and the message waits behind it", async () => {
  const card = { id: 2, role: "assistant", text: "", interrupt: { uuid: "u1", prompt: "?", schema: {}, status: "pending", resolved: false } };
  server(() => ({}));
  q.sendTurn("Hello");
  await nudge();
  vi.stubGlobal("fetch", vi.fn(async () => new Response(JSON.stringify({ turns: [card], has_more: false }))));
  back("card");
  await endLine("done");
  await nudge(50);
  expect((at.messages.a[0] as Msg).content[0]).toMatchObject({ toolName: "flowdrop_choice", args: { uuid: "u1" } });
  (at.messages.a[0] as { ask?: boolean }).ask = true;
  await nudge(5_000);
  expect([sent(), why()]).toEqual([[], ["Hello:card"]]);
});

it("a line that was given up is asked about, and never goes out twice", async () => {
  let known: Record<string, unknown> | null = null;
  const calls = server((what) => (what === "withdraw" ? { state: "withdrawn" } : known));
  q.sendTurn("Hello");
  await nudge();
  await endLine("cut");
  expect(why()).toEqual(["Hello:checking"]);
  await vi.advanceTimersByTimeAsync(10_000);
  expect([why(), calls.includes("withdraw")]).toEqual([["Hello:checking"], false]);
  known = { state: "unknown" };
  await vi.advanceTimersByTimeAsync(4_000);
  expect([why(), at.messages.a]).toEqual([["Hello:unsent"], []]);
});

it("L4: what is removed while nobody knows is stopped before anything else goes there", async () => {
  server(() => null);
  const n = q.sendTurn("Hello")!;
  await nudge();
  await endLine("cut");
  q.removeEntry(n);
  expect(q.getQueue()).toEqual([]);
  const stops: string[] = [];
  vi.stubGlobal("fetch", vi.fn(async (url: string) => {
    if (url.endsWith("/stop")) stops.push(url);
    return url === "/x" ? new Response("event: done\ndata: {}\n\n") : new Response("{}");
  }));
  const { turnLine } = await import("./turn-line");
  const line = turnLine({ url: "/x", number: "next", conversation: "a", body: {}, signal: new AbortController().signal, say: () => undefined, stored: () => undefined });
  void (async () => { for (let got = await line.next(); !got.done; got = await line.next()); })();
  await vi.advanceTimersByTimeAsync(100);
  expect(stops).toEqual([expect.stringContaining(`/turn/${n}/stop`)]);
});

it.each([
  ["it never arrived", { state: "unknown" }, ["Hello:reload"]],
  ["it is in the conversation", { state: "working", changed: true }, []],
  ["it ended before it began", { state: "broke_off", changed: false }, ["Hello:interrupted"]],
] as const)("after a reload one on its way is asked about: %s", async (_, said, shown) => {
  at.messages.a = [{ role: "assistant", content: [] }];
  q.sendTurn("Hello");
  await nudge();
  at.messages.a = [{ role: "assistant", content: [] }];
  server((what) => (what === "withdraw" ? { state: "withdrawn" } : said));
  await load();
  await nudge();
  expect([sent(), why()]).toEqual([[], shown]);
});

it("T3: a copied tab leaves the entries to the first one", async () => {
  at.messages.a = [{ role: "assistant", content: [] }];
  at.running = true;
  q.sendTurn("Kept");
  await nudge();
  const [first, offFirst] = [q, off];
  vi.useRealTimers();
  vi.resetModules();
  q = await import("./turn-queue");
  off = q.bindQueue({ chat, thread } as never);
  await new Promise((r) => setTimeout(r, 300));
  expect([q.getQueue(), first.getQueue().length]).toEqual([[], 1]);
  offFirst();
});

it("Q4: one that goes out again by itself keeps its number, so an earlier try does nothing more", async () => {
  server(() => ({}));
  const n = q.sendTurn("Hello")!;
  await nudge();
  back("busy");
  await endLine("done");
  expect(q.whereIs(n)).toBe("waiting");
  await vi.advanceTimersByTimeAsync(2_100);
  expect([sent(), (at.messages.a as Msg[])[0].metadata!.custom!.turn, q.numberNow(n), q.whereIs(n)]).toEqual([["Hello"], n, n, "sent"]);
});

it("a withdraw that was not noted proves nothing", async () => {
  let noted = false;
  server((what) => (what === "withdraw" && noted ? { state: "withdrawn" } : { state: "unknown" }));
  q.sendTurn("Hello");
  await nudge();
  await endLine("cut");
  await vi.advanceTimersByTimeAsync(10_000);
  expect(why()).toEqual(["Hello:checking"]);
  noted = true;
  await vi.advanceTimersByTimeAsync(4_000);
  expect(why()).toEqual(["Hello:unsent"]);
});

it("Stop without a connection: the rest of the answer is loaded when it is back", async () => {
  at.messages.a = [];
  let loads = 0;
  vi.stubGlobal("fetch", vi.fn(async (url: string) => {
    if (url.includes("/stop")) throw new TypeError("offline");
    if (url.includes("/events")) loads++;
    return new Response(JSON.stringify({ turns: [], has_more: false }));
  }));
  const n = q.sendTurn("Hello")!;
  await nudge();
  const run = turns.followed({ async *run({ abortSignal }: { abortSignal: AbortSignal }) {
    turns.carries("a", n);
    turns.went(n, "a", "stored");
    yield {};
    await new Promise((r) => abortSignal.addEventListener("abort", r));
  } } as never, async () => "a", "cut");
  const over = (async () => { for await (const _ of run.run({ abortSignal: new AbortController().signal } as never) as AsyncIterable<unknown>); })();
  await vi.advanceTimersByTimeAsync(1);
  void turns.stopTurn("a", () => undefined);
  await vi.advanceTimersByTimeAsync(3_000);
  await over;
  await nudge(10);
  expect([turns.phaseOf("a"), loads]).toEqual(["idle", 1]);
});

it("without a server a Stop leaves nothing behind that waits for one", async () => {
  at.mock = true;
  q.sendTurn("Hello");
  await nudge();
  await endLine("cut");
  await nudge(5_000);
  q.sendTurn("Next");
  await nudge();
  expect([sent(), why()]).toEqual([["Hello", "Next"], []]);
});
