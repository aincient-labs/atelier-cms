// @vitest-environment jsdom
/**
 * ReferenceField's `whenUnpublished` slot (DECISIONS 0562): Special pages warns
 * when the chosen front page isn't published, because visitors then get the
 * access-denied page at the site's address. The field resolves the token and
 * shows the slot only while the resolved reference is unpublished.
 */

import { afterEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { PICKER_BATCH, ReferenceField, clearReferenceSearchCache } from "./reference-field";
import { LinkField, typedLinkKind } from "./link-field";
import { clearPageIndex } from "./page-index";
import { Notice } from "./notice";

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

function resolvesTo(status: "published" | "unpublished" | null) {
  vi.stubGlobal(
    "fetch",
    vi.fn(async () => new Response(JSON.stringify({
        item: { token: "entity:node:2", type: "node", label: "Home", status, thumb: null, description: null, edit_url: null },
      }))),
  );
}

const field = () => (
  <ReferenceField
    label="Front page"
    value="entity:node:2"
    onChange={() => {}}
    types={["node"]}
    whenUnpublished={<Notice tone="warning">Not published yet</Notice>}
  />
);

describe("ReferenceField whenUnpublished", () => {
  it("shows the slot once the reference resolves unpublished, as a polite status", async () => {
    resolvesTo("unpublished");
    render(field());
    const note = await screen.findByText("Not published yet");
    expect(note.closest("[role]")?.getAttribute("role")).toBe("status");
  });

  it("stays hidden for a published reference", async () => {
    resolvesTo("published");
    render(field());
    await screen.findByText("Home");
    expect(screen.queryByText("Not published yet")).toBeNull();
  });
});

/* ---------------------------------------- drafts + picker client (0563 m2–m3) */


const page = (n: number, status: "published" | "unpublished" = "published") => ({
  token: `entity:node:${n}`,
  type: "node",
  label: `Page ${n}`,
  description: `/page-${n}`,
  thumb: null,
  status,
  edit_url: null,
  meta: {},
});

/** fetch stub: resolve → a draft page; search → `total` pages, honouring limit. */
function stubSearch(total: number) {
  const calls: string[] = [];
  vi.stubGlobal(
    "fetch",
    vi.fn(async (url: string) => {
      calls.push(url);
      if (url.includes("/reference/resolve")) {
        return new Response(JSON.stringify({ item: page(2, "unpublished") }));
      }
      const limit = Number(new URL(url, "http://x").searchParams.get("limit") ?? 50);
      const rows = Array.from({ length: Math.min(total, limit) }, (_, i) => page(i + 1, i === 0 ? "unpublished" : "published"));
      return new Response(JSON.stringify({ items: rows }));
    }),
  );
  return calls;
}

describe("ReferenceField drafts and picker", () => {
  afterEach(() => clearReferenceSearchCache());

  it("labels a draft page and says its link stays hidden until published", async () => {
    stubSearch(0);
    render(<ReferenceField label="Button link" value="entity:node:2" onChange={() => {}} types={["node"]} />);
    expect(await screen.findByText("Draft")).toBeTruthy();
    expect(screen.getByText(/the link stays hidden from visitors until it is published/)).toBeTruthy();
  });

  it("lists 24, offers Show more, and does not refetch on a host re-render", async () => {
    const calls = stubSearch(30);
    const { rerender } = render(<ReferenceField label="Block" value="" onChange={() => {}} types={["block"]} />);
    fireEvent.click(screen.getByRole("button", { name: /Choose an item/ }));
    await screen.findByText("Page 1");
    expect(screen.getAllByRole("option")).toHaveLength(PICKER_BATCH);
    expect(screen.getAllByText("Draft").length).toBe(1);
    const searches = () => calls.filter((u) => u.includes("/reference/search")).length;
    const before = searches();
    // A new array literal with the same content must not start a new search.
    rerender(<ReferenceField label="Block" value="" onChange={() => {}} types={["block"]} />);
    await act(async () => new Promise((r) => setTimeout(r, 250)));
    expect(searches()).toBe(before);

    fireEvent.click(screen.getByText("Show more"));
    await waitFor(() => expect(screen.getAllByRole("option")).toHaveLength(30));
    expect(screen.queryByText("Show more")).toBeNull();
  });

  it("loads the grid while the host keeps re-rendering faster than the debounce (0563 m0)", async () => {
    // The Brand studio re-renders continuously and passes `types={["media"]}`
    // inline: when the debounce restarted on every new array, the logo picker
    // sat on "Loading the library" for minutes.
    stubSearch(3);
    const { rerender } = render(<ReferenceField label="Logo" value="" onChange={() => {}} types={["media"]} />);
    fireEvent.click(screen.getByRole("button", { name: /Choose an image/ }));
    // Keep re-rendering every 60 ms for 1.2 s; the grid must be up before it stops.
    for (let i = 0; i < 20 && !screen.queryByText("Page 1"); i++) {
      await act(async () => new Promise((r) => setTimeout(r, 60)));
      rerender(<ReferenceField label="Logo" value="" onChange={() => {}} types={["media"]} />);
    }
    expect(screen.getAllByRole("option").length).toBe(3);
  });

  it("aborts the previous search when the query changes", async () => {
    stubSearch(3);
    const aborted: boolean[] = [];
    const realFetch = globalThis.fetch as unknown as (u: string, i?: RequestInit) => Promise<unknown>;
    vi.stubGlobal("fetch", (u: string, init?: RequestInit) => {
      init?.signal?.addEventListener("abort", () => aborted.push(true));
      return u.includes("q=pa") ? new Promise(() => {}) : realFetch(u, init);
    });
    render(<ReferenceField label="Block" value="" onChange={() => {}} types={["block"]} />);
    fireEvent.click(screen.getByRole("button", { name: /Choose an item/ }));
    await screen.findByText(/Page 1/);
    fireEvent.change(screen.getByPlaceholderText("Search…"), { target: { value: "pa" } });
    await act(async () => new Promise((r) => setTimeout(r, 250)));
    expect(aborted.length).toBe(0);
    fireEvent.change(screen.getByPlaceholderText("Search…"), { target: { value: "x" } });
    expect(aborted.length).toBe(1);
  });
});

/* ------------------------------------- the compact row + page index (0563 m7) */

const INDEX = [
  { page: 3, token: "entity:node:3", title: "About", address: "/about", published: true, parents: [] },
  { page: 4, token: "entity:node:4", title: "Team", address: "/about/team", published: false, parents: ["About"] },
  { page: 5, token: "entity:node:5", title: "Pricing", address: "/pricing", published: true, parents: [] },
  { page: 6, token: "entity:node:6", title: "Café menu", address: "/cafe", published: true, parents: [] },
];

/** fetch stub: the page index, and resolve → the indexed page (or null). */
function stubIndex() {
  const calls: string[] = [];
  vi.stubGlobal(
    "fetch",
    vi.fn(async (url: string) => {
      calls.push(url);
      if (url.includes("/reference/pages")) return new Response(JSON.stringify({ pages: INDEX }));
      const token = new URL(url, "http://x").searchParams.get("token");
      const p = INDEX.find((x) => x.token === token);
      return new Response(JSON.stringify({
          item: p ? { token: p.token, type: "node", label: p.title, description: p.address, thumb: null, status: p.published ? "published" : "unpublished", edit_url: "/node/" + p.page + "/edit", meta: {} } : null,
        }));
    }),
  );
  return calls;
}

describe("ReferenceField row (0563 m7)", () => {
  afterEach(() => clearPageIndex());

  it("picks a page from the index in a pop-over: drafts labelled, addresses shown, accent-blind search", async () => {
    const calls = stubIndex();
    const onChange = vi.fn();
    render(<ReferenceField label="Front page" value="" onChange={onChange} types={["node"]} />);
    fireEvent.click(screen.getByRole("button", { name: /Front page: Choose a page/ }));
    await screen.findByText("Pricing");
    expect(screen.getAllByRole("option").map((o) => o.textContent)).toEqual(["About/about", "TeamDraft/about/team", "Pricing/pricing", "Café menu/cafe"]);
    expect(calls.some((u) => u.includes("/reference/search"))).toBe(false);
    fireEvent.change(screen.getByLabelText("Search pages"), { target: { value: "cafe" } });
    expect(screen.getAllByRole("option").map((o) => o.textContent)).toEqual(["Café menu/cafe"]);
    fireEvent.click(screen.getByRole("option"));
    expect(onChange).toHaveBeenCalledWith("entity:node:6");
  });

  it("offers a token pasted into the search box as-is", async () => {
    stubIndex();
    const onChange = vi.fn();
    render(<ReferenceField label="Front page" value="" onChange={onChange} types={["node"]} />);
    fireEvent.click(screen.getByRole("button", { name: /Choose a page/ }));
    fireEvent.change(await screen.findByLabelText("Search pages"), { target: { value: " entity:node:42 " } });
    fireEvent.click(screen.getByRole("option", { name: /Use entity:node:42/ }));
    expect(onChange).toHaveBeenCalledWith("entity:node:42");
  });

  it("shows a set page as one row; its ⋯ menu edits, shows the token, and removes", async () => {
    stubIndex();
    const onChange = vi.fn();
    render(<ReferenceField label="Front page" value="entity:node:5" onChange={onChange} types={["node"]} />);
    expect(await screen.findByRole("button", { name: "Front page: Pricing" })).toBeTruthy();
    expect(screen.getByText("/pricing")).toBeTruthy();
    // No raw token on screen until asked for.
    expect(screen.queryByText("entity:node:5")).toBeNull();

    const more = screen.getByRole("button", { name: "More for front page" });
    fireEvent.keyDown(more, { key: "Enter" });
    expect(screen.getByRole("menuitem", { name: /Edit/ }).getAttribute("href")).toBe("/node/5/edit");
    fireEvent.click(screen.getByRole("menuitem", { name: "Reference token…" }));
    const input = (await screen.findByRole("textbox", { name: "Reference token" })) as HTMLInputElement;
    expect(input.value).toBe("entity:node:5");
    fireEvent.change(input, { target: { value: "entity:node:3" } });
    fireEvent.click(screen.getByRole("button", { name: "Use this token" }));
    expect(onChange).toHaveBeenLastCalledWith("entity:node:3");

    fireEvent.keyDown(screen.getByRole("button", { name: "More for front page" }), { key: "Enter" });
    fireEvent.click(screen.getByRole("menuitem", { name: "Remove" }));
    expect(onChange).toHaveBeenLastCalledWith("");
  });

  it("says a reference that no longer resolves is not found", async () => {
    stubIndex();
    render(<ReferenceField label="Front page" value="entity:node:99" onChange={() => {}} types={["node"]} />);
    expect(await screen.findByText("Not found")).toBeTruthy();
    expect(screen.getByText(/entity:node:99: it may have been deleted/)).toBeTruthy();
  });
});

describe("LinkField: one Link to… box (0563 m7)", () => {
  afterEach(() => clearPageIndex());

  it("names what typed text is", () => {
    expect(typedLinkKind("/pricing")).toBe("path");
    expect(typedLinkKind("#faq")).toBe("anchor");
    expect(typedLinkKind("https://example.com")).toBe("external");
    expect(typedLinkKind("mailto:hi@example.com")).toBe("external");
    expect(typedLinkKind("//evil.example")).toBe(null);
    expect(typedLinkKind("pricing page")).toBe(null);
  });

  it("suggests pages by title or address and a typed path as typed; Enter picks the page token", async () => {
    stubIndex();
    let value = "";
    const onChange = vi.fn((v: string) => (value = v));
    const { rerender } = render(<LinkField label="Button link" value={value} onChange={onChange} />);
    const box = screen.getByRole("combobox", { name: "Button link: link to" });
    await act(async () => new Promise((r) => setTimeout(r, 0)));
    fireEvent.focus(box);
    fireEvent.change(box, { target: { value: "/pri" } });
    rerender(<LinkField label="Button link" value={value} onChange={onChange} />);
    expect(screen.getAllByRole("option").map((o) => o.textContent)).toEqual(["Pricing/pricing", "Use “/pri” as typedAddress on this site"]);
    fireEvent.keyDown(box, { key: "Enter" });
    expect(onChange).toHaveBeenLastCalledWith("entity:node:5");
  });

  it("offers only the typed address for an external link, and hints at plain words", async () => {
    stubIndex();
    const { rerender } = render(<LinkField label="Link" value="https://example.com" onChange={() => {}} />);
    await act(async () => new Promise((r) => setTimeout(r, 0)));
    fireEvent.focus(screen.getByRole("combobox"));
    expect(screen.getAllByRole("option").map((o) => o.textContent)).toEqual(["Use “https://example.com” as typedExternal address"]);
    rerender(<LinkField label="Link" value="nowhere at all" onChange={() => {}} />);
    fireEvent.blur(screen.getByRole("combobox"));
    expect(screen.getByText(/Not a link yet/)).toBeTruthy();
  });

  it("shows a chosen page as the reference row", async () => {
    stubIndex();
    render(<LinkField label="Link" value="entity:node:4" onChange={() => {}} />);
    expect(await screen.findByRole("button", { name: "Link: Team (Draft)" })).toBeTruthy();
    expect(screen.queryByRole("combobox")).toBeNull();
    expect(screen.getByText(/the link stays hidden from visitors until it is published/)).toBeTruthy();
  });
});
