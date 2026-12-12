// @vitest-environment jsdom
/**
 * The `chrome_preview` card's structure placements (DECISIONS 0556, C-04): the
 * navigation agent's placements land in the SAME shared chrome draft the
 * studio edits — a page moves with its subtree, a placement that no longer
 * fits is skipped with one plain line, and before the studio has seeded the
 * structure nothing is placed and the card says where to go. With the studio
 * open, the placement arrives through the draft subscription as a structure
 * change, so Publish runs the address preview + moves confirmation.
 */

import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";

vi.mock("@console/sdk", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@console/sdk")>()),
  ensureStudio: () => {},
  consoleNav: { adoptRoom: () => {} },
  useConsoleChat: () => ({ activeThread: () => ({ remoteId: null }) }),
  offerWrapup: () => {},
  reloadChromePreview: () => {},
}));

import {
  getChromeDraft,
  resetChromeDraft,
  seedChromeDraft,
  setChromeDraft,
  type ChromeManifest,
  type StructureItem,
} from "@console/sdk";
import { ChromePreviewCard, applyOps } from "./chrome-preview-tool";
import { GlobalsStudio } from "./globals-studio";

const item = (page: number, title: string, children: StructureItem[] = []): StructureItem => {
  const seg = title.toLowerCase().replace(/[^a-z0-9]+/g, "-");
  return { page, title, published: true, languages: ["en"], segments: {}, segment: seg, title_segment: seg, address: `/${seg}`, children };
};

const manifest = (): ChromeManifest => ({
  chrome: { header: {}, footer: {} },
  registry: { header: [], footer: [] },
  identity: {
    guidelines: { name: "", tagline: "", description: "", tone: "", imagery_style: "", imagery_avoid: "" },
    footer_note: "",
    logo: "",
    favicon: "",
    site: { mail: "", front: "", page_403: "", page_404: "" },
  },
  privacy: { font_delivery: "local", options: ["local"], banner_active: false },
  menus: { main: [], footer: [] },
  structure: {
    nested: true,
    langcode: "en",
    tree: [item(1, "Home"), item(2, "Services", [item(21, "Web design")]), item(3, "About")],
  },
});

const pages = () => getChromeDraft()?.structure?.tree.map((i) => [i.page, i.children.map((c) => c.page)]);

let calls: { path: string; body: unknown }[];

beforeEach(() => {
  calls = [];
  vi.stubGlobal(
    "fetch",
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const path = String(input).replace(/^.*?\/atelier/, "");
      const body = init?.body ? JSON.parse(String(init.body)) : undefined;
      calls.push({ path, body });
      const json =
        path === "/chrome/manifest"
          ? manifest()
          : path === "/structure/preview"
            ? { error: null, moves: [{ page: 3, langcode: "en", title: "About", from: "/about", to: "/services/about" }] }
            : { error: `no route for ${path}` };
      const ok = path === "/chrome/manifest" || path === "/structure/preview";
      return { ok, status: ok ? 200 : 404, json: async () => json, text: async () => "" } as unknown as Response;
    }),
  );
});

afterEach(() => {
  cleanup();
  resetChromeDraft();
  vi.unstubAllGlobals();
  document.getElementById("ain-studio-actions")?.remove();
});

describe("chrome_preview structure placements", () => {
  it("moves a page in the shared draft, with its subtree and segment", () => {
    setChromeDraft(seedChromeDraft(manifest()));
    const out = applyOps({
      structure: { langcode: "en", placements: [{ page: 2, parent: 3, segment: "our-work" }] },
    });
    expect(out).toEqual({ placed: 1, skipped: 0, unseeded: false });
    expect(pages()).toEqual([[1, []], [3, [2]]]);
    const services = getChromeDraft()!.structure!.tree[1].children[0];
    expect(services).toEqual({ page: 2, segments: { en: "our-work" }, children: [{ page: 21, segments: {}, children: [] }] });
  });

  it("skips placements that no longer fit, applies the rest, and says so in the card", () => {
    setChromeDraft(seedChromeDraft(manifest()));
    render(
      <ChromePreviewCard
        toolCallId="call-skip"
        payload={{
          structure: {
            langcode: "en",
            placements: [
              { page: 99, parent: 0 },
              { page: 2, parent: 21 },
              { page: 3, parent: 2, after: 21 },
            ],
          },
        }}
      />,
    );
    expect(screen.getByText("Skipped 2 placements that no longer fit the structure.")).toBeTruthy();
    expect(pages()).toEqual([[1, []], [2, [21, 3]]]);
  });

  it("asks to open the Structure view when the studio hasn't seeded the structure", () => {
    const seeded = seedChromeDraft(manifest());
    delete seeded.structure;
    setChromeDraft(seeded);
    render(
      <ChromePreviewCard
        toolCallId="call-unseeded"
        payload={{ structure: { langcode: "en", placements: [{ page: 3, parent: 2 }] } }}
      />,
    );
    expect(screen.getByText("Open the Structure view to stage page placements.")).toBeTruthy();
    expect(getChromeDraft()?.structure).toBeUndefined();
  });

  it("with the studio open, a placement is a structure change that Publish confirms", async () => {
    const slot = document.createElement("div");
    slot.id = "ain-studio-actions";
    document.body.appendChild(slot);
    render(<GlobalsStudio onClose={() => {}} />);
    await waitFor(() => expect(document.querySelector('[data-page="3"]')).toBeTruthy());
    const address = () =>
      within(document.querySelector('[data-page="3"]') as HTMLElement).getByTestId("structure-address").textContent;
    expect(address()).toBe("/about");

    act(() => {
      applyOps({ structure: { langcode: "en", placements: [{ page: 3, parent: 2 }] } });
    });

    // The studio picked the draft up through its subscription.
    await waitFor(() => expect(address()).toBe("/services/about"));
    const publish = within(slot).getByRole("button", { name: "Publish" });
    expect((publish as HTMLButtonElement).disabled).toBe(false);
    fireEvent.click(publish);
    const dialog = await screen.findByRole("dialog");
    expect(within(dialog).getByText("/services/about")).toBeTruthy();
    expect(calls.find((c) => c.path === "/structure/preview")?.body).toEqual({
      tree: [
        { page: 1, segments: {}, children: [] },
        { page: 2, segments: {}, children: [{ page: 21, segments: {}, children: [] }, { page: 3, segments: {}, children: [] }] },
      ],
    });
  });
});
