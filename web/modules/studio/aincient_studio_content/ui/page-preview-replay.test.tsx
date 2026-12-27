// @vitest-environment jsdom
import { cleanup, fireEvent, render } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { consoleNav, editsPending, ensureStudio, getPageDraft, getPageNode, loadPageIntoStudio, rememberThreadWorkingNode, setPageDirty, setPageNode } from "@console/sdk";
import { PagePreviewCard } from "./page-preview-tool";

// The same handles on every render, as the real ones: a card runs once.
vi.mock("@console/aui", async (original) => {
  const console = { getState: () => ({ isRunning: false }), cancelRun: () => undefined };
  const chat = { activeThread: () => ({ remoteId: thread }) };
  return { ...(await original<object>()), useConsoleThread: () => console, useConsoleChat: () => chat };
});

/** The cards of an old conversation nobody saved a page from. */
let thread = "thr_x";
let applies = 0;
let n = 0;
let answer: Promise<void> | undefined;
beforeEach(() => {
  applies = 0;
  answer = undefined;
  vi.stubGlobal("fetch", vi.fn(async (url: string) => {
    const json = (v: unknown) => new Response(JSON.stringify(v), { status: 200 });
    if (String(url).includes("/page/apply")) {
      applies++;
      await answer;
      return json({ schema: { type: "landing", title: "Old", sections: [] }, rejected: [] });
    }
    return json({ node_id: 5, schema: { type: "landing", title: "Page five", sections: [] }, base_vid: 1, can_edit: false });
  }));
});
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});
const replay = () => render(<PagePreviewCard payload={{ __historical: true, ops: [{ op: "set_meta", title: "Old" }] }} toolCallId={`call-${n++}`} />);

it("a replay rebuilds a page that has no saved one", async () => {
  setPageNode(null);
  replay();
  await vi.waitFor(() => expect(getPageDraft()?.title).toBe("Old"));
});

it("a replay never goes into a saved page, open or opened meanwhile", async () => {
  await loadPageIntoStudio("5", null);
  replay();
  await new Promise((r) => setTimeout(r, 20));
  expect([applies, getPageDraft()!.title]).toEqual([0, "Page five"]);

  setPageNode(null);
  let go!: () => void;
  answer = new Promise((r) => (go = r));
  const { container } = replay();
  await vi.waitFor(() => expect(applies).toBe(1));
  await loadPageIntoStudio("5", null);
  go();
  await new Promise((r) => setTimeout(r, 20));
  expect([getPageNode(), getPageDraft()!.title]).toEqual(["5", "Page five"]);
  expect(container.textContent).not.toContain("Refused");
});

/** Leave the new page, as going to the list does. */
const leave = async () => {
  cleanup();
  await loadPageIntoStudio("5", null);
  setPageNode(null);
};
const card = (id: string, extra = {}) => render(<PagePreviewCard payload={{ ops: [{ op: "set_meta", title: "Old" }], ...extra }} toolCallId={id} />);

it("coming back to a conversation builds its page again, each time once", async () => {
  setPageNode(null);
  for (const [id, extra] of [["again-old", { __historical: true }], ["again-live", {}]] as const) {
    await leave();
    applies = 0;
    card(id, extra);
    await vi.waitFor(() => expect(applies).toBe(1));
    // Shown again while the page is still open: nothing twice.
    cleanup();
    card(id, extra);
    await new Promise((r) => setTimeout(r, 20));
    expect(applies).toBe(1);
    await leave();
    card(id, extra);
    await vi.waitFor(() => expect(applies).toBe(2));
  }
});

it("until it is built again, the next message of that conversation waits", async () => {
  setPageNode(null);
  card("waits");
  await vi.waitFor(() => expect(applies).toBe(1));
  await vi.waitFor(() => expect(editsPending(thread)).toBe(false));
  await leave();
  let go!: () => void;
  answer = new Promise((r) => (go = r));
  card("waits");
  expect(editsPending(thread)).toBe(true);
  go();
  await vi.waitFor(() => expect(editsPending(thread)).toBe(false));
});

