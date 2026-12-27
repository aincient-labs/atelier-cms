// @vitest-environment jsdom
import { beforeEach, expect, it, vi } from "vitest";
import type { ThreadPage } from "./threads-api";

let page: Partial<ThreadPage>;
vi.mock("./aui", () => ({ MessageRepository: { fromArray: (m: unknown[]) => m }, useConsoleChat: () => null }));
vi.mock("./threads-api", () => ({ fetchThreadPage: async () => ({ messages: [], hasMore: false, ...page }) }));
vi.mock("./thread-working-node", () => ({ threadWorkingNode: () => undefined }));
const { claimTurn, dropBubble, foundIn, isTending, takePickUp, tend, wantAll, wantTail, withTail } = await import("./turn-pickup");
const { phaseOf } = await import("./turns");

const m = (role: string, turn: string | undefined, text = "") => ({ role, content: [{ type: "text", text }], metadata: { custom: { turn } } }) as never;
let n = 0;
let id = "";
let live: unknown[];
let running: boolean;
let followed: number;
let lengths: number[] = [];
const chat = { activeThread: () => ({ id: "l", remoteId: id }) } as never;
const thread = { getState: () => ({ isRunning: running, isLoading: false, messages: [] }), // `getState()` tells the old ones until the next render.
  messages: () => live,
  import: (all: unknown[]) => void (live = all),
  follow: () => void (followed++, lengths.push(live.length)) } as never;
const go = async () => {
  const again = () => tend(chat, thread, again);
  again();
  await new Promise((r) => setTimeout(r, 20));
};
beforeEach(() => {
  lengths = [];
  [id, live, running, followed, page] = [`c${++n}`, [], false, 0, {}];
  sessionStorage.clear();
});

it("T1: a turn that runs on the server is followed, and its half answer goes", async () => {
  live = [m("user", "n1"), m("assistant", "n1", "Hel")];
  foundIn(id, { turn: { number: "n1" }, messages: [] });
  await go();
  expect([followed, live.length, phaseOf(id), lengths]).toEqual([1, 1, "leaving", [1]]);
  expect(takePickUp(id)).toEqual({ number: "n1", mine: false });
  expect(takePickUp(id)).toBeUndefined();
});

it("T7: only the tab that sent it applies what it changes", () => {
  live = [m("user", "n1")];
  claimTurn("n1");
  foundIn(id, { turn: { number: "n1" }, messages: [] });
  tend(chat, thread, () => undefined);
  expect(takePickUp(id)?.mine).toBe(true);
});

it("nothing is changed while an answer is written", async () => {
  live = [m("user", "n1")];
  running = true;
  dropBubble(id, "n1");
  wantTail(id);
  await go();
  expect([live.length, isTending(id)]).toEqual([1, true]);
  running = false;
  await go();
  expect([live.length, isTending(id)]).toEqual([0, false]);
});

it("the newest messages are the server's, the older ones stay", () => {
  const [old, a, b, c] = [m("user", "n0"), m("user", "n1", "live"), m("assistant", "n1", "live"), m("user", "n2")];
  const stored = [m("user", "n1", "kept"), m("assistant", "n1", "kept"), m("user", "n3"), m("assistant", "n3")];
  expect(withTail([old, a, b, c], stored)).toEqual([old, ...stored]);
  expect(withTail([old], stored)).toBeNull();
});

it("what happened in another tab is loaded, and a turn found there is followed", async () => {
  live = [m("user", "n1"), m("assistant", "n1")];
  page = { messages: [m("user", "n1"), m("assistant", "n1"), m("user", "n2")], turn: { number: "n2" } };
  wantTail(id);
  await go();
  expect([live.length, followed]).toEqual([3, 1]);
});

it("a conversation that could not be loaded is tried again, one that is refused is not", async () => {
  vi.useFakeTimers();
  page = { failed: "lost" };
  wantTail(id);
  const again = () => tend(chat, thread, again);
  again();
  await vi.advanceTimersByTimeAsync(10);
  page = { messages: [m("user", "n1")] };
  await vi.advanceTimersByTimeAsync(3_100);
  expect([live.length, isTending(id)]).toEqual([1, false]);
  page = { failed: "refused" };
  wantTail(id);
  again();
  await vi.advanceTimersByTimeAsync(10);
  expect([live.length, isTending(id)]).toEqual([1, false]);
  vi.useRealTimers();
});

it("T1: let in but not stored yet: its message is waited for, and the answer goes below it", async () => {
  vi.useFakeTimers();
  live = [m("user", "n0"), m("assistant", "n0")];
  foundIn(id, { turn: { number: "n1" }, messages: [] });
  const again = () => tend(chat, thread, again);
  again();
  expect([followed, isTending(id)]).toEqual([0, true]);
  page = { messages: [m("user", "n0"), m("assistant", "n0"), m("user", "n1")], turn: { number: "n1" } };
  await vi.advanceTimersByTimeAsync(2_100);
  expect([followed, lengths]).toEqual([1, [3]]);
  vi.useRealTimers();
});

const card = { role: "assistant", content: [{ type: "tool-call", toolName: "flowdrop_choice", args: { uuid: "u1" } }], metadata: { custom: {} } } as never;
const chosen = { role: "user", content: [{ type: "text", text: "Yes" }], metadata: { custom: { hitlAction: { verb: "approved" } } } } as never;
it.each([
  ["message", [m("user", "n1"), m("assistant", "n1")], undefined, 1],
  ["answer to a card", [m("user", "n0"), card, chosen, m("assistant", "n0")], "u1", 3],
] as const)("T7: it ended during a reload: the tab that sent it still applies it (%s)", async (_, messages, of, length) => {
  live = [...messages];
  foundIn(id, { messages: [...messages] });
  expect(isTending(id)).toBe(false);
  claimTurn("n1", of);
  foundIn(id, { messages: [...messages] });
  await go();
  expect([followed, lengths, takePickUp(id)]).toEqual([1, [length], { number: "n1", ...(of ? { card: of } : {}), mine: true }]);
});

it("one that could not be loaded at first is shown whole, not only from the message sent meanwhile", async () => {
  live = [m("user", "n3"), m("assistant", "n3")];
  page = { messages: [m("user", "n1"), m("assistant", "n1"), m("user", "n3"), m("assistant", "n3")], hasMore: true, oldestId: "5" };
  wantAll(id);
  await go();
  expect(live.length).toBe(4);
  const { windowEdge } = await import("./thread-pages");
  expect(windowEdge(id)).toMatchObject({ hasMore: true, oldestId: "5" });
});

it("one that can never be loaded does not hold up what is said there", async () => {
  vi.useFakeTimers();
  page = { failed: "lost" };
  wantTail(id);
  const again = () => tend(chat, thread, again);
  again();
  await vi.advanceTimersByTimeAsync(10_000);
  expect(isTending(id)).toBe(true);
  await vi.advanceTimersByTimeAsync(20_000);
  expect(isTending(id)).toBe(false);
  page = { messages: [m("user", "n1")] };
  await vi.advanceTimersByTimeAsync(60_000);
  expect(live.length).toBe(1);
  vi.useRealTimers();
});
