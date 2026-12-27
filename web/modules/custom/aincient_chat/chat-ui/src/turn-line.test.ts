// @vitest-environment jsdom
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { LINE, nudge, turnLine, withdrawTurn, type Line, type LineEnd, type SseFrame, type TurnState } from "./turn-line";

vi.mock("./adapter", async (real) => ({ ...(await real<object>()), base: () => "/api" }));

/** One try of sending: what arrives, and whether the line stays open after it. */
type Try = "offline" | "silent" | number | { frames: [string, unknown][]; open?: boolean };
let tries: Try[];
let state: TurnState | null;
let withdrawn: TurnState | null;
let stored: unknown[];
let calls: string[];
let bodies: any[];
let said: string[];
let wasStored: number;
let cut: AbortController;

const sse = (frames: [string, unknown][]) => frames.map(([e, d]) => `event: ${e}\ndata: ${JSON.stringify(d)}\n\n`).join("");
const json = (what: unknown, status = 200) => new Response(JSON.stringify(what), { status });

beforeEach(() => {
  vi.useFakeTimers();
  [tries, state, withdrawn, stored, calls, bodies, said, wasStored, cut] = [["offline"], { state: "unknown" }, { state: "withdrawn" }, [], [], [], [], 0, new AbortController()];
  vi.stubGlobal("fetch", vi.fn(async (url: string, init?: RequestInit) => {
    const what = url === "/api" ? "send" : url.includes("/withdraw") ? "withdraw" : url.includes("/turn/") ? "ask" : url.includes("/thread/") ? "load" : "other";
    calls.push(what);
    if (what === "load") return json({ turns: stored, has_more: false });
    if (what === "ask" || what === "withdraw") {
      const now = what === "ask" ? state : withdrawn;
      if (now === null) throw new TypeError("offline");
      return json(now);
    }
    if (what === "other") return json({});
    bodies.push(JSON.parse(String(init!.body)));
    const next = tries.length > 1 ? tries.shift()! : tries[0];
    if (next === "offline") throw new TypeError("offline");
    if (next === "silent") return new Promise<Response>((_, no) => init!.signal!.addEventListener("abort", () => no(new DOMException("x", "AbortError"))));
    if (typeof next === "number") return new Response("<html>", { status: next });
    return new Response(new ReadableStream({
      start(c) {
        c.enqueue(new TextEncoder().encode(sse(next.frames)));
        if (!next.open) c.close();
      },
    }));
  }));
});
afterEach(() => {
  cut.abort();
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

type Run = { frames: SseFrame[]; end?: LineEnd };
const run = (more: Partial<Line> = {}): Run => {
  const out: Run = { frames: [] };
  const line = turnLine({ url: "/api", number: "n1", conversation: "a", body: { message: "Hi" }, signal: cut.signal, say: (w) => said.push(w), stored: () => void wasStored++, ...more });
  void (async () => {
    for (let got = await line.next(); ; got = await line.next()) {
      if (got.done) return void (out.end = got.value);
      out.frames.push(got.value);
    }
  })();
  return out;
};
const after = (ms: number) => vi.advanceTimersByTimeAsync(ms);
const count = (what: string) => calls.filter((c) => c === what).length;
const accepted: [string, unknown] = ["turn", { state: "accepted", number: "n1" }];
const answer = [{ id: 1, role: "user", text: "Hi", number: "n1" }, { id: 2, role: "assistant", text: "Hello.", number: "n1" }];
const text = (r: Run) => (r.frames.find((f) => f.event === "history")?.data.messages as any[] | undefined)?.flatMap((m) => m.content.map((p: any) => p.text));

it("an answer that arrives whole", async () => {
  tries = [{ frames: [accepted, ["turn", { state: "stored" }], ["result", { text: "Hello." }], ["turn", { state: "done", changed: true }], ["done", {}]] }];
  const r = run();
  await after(10);
  expect([r.end, r.frames.map((f) => f.event), count("ask"), wasStored > 0]).toEqual([{ how: "done" }, ["result"], 0, true]);
  expect(bodies).toEqual([{ message: "Hi", number: "n1" }]);
});

it("the name arrives after the end, and nobody waits for it", async () => {
  tries = [{ frames: [accepted, ["done", {}], ["thread_title", { title: "T" }]], open: true }];
  const later = vi.fn();
  const r = run({ later });
  await after(10);
  expect(r.end).toEqual({ how: "done" });
  expect(later).toHaveBeenCalledWith({ event: "thread_title", data: { title: "T" } });
});

it("L1: sent again under the same number until it gets through", async () => {
  tries = ["offline", 502, { frames: [accepted, ["result", { text: "Hello." }], ["done", {}]] }];
  const r = run();
  await after(4_100);
  expect([r.end, bodies.map((b) => b.number)]).toEqual([{ how: "done" }, ["n1", "n1", "n1"]]);
});

it("L2: accepted is lost, and the next try learns that it runs", async () => {
  tries = ["offline", { frames: [["turn", { state: "working" }], ["done", {}]] }];
  state = { state: "working", changed: true };
  const r = run();
  await after(5_000);
  expect([r.end, wasStored > 0]).toEqual([undefined, true]);
  [state, stored] = [{ state: "done", changed: true }, answer];
  await after(LINE.ask(0));
  expect([r.end, text(r), bodies.length]).toEqual([{ how: "done" }, ["Hello."], 2]);
});

it("L3: after the last try it is withdrawn, and only then it comes back", async () => {
  const r = run();
  await after(12_100);
  expect([r.end, count("send"), count("withdraw")]).toEqual([{ how: "back", back: { why: "unsent" } }, 4, 1]);
});

it("L3: when it did arrive after all it is followed, not given back", async () => {
  withdrawn = state = { state: "working", changed: true };
  const r = run();
  await after(12_100);
  [state, stored] = [{ state: "done", changed: true }, answer];
  await after(LINE.ask(0));
  expect([r.end, text(r)]).toEqual([{ how: "done" }, ["Hello."]]);
});

it("L4: without an answer to that it says so, and goes on until it knows", async () => {
  withdrawn = null;
  const r = run();
  await after(60_000);
  expect([r.end, count("send"), said[said.length - 1]]).toEqual([undefined, 4, "We don’t know yet if your message arrived. Checking when the connection is back."]);
  withdrawn = { state: "withdrawn" };
  await after(10_000);
  expect(r.end).toEqual({ how: "back", back: { why: "unsent" } });
});

it.each([false, true])("L5: a line that breaks is followed by asking, then the kept answer is shown (open: %s)", async (open) => {
  tries = [{ frames: [accepted, ["token", { text: "Hel" }]], open }];
  state = { state: "working", changed: true };
  const r = run();
  await after(30_000);
  expect([r.end, count("send")]).toEqual([undefined, 1]);
  [state, stored] = [{ state: "done", changed: true }, answer];
  await after(30_000);
  expect([r.end, text(r)]).toEqual([{ how: "done" }, ["Hello."]]);
});

it("L6: silent for a while with the line open is asked beside it, and the line still counts", async () => {
  let more!: (frames: [string, unknown][]) => void;
  vi.stubGlobal("fetch", vi.fn(async (url: string) => {
    if (url !== "/api") return json({ state: "working", changed: true });
    return new Response(new ReadableStream({ start: (c) => { more = (f) => c.enqueue(new TextEncoder().encode(sse(f))); more([accepted]); } }));
  }));
  const r = run();
  await after(LINE.quiet + 100);
  expect(said).toContain("Still working");
  more([["result", { text: "Hello." }], ["done", {}]]);
  await after(10);
  expect([r.end, r.frames.map((f) => f.event)]).toEqual([{ how: "done" }, ["result"]]);
});

it("L7: on waking it looks at once", async () => {
  tries = [{ frames: [accepted] }];
  state = { state: "working", changed: true };
  run();
  await after(200_000);
  const before = count("ask");
  window.dispatchEvent(new Event("online"));
  await after(1);
  expect(count("ask")).toBe(before + 1);
  nudge("n1");
  await after(1);
  expect(count("ask")).toBe(before + 2);
});

it("L8: a minute without an answer is said, and it goes on asking", async () => {
  tries = [{ frames: [accepted] }];
  state = null;
  const r = run();
  await after(50_000);
  expect(said).not.toContain("No connection. Your request may still be running.");
  await after(40_000);
  expect(said).toContain("No connection. Your request may still be running.");
  [state, stored] = [{ state: "done", changed: true }, answer];
  await after(10_000);
  expect(r.end).toEqual({ how: "done" });
});

it("L10: not known although it was accepted: the conversation says it", async () => {
  tries = [{ frames: [accepted] }];
  const lost = run();
  await after(100);
  expect(lost.end).toEqual({ how: "back", back: { why: "unsent" } });
  stored = answer;
  const kept = run();
  await after(100);
  expect([kept.end, text(kept)]).toEqual([{ how: "done" }, ["Hello."]]);
});

it("the kept answer cannot be loaded at first: it goes on, and never ends blank", async () => {
  tries = [{ frames: [accepted] }];
  state = { state: "done", changed: true };
  const real = fetch;
  let down = true;
  vi.stubGlobal("fetch", vi.fn(async (url: string, init?: RequestInit) => {
    if (down && url.includes("/thread/")) throw new TypeError("offline");
    return real(url, init);
  }));
  const r = run();
  await after(5_000);
  expect(r.end).toBeUndefined();
  [down, stored] = [false, answer];
  await after(5_000);
  expect([r.end, text(r)]).toEqual([{ how: "done" }, ["Hello."]]);
});

it.each([
  [{ state: "busy", reason: "Busy." }, { why: "busy", reason: "Busy." }],
  [{ state: "starting" }, { why: "busy", reason: undefined }],
  [{ state: "refused", reason: "Wrapped up." }, { why: "refused", reason: "Wrapped up." }],
  [{ state: "needs_you", changed: false, card: { uuid: "u" } }, { why: "card" }],
  [{ state: "withdrawn" }, { why: "stopped" }],
  [{ state: "broke_off", changed: false }, { why: "interrupted" }],
])("the server did nothing with it: %j", async (what, back) => {
  tries = [{ frames: [["turn", what], ["done", {}]] }];
  const r = run();
  await after(10);
  expect(r.end).toEqual({ how: "back", back });
});

it("ended before it began keeps the reason that was given", async () => {
  tries = [{ frames: [accepted, ["error", { message: "That choice was already answered." }], ["turn", { state: "failed", changed: false }], ["done", {}]] }];
  const r = run();
  await after(10);
  expect(r.end).toEqual({ how: "back", back: { why: "interrupted", reason: "That choice was already answered." } });
});

it("a turn that failed after it began is failed, with its error shown", async () => {
  tries = [{ frames: [accepted, ["turn", { state: "stored" }], ["error", { message: "No." }], ["turn", { state: "failed", changed: true }], ["done", {}]] }];
  const r = run();
  await after(10);
  expect([r.end, r.frames.map((f) => f.event)]).toEqual([{ how: "failed" }, ["error"]]);
});

it("one that is only followed is never sent", async () => {
  [state, stored] = [{ state: "done", changed: true }, answer];
  const r = run({ body: undefined });
  await after(10);
  expect([r.end, text(r), count("send")]).toEqual([{ how: "done" }, ["Hello."], 0]);
});

it("given up here it stops asking", async () => {
  tries = [{ frames: [accepted] }];
  state = { state: "working", changed: true };
  const r = run();
  await after(5_000);
  cut.abort();
  await after(10);
  const n = calls.length;
  await after(60_000);
  expect([r.end, calls.length]).toEqual([{ how: "cut" }, n]);
});

it("withdrawing names the conversation", async () => {
  await withdrawTurn("n1", "a");
  expect(JSON.parse(String((fetch as any).mock.calls[0][1].body))).toEqual({ thread_id: "a" });
});

it("I4: an error before the message was let in is asked about, and the words come back", async () => {
  tries = [{ frames: [["error", { message: "No." }], ["done", {}]] }];
  const r = run();
  await after(100);
  expect([r.end, wasStored]).toEqual([{ how: "back", back: { why: "unsent" } }, 0]);
});

it("no to a later try says nothing about the first one, which may run", async () => {
  tries = ["offline", 429];
  withdrawn = state = { state: "working", changed: true };
  const r = run();
  await after(12_100);
  expect(r.end).toBeUndefined();
  [state, stored] = [{ state: "done", changed: true }, answer];
  await after(LINE.ask(0));
  expect([r.end, text(r)]).toEqual([{ how: "done" }, ["Hello."]]);
});

it("no to the first try is the answer", async () => {
  tries = [429];
  const r = run();
  await after(10);
  expect(r.end).toMatchObject({ how: "back", back: { why: "refused" } });
});

it("a withdraw that was not noted is asked for again", async () => {
  withdrawn = { state: "unknown" };
  const r = run();
  await after(20_000);
  expect(r.end).toBeUndefined();
  withdrawn = { state: "withdrawn" };
  await after(10_000);
  expect(r.end).toEqual({ how: "back", back: { why: "unsent" } });
});
