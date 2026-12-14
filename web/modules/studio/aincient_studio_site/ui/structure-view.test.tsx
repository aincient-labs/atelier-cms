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
import { cleanup, createEvent, fireEvent, render, screen, waitFor, within } from "@testing-library/react";

// The studio reaches the console through `@console/sdk`; double only the
// runtime seams a bare render lacks, keep every other export real.
vi.mock("@console/sdk", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@console/sdk")>()),
  useConsoleChat: () => ({ activeThread: () => ({ remoteId: null }) }),
  offerWrapup: () => {},
  reloadChromePreview: () => {},
}));

import { resetChromeDraft, type ChromeMenuLink, type SiteStructure, type StructureDraftItem, type StructureItem } from "@console/sdk";
import { StructureView, dropLabel } from "./structure-view";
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
const selectOf = (page: number) => rowOf(page).querySelector(".ain-globals-structure__select") as HTMLButtonElement;
const addressOf = (page: number) => within(rowOf(page)).getByTestId("structure-address").textContent;
/** Open a row (room:D-02) — its details render in place. */
const openRow = (page: number) => {
  if (selectOf(page).getAttribute("aria-expanded") !== "true") fireEvent.click(selectOf(page));
};
const prefixOf = (page: number) => {
  openRow(page);
  return within(rowOf(page)).getByTestId("structure-prefix").textContent;
};
/** Pick an item of the opened row's Move menu (Radix opens on pointerdown / Enter). */
const moveVia = async (page: number, title: string, item: string) => {
  openRow(page);
  const trigger = within(rowOf(page)).getByRole("button", { name: `Move ${title}` });
  fireEvent.keyDown(trigger, { key: "Enter" });
  fireEvent.click(await screen.findByRole("menuitem", { name: item }));
};
const order = () => Array.from(document.querySelectorAll("[data-page]")).map((el) => Number((el as HTMLElement).dataset.page));

/** A drag event at `y` px down a 40px-high row (jsdom has no layout). */
const dragAt = (type: "dragOver" | "drop", el: HTMLElement, y: number) => {
  const dataTransfer = { setData: () => {}, setDragImage: () => {}, effectAllowed: "", dropEffect: "" };
  const line = el.querySelector(".ain-globals-structure__line") as HTMLElement;
  line.getBoundingClientRect = () => ({ top: 0, height: 40, bottom: 40, left: 0, right: 0, width: 0, x: 0, y: 0, toJSON: () => ({}) });
  const ev = createEvent[type](el, { dataTransfer });
  Object.defineProperty(ev, "clientY", { value: y });
  fireEvent(el, ev);
};
const dragStart = (page: number) =>
  fireEvent.dragStart(rowOf(page).querySelector(".ain-globals-menu__grip")!, {
    dataTransfer: { setData: () => {}, setDragImage: () => {}, effectAllowed: "" },
  });

type Route = (body: unknown, method: string) => { status?: number; json: unknown };
let routes: Record<string, Route>;
let calls: { path: string; method: string; body: unknown }[];

const jsonResponse = (status: number, json: unknown) =>
  ({ ok: status >= 200 && status < 300, status, json: async () => json, text: async () => "" }) as unknown as Response;