it("a conversation whose page was saved does not build it a second time", async () => {
  thread = "thr_saved";
  await leave();
  card("saved", {});
  await vi.waitFor(() => expect(applies).toBe(1));
  rememberThreadWorkingNode("thr_saved", { nid: 9, langcode: null });
  await leave();
  card("saved", {});
  card("saved-old", { __historical: true });
  await new Promise((r) => setTimeout(r, 20));
  expect(applies).toBe(1);
  thread = "thr_x";
});

it("a late live edit does not move the person out of the page they opened", async () => {
  await leave();
  let go!: () => void;
  answer = new Promise((r) => (go = r));
  card("late-live");
  await vi.waitFor(() => expect(applies).toBe(1));
  const { consoleNav } = await import("@console/sdk");
  consoleNav.adoptRoom({ kind: "node", doc: "page", nid: 5, langcode: null });
  setPageNode("5");
  await loadPageIntoStudio("5", null);
  const adopt = vi.spyOn(consoleNav, "adoptRoom");
  go();
  await new Promise((r) => setTimeout(r, 20));
  expect(adopt).not.toHaveBeenCalled();
  adopt.mockRestore();
});

it("New chat during the agent's first edit in General leaves room and studio together", async () => {
  const { consoleNav, activeStudioKey } = await import("@console/sdk");
  await leave();
  consoleNav.adoptRoom({ kind: "studio", studio: "general" });
  let go!: () => void;
  answer = new Promise((r) => (go = r));
  card("first-in-general");
  await vi.waitFor(() => expect(applies).toBe(1));
  // The new page is another one from here on, as after New chat.
  await loadPageIntoStudio("5", null);
  setPageNode(null);
  expect([consoleNav.studio(), activeStudioKey()]).toEqual(["general", "content"]);
  go();
  await vi.waitFor(() => expect(consoleNav.studio()).toBe(activeStudioKey()));
});

/** Another page is on its way in while the agent's edit of page 5 comes back (B9). */
const meanwhile = async (status: number) => {
  const { consoleNav } = await import("@console/sdk");
  await leave();
  await loadPageIntoStudio("5", null);
  consoleNav.adoptRoom({ kind: "node", doc: "page", nid: 5, langcode: null });
  let edited!: () => void;
  let loaded!: () => void;
  const [edit, load] = [new Promise<void>((r) => (edited = r)), new Promise<void>((r) => (loaded = r))];
  vi.stubGlobal("fetch", vi.fn(async (url: string) => {
    const six = String(url).includes("/page/6/");
    await (six ? load : String(url).includes("/page/apply") ? edit : undefined);
    if (String(url).includes("/page/apply")) applies++;
    const title = six ? "Page six" : "Edited";
    return new Response(JSON.stringify({ node_id: six ? 6 : 5, schema: { type: "landing", title, sections: [] }, rejected: [], base_vid: 1, can_edit: false }), { status: six ? status : 200 });
  }));
  card(`during-${status}`);
  consoleNav.enterRoom({ kind: "node", doc: "page", nid: 6, langcode: null });
  consoleNav.threadSettled();
  expect(consoleNav.inNav("loadingDoc")).toBe(true);
  edited();
  await vi.waitFor(() => expect(applies).toBe(1));
  await new Promise((r) => setTimeout(r, 20));
  const during = consoleNav.room();
  loaded();
  await vi.waitFor(() => expect(consoleNav.inNav("loadingDoc")).toBe(false));
  await new Promise((r) => setTimeout(r, 20));
  return { during, room: consoleNav.room(), nav: consoleNav };
};

it("a live edit of the page being left does not take the room back", async () => {
  const { during, room, nav } = await meanwhile(200);
  expect(during).toMatchObject({ nid: 6 });
  expect([room, getPageNode()]).toMatchObject([{ nid: 6 }, "6"]);
  expect(nav.document()).toMatchObject({ status: "loaded", nid: 6 });
});

it("nor away from a page that is gone", async () => {
  const { room, nav } = await meanwhile(404);
  expect(room).toMatchObject({ nid: 6 });
  expect(nav.inNav("deadEnd")).toBe(true);
});

