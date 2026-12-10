// @vitest-environment jsdom
/**
 * The Structure view (DECISIONS 0556), rendered.
 *
 * The contract with the operator: each page shows its address as a read-only
 * prefix (its parents' segments) plus its own editable segment, and typing a
 * parent's segment re-addresses its children at once; the one-time Update
 * addresses notice shows only while addresses don't follow the structure; and
 * the studio's Publish, when the structure moved addresses, first lists every
 * move for confirmation (D-03) and only then saves the whole tree.
 */

import { useState } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";

// The studio reaches the console through `@console/sdk`; double only the
// runtime seams a bare render lacks, keep every other export real.
vi.mock("@console/sdk", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@console/sdk")>()),
  useConsoleChat: () => ({ activeThread: () => ({ remoteId: null }) }),
  offerWrapup: () => {},
  reloadChromePreview: () => {},
}));

import { resetChromeDraft, type ChromeMenuLink, type SiteStructure, type StructureDraftItem, type StructureItem } from "@console/sdk";
import { StructureView } from "./structure-view";
import { GlobalsStudio } from "./globals-studio";
import { seedStructure } from "./structure-tree";

const item = (page: number, title: string, children: StructureItem[] = [], extra: Partial<StructureItem> = {}): StructureItem => {
  const seg = title.toLowerCase().replace(/[^a-z0-9]+/g, "-");
  return {
    page,
    title,
    published: true,
    languages: ["en"],
    segments: {},
    segment: seg,
    title_segment: seg,
    address: `/${seg}`,
    children,
    ...extra,
  };
};

const site = (nested = true): SiteStructure => ({
  nested,
  langcode: "en",
  tree: [item(1, "Home"), item(2, "Services", [item(21, "Web design", [], { published: false })]), item(3, "About")],
});

function Harness({ structure, header = [] }: { structure: SiteStructure; header?: ChromeMenuLink[] }) {
  const [tree, setTree] = useState<StructureDraftItem[]>(seedStructure(structure)!.tree);
  return (
    <StructureView
      structure={structure}
      tree={tree}
      draftChanged={false}
      headerLinks={header}
      onChange={setTree}
      onAddToHeader={() => {}}
      onPageAdded={() => {}}
      onStructureReplaced={() => {}}
    />
  );
}

const rowOf = (page: number) => document.querySelector(`[data-page="${page}"]`) as HTMLElement;
const prefixOf = (page: number) => within(rowOf(page)).getByTestId("structure-prefix").textContent;

type Route = (body: unknown, method: string) => { status?: number; json: unknown };
let routes: Record<string, Route>;
let calls: { path: string; method: string; body: unknown }[];

const jsonResponse = (status: number, json: unknown) =>
  ({ ok: status >= 200 && status < 300, status, json: async () => json, text: async () => "" }) as unknown as Response;

beforeEach(() => {
  routes = {};
  calls = [];
  vi.stubGlobal(
    "fetch",
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const path = String(input).replace(/^.*?\/atelier/, "");
      const method = init?.method ?? "GET";
      const body = init?.body ? JSON.parse(String(init.body)) : undefined;
      calls.push({ path, method, body });
      const route = routes[path];
      if (!route) return jsonResponse(404, { error: `no route for ${path}` });
      const { status = 200, json } = route(body, method);
      return jsonResponse(status, json);
    }),
  );
});

afterEach(() => {
  cleanup();
  resetChromeDraft();
  vi.unstubAllGlobals();
  document.getElementById("ain-studio-actions")?.remove();
});

describe("StructureView", () => {
  it("renders every page with its parents' segments as a read-only prefix", () => {
    render(<Harness structure={site()} />);
    expect(prefixOf(1)).toBe("/");
    expect(prefixOf(2)).toBe("/");
    expect(prefixOf(21)).toBe("/services/");
    // Empty input = follows the title; the title's segment is the placeholder.
    const input = screen.getByRole("textbox", { name: "Address of Web design" }) as HTMLInputElement;
    expect(input.value).toBe("");
    expect(input.placeholder).toBe("web-design");
    // An unpublished page says so.
    expect(within(rowOf(21)).getByText("Draft")).toBeTruthy();
    expect(within(rowOf(2)).queryByText("Draft")).toBeNull();
  });

  it("editing a parent's segment re-addresses its children, cleaned", () => {
    render(<Harness structure={site()} />);
    fireEvent.change(screen.getByRole("textbox", { name: "Address of Services" }), { target: { value: "Our Work" } });
    expect(prefixOf(21)).toBe("/our-work/");
    // The parent's own input keeps what was typed (the server cleans on Publish).
    expect((screen.getByRole("textbox", { name: "Address of Services" }) as HTMLInputElement).value).toBe("Our Work");
  });

  it("moves with the keyboard buttons: indent under the previous page, then out again", () => {
    render(<Harness structure={site()} />);
    expect((screen.getByRole("button", { name: "Move Home under previous page" }) as HTMLButtonElement).disabled).toBe(true);
    fireEvent.click(screen.getByRole("button", { name: "Move About under previous page" }));
    expect(prefixOf(3)).toBe("/services/");
    fireEvent.click(screen.getByRole("button", { name: "Move About out one level" }));
    expect(prefixOf(3)).toBe("/");
  });

  it("offers Add to header only for pages not already in the header", () => {
    render(<Harness structure={site()} header={[{ title: "About", url: "entity:node:3", enabled: true }]} />);
    expect(within(rowOf(2)).getByRole("button", { name: "Add to header" })).toBeTruthy();
    expect(within(rowOf(3)).queryByRole("button", { name: "Add to header" })).toBeNull();
  });

  it("shows the Update addresses notice only while addresses don't follow the structure", async () => {
    const { unmount } = render(<Harness structure={site(true)} />);
    expect(screen.queryByText(/Addresses don.t follow the structure yet/)).toBeNull();
    expect(screen.queryByRole("button", { name: "Update addresses…" })).toBeNull();
    unmount();

    routes["/structure/update-addresses"] = () => ({
      json: { nested: false, moves: [{ page: 21, langcode: "en", title: "Web design", from: "/web-design", to: "/services/web-design" }] },
    });
    render(<Harness structure={site(false)} />);
    expect(screen.getByText(/Addresses don.t follow the structure yet/)).toBeTruthy();
    // Not nested: the address is the segment alone, and the current one is shown.
    expect(prefixOf(21)).toBe("/");
    expect(within(rowOf(21)).getByText("/web-design")).toBeTruthy();

    fireEvent.click(screen.getByRole("button", { name: "Update addresses…" }));
    await screen.findByText("/services/web-design");
    expect(screen.getByRole("button", { name: "Update addresses" })).toBeTruthy();
  });

  it("says so on a site without a structure", () => {
    render(
      <StructureView
        structure={null}
        tree={[]}
        draftChanged={false}
        headerLinks={[]}
        onChange={() => {}}
        onAddToHeader={() => {}}
        onPageAdded={() => {}}
        onStructureReplaced={() => {}}
      />,
    );
    expect(screen.getByText(/no site structure yet/)).toBeTruthy();
  });
});

