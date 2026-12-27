// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { consoleNav, getPageNode, setPageDraft } from "@console/sdk";
import { PageStudio } from "./page-studio";

const chat = vi.hoisted(() => ({ subscribe: () => () => undefined, activeThread: () => ({ remoteId: "" }) }));
vi.mock("@console/aui", async (original) => ({ ...(await original<object>()), useConsoleChat: () => chat }));

const page = { type: "landing", title: "New", sections: [{ id: "aaaa", component: "hero", props: {} }] };

/** A server that makes pages; `lose`: the answer to a save does not arrive. */
let pages: number[];
let live: number[];
let lose: boolean;
let notes: Map<string, unknown>;
beforeEach(() => {
  [pages, live, lose, notes] = [[], [], true, new Map()];
  vi.stubGlobal("ResizeObserver", class { observe() {} unobserve() {} disconnect() {} });
  vi.stubGlobal("matchMedia", () => ({ matches: false, addEventListener() {}, removeEventListener() {} }));
  vi.stubGlobal("fetch", vi.fn(async (url: string, init?: RequestInit) => {
    const path = String(url);
    const json = (v: unknown, status = 200) => new Response(JSON.stringify(v), { status });
    const body = init?.body ? JSON.parse(String(init.body)) : {};
    if (path.includes("/once/")) {
      if (lose) throw new TypeError("line");
      const number = path.split("/").pop()!;
      return json(notes.has(number) ? { state: "done", answer: notes.get(number) } : { state: "unknown" });
    }
    if (path.endsWith("/page/save")) {
      const id = body.node_id ? Number(body.node_id) : 9 + pages.length;
      if (!body.node_id) pages.push(id);
      const answer = { node_id: id, base_vid: 1 };
      notes.set(new Headers(init?.headers).get("X-Atelier-Once") ?? "", answer);
      if (lose) throw new TypeError("line");
      return json(answer);
    }
    const drafts = path.split("/drafts/")[1]?.split("?")[0];
    if (drafts === "progress") return json({ active: null, locked: 0, ask: false, may_start_new: true, owners: [] });
    if (drafts === "channel") return json({ channel: "ch", kind: "person" }, 201);
    if (drafts === "open") return json({ page: "vid:1", draft: 1, version: 1, format: "page/1", document: structuredClone(page) });
    if (drafts === "look") return json({ page: "vid:1", draft: 1, version: 1, locked: null });
    if (drafts === "push") return json({ kind: body.kind ?? "edit", seq: body.seq, state: "done", version: 2, refetch: false, locked: false, changes: [{ result: "done" }], ...(body.kind === "record" ? { page: "vid:2:hash" } : {}) });
    if (drafts) return json({ drafts: [], answers: [] });
    if (path.endsWith("/9/schema")) return json({ node_id: 9, schema: page, base_vid: 2, can_edit: true });
    if (path.endsWith("/going-live")) return json({ first: true, changes: [], others: [], shown: pages.length > 0 && !lose && getPageNode() ? { draft: 1, version: 1, page: "vid:1" } : { vid: 1 } });
    if (path.endsWith("/page/publish")) {
      live.push(Number(body.node_id));
      return json({ node_id: Number(body.node_id), base_vid: 2 });
    }
    if (path.includes("/draft/")) return json({ error: "No shared drafts here." }, 404);
    return json(path.includes("/page/manifest") ? { sections: [], reference: [], image_props: [] } : { items: [] });
  }));
  document.body.append(Object.assign(document.createElement("div"), { id: "ain-studio-actions" }));
});
afterEach(() => {
  cleanup();
  document.body.replaceChildren();
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

const button = (name: RegExp) => screen.findAllByRole("button", { name }).then((all) => all[all.length - 1]);

it("Publish of a new page whose answer was lost: published again, it is still one page", async () => {
  vi.useFakeTimers({ shouldAdvanceTime: true });
  consoleNav.adoptRoom({ kind: "draft" });
  render(<PageStudio onClose={() => undefined} />);
  act(() => setPageDraft(structuredClone(page)));
  fireEvent.click(await button(/^Publish$/));
  await screen.findByRole("dialog");
  fireEvent.click(await button(/^Publish/));
  await act(() => vi.advanceTimersByTimeAsync(200_000));
  await screen.findByText(/not done twice/);
  expect([pages, live]).toEqual([[9], []]);

  lose = false;
  fireEvent.click(await button(/^Publish$/));
  await screen.findByRole("dialog");
  fireEvent.click(await button(/^Publish/));
  // It was there already: it is shown once more, and then that page goes live.
  await waitFor(() => expect(getPageNode()).toBe("9"));
  await screen.findByRole("dialog");
  await waitFor(() => expect(screen.getAllByRole<HTMLButtonElement>("button", { name: /^Publish/ }).pop()?.disabled).toBe(false));
  fireEvent.click(await button(/^Publish/));
  await waitFor(() => expect(live).toEqual([9]));
  expect(pages).toEqual([9]);
});
