import type { ChromeDraft, ChromeMenuLink } from "@console/sdk";

/**
 * The Navigation agent's proposed menu and special-page changes (DECISIONS
 * 0563 m6), applied to the room's draft. Pure: the card calls it with the
 * current draft and stores the result; the room's Publish makes it live.
 *
 * Links already in a menu are named by their text (the agent sees the menus
 * that way), matched without regard to case or surrounding space. A name that
 * matches no link, or two, fails that row and leaves the rest to apply.
 */

export type NavigationChange = {
  action: "add_link" | "rename_link" | "remove_link" | "set_special";
  menu?: "main" | "footer";
  title?: string;
  link?: string;
  url?: string;
  under?: string;
  after?: string;
  role?: "front" | "page_404" | "page_403";
  page?: number | null;
  page_title?: string;
  page_address?: string;
  page_status?: "published" | "draft";
  notice?: string;
  error?: string;
};

export type RowResult = { ok: boolean; message?: string };

export const MENU_LABEL: Record<"main" | "footer", string> = { main: "header menu", footer: "footer menu" };
export const ROLE_LABEL: Record<"front" | "page_404" | "page_403", string> = {
  front: "Front page",
  page_404: "Not-found page",
  page_403: "Access-denied page",
};

const norm = (s: string) => s.trim().replace(/\s+/g, " ").toLowerCase();

type Found = { list: ChromeMenuLink[]; index: number };

/** Every link called `text`, at any depth. */
function findAll(links: ChromeMenuLink[], text: string, out: Found[] = []): Found[] {
  links.forEach((link, index) => {
    if (norm(link.title) === norm(text)) out.push({ list: links, index });
    if (link.children?.length) findAll(link.children, text, out);
  });
  return out;
}

/**
 * The names a link may go by while this batch applies: a rename in the same
 * card means the agent may call it by its old or its new text (0563 m6).
 */
let aliases: [string, string][] = [];

/** The names `text` may stand for in this batch: itself, then its rename. */
function namesFor(text: string): string[] {
  const out = [text];
  for (const [from, to] of aliases) {
    if (norm(text) === norm(to)) out.push(from);
    else if (norm(text) === norm(from)) out.push(to);
  }
  return out;
}

/** Index of the sibling called `text` (or its rename) in one list, or -1. */
function siblingIndex(list: ChromeMenuLink[], text: string): number {
  for (const name of namesFor(text)) {
    const i = list.findIndex((l) => norm(l.title) === norm(name));
    if (i >= 0) return i;
  }
  return -1;
}

function findOne(links: ChromeMenuLink[], text: string, where: string): Found {
  let hits: Found[] = [];
  for (const name of namesFor(text)) {
    hits = findAll(links, name);
    if (hits.length) break;
  }
  if (hits.length === 0) throw new Error(`No link called “${text}” in the ${where}.`);
  if (hits.length > 1) throw new Error(`${hits.length} links are called “${text}” in the ${where}; edit it in the menu editor.`);
  return hits[0];
}

function applyOne(draft: ChromeDraft, c: NavigationChange): void {
  if (c.action === "set_special") {
    if (!c.role) throw new Error("No special page named.");
    draft.identity.site = { ...draft.identity.site, [c.role]: c.page ? `entity:node:${c.page}` : "" };
    return;
  }
  const menu = c.menu ?? "main";
  const where = MENU_LABEL[menu];
  const links = draft.menus[menu];
  if (c.action === "rename_link") {
    const hit = findOne(links, c.link ?? "", where);
    hit.list[hit.index] = { ...hit.list[hit.index], title: c.title ?? "" };
    return;
  }
  if (c.action === "remove_link") {
    const hit = findOne(links, c.link ?? "", where);
    if (hit.list[hit.index].children?.length) {
      throw new Error(`“${c.link}” has links under it; move or remove those in the menu editor first.`);
    }
    hit.list.splice(hit.index, 1);
    return;
  }
  // add_link
  let target = links;
  if (c.under) {
    const parent = findOne(links, c.under, where);
    const node = parent.list[parent.index];
    node.children = node.children ? [...node.children] : [];
    parent.list[parent.index] = node;
    target = node.children;
  }
  const link: ChromeMenuLink = { title: c.title ?? "", url: c.url ?? "", enabled: true };
  const after = c.after ? siblingIndex(target, c.after) : -1;
  if (c.after && after < 0) throw new Error(`No link called “${c.after}” to place it after.`);
  if (after >= 0) target.splice(after + 1, 0, link);
  else target.push(link);
}

/**
 * Apply every applicable change, in order, to a copy of `draft`. A failed row
 * changes nothing and does not stop the rest.
 */
export function applyNavigationChanges(draft: ChromeDraft, changes: NavigationChange[]): { draft: ChromeDraft; results: RowResult[] } {
  const next: ChromeDraft = JSON.parse(JSON.stringify(draft));
  const results: RowResult[] = [];
  aliases = changes
    .filter((c) => c.action === "rename_link" && !c.error && c.link && c.title)
    .map((c) => [c.link as string, c.title as string]);
  for (const change of changes) {
    if (change.error) {
      results.push({ ok: false, message: change.error });
      continue;
    }
    // Each row works on a scratch copy, so a row that fails halfway leaves no trace.
    const scratch: ChromeDraft = JSON.parse(JSON.stringify(next));
    try {
      applyOne(scratch, change);
      next.menus = scratch.menus;
      next.identity = scratch.identity;
      results.push({ ok: true });
    } catch (e) {
      results.push({ ok: false, message: e instanceof Error ? e.message : String(e) });
    }
  }
  return { draft: next, results };
}
