// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { ConsoleNotice, tell } from "./console-notice";
import { FailedState } from "./kit/failed-state";
import { loadThreads, useThreadsMissing } from "./thread-list-load";
import { isThreadSealed } from "./thread-seal";
import { wrapUp } from "./wrap-up";

let answer: () => Response;
const down = () => new Response("", { status: 503 });
const threads = () => new Response(JSON.stringify({ threads: [{ remoteId: "thr_a", title: "A", lastActivity: 1 }] }));
function List() {
  const missing = useThreadsMissing();
  return missing ? <FailedState {...missing}>Your conversations could not be loaded.</FailedState> : null;
}
beforeEach(() => {
  vi.useFakeTimers();
  vi.stubGlobal("fetch", vi.fn(async (url: string) => (String(url).includes("token") ? new Response("t") : answer())));
});
afterEach(() => {
  cleanup();
  tell("");
  vi.useRealTimers();
  vi.unstubAllGlobals();
});
const settle = (ms = 0) => act(() => vi.advanceTimersByTimeAsync(ms));

it("no answer is not an empty list: it is said, and asked again until it is there", async () => {
  answer = down;
  render(<List />);
  const done = vi.fn();
  void loadThreads().then(done);
  await settle();
  expect(screen.getByRole("alert").textContent).toContain("could not be loaded");
  await settle(10_000);
  expect(done).not.toHaveBeenCalled();
  answer = threads;
  await settle(10_000);
  expect(done.mock.calls[0][0]).toHaveLength(1);
  expect(screen.queryByRole("alert")).toBeNull();
});

it("Try again does not wait for the next time", async () => {
  answer = down;
  render(<List />);
  const done = vi.fn();
  void loadThreads().then(done);
  await settle();
  answer = threads;
  fireEvent.click(screen.getByRole("button", { name: "Try again" }));
  await settle();
  expect(done).toHaveBeenCalledTimes(1);
  await settle(20_000);
  expect(fetch).toHaveBeenCalledTimes(2);
});

it("not allowed: it is not asked again and again", async () => {
  answer = () => new Response(JSON.stringify({ error: "You may not see this." }), { status: 403 });
  render(<List />);
  void loadThreads();
  await settle(60_000);
  expect(fetch).toHaveBeenCalledTimes(1);
  expect(screen.queryByRole("button")).toBeNull();
  answer = threads;
  await act(async () => void window.dispatchEvent(new Event("focus")));
  await settle();
  expect(screen.queryByRole("alert")).toBeNull();
});

it("a conversation that could not be finished is open again, and that is said", async () => {
  answer = down;
  render(<ConsoleNotice />);
  wrapUp("thr_a");
  expect(isThreadSealed("thr_a")).toBe(true);
  await settle();
  expect(isThreadSealed("thr_a")).toBe(false);
  expect(screen.getByRole("alert").textContent).toContain("could not be finished");
  fireEvent.click(screen.getByRole("button", { name: "Close" }));
  expect(screen.getByRole("alert").textContent).toBe("");
});
