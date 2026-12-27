// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import { getPageDraft, loadPageIntoStudio, setPageDraft } from "@console/sdk";
import { PageStudio } from "./page-studio";

const chat = vi.hoisted(() => ({ subscribe: () => () => undefined, activeThread: () => ({ remoteId: "" }) }));
vi.mock("@console/aui", async (original) => ({ ...(await original<object>()), useConsoleChat: () => chat }));

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

/** Changing a translation's layout reads the page again from the server. */
it("changing the layout of a translation asks while the last changes are not in the draft", async () => {
  vi.stubGlobal("ResizeObserver", class { observe() {} unobserve() {} disconnect() {} });
  vi.stubGlobal("matchMedia", () => ({ matches: false, addEventListener() {}, removeEventListener() {} }));
  const flips: string[] = [];
  let answer = () => {};
  vi.stubGlobal("fetch", vi.fn(async (url: string) => {
    const path = String(url);
    const json = (v: unknown) => new Response(JSON.stringify(v), { status: 200 });
    if (path.includes("/converge")) {
      flips.push(path);
      if (flips.length === 1) await new Promise<void>((r) => (answer = r));
      return json({ ok: true });
    }
    if (path.includes("/page/6/schema")) return json({ node_id: 6, schema: { type: "landing", title: "Sechs", sections: [] }, base_vid: 1, can_edit: true, layout_mode: "asymmetric", translations: ["en", "de"] });
    if (path.includes("/drafts/progress")) return json({ active: null, locked: 0, ask: false, may_start_new: true, owners: [] });
    if (path.includes("/drafts/channel")) return new Response(JSON.stringify({ channel: "ch", kind: "person" }), { status: 201 });
    if (path.includes("/drafts/open")) return json({ page: "vid:1", draft: 1, version: 1, format: "page/1", document: { type: "landing", title: "Sechs", sections: [] } });
    // What is typed does not reach the draft.
    if (path.includes("/drafts/push")) throw new TypeError("offline");
    return json(path.includes("/page/manifest") ? { sections: [], reference: [], image_props: [] } : { items: [] });
  }));
  render(<PageStudio onClose={() => undefined} />);
  await act(() => loadPageIntoStudio("6", "de"));
  const flip = await screen.findByRole("button", { name: "Re-inherit source layout" });
  await waitFor(() => expect((flip as HTMLButtonElement).disabled).toBe(false));

  // Nothing unsaved: it just changes.
  fireEvent.click(flip);
  await waitFor(() => expect(flips.length).toBe(1));
  // Until it is done nothing can be typed: that would go without a word.
  const title = () => screen.getByDisplayValue("Sechs") as HTMLInputElement;
  expect(title().matches(":disabled")).toBe(true);
  answer();
  await waitFor(() => expect(title().matches(":disabled")).toBe(false));

  const press = async () => {
    fireEvent.click(await screen.findByRole("button", { name: "Re-inherit source layout" }));
    return screen.findByRole("alertdialog", { name: "Confirm layout change" });
  };
  act(() => setPageDraft({ ...getPageDraft()!, title: "Getippt" }));
  await screen.findByText(/not shared yet/, {}, { timeout: 4000 });
  await press();
  fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
  expect([flips.length, getPageDraft()!.title]).toEqual([1, "Getippt"]);

  // Put back meanwhile: the question goes.
  await press();
  act(() => setPageDraft({ ...getPageDraft()!, title: "Sechs" }));
  await waitFor(() => expect(screen.queryByRole("alertdialog")).toBeNull());

  act(() => setPageDraft({ ...getPageDraft()!, title: "Getippt" }));
  await press();
  fireEvent.click(screen.getByRole("button", { name: "Change layout anyway" }));
  await waitFor(() => expect(flips.length).toBe(2));
  // Nothing typed is dropped: it is still on its way.
  expect(getPageDraft()!.title).toBe("Getippt");
});
