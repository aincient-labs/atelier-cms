// @vitest-environment jsdom
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import type { TurnAdapter } from "./aui";
import { carries, followed, leaving, onTurnEnd, PACE, phaseOf, stopTurn, turnSaid } from "./turns";

/** What the server says to Stop, in order; the last one again and again. */
let answers: ("ok" | "down")[] = [];
let asked: string[] = [];
let ends: [string, string][] = [];
let off: () => void;
let id = "";
let n = 0;

beforeEach(() => {
  vi.useFakeTimers();
  [answers, asked, ends, id] = [["ok"], [], [], `thr_${++n}`];
  off = onTurnEnd((conversation, how) => ends.push([conversation, how]));
  vi.stubGlobal("fetch", vi.fn(async (url: string) => {
    if (!url.endsWith("/stop")) return new Response("t");
    asked.push(url);
    const say = answers.length > 1 ? answers.shift()! : answers[0];
    if (say === "down") throw new TypeError("offline");
    return new Response(JSON.stringify({ state: "stopping" }));
  }));
});
afterEach(() => {
  off();
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

/** A run that ends when told to. */
function run(): { end: (how: "done" | "failed" | "cut" | "broken") => Promise<void>; cancel: () => void } {
  let finish!: (how: string) => void;
  const line = new Promise<string>((r) => (finish = r));
  const adapter: TurnAdapter = {
    async *run() {
      carries(id, `n-${id}`);
      yield { content: [] };
      const how = await line;
      if (how === "broken") throw new TypeError("network error");
      if (how === "done" || how === "failed") turnSaid(id, how);
    },
  };
  const cut = new AbortController();
  const over = (async () => {
    for await (const _ of followed(adapter, async () => id, "cut").run({ abortSignal: cut.signal } as never) as AsyncIterable<unknown>);
  })().catch(() => undefined);
  return {
    end: async (how) => {
      finish(how);
      await over;
    },
    cancel: () => (cut.abort(), finish("cut")),
  };
}

it.each(["done", "failed", "cut"] as const)("knows that a turn works, and that it ended: %s", async (how) => {
  const turn = run();
  await vi.advanceTimersByTimeAsync(1);
  expect(phaseOf(id)).toBe("working");
  await turn.end(how);
  expect([phaseOf(id), ends]).toEqual(["idle", [[id, how]]]);
});

it("a line that breaks is cut, not done", async () => {
  const turn = run();
  await turn.end("broken");
  expect(ends).toEqual([[id, "cut"]]);
});

it("asks the server to stop, once it has said yes no more, and leaves the stream alone", async () => {
  const turn = run();
  await vi.advanceTimersByTimeAsync(1);
  const giveUp = vi.fn();
  void stopTurn(id, giveUp);
  void stopTurn(id, giveUp);
  expect(phaseOf(id)).toBe("stopping");
  await vi.advanceTimersByTimeAsync(200_000);
  expect(asked).toEqual([expect.stringMatching(new RegExp(`/turn/n-${id}/stop$`))]);
  expect(phaseOf(id)).toBe("stopping");
  await turn.end("done");
  expect([phaseOf(id), ends, giveUp.mock.calls.length]).toEqual(["idle", [[id, "stopped"]], 0]);
});

it("Stop pressed while the message is leaving is sent when its run begins", async () => {
  leaving(id);
  void stopTurn(id, () => undefined);
  const turn = run();
  await vi.advanceTimersByTimeAsync(PACE.again + 1);
  expect([phaseOf(id), asked.length]).toEqual(["stopping", 1]);
  await turn.end("done");
  expect(ends).toEqual([[id, "stopped"]]);
});

it("one failed request is not enough to give up", async () => {
  answers = ["down", "ok"];
  const turn = run();
  await vi.advanceTimersByTimeAsync(1);
  void stopTurn(id, () => undefined);
  await vi.advanceTimersByTimeAsync(5000);
  expect([phaseOf(id), asked.length]).toEqual(["stopping", 2]);
  await turn.end("done");
});

it("gives up here when the server cannot be reached, and ends this conversation's own run", async () => {
  answers = ["down"];
  const signals: AbortSignal[] = [];
  const over = (async () => {
    const adapter = { async *run(o: any) { signals.push(o.abortSignal); carries(id, "n"); yield {}; await new Promise((_, no) => o.abortSignal.addEventListener("abort", () => no(new DOMException("x", "AbortError")))); } };
    for await (const _ of followed(adapter as never, async () => id, "cut").run({ abortSignal: new AbortController().signal } as never) as AsyncIterable<unknown>);
  })();
  await vi.advanceTimersByTimeAsync(1);
  void stopTurn(id, () => undefined);
  await vi.advanceTimersByTimeAsync(2500);
  await over;
  expect([signals[0].aborted, phaseOf(id), ends]).toEqual([true, "idle", [[id, "stopped"]]]);
});

it("a Stop still on its way does not hold up the end: it belongs to that number", async () => {
  const turn = run();
  await vi.advanceTimersByTimeAsync(1);
  vi.stubGlobal("fetch", vi.fn(() => new Promise<Response>(() => undefined)));
  void stopTurn(id, () => undefined);
  await turn.end("done");
  expect([phaseOf(id), ends]).toEqual(["idle", [[id, "stopped"]]]);
});

it("gives up at once without a conversation on the server", async () => {
  const giveUp = vi.fn();
  await stopTurn(undefined, giveUp);
  expect(giveUp).toHaveBeenCalledTimes(1);
});

it("a message whose run never starts does not hold the conversation for ever", async () => {
  leaving(id);
  expect(phaseOf(id)).toBe("leaving");
  await vi.advanceTimersByTimeAsync(16_000);
  expect([phaseOf(id), ends]).toEqual(["idle", [[id, "cut"]]]);
});