it("nor away from one that could not be loaded: the page left is closed behind its Try again", async () => {
  const { room, nav } = await meanwhile(500);
  expect([room, getPageNode()]).toMatchObject([{ nid: 6 }, null]);
  expect(nav.inNav("failedDoc")).toBe(true);
});

it("a live edit leaves the question about unsaved changes standing", async () => {
  const { consoleNav } = await import("@console/sdk");
  await leave();
  await loadPageIntoStudio("5", null);
  consoleNav.adoptRoom({ kind: "node", doc: "page", nid: 5, langcode: null });
  consoleNav.setDirty(true);
  let go!: () => void;
  answer = new Promise((r) => (go = r));
  card("asked");
  consoleNav.enterRoom({ kind: "list" });
  go();
  await vi.waitFor(() => expect(getPageDraft()?.title).toBe("Old"));
  await new Promise((r) => setTimeout(r, 20));
  expect(consoleNav.inNav("confirmDiscard")).toBe(true);
  consoleNav.cancel();
  consoleNav.setDirty(false);
});

it.each(["page", "block"] as const)("nor when a second %s is opened before the first is there", async (doc) => {
  const { consoleNav } = await import("@console/sdk");
  await leave();
  await loadPageIntoStudio("5", null);
  consoleNav.adoptRoom({ kind: "node", doc: "page", nid: 5, langcode: null });
  const go: Record<string, () => void> = {};
  vi.stubGlobal("fetch", vi.fn(async (url: string) => {
    const nid = /\/(?:page|block)\/(\d)\/schema/.exec(String(url))?.[1] ?? (String(url).includes("/page/apply") ? "edit" : "");
    if (nid) await new Promise<void>((r) => (go[nid] = r));
    if (nid === "6" && doc === "block") throw new Error("network");
    return new Response(JSON.stringify({ node_id: Number(nid), schema: { type: "landing", title: `Page ${nid}`, sections: [] }, rejected: [], base_vid: 1, can_edit: false }), { status: 200 });
  }));
  card(`second-${doc}`);
  await vi.waitFor(() => expect(go.edit).toBeTruthy());
  for (const nid of [6, 7]) {
    consoleNav.enterRoom({ kind: "node", doc: nid === 6 ? doc : "page", nid, langcode: null });
    consoleNav.threadSettled();
    await vi.waitFor(() => expect(go[nid]).toBeTruthy());
  }
  go["6"]();
  await new Promise((r) => setTimeout(r, 20));
  expect(consoleNav.inNav("loadingDoc")).toBe(true);
  go.edit();
  await new Promise((r) => setTimeout(r, 20));
  go["7"]();
  await vi.waitFor(() => expect(getPageNode()).toBe("7"));
  await new Promise((r) => setTimeout(r, 20));
  expect(consoleNav.room()).toMatchObject({ nid: 7 });
  expect(consoleNav.document()).toMatchObject({ status: "loaded", nid: 7 });
});

it("shows what the server wrote into the shared draft, and applies nothing itself", async () => {
  setPageNode(null);
  applies = 0;
  const written = {
    draft: 7,
    changes: [{ path: "title", label: "Page title" }],
    refused: [{ op: "update_section", code: "conflict", reason: "x", facts: { by: "Ben", version: 3 } }],
    stopped: null,
  };
  for (const extra of [{}, { __historical: true, __homed: true }]) {
    const { container } = card(`written-${Object.keys(extra).length}`, { ops: [], written, ...extra });
    expect(container.textContent).toContain("1 field changed");
    expect(container.textContent).toContain("Ben changed this in version 3.");
    cleanup();
  }
  const { container } = card("written-stopped", { ops: [], written: { ...written, changes: [], refused: [], stopped: { code: "needs_review", reason: "x", facts: { by: "Ben" } } } });
  expect(container.textContent).toContain("Stopped: Ben sent this page to review");
  expect(applies).toBe(0);
});

