// @vitest-environment jsdom
import { beforeEach, expect, it, vi } from "vitest";
import { loadLatestPage, loadOlderPage, PAGE_SIZE, windowEdge } from "./thread-pages";
import { rememberThreadWorkingNode } from "./thread-working-node";

/** A page nobody saved is built again from ALL edits of its conversation. */
let asked: URLSearchParams[];
beforeEach(() => {
  asked = [];
  vi.stubGlobal("fetch", vi.fn(async (url: string) => {
    asked.push(new URL(url, "http://x").searchParams);
    return new Response(JSON.stringify({ turns: [], has_more: false }), { status: 200 });
  }));
});

it("asks for the whole conversation when it holds page edits and no page was saved", async () => {
  await loadLatestPage("thr_unsaved");
  expect([asked[0].get("limit"), asked[0].get("whole_with")]).toEqual([String(PAGE_SIZE), "page_preview"]);
});

it("a conversation with a saved page opens on its newest turns", async () => {
  rememberThreadWorkingNode("thr_saved", { nid: 9, langcode: null });
  await loadLatestPage("thr_saved");
  expect([asked[0].get("limit"), asked[0].has("whole_with")]).toEqual([String(PAGE_SIZE), false]);
});

it("older messages that got no answer are not called the end", async () => {
  vi.mocked(fetch).mockImplementationOnce(async () => new Response(JSON.stringify({ turns: [{ id: 5, role: "user", text: "Hi" }], has_more: true })));
  await loadLatestPage("thr_long");
  const thread = { import: vi.fn(), getState: () => ({ messages: [] }) } as unknown as Parameters<typeof loadOlderPage>[0];
  vi.mocked(fetch).mockImplementationOnce(async () => new Response("", { status: 503 }));
  expect(await loadOlderPage(thread, "thr_long")).toBe(0);
  expect(windowEdge("thr_long")).toMatchObject({ hasMore: true, failed: true, oldestId: "5" });
  vi.mocked(fetch).mockImplementationOnce(async () => new Response(JSON.stringify({ turns: [{ id: 1, role: "user", text: "First" }], has_more: false })));
  expect(await loadOlderPage(thread, "thr_long")).toBe(1);
  expect(windowEdge("thr_long")).toMatchObject({ hasMore: false });
});
