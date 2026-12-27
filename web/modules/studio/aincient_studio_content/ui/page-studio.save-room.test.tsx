// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import { consoleNav, getPageNode, setPageDraft } from "@console/sdk";
import { PageStudio } from "./page-studio";

const chat = vi.hoisted(() => ({ subscribe: () => () => undefined, activeThread: () => ({ remoteId: "" }) }));
vi.mock("@console/aui", async (original) => ({ ...(await original<object>()), useConsoleChat: () => chat }));

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

/** The first save has its page, and waits for the editor lock; meanwhile the
 *  person opens another page. */
it("a first save that ends late does not take the room back", async () => {
  vi.stubGlobal("ResizeObserver", class { observe() {} unobserve() {} disconnect() {} });
  vi.stubGlobal("matchMedia", () => ({ matches: false, addEventListener() {}, removeEventListener() {} }));
  let locked!: () => void;
  let loaded!: () => void;
  const [lock, load] = [new Promise<void>((r) => (locked = r)), new Promise<void>((r) => (loaded = r))];
  vi.stubGlobal("fetch", vi.fn(async (url: string) => {
    const path = String(url);
    const json = (v: unknown) => new Response(JSON.stringify(v), { status: 200 });
    if (path.includes("/page/save")) return json({ node_id: 9, base_vid: 1 });
    if (path.includes("/page/6/schema")) {
      await load;
      return json({ node_id: 6, schema: { type: "landing", title: "Six", sections: [] }, base_vid: 1, can_edit: false });
    }
    if (path.includes("lock")) await lock;
    return json(path.includes("/page/manifest") ? { sections: [], reference: [], image_props: [] } : { items: [] });
  }));
  consoleNav.adoptRoom({ kind: "draft" });
  // The top bar, where the studio puts its buttons.
  document.body.append(Object.assign(document.createElement("div"), { id: "ain-studio-actions" }));
  render(<PageStudio onClose={() => undefined} />);
  act(() => setPageDraft({ type: "landing", title: "New", sections: [{ id: "aaaa", component: "hero", props: {} }] }));
  fireEvent.click(await screen.findByRole("button", { name: /^Save draft/ }));
  await waitFor(() => expect(getPageNode()).toBe("9"));
  consoleNav.enterRoom({ kind: "node", doc: "page", nid: 6, langcode: null });
  consoleNav.threadSettled();
  locked();
  await new Promise((r) => setTimeout(r, 30));
  expect(consoleNav.room()).toMatchObject({ nid: 6 });
  loaded();
  await waitFor(() => expect(getPageNode()).toBe("6"));
  await waitFor(() => expect(consoleNav.document()).toMatchObject({ status: "loaded", nid: 6 }));
});
