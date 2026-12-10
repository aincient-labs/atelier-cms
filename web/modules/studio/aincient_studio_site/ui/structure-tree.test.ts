// @vitest-environment jsdom
// (jsdom only because the seed helper reaches `@console/sdk`, whose barrel reads `window` on import.)
/**
 * The Structure view's pure helpers (`structure-tree.ts`): seeding the draft
 * from the manifest, the read-only address prefixes (typed segment, else the
 * title's), segment edits that keep other languages, the moves (shared with the
 * menu editor through `menu-tree.ts`), appending an added page, and the
 * draft-vs-baseline comparison that drives the dirty count and Publish.
 */

import { describe, expect, it } from "vitest";
import type { ChromeMenuLink, SiteStructure, StructureItem } from "@console/sdk";
import { nestLink, outdentLink, reorderLink } from "./menu-tree";
import {
  appendPage,
  cleanSegment,
  computePrefixes,
  flattenStructure,
  indexStructure,
  menuLinksTo,
  pathOfPage,
  placePage,
  placePages,
  sameStructure,
  seedStructure,
  setSegment,
  type StructureDraftItem,
} from "./structure-tree";

const item = (page: number, title: string, children: StructureItem[] = [], segments: Record<string, string> = {}): StructureItem => ({
  page,
  title,
  published: true,
  languages: ["en"],
  segments,
  segment: cleanSegment(segments.en ?? title),
  title_segment: cleanSegment(title),
  address: `/${cleanSegment(title)}`,
  children,
});

// Home, Services [Web design, Hosting], About
const structure = (): SiteStructure => ({
  nested: true,
  langcode: "en",
  tree: [
    item(1, "Home"),
    item(2, "Services", [item(21, "Web design"), item(22, "Hosting", [], { de: "hosting-de" })]),
    item(3, "About"),
  ],
});

const tree = (): StructureDraftItem[] => seedStructure(structure())!.tree;

/** A compact shape: page ids, nested where there are children. */
type Shape = (number | [number, Shape])[];
const shape = (t: StructureDraftItem[]): Shape => t.map((i) => (i.children.length ? [i.page, shape(i.children)] : i.page));

describe("seedStructure", () => {
  it("keeps page ids, typed segments and order; drops the display fields", () => {
    const seeded = seedStructure(structure());
    expect(seeded?.tree[1]).toEqual({
      page: 2,
      segments: {},
      children: [
        { page: 21, segments: {}, children: [] },
        { page: 22, segments: { de: "hosting-de" }, children: [] },
      ],
    });
  });

  it("is null for a site without a structure", () => {
    expect(seedStructure(null)).toBeNull();
    expect(seedStructure(undefined)).toBeNull();
  });
});

describe("cleanSegment", () => {
  it("lowercases, drops accents and joins the rest with single hyphens", () => {
    expect(cleanSegment("  Web Design ")).toBe("web-design");
    expect(cleanSegment("Über uns & mehr!")).toBe("uber-uns-mehr");
    expect(cleanSegment("--")).toBe("");
  });
});

describe("computePrefixes", () => {
  it("builds each page's prefix from its ancestors' segments", () => {
    const p = computePrefixes(tree(), "en", indexStructure(structure().tree));
    expect(p.get(1)).toBe("/");
    expect(p.get(2)).toBe("/");
    expect(p.get(21)).toBe("/services/");
  });

  it("uses an ancestor's typed segment (cleaned) over its title", () => {
    const t = setSegment(tree(), 2, "en", "Our Work");
    const p = computePrefixes(t, "en", indexStructure(structure().tree));
    expect(p.get(21)).toBe("/our-work/");
    expect(p.get(22)).toBe("/our-work/");
  });

  it("follows the edited language only", () => {
    const t = setSegment(tree(), 2, "de", "leistungen");
    expect(computePrefixes(t, "en", indexStructure(structure().tree)).get(21)).toBe("/services/");
  });
});

describe("setSegment", () => {
  it("sets one language and keeps the others", () => {
    const next = setSegment(tree(), 22, "en", "hosting-plans");
    expect(next[1].children[1].segments).toEqual({ de: "hosting-de", en: "hosting-plans" });
  });

  it("an empty value clears the language (follows the title again)", () => {
    const typed = setSegment(tree(), 22, "en", "x");
    const cleared = setSegment(typed, 22, "en", "  ");
    expect(cleared[1].children[1].segments).toEqual({ de: "hosting-de" });
  });

  it("never mutates the input", () => {
    const t = tree();
    const before = JSON.stringify(t);
    setSegment(t, 21, "en", "web");
    expect(JSON.stringify(t)).toBe(before);
  });
});

describe("flattenStructure", () => {
  it("lists depth first with path, depth, index and sibling count", () => {
    const rows = flattenStructure(tree());
    expect(rows.map((r) => r.item.page)).toEqual([1, 2, 21, 22, 3]);
    expect(rows[3]).toMatchObject({ path: [1, 1], depth: 1, index: 1, siblings: 2 });
  });
});