it("offers to open the page when a custom studio with unsaved changes was not left for it", async () => {
  setPageNode(null);
  ensureStudio("general");
  consoleNav.adoptRoom({ kind: "studio", studio: "general" });
  setPageDirty(true, "The Leads studio");
  const { getByRole, queryByRole } = card("held-1");
  await vi.waitFor(() => expect(getPageDraft()?.title).toBe("Old"));
  expect(consoleNav.room()).toMatchObject({ kind: "studio", studio: "general" });
  setPageDirty(false);
  fireEvent.click(getByRole("button", { name: "Open the page" }));
  await vi.waitFor(() => expect(consoleNav.room().kind).not.toBe("studio"));
  expect(queryByRole("button", { name: "Open the page" })).toBeNull();
});

it("an edit that was not applied says so, and can be applied again, but into no other page", async () => {
  await leave();
  const usual = vi.mocked(fetch).getMockImplementation()!;
  let down = true;
  vi.mocked(fetch).mockImplementation(async (url, init) => (down && String(url).includes("/page/apply") ? new Response("", { status: 500 }) : usual(url, init)));
  const { container, findByRole } = render(<PagePreviewCard payload={{ ops: [{ op: "set_meta", title: "Old" }] }} toolCallId={`call-${n++}`} />);
  const again = await findByRole("button", { name: "Apply again" });
  expect(container.textContent).toContain("Not applied");
  expect(container.textContent).not.toContain("Applied to preview");
  fireEvent.click(again);
  expect(await findByRole("button", { name: "Apply again" })).toBeTruthy();
  down = false;
  fireEvent.click(await findByRole("button", { name: "Apply again" }));
  await vi.waitFor(() => expect(container.textContent).toContain("Applied to preview"));
  expect(getPageDraft()!.title).toBe("Old");

  down = true;
  await leave();
  const other = render(<PagePreviewCard payload={{ ops: [{ op: "set_meta", title: "Old" }] }} toolCallId={`call-${n++}`} />);
  const late = await other.findByRole("button", { name: "Apply again" });
  await loadPageIntoStudio("5", null);
  down = false;
  fireEvent.click(late);
  await vi.waitFor(() => expect(other.container.textContent).toContain("Refused"));
  expect(getPageDraft()!.title).toBe("Page five");
});

it("one that failed is never applied by itself, least of all to another page", async () => {
  thread = "thr_failed";
  await leave();
  const usual = vi.mocked(fetch).getMockImplementation()!;
  let down = true;
  vi.mocked(fetch).mockImplementation(async (url, init) => (down && String(url).includes("/page/apply") ? new Response("", { status: 500 }) : usual(url, init)));
  const first = card("failed-once");
  await first.findByRole("button", { name: "Apply again" });
  down = false;
  // Saved as page 9 since; now page 5 is open, and the conversation is opened again.
  rememberThreadWorkingNode("thr_failed", { nid: 9, langcode: null });
  await leave();
  await loadPageIntoStudio("5", null);
  const second = card("failed-once");
  await new Promise((r) => setTimeout(r, 20));
  expect([applies, getPageDraft()!.title]).toEqual([0, "Page five"]);
  expect(second.container.textContent).toContain("Not applied");
  expect(second.queryByRole("button", { name: "Apply again" })).toBeNull();
  expect(editsPending(thread)).toBe(false);
  thread = "thr_x";
});

it("the next message waits for a second try", async () => {
  await leave();
  const usual = vi.mocked(fetch).getMockImplementation()!;
  let down = true;
  vi.mocked(fetch).mockImplementation(async (url, init) => (down && String(url).includes("/page/apply") ? new Response("", { status: 500 }) : usual(url, init)));
  const { findByRole } = card("waits-again");
  const button = await findByRole("button", { name: "Apply again" });
  down = false;
  let go!: () => void;
  answer = new Promise((r) => (go = r));
  fireEvent.click(button);
  expect(editsPending(thread)).toBe(true);
  go();
  await vi.waitFor(() => expect(editsPending(thread)).toBe(false));
});

it("a stored card of a saved page does not claim that its edits went in", async () => {
  thread = "thr_stored";
  rememberThreadWorkingNode("thr_stored", { nid: 9, langcode: null });
  await leave();
  const { container } = card("stored-one", { __historical: true });
  await new Promise((r) => setTimeout(r, 20));
  expect(container.textContent).toContain("suggested");
  expect(container.textContent).not.toContain("Applied");
  thread = "thr_x";
});