beforeEach(() => {
  routes = {};
  calls = [];
  // These cases describe the desktop layout (details open in the row). jsdom ≥ 31
  // implements matchMedia against a 1024px window, which is below RAIL_SHEET_QUERY,
  // so pin a desktop viewport; the narrow sheet has its own coverage.
  vi.stubGlobal(
    "matchMedia",
    (query: string) =>
      ({ matches: false, media: query, addEventListener: () => {}, removeEventListener: () => {} }) as unknown as MediaQueryList,
  );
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
  it("reads first: every row shows its title and full address, nothing to edit until opened", () => {
    render(<Harness structure={site()} />);
    expect(addressOf(1)).toBe("/home");
    expect(addressOf(21)).toBe("/services/web-design");
    expect(screen.queryByRole("textbox")).toBeNull();
    fireEvent.click(selectOf(21));
    expect(selectOf(21).getAttribute("aria-expanded")).toBe("true");
    expect(screen.getByRole("textbox", { name: "Address of Web design" })).toBeTruthy();
    // One row open at a time.
    fireEvent.click(selectOf(3));
    expect(screen.queryByRole("textbox", { name: "Address of Web design" })).toBeNull();
    expect(screen.getByRole("textbox", { name: "Address of About" })).toBeTruthy();
  });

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
    openRow(2);
    fireEvent.change(screen.getByRole("textbox", { name: "Address of Services" }), { target: { value: "Our Work" } });
    expect(addressOf(21)).toBe("/our-work/web-design");
    openRow(2);
    // The parent's own input keeps what was typed (the server cleans on Publish).
    expect((screen.getByRole("textbox", { name: "Address of Services" }) as HTMLInputElement).value).toBe("Our Work");
    expect(addressOf(2)).toBe("/our-work");
  });

  it("moves with the opened row's Move menu: under the previous page, then out again (room:C-03)", async () => {
    render(<Harness structure={site()} />);
    openRow(1);
    fireEvent.keyDown(within(rowOf(1)).getByRole("button", { name: "Move Home" }), { key: "Enter" });
    expect((await screen.findByRole("menuitem", { name: "Move under previous page" })).getAttribute("data-disabled")).not.toBeNull();
    fireEvent.keyDown(document.activeElement!, { key: "Escape" });

    await moveVia(3, "About", "Move under previous page");
    expect(addressOf(3)).toBe("/services/about");
    await moveVia(3, "About", "Move out one level");
    expect(addressOf(3)).toBe("/about");
  });

  it("moves the focused row with Alt+arrow and keeps focus on it (room:C-03)", () => {
    render(<Harness structure={site()} />);
    selectOf(3).focus();
    fireEvent.keyDown(selectOf(3), { key: "ArrowUp", altKey: true });
    expect(order()).toEqual([1, 3, 2, 21]);
    expect(document.activeElement).toBe(selectOf(3));
    expect(screen.getByText("About moved up.")).toBeTruthy();

    // Alt+Right: under the previous sibling (Home).
    fireEvent.keyDown(selectOf(3), { key: "ArrowRight", altKey: true });
    expect(addressOf(3)).toBe("/home/about");
    expect(document.activeElement).toBe(selectOf(3));
    expect(screen.getByText("About moved under Home.")).toBeTruthy();

    // Alt+Left: out one level again; Alt+Down: after Services.
    fireEvent.keyDown(selectOf(3), { key: "ArrowLeft", altKey: true });
    expect(addressOf(3)).toBe("/about");
    fireEvent.keyDown(selectOf(3), { key: "ArrowDown", altKey: true });
    expect(order()).toEqual([1, 2, 21, 3]);
    expect(document.activeElement).toBe(selectOf(3));

    // A move that can't happen does nothing (the first row can't go up).
    fireEvent.keyDown(selectOf(1), { key: "ArrowUp", altKey: true });
    expect(order()).toEqual([1, 2, 21, 3]);
  });

  it("walks the rows with the plain arrow keys, without moving anything", () => {
    render(<Harness structure={site()} />);
    selectOf(2).focus();
    fireEvent.keyDown(selectOf(2), { key: "ArrowDown" });
    expect(document.activeElement).toBe(selectOf(21));
    fireEvent.keyDown(selectOf(21), { key: "ArrowUp" });
    expect(document.activeElement).toBe(selectOf(2));
    expect(order()).toEqual([1, 2, 21, 3]);
  });

  it("offers Add to header only for pages not already in the header", () => {
    render(<Harness structure={site()} header={[{ title: "About", url: "entity:node:3", enabled: true }]} />);
    openRow(2);
    expect(within(rowOf(2)).getByRole("button", { name: "Add to header" })).toBeTruthy();
    openRow(3);
    expect(within(rowOf(3)).queryByRole("button", { name: "Add to header" })).toBeNull();
    expect(within(rowOf(3)).getByText("In the header")).toBeTruthy();
  });

  it("finds a page by title or address, keeping its parents for context", () => {
    render(<Harness structure={site()} />);
    const find = screen.getByRole("searchbox", { name: "Find a page by title or address" });
    fireEvent.change(find, { target: { value: "web" } });
    expect(order()).toEqual([2, 21]);
    fireEvent.change(find, { target: { value: "/about" } });
    expect(order()).toEqual([3]);
    fireEvent.change(find, { target: { value: "nothing-like-this" } });
    expect(order()).toEqual([]);
    expect(screen.getByText(/No page matches/)).toBeTruthy();
  });

  it("folds a branch and says how many sub-pages it hides", () => {
    render(<Harness structure={site()} />);
    fireEvent.click(screen.getByRole("button", { name: "Hide the sub-pages of Services" }));
    expect(order()).toEqual([1, 2, 3]);
    expect(within(rowOf(2)).getByText("1 sub-page")).toBeTruthy();
    fireEvent.click(screen.getByRole("button", { name: "Show the sub-pages of Services" }));
    expect(order()).toEqual([1, 2, 21, 3]);
  });

  it("names where a drop lands, then moves the page there (owner, 2026-12-11)", () => {
    render(<Harness structure={site()} />);
    dragStart(3);
    dragAt("dragOver", rowOf(1), 5);
    expect(rowOf(1).dataset.drop).toBe("before");
    expect(rowOf(1).textContent).toContain("Before \u201cHome\u201d, same level");
    dragAt("dragOver", rowOf(1), 20);
    expect(rowOf(1).dataset.drop).toBe("nest");
    expect(rowOf(1).textContent).toContain("Inside \u201cHome\u201d, as a sub-page");
    dragAt("drop", rowOf(1), 20);
    expect(addressOf(3)).toBe("/home/about");
    expect(rowOf(1).dataset.drop).toBeUndefined();
  });

  it("below an unfolded parent, the lower edge drops in as its first sub-page", () => {
    render(<Harness structure={site()} />);
    dragStart(3);
    dragAt("dragOver", rowOf(2), 38);
    expect(rowOf(2).dataset.drop).toBe("first");
    dragAt("drop", rowOf(2), 38);
    expect(order()).toEqual([1, 2, 3, 21]);
    expect(addressOf(3)).toBe("/services/about");
  });

  it("never offers a drop into the dragged page's own branch", () => {
    render(<Harness structure={site()} />);
    dragStart(2);
    dragAt("dragOver", rowOf(21), 20);
    expect(rowOf(21).dataset.drop).toBeUndefined();
    dragAt("drop", rowOf(21), 20);
    expect(order()).toEqual([1, 2, 21, 3]);
  });

  it("words every drop the same way: beside a page, or inside it", () => {
    expect(dropLabel("before", "Services")).toBe("Before \u201cServices\u201d, same level");
    expect(dropLabel("after", "Services")).toBe("After \u201cServices\u201d, same level");
    expect(dropLabel("nest", "Services")).toBe("Inside \u201cServices\u201d, as a sub-page");
    expect(dropLabel("first", "Services")).toBe("Inside \u201cServices\u201d, as its first sub-page");
  });

  it("shows and sets a page's special-page role", () => {
    const roles: Record<string, string> = { front: "entity:node:1", page_404: "", page_403: "" };
    const onRole = vi.fn();
    render(
      <StructureView
        structure={site()}
        tree={seedStructure(site())!.tree}
        draftChanged={false}
        headerLinks={[]}
        roles={roles}
        onChange={() => {}}
        onAddToHeader={() => {}}
        onRole={onRole}
        onPageAdded={() => {}}
        onStructureReplaced={() => {}}
      />,
    );
    expect(within(rowOf(1)).getByText("Front page")).toBeTruthy();
    openRow(3);
    fireEvent.change(within(rowOf(3)).getByRole("combobox", { name: "Special page" }), { target: { value: "page_404" } });
    expect(onRole).toHaveBeenCalledWith(3, "page_404");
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
    expect(addressOf(21)).toBe("/web-design");
    expect(within(rowOf(21)).getByText("/web-design", { selector: "p code" })).toBeTruthy();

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
    await waitFor(() => expect(rowOf(3)).toBeTruthy());
    expect(screen.getByRole("tab", { name: "Structure" }).getAttribute("aria-selected")).toBe("true");
    // Special pages is a view of its own (owner, 2026-12-11).
    expect(screen.getAllByRole("tab").map((t) => t.textContent)).toEqual(["Structure", "Header and footer", "Special pages"]);
    expect(screen.queryByLabelText("Front page")).toBeNull();
    // No preview on Structure (owner, 2026-12-11): no Preview button anywhere.
    expect(screen.queryByRole("button", { name: /Preview/ })).toBeNull();
    openRow(3);
    expect(screen.queryByRole("button", { name: /Preview/ })).toBeNull();

    await moveVia(3, "About", "Move under previous page");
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
    await waitFor(() => expect(rowOf(3)).toBeTruthy());
    openRow(3);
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
