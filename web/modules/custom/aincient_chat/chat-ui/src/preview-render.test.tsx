// @vitest-environment jsdom
import { act, cleanup, renderHook } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { usePreviewLayers } from "./preview-render";

/** The preview the page, Navigation and Components panes share (0681). */
let status: number;
let html: string;
let asked: unknown[];
let draft: { title: string } | null;
beforeEach(() => {
  vi.useFakeTimers();
  [status, html, asked, draft] = [200, "<p>one</p>", [], { title: "A" }];
  vi.stubGlobal("fetch", vi.fn(async (_url: string, init: RequestInit) => {
    asked.push(JSON.parse(String(init.body)));
    return new Response(status === 200 ? html : status === 503 ? "" : JSON.stringify({ error: "That section is not known." }), { status });
  }));
});
afterEach(() => {
  cleanup();
  vi.useRealTimers();
  vi.unstubAllGlobals();
});
const pass = async (ms: number) => {
  await act(async () => void (await vi.advanceTimersByTimeAsync(ms)));
  // The answer to what the time that passed asked for.
  await act(async () => void (await vi.advanceTimersByTimeAsync(5)));
};
const open = async () => {
  const { result, unmount } = renderHook(() => usePreviewLayers("/preview", () => draft));
  act(() => result.current.render());
  await pass(10);
  return { now: () => result.current, unmount };
};

it("a 503 is asked again until the preview is there", async () => {
  status = 503;
  const { now } = await open();
  expect(now().error).toContain("Trying again");
  status = 200;
  await pass(5100);
  expect([now().error, now().layers.map((l) => l.html)]).toEqual([null, ["<p>one</p>"]]);
});

it("at once when the line is back, and once only", async () => {
  status = 503;
  const { now } = await open();
  status = 200;
  const before = asked.length;
  window.dispatchEvent(new Event("online"));
  await pass(10);
  expect(now().error).toBeNull();
  await pass(20_000);
  expect(asked.length).toBe(before + 1);
});

it("a refusal is said, not repeated", async () => {
  status = 422;
  const { now } = await open();
  const before = asked.length;
  await pass(20_000);
  expect(now().error).toContain("That section is not known.");
  expect(asked.length).toBe(before);
});

it("an outage ends with a newer draft, and with the pane", async () => {
  status = 503;
  const { now, unmount } = await open();
  draft = { title: "B" };
  status = 200;
  act(() => now().soon());
  expect(now().updating).toBe(true);
  await pass(300);
  await pass(20_000);
  expect(asked.filter((a) => (a as { title: string }).title === "B")).toHaveLength(1);
  expect(asked[asked.length - 1]).toEqual({ title: "B" });
  status = 503;
  act(() => now().render());
  await pass(10);
  unmount();
  const left = asked.length;
  await pass(20_000);
  expect(asked.length).toBe(left);
});

it("the new one fades in over the old, which then goes; the same markup changes nothing", async () => {
  const { now } = await open();
  act(() => now().loaded(now().layers[0].key));
  html = "<p>two</p>";
  act(() => now().soon());
  await pass(300);
  expect(now().layers.map((l) => [l.html, l.shown])).toEqual([["<p>one</p>", true], ["<p>two</p>", false]]);
  act(() => now().loaded(now().layers[1].key));
  await pass(300);
  expect(now().layers.map((l) => l.html)).toEqual(["<p>two</p>"]);
  act(() => now().soon());
  await pass(300);
  expect([now().layers.length, now().updating]).toEqual([1, false]);
});

it("an emptied draft shows nothing and asks nothing", async () => {
  const { now } = await open();
  draft = null;
  const before = asked.length;
  act(() => now().soon());
  expect(now().updating).toBe(false);
  await pass(300);
  expect([now().layers, asked.length]).toEqual([[], before]);
});