describe("GlobalsStudio Publish with structure changes (D-03)", () => {
  const manifest = () => ({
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
    structure: site(),
  });

  it("opens on Structure, lists every moving address, and saves the tree only after Publish", async () => {
    const slot = document.createElement("div");
    slot.id = "ain-studio-actions";
    document.body.appendChild(slot);
    routes["/chrome/manifest"] = () => ({ json: manifest() });
    routes["/structure/preview"] = () => ({
      json: {
        error: null,
        moves: [{ page: 3, langcode: "en", title: "About", from: "/about", to: "/services/about" }],
      },
    });
    routes["/chrome/save"] = () => ({ json: { ...manifest(), moved: [{ page: 3 }] } });

    render(<GlobalsStudio onClose={() => {}} />);
    // Structure is the first view.
    await screen.findByRole("textbox", { name: "Address of About" });
    expect(screen.getByRole("tab", { name: "Structure" }).getAttribute("aria-selected")).toBe("true");

    fireEvent.click(screen.getByRole("button", { name: "Move About under previous page" }));
    const publish = within(slot).getByRole("button", { name: "Publish" });
    await waitFor(() => expect((publish as HTMLButtonElement).disabled).toBe(false));
    fireEvent.click(publish);

    const dialog = await screen.findByRole("dialog");
    expect(within(dialog).getByText("About", { selector: ".ain-globals-structure__movetitle" })).toBeTruthy();
    expect(within(dialog).getByText("/about")).toBeTruthy();
    expect(within(dialog).getByText("/services/about")).toBeTruthy();
    expect(within(dialog).getByText("Every old address will redirect to the new one.")).toBeTruthy();
    // Nothing saved yet.
    expect(calls.some((c) => c.path === "/chrome/save")).toBe(false);
    expect(calls.find((c) => c.path === "/structure/preview")?.body).toEqual({
      tree: [
        { page: 1, segments: {}, children: [] },
        { page: 2, segments: {}, children: [{ page: 21, segments: {}, children: [] }, { page: 3, segments: {}, children: [] }] },
      ],
    });

    fireEvent.click(within(dialog).getByRole("button", { name: "Publish" }));
    await waitFor(() => expect(calls.some((c) => c.path === "/chrome/save")).toBe(true));
    const save = calls.find((c) => c.path === "/chrome/save")!.body as { structure?: { tree: StructureDraftItem[] } };
    expect(save.structure?.tree[1].children.map((c) => c.page)).toEqual([21, 3]);
  });

  it("does not send the structure when it did not change", async () => {
    const slot = document.createElement("div");
    slot.id = "ain-studio-actions";
    document.body.appendChild(slot);
    routes["/chrome/manifest"] = () => ({ json: manifest() });
    routes["/chrome/save"] = () => ({ json: { ...manifest(), moved: [] } });

    render(<GlobalsStudio onClose={() => {}} />);
    await screen.findByRole("textbox", { name: "Address of About" });
    fireEvent.click(within(rowOf(3)).getByRole("button", { name: "Add to header" }));
    const publish = within(slot).getByRole("button", { name: "Publish" });
    await waitFor(() => expect((publish as HTMLButtonElement).disabled).toBe(false));
    fireEvent.click(publish);
    await waitFor(() => expect(calls.some((c) => c.path === "/chrome/save")).toBe(true));
    expect(calls.some((c) => c.path === "/structure/preview")).toBe(false);
    const body = calls.find((c) => c.path === "/chrome/save")!.body as Record<string, unknown> & { menus: { main: ChromeMenuLink[] } };
    expect("structure" in body).toBe(false);
    expect(body.menus.main).toEqual([{ title: "About", url: "entity:node:3", enabled: true, children: [] }]);
  });
});
