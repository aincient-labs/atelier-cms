import {
  structureDraftTree,
  type ChromeMenuLink,
  type SiteStructure,
  type StructureDraftItem,
  type StructureItem,
} from "@console/sdk";
import { levelAt, moveLink, setLevelAt } from "./menu-tree";

/**
 * Pure helpers for the Structure view (DECISIONS 0556): every page of the site
 * in one tree, where a page's address is its parents' segments plus its own.
 *
 * The draft tree (`StructureDraftItem[]`) carries only what Publish sends — page
 * ids, typed segments by langcode, order. Everything shown beside it (title,
 * draft state, the title's own segment, the live address) is looked up by page
 * id in the manifest's decorated tree, so a moved row keeps its display.
 *
 * Moves reuse the menu editor's index-path helpers (`menu-tree.ts`, generic
 * over any `children` tree); this file adds what is specific to addresses.
 */

export type { StructureDraftItem };

/** The draft slice seeded from the manifest's structure (`null` = no structure). */
export function seedStructure(structure: SiteStructure | null | undefined): { tree: StructureDraftItem[] } | null {
  return structure ? { tree: structureDraftTree(structure.tree) } : null;
}

/** page id → the manifest's decorated item (title, title_segment, address…). */
export function indexStructure(tree: StructureItem[] | undefined): Map<number, StructureItem> {
  const out = new Map<number, StructureItem>();
  const walk = (level: StructureItem[]) => {
    for (const item of level) {
      out.set(item.page, item);
      walk(item.children ?? []);
    }
  };
  walk(tree ?? []);
  return out;
}

/**
 * A segment as an address uses it — an approximation of the server's cleaning
 * (lowercase, accents dropped, every run of other characters one hyphen). The
 * server cleans for real on Publish; this is only for showing children's prefixes.
 */
export function cleanSegment(text: string): string {
  return text
    .normalize("NFKD")
    .replace(/[̀-ͯ]/g, "")
    .toLowerCase()
    .trim()
    .replace(/[^a-z0-9]+/g, "-")
    .replace(/^-+|-+$/g, "");
}

/** The segment a draft item uses in `langcode`: its typed one (cleaned), else its title's. */
export function effectiveSegment(
  item: StructureDraftItem,
  langcode: string,
  info: StructureItem | undefined,
): string {
  const typed = cleanSegment(item.segments[langcode] ?? "");
  return typed || info?.title_segment || String(item.page);
}

/**
 * page id → its read-only address prefix: "/" for a top-level page, else every
 * ancestor's effective segment, e.g. "/services/" for a child of Services.
 */
export function computePrefixes(
  tree: StructureDraftItem[],
  langcode: string,
  index: Map<number, StructureItem>,
): Map<number, string> {
  const out = new Map<number, string>();
  const walk = (level: StructureDraftItem[], prefix: string) => {
    for (const item of level) {
      out.set(item.page, prefix);
      walk(item.children, `${prefix}${effectiveSegment(item, langcode, index.get(item.page))}/`);
    }
  };
  walk(tree, "/");
  return out;
}

/** One row of the flattened tree: the item, where it sits, and its neighbours. */
export type FlatRow = {
  item: StructureDraftItem;
  path: number[];
  depth: number;
  /** Index within its sibling array, and that array's length. */
  index: number;
  siblings: number;
};

/** The tree depth first (parents before children) — the order the view lists rows in. */
export function flattenStructure(tree: StructureDraftItem[]): FlatRow[] {
  const out: FlatRow[] = [];
  const walk = (level: StructureDraftItem[], parent: number[]) => {
    level.forEach((item, index) => {
      const path = [...parent, index];
      out.push({ item, path, depth: parent.length, index, siblings: level.length });
      walk(item.children, path);
    });
  };
  walk(tree, []);
  return out;
}

/** Set (or, with an empty value, clear) page `page`'s typed segment for `langcode`. Other languages are kept. */
export function setSegment(
  tree: StructureDraftItem[],
  page: number,
  langcode: string,
  value: string,
): StructureDraftItem[] {
  return tree.map((item) => {
    if (item.page === page) {
      const segments = { ...item.segments };
      if (value.trim() === "") delete segments[langcode];
      else segments[langcode] = value;
      return { ...item, segments };
    }
    return item.children.length ? { ...item, children: setSegment(item.children, page, langcode, value) } : item;
  });
}

