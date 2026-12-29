import type { ChromeDraft, ChromeMenuLink } from "./globals-state";

/**
 * Unsaved changes of the site chrome, carried onto newer saved data: what is
 * different in `mine` from what it was made from (`base`) is changed in `saved`
 * too, link by link and page by page. Everything else is as saved, so that
 * nobody's published change is undone by a draft that never knew of it.
 */

/** What to tell the person: changed by both (mine is kept), gone with my change,
 *  or left where somebody else put it. `theirs`: what somebody else wrote in one
 *  of `both`, where that is something to read. */
export type Carried = { both: string[]; gone: string[]; stays: string[]; theirs?: Record<string, string> };
export const nothingCarried = (): Carried => ({ both: [], gone: [], stays: [] });

type Item = { children?: Item[]; [field: string]: unknown };
type Key = string | number | null | undefined;

const clone = <T,>(value: T): T => JSON.parse(JSON.stringify(value)) as T;
const canonical = (value: unknown): unknown =>
  Array.isArray(value)
    ? value.map(canonical)
    : value && typeof value === "object"
      ? Object.fromEntries(Object.entries(value).filter(([key, v]) => !(key === "children" && Array.isArray(v) && v.length === 0)).sort(([a], [b]) => (a < b ? -1 : 1)).map(([key, v]) => [key, canonical(v)]))
      : value;
export const sameChrome = (a: unknown, b: unknown): boolean => JSON.stringify(canonical(a)) === JSON.stringify(canonical(b));
const own = ({ children: _, ...rest }: Item): Item => rest;
const isMap = (value: unknown): value is Record<string, unknown> => !!value && typeof value === "object" && !Array.isArray(value);

/** Puts my changes of `item` into `target`, field by field, and says whether
 *  somebody else changed one of the same fields to something else. */
function change(target: Item, was: Item | undefined, item: Item): boolean {
  let both = false;
  for (const [field, value] of Object.entries(own(item))) {
    const before = was?.[field];
    if (was && sameChrome(value, before)) continue;
    // An address part for each language: each one is a field.
    if (isMap(value) && isMap(before) && isMap(target[field])) {
      const [into, old] = [target[field], before];
      for (const key of new Set([...Object.keys(value), ...Object.keys(old)])) {
        if (sameChrome(value[key], old[key])) continue;
        both ||= !sameChrome(into[key], old[key]) && !sameChrome(into[key], value[key]);
        if (key in value) into[key] = clone(value[key]);
        else delete into[key];
      }
      continue;
    }
    both ||= !!was && !sameChrome(target[field], before) && !sameChrome(target[field], value);
    target[field] = clone(value);
  }
  return both;
}

/** `idOf`: what a link or page is known by; undefined for one that is new. */
export function carryTree<T extends { children?: T[] }>(base: T[], mine: T[], saved: T[], idOf: (item: T) => Key, name: (item: T) => string, told: Carried): T[] {
  if (sameChrome(mine, base)) return clone(saved);
  if (sameChrome(saved, base)) return clone(mine);
  const id = idOf as unknown as (item: Item) => Key;
  const say = name as unknown as (item: Item) => string;
  const out = clone(saved) as Item[];

  const index = (tree: Item[], under: Key = null, all = new Map<Key, { item: Item; under: Key }>()) => {
    for (const item of tree) {
      if (id(item) !== undefined) all.set(id(item), { item, under });
      index(item.children ?? [], id(item), all);
    }
    return all;
  };
  const find = (key: Key, list: Item[] = out): { item: Item; list: Item[] } | null => {
    for (const item of list) {
      if (id(item) === key) return { item, list };
      const below = find(key, item.children ?? []);
      if (below) return below;
    }
    return null;
  };
  const holds = (item: Item, list: Item[]): boolean => item.children === list || (item.children ?? []).some((child) => holds(child, list));
  const before = index(base as Item[]);
  const now = index(mine as Item[]);
  const theirs = index(saved as Item[]);

  // Taken out by me. What somebody else put below it moves up.
  for (const [key, was] of before) {
    const at = now.has(key) ? null : find(key);
    if (!at) continue;
    if (!sameChrome(own(at.item), own(was.item))) told.both.push(say(at.item));
    at.list.splice(at.list.indexOf(at.item), 1, ...(at.item.children ?? []));
  }

  const walk = (level: Item[], into: Item[], under: Key): void => {
    const stayed = (keys: Key[]) => keys.filter((key) => before.get(key)?.under === under && now.get(key)?.under === under);
    const order = stayed([...before.keys()]);
    const sorted = !sameChrome(order, stayed(level.map(id)));
    if (sorted) {
      const left = order.filter((key) => theirs.get(key)?.under === under);
      const [was, my, their] = [order, stayed(level.map(id)), [...theirs.keys()]].map((keys) => keys.filter((key) => left.includes(key)));
      if (!sameChrome(their, was) && !sameChrome(their, my)) told.both.push("the order");
    }
    let previous: Item | null = null;
    const put = (item: Item) => into.splice(previous ? into.indexOf(previous) + 1 : 0, 0, item);
    for (const item of level) {
      const key = id(item);
      const was = before.get(key);
      const at = key === undefined ? null : find(key);
      let target: Item;
      if (!at && was) {
        // Taken out by somebody else; what is new below it stays, one level up.
        if (!sameChrome(own(item), own(was.item))) told.gone.push(say(was.item));
        walk(item.children ?? [], into, key);
        continue;
      }
      if (!at) {
        target = own(item);
        put(target);
      } else {
        target = at.item;
        const changed = change(target, was?.item, item);
        if (changed) told.both.push(say(target));
        const moved = !was || was.under !== under;
        const stuck = moved && holds(target, into);
        const their = theirs.get(key)?.under;
        if (stuck) told.stays.push(say(target));
        else if (was && moved && their !== was.under && their !== under) told.both.push(say(target));
        if ((moved && !stuck) || (sorted && at.list === into)) {
          at.list.splice(at.list.indexOf(target), 1);
          put(target);
        }
      }
      target.children ??= [];
      walk(item.children ?? [], target.children, key);
      if (into.includes(target)) previous = target;
    }
  };
  walk(mine as Item[], out, null);
  return out as T[];
}

