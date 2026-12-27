// @vitest-environment jsdom
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import type { Entry, Reason } from "./turn-queue";

const s = vi.hoisted(() => ({ queue: [] as unknown[], reasons: new Map<string, unknown>(), did: vi.fn(), known: ["a", "b"] }));
vi.mock("./turn-queue", () => {
  const does = (name: string) => (...args: unknown[]) => s.did(name, ...args);
  return {
    useQueue: () => s.queue,
    useReasons: () => s.reasons,
    queuedIn: (list: Entry[]) => list.filter((e) => e.conversation === "a"),
    ...Object.fromEntries(["bringHere", "dropFile", "editEntry", "moveEntry", "removeEntry", "retryFile", "sendAnyway", "sendInstead", "sendNow"].map((n) => [n, does(n)])),
  };
});
vi.mock("./aui", () => ({
  useConsoleChat: () => ({ activeThread: () => ({ id: "a", remoteId: "a" }), threadList: () => ({ ids: s.known, isLoading: false }), threadById: (id: string) => ({ id, remoteId: id }) }),
}));
vi.mock("./thread-seal-hooks", () => ({ useThreadRemoteId: () => "a" }));
vi.mock("./attachment-state", () => ({ canRetry: (id: string) => id === "again" }));
vi.mock("./console-nav", () => ({ consoleNav: { newThread: () => s.did("newThread"), enterRoom: (_r: unknown, id: string) => s.did("open", id) } }));
vi.mock("./switch-guard", () => ({ useGuardedNewChat: () => (go: () => void) => go(), useGuardedSwitch: () => (go: () => void) => go() }));
vi.mock("./rooms", () => ({ roomOfThread: () => ({}) }));

import { QueueList, reasonWords } from "./queue-list";

const entry = (over: Partial<Entry> = {}): Entry => ({ number: "1", thread: "a", conversation: "a", text: "Shorter", files: [], about: {}, made: "typed", at: 0, ...over });
const file = (id: string) => ({ id, state: "failed" as const, ref: "", filename: "x.png", kind: "image" as const, thumb: undefined });
const show = (e: Entry, reason: Reason) => {
  s.queue = [e];
  s.reasons = new Map([[e.number, reason]]);
  render(<QueueList />);
};
const buttons = () => screen.queryAllByRole("button").map((b) => b.textContent);

beforeEach(() => {
  s.did.mockClear();
  s.known = ["a", "b"];
});
afterEach(cleanup);

it.each<[Reason, string[]]>([
  [{ why: "busy" }, ["Edit", "Remove"]],
  [{ why: "reload" }, ["Send now", "Edit", "Remove"]],
  [{ why: "ended" }, ["Send now", "Edit", "Remove"]],
  [{ why: "card" }, ["Send instead", "Edit", "Remove"]],
  [{ why: "slow" }, ["Send anyway", "Edit", "Remove"]],
  [{ why: "held", reason: "Ben is writing." }, ["Send anyway", "Edit", "Remove"]],
  [{ why: "file", file: file("again") }, ["Try again", "Send without it", "Edit", "Remove"]],
  [{ why: "file", file: file("gone") }, ["Send without it", "Edit", "Remove"]],
  [{ why: "closed" }, ["Take it to a new conversation", "Remove"]],
])("says why it waits and offers what helps: %o", (reason, ways) => {
  show(entry(), reason);
  expect(buttons()).toEqual(ways);
  expect(screen.getAllByText(new RegExp(reasonWords(reason).slice(0, 20))).length).toBeGreaterThan(0);
});

it("one a card said cannot be edited", () => {
  show(entry({ made: "pressed" }), { why: "busy" });
  expect(buttons()).toEqual(["Remove"]);
});

it("one that leaves at once is never shown", () => {
  vi.useFakeTimers();
  show(entry({ at: Date.now() }), { why: "draft" });
  expect([buttons(), screen.getByRole("status").textContent]).toEqual([[], ""]);
  act(() => void vi.advanceTimersByTime(600));
  expect(buttons()).toEqual(["Edit", "Remove"]);
  vi.useRealTimers();
});

it("edits in place", () => {
  show(entry({ editing: true }), { why: "busy" });
  fireEvent.change(screen.getByLabelText("Edit this message"), { target: { value: "Longer" } });
  fireEvent.click(screen.getByText("Save"));
  expect(s.did).toHaveBeenCalledWith("editEntry", "1", false, "Longer");
});

it("what waits in another conversation is not out of sight", () => {
  show(entry({ conversation: "b" }), { why: "behind" });
  fireEvent.click(screen.getByText("Open it"));
  expect(s.did).toHaveBeenCalledWith("open", "b");
  cleanup();
  s.known = ["a"];
  show(entry({ conversation: "b" }), { why: "behind" });
  fireEvent.click(screen.getByText("Bring it here"));
  expect(s.did).toHaveBeenCalledWith("bringHere", "1");
});