/** The index path of page `page`, or null when it isn't in the tree. */
export function pathOfPage(tree: StructureDraftItem[], page: number): number[] | null {
  for (let i = 0; i < tree.length; i++) {
    if (tree[i].page === page) return [i];
    const sub = pathOfPage(tree[i].children, page);
    if (sub) return [i, ...sub];
  }
  return null;
}

/**
 * Append a new page as the LAST child of page `parent` (0 = the top level) —
 * where "Add page here" puts it on the server. A missing parent appends at the
 * top level; a page already in the tree is left where it is.
 */
export function appendPage(tree: StructureDraftItem[], parent: number, page: number): StructureDraftItem[] {
  if (pathOfPage(tree, page)) return tree;
  const item: StructureDraftItem = { page, segments: {}, children: [] };
  const at = parent ? pathOfPage(tree, parent) : [];
  const where = at ?? [];
  return setLevelAt(tree, where, [...levelAt(tree, where), item]);
}

/** The tree with each item's segments in a canonical form (no empty values, sorted keys). */
function canonical(tree: StructureDraftItem[]): unknown {
  return tree.map((item) => [
    item.page,
    Object.keys(item.segments)
      .filter((k) => (item.segments[k] ?? "").trim() !== "")
      .sort()
      .map((k) => [k, item.segments[k]]),
    canonical(item.children),
  ]);
}

/**
 * Whether two structure drafts mean the same thing (same pages, order, nesting
 * and typed segments). An absent draft structure (an older draft) counts as
 * unchanged.
 */
export function sameStructure(
  base: { tree: StructureDraftItem[] } | null | undefined,
  draft: { tree: StructureDraftItem[] } | null | undefined,
): boolean {
  if (draft === undefined) return true;
  if (!base || !draft) return !base && !draft;
  return JSON.stringify(canonical(base.tree)) === JSON.stringify(canonical(draft.tree));
}

/** The menu-link url that points at a page (the reference token the menu editor stores). */
export const pageLinkUrl = (page: number) => `entity:node:${page}`;

/** Whether `links` (a menu tree) already holds a link to page `page`, at any depth. */
export function menuLinksTo(links: ChromeMenuLink[], page: number): boolean {
  const url = pageLinkUrl(page);
  return links.some((l) => l.url === url || menuLinksTo(l.children ?? [], page));
}

/**
 * One page placement the navigation agent stages (the `chrome_preview` card's
 * `structure.placements`): put `page` under `parent` (0 = the top level), right
 * after its sibling `after` — or last when `after` is absent or not a child of
 * `parent` — and, when `segment` is present, set its typed segment for the
 * langcode (already cleaned; "" = follows the title).
 */
export type StructurePlacement = { page: number; parent: number; after?: number; segment?: string };

/**
 * Apply one placement to the draft tree. The page moves with its whole
 * subtree. Refused (the tree comes back unchanged, the page in `skipped`): an
 * unknown page or parent, and a move under the page itself or one of its own
 * descendants.
 */
export function placePage(
  tree: StructureDraftItem[],
  placement: StructurePlacement,
  langcode: string,
): { tree: StructureDraftItem[]; skipped: number[] } {
  const { page, parent, after, segment } = placement;
  const refuse = { tree, skipped: [page] };
  const from = pathOfPage(tree, page);
  if (!from) return refuse;
  let toParent: number[] = [];
  if (parent) {
    const at = pathOfPage(tree, parent);
    if (!at) return refuse;
    // Under itself or its own subtree: a cycle.
    if (from.every((v, i) => at[i] === v)) return refuse;
    toParent = at;
  }
  const siblings = levelAt(tree, toParent);
  const afterIndex = after === undefined ? -1 : siblings.findIndex((s) => s.page === after);
  const gap = afterIndex >= 0 ? afterIndex + 1 : siblings.length;
  let next = moveLink(tree, from, toParent, gap);
  if (segment !== undefined) next = setSegment(next, page, langcode, segment);
  return { tree: next, skipped: [] };
}

/** Apply placements in order; a refused one is skipped and the rest still apply. */
export function placePages(
  tree: StructureDraftItem[],
  placements: StructurePlacement[],
  langcode: string,
): { tree: StructureDraftItem[]; skipped: number[] } {
  let current = tree;
  const skipped: number[] = [];
  for (const p of placements) {
    const r = placePage(current, p, langcode);
    current = r.tree;
    skipped.push(...r.skipped);
  }
  return { tree: current, skipped };
}