describe("moves (menu-tree helpers over the structure)", () => {
  it("reorders, indents under the previous sibling and outdents", () => {
    expect(shape(reorderLink(tree(), [], 2, 0))).toEqual([3, 1, [2, [21, 22]]]);
    expect(shape(nestLink(tree(), [], 2, 1))).toEqual([1, [2, [21, 22, 3]]]);
    expect(shape(outdentLink(tree(), [1, 0]))).toEqual([1, [2, [22]], 21, 3]);
  });

  it("a moved branch keeps its segments", () => {
    const t = setSegment(tree(), 2, "en", "work");
    const moved = nestLink(t, [], 1, 0);
    expect(moved[0].children[0]).toMatchObject({ page: 2, segments: { en: "work" } });
  });
});

describe("appendPage / pathOfPage", () => {
  it("appends a new page as the parent's last child", () => {
    const next = appendPage(tree(), 2, 40);
    expect(shape(next)).toEqual([1, [2, [21, 22, 40]], 3]);
    expect(pathOfPage(next, 40)).toEqual([1, 2]);
  });

  it("parent 0 appends at the top level; a page already there stays put", () => {
    expect(shape(appendPage(tree(), 0, 40))).toEqual([1, [2, [21, 22]], 3, 40]);
    const t = tree();
    expect(appendPage(t, 0, 21)).toBe(t);
  });
});

describe("sameStructure", () => {
  it("is true for equal trees, ignoring segment key order and empty values", () => {
    const a = { tree: setSegment(setSegment(tree(), 21, "en", "a"), 21, "fr", "b") };
    const b = { tree: setSegment(setSegment(tree(), 21, "fr", "b"), 21, "en", "a") };
    b.tree[1].children[0].segments.de = "";
    expect(sameStructure(a, b)).toBe(true);
  });

  it("is false after a move or a segment edit", () => {
    expect(sameStructure({ tree: tree() }, { tree: reorderLink(tree(), [], 0, 1) })).toBe(false);
    expect(sameStructure({ tree: tree() }, { tree: setSegment(tree(), 3, "en", "about-us") })).toBe(false);
  });

  it("treats an absent draft structure as unchanged, and null only equal to null", () => {
    expect(sameStructure({ tree: tree() }, undefined)).toBe(true);
    expect(sameStructure(null, null)).toBe(true);
    expect(sameStructure(null, { tree: [] })).toBe(false);
  });
});

describe("menuLinksTo", () => {
  it("finds a page link at any depth of the header menu", () => {
    const links: ChromeMenuLink[] = [
      { title: "Home", url: "/", enabled: true },
      { title: "Services", url: "/services", enabled: true, children: [{ title: "Web", url: "entity:node:21", enabled: true }] },
    ];
    expect(menuLinksTo(links, 21)).toBe(true);
    expect(menuLinksTo(links, 2)).toBe(false);
  });
});

describe("placePage (the navigation agent's placements)", () => {
  it("moves a page with its subtree last under a parent", () => {
    const r = placePage(tree(), { page: 2, parent: 3 }, "en");
    expect(r.skipped).toEqual([]);
    expect(shape(r.tree)).toEqual([1, [3, [[2, [21, 22]]]]]);
  });

  it("places a page right after a sibling, or last when that sibling isn't under the parent", () => {
    expect(shape(placePage(tree(), { page: 3, parent: 2, after: 21 }, "en").tree)).toEqual([1, [2, [21, 3, 22]]]);
    expect(shape(placePage(tree(), { page: 3, parent: 2, after: 1 }, "en").tree)).toEqual([1, [2, [21, 22, 3]]]);
  });

  it("moves a page to the top level (parent 0), after a top-level sibling", () => {
    expect(shape(placePage(tree(), { page: 22, parent: 0, after: 1 }, "en").tree)).toEqual([1, 22, [2, [21]], 3]);
    expect(shape(placePage(tree(), { page: 22, parent: 0 }, "en").tree)).toEqual([1, [2, [21]], 3, 22]);
  });

  it("refuses a move under the page itself or its own descendant", () => {
    const t = tree();
    expect(placePage(t, { page: 2, parent: 2 }, "en")).toEqual({ tree: t, skipped: [2] });
    expect(placePage(t, { page: 2, parent: 21 }, "en")).toEqual({ tree: t, skipped: [2] });
  });

  it("sets the segment for the langcode only; \"\" clears it; absent keeps it", () => {
    const set = placePage(tree(), { page: 22, parent: 2, segment: "web-hosting" }, "en").tree;
    expect(set[1].children[1].segments).toEqual({ de: "hosting-de", en: "web-hosting" });
    const cleared = placePage(set, { page: 22, parent: 2, segment: "" }, "en").tree;
    expect(cleared[1].children[1].segments).toEqual({ de: "hosting-de" });
    const kept = placePage(set, { page: 22, parent: 0 }, "en").tree;
    expect(kept[3].segments).toEqual({ de: "hosting-de", en: "web-hosting" });
  });

  it("skips an unknown page or parent and still applies the rest", () => {
    const t = tree();
    expect(placePage(t, { page: 99, parent: 0 }, "en")).toEqual({ tree: t, skipped: [99] });
    expect(placePage(t, { page: 3, parent: 98 }, "en")).toEqual({ tree: t, skipped: [3] });
    const r = placePages(t, [{ page: 99, parent: 0 }, { page: 3, parent: 2 }], "en");
    expect(r.skipped).toEqual([99]);
    expect(shape(r.tree)).toEqual([1, [2, [21, 22, 3]]]);
  });
});
