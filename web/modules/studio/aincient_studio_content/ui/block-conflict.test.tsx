// @vitest-environment jsdom
/** A block somebody else saved meanwhile: loading theirs drops what was typed,
 *  so the notice has the words to copy. */
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { consoleNav, getPageDraft, loadBlockIntoStudio, setPageDraft, type PageSchema } from "@console/sdk";
import { PageStudio } from "./page-studio";

const chat = vi.hoisted(() => ({ subscribe: () => () => undefined, activeThread: () => ({ remoteId: "" }) }));
vi.mock("@console/aui", async (original) => ({ ...(await original<object>()), useConsoleChat: () => chat }));

const block = (text: string) => ({ type: "block", title: "Call to action", sections: [{ id: "aaaa", component: "heading", props: { text, note: "Unchanged" } }] });

beforeEach(() => {
  vi.stubGlobal("ResizeObserver", class { observe() {} unobserve() {} disconnect() {} });
  vi.stubGlobal("matchMedia", () => ({ matches: false, addEventListener() {}, removeEventListener() {} }));
  vi.stubGlobal("fetch", vi.fn(async (url: string) => {
    const path = String(url);
    const json = (v: unknown, status = 200) => new Response(JSON.stringify(v), { status });
    if (path.endsWith("/block/save")) return json({ error: "Changed.", conflict: true, base_vid: 1, current_vid: 2 }, 409);
    if (/\/block\/7\/schema/.test(path)) return json({ node_id: 7, schema: block("Hello"), base_vid: 1, can_edit: true, moderation_state: "draft", transitions: [] });
    return json(path.includes("/manifest") ? { sections: [], reference: [], image_props: [] } : { items: [] });
  }));
  document.body.append(Object.assign(document.createElement("div"), { id: "ain-studio-actions" }));
});
afterEach(() => {
  cleanup();
  document.body.replaceChildren();
  vi.unstubAllGlobals();
});

it("a refused save of a block shows the words that are not saved", async () => {
  consoleNav.adoptRoom({ kind: "node", doc: "block", nid: 7, langcode: null });
  render(<PageStudio onClose={() => undefined} />);
  await act(() => loadBlockIntoStudio("7", null));
  act(() => setPageDraft(block("Hello from Ben") as unknown as PageSchema));
  fireEvent.click((await screen.findAllByRole("button", { name: /^Save draft/ })).pop()!);
  const notice = (await screen.findByRole("button", { name: "Reload latest" })).closest("[role=alert]")!;
  expect(notice.textContent).toContain("copy them first:Hello from Ben");
  expect(notice.textContent).not.toContain("Unchanged");
  expect(getPageDraft()?.sections?.[0].props).toMatchObject({ text: "Hello from Ben" });
});