/** Settings one by one. `label` names one for the person, or keeps quiet. */
function carryFields<T extends object>(base: T, mine: T, saved: T, told: Carried, label: (key: string) => string | null): T {
  const out = { ...saved } as Record<string, unknown>;
  const [was, my] = [base, mine] as Record<string, unknown>[];
  for (const key of new Set([...Object.keys(was), ...Object.keys(my)])) {
    if (sameChrome(my[key], was[key])) continue;
    const text = label(key);
    if (text && !sameChrome(out[key], was[key]) && !sameChrome(out[key], my[key])) told.both.push(text);
    if (key in my) out[key] = clone(my[key]);
    else delete out[key];
  }
  return out as T;
}

const SITE: Record<string, string> = { mail: "site email", front: "front page", page_403: "access denied page", page_404: "not found page" };
const words = (text: string) => text.replace(/_/g, " ");
/** The brand's settings are a copy here; Identity looks after them. */
const setting = (section: string) => (key: string) => (key.startsWith("logo_") ? null : `${section}: ${words(key)}`);
const quiet = () => null;

export function carryChrome(base: ChromeDraft, mine: ChromeDraft, saved: ChromeDraft, pageName: (page: number) => string): { draft: ChromeDraft; told: Carried } {
  const told = nothingCarried();
  const { guidelines: _g, site: _s, ...logos } = mine.identity;
  const top = (from: ChromeDraft) => Object.fromEntries(Object.keys(logos).map((key) => [key, from.identity[key as keyof typeof logos]]));
  if (mine.identity.site.mail !== saved.identity.site.mail) told.theirs = { [SITE.mail]: saved.identity.site.mail || "none" };
  const menu = (which: "main" | "footer") => carryTree(base.menus[which], mine.menus[which], saved.menus[which], (link) => link.id, (link) => link.title, told);
  return {
    draft: {
      chrome: {
        header: carryFields(base.chrome.header, mine.chrome.header, saved.chrome.header, told, setting("header")),
        footer: carryFields(base.chrome.footer, mine.chrome.footer, saved.chrome.footer, told, setting("footer")),
      },
      identity: {
        ...saved.identity,
        ...carryFields(top(base), top(mine), top(saved), told, quiet),
        guidelines: carryFields(base.identity.guidelines, mine.identity.guidelines, saved.identity.guidelines, told, quiet),
        site: carryFields(base.identity.site, mine.identity.site, saved.identity.site, told, (key) => SITE[key] ?? words(key)),
      },
      menus: { main: menu("main"), footer: menu("footer") },
      structure:
        saved.structure && mine.structure && base.structure
          ? { tree: carryTree(base.structure.tree, mine.structure.tree, saved.structure.tree, (item) => item.page, (item) => pageName(item.page), told) }
          : clone(saved.structure),
    },
    told: { ...told, both: [...new Set(told.both)], gone: [...new Set(told.gone)], stays: [...new Set(told.stays)] },
  };
}

/** Links added in the draft get the ids the site gave them: `sent` is what was
 *  published, `saved` what came of it, link for link. */
export function withIds(links: ChromeMenuLink[], sent: ChromeMenuLink[], saved: ChromeMenuLink[]): ChromeMenuLink[] {
  const ids = new Map<string, number[]>();
  const key = (link: ChromeMenuLink) => JSON.stringify([link.title, link.url]);
  const collect = (from: ChromeMenuLink[], to: ChromeMenuLink[]) =>
    from
      .filter((link) => link.title.trim() !== "")
      .forEach((link, i) => {
        const got = to[i];
        if (!got) return;
        if (link.id === undefined && got.id !== undefined) ids.set(key(link), [...(ids.get(key(link)) ?? []), got.id]);
        collect(link.children ?? [], got.children ?? []);
      });
  collect(sent, saved);
  const give = (level: ChromeMenuLink[]): ChromeMenuLink[] =>
    level.map((link) => {
      const found = link.id === undefined ? ids.get(key(link))?.shift() : undefined;
      return { ...link, ...(found === undefined ? {} : { id: found }), ...(link.children ? { children: give(link.children) } : {}) };
    });
  return give(links);
}

/** The same in words, or nothing. */
export function carriedText({ both, gone, stays, theirs = {} }: Carried): string {
  const list = (names: string[]) => names.map((name) => (name === "the order" ? name : `“${name}”${theirs[name] ? ` (theirs: ${theirs[name]})` : ""}`)).join(", ");
  return [
    both.length > 0 ? `Also changed by somebody else: ${list(both)}. Yours is shown.` : "",
    gone.length > 0 ? `Removed by somebody else, so your change to it is gone: ${list(gone)}.` : "",
    stays.length > 0 ? `Moved by somebody else too, so your move is gone: ${list(stays)}.` : "",
  ]
    .filter(Boolean)
    .join(" ");
}
