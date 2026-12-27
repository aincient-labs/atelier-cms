import { mergeText, withParagraphs, type Offered } from "./draft-text";

/**
 * Shared drafts, the pure half (docs/shared-drafts.md): what differs between two
 * copies of a document, and a person's newer typing carried onto one somebody
 * else changed meanwhile. No state, no network. What is special about a kind of
 * document (its operations, which texts are long) it gets as a {@link DocKind};
 * for pages that is `page-ops.ts`.
 *
 * Paths are those of the server's `WorkingCopyPatch`: an object recurses by
 * key; a list whose items all have a unique string `id` is KEYED (`@<id>` per
 * item, its order at `#`); any other list is one value.
 */

export type DraftOp = { op: string; [key: string]: unknown };
type Flat = Map<string, unknown>;
export type Obj = Record<string, unknown>;

export const isObject = (v: unknown): v is Obj => typeof v === "object" && v !== null && !Array.isArray(v);
const escape = (s: string): string => s.replace(/~/g, "~0").replace(/\//g, "~1");
const unescape = (s: string): string => s.replace(/~1/g, "/").replace(/~0/g, "~");
const keySegment = (key: string): string => {
  const s = escape(key);
  return s.startsWith("@") ? `~2${s.slice(1)}` : s.startsWith("#") ? `~3${s.slice(1)}` : s;
};
const segmentKey = (s: string): string =>
  unescape(s.startsWith("~2") ? `@${s.slice(2)}` : s.startsWith("~3") ? `#${s.slice(2)}` : s);

/** A value with its object keys sorted: key order carries no meaning in JSON.
 *  PHP has one empty array, so `{}` and `[]` are the same value too. */
function canonical(v: unknown): unknown {
  if (Array.isArray(v)) return v.map(canonical);
  if (!isObject(v)) return v;
  const keys = Object.keys(v).sort();
  return keys.length === 0 ? [] : Object.fromEntries(keys.map((k) => [k, canonical(v[k])]));
}
export const sameValue = (a: unknown, b: unknown): boolean => JSON.stringify(canonical(a)) === JSON.stringify(canonical(b));

function keyedIds(list: unknown[]): string[] | null {
  const ids = list.map((item) => (isObject(item) ? item.id : null));
  return list.length > 0 && ids.every((id) => typeof id === "string" && id !== "") && new Set(ids).size === ids.length
    ? (ids as string[])
    : null;
}

function unflatten<D>(flat: Flat): D {
  type Entry = [string[], unknown];
  const build = (entries: Entry[]): unknown => {
    if (entries.length === 1 && entries[0][0].length === 0) return entries[0][1];
    const groups = new Map<string, Entry[]>();
    for (const [[first, ...rest], value] of entries.filter(([segs]) => segs.length > 0)) {
      groups.set(first, [...(groups.get(first) ?? []), [rest, value]]);
    }
    const order = groups.get("#");
    if (!order) return Object.fromEntries([...groups].map(([seg, group]) => [segmentKey(seg), build(group)]));
    groups.delete("#");
    const list: unknown[] = [];
    for (const id of build(order) as string[]) {
      const group = groups.get(`@${escape(id)}`);
      if (group) list.push(build(group));
      groups.delete(`@${escape(id)}`);
    }
    // Items no order names go last rather than get lost.
    for (const group of groups.values()) list.push(build(group));
    return list;
  };
  return build([...flat].map(([path, value]): Entry => [path.split("/"), value])) as D;
}

/** Set (or remove) one path, keeping a value and a branch apart. */
function put(flat: Flat, path: string, exists: boolean, value: unknown): void {
  if (!exists) {
    flat.delete(path);
    return;
  }
  for (const other of [...flat.keys()]) {
    if (other.startsWith(`${path}/`) || path.startsWith(`${other}/`)) flat.delete(other);
  }
  flat.set(path, value);
}

/**
 * The order of a list I changed, on theirs: their order, without what I
 * removed, with what I added behind the item it followed. Only when they left
 * the order of the items we both kept alone does mine stand; where we both
 * moved them theirs stays, and mine is a clash. The server's rule
 * (`WorkingCopyMerge::mergeOrder`). `stays`: I removed it, but they changed it.
 */
function mergeOrder(old: string[], mine: string[], theirs: string[], stays: (id: string) => boolean): { order: string[]; clash: boolean } {
  const removed = old.filter((id) => !mine.includes(id) && !stays(id));
  const before = (list: string[], at: number, out: string[]): string | undefined => list.slice(0, at).reverse().find((id) => out.includes(id));
  const insert = (out: string[], id: string, list: string[]): void => {
    const after = before(list, list.indexOf(id), out);
    out.splice(after === undefined ? 0 : out.indexOf(after) + 1, 0, id);
  };
  if (sameValue(old, theirs)) {
    const out = [...mine];
    for (const id of old) if (!out.includes(id) && !removed.includes(id)) insert(out, id, old);
    return { order: out, clash: false };
  }
  const common = old.filter((id) => mine.includes(id) && theirs.includes(id));
  const [mineOrder, theirOrder] = [mine, theirs].map((list) => list.filter((id) => common.includes(id)));
  const mineMoved = !sameValue(mineOrder, common);
  let out: string[];
  let clash = false;
  if (mineMoved && sameValue(theirOrder, common)) {
    out = mineOrder;
    theirs.forEach((id, i) => {
      if (out.includes(id) || removed.includes(id)) return;
      if (theirs.slice(i + 1).some((next) => out.includes(next))) insert(out, id, theirs);
      else out.push(id);
    });
  } else {
    out = theirs.filter((id) => !removed.includes(id));
    clash = mineMoved && !sameValue(mineOrder, theirOrder);
  }
  for (const id of mine) if (!old.includes(id) && !out.includes(id)) insert(out, id, mine);
  return { order: out, clash };
}

/** Values the server trims (or a person is still typing a space after). */
export const onlySpacing = (a: unknown, b: unknown): boolean =>
  typeof a === "string" && typeof b === "string" && a !== b && a.trim() === b.trim();

/** An empty list has no items to tell that it is keyed: where another copy of
 *  the page has items in it, it is that list with nothing in its order. */
function alignEmptyLists(flats: Flat[]): void {
  for (const flat of flats) {
    for (const [path, value] of [...flat]) {
      if (!Array.isArray(value) || value.length > 0 || !flats.some((f) => f.has(`${path}/#`))) continue;
      flat.delete(path);
      flat.set(`${path}/#`, []);
    }
  }
}

function pathsBetween(a: Flat, b: Flat): string[] {
  return [...new Set([...a.keys(), ...b.keys()])].filter((p) => a.has(p) !== b.has(p) || !sameValue(a.get(p), b.get(p)));
}

const overlaps = (a: string, b: string): boolean => a === b || a.startsWith(`${b}/`) || b.startsWith(`${a}/`);

/** Somebody else's text (of a long one, a paragraph) where the person has
 *  another one, which is not shared until they chose (0652). `was`: the
 *  paragraph we both changed; without it the whole value is offered. */
export type Offer = { path: string; theirs: string; was?: string; /** Who wrote it, when the server said. */ by?: string };

const paragraphs = (offers: Offer[], path: string): Offered[] => offers.flatMap((o) => (o.path === path && o.was !== undefined ? [{ theirs: o.theirs, was: o.was }] : []));

/** A value two people may write: no id, component or order. */
const isText = (path: string): boolean => !STRUCTURE.has(path.split("/").pop() ?? "") && !/(^|\/)#$/.test(path);
const isWritten = (v: unknown): v is string => typeof v === "string" && v.trim() !== "";

/** The keyed items a path goes through: `sections/@a/props/x` → `sections/@a`. */
function itemPaths(path: string): string[] {
  const segs = path.split("/");
  return segs.flatMap((seg, i) => (seg.startsWith("@") ? [segs.slice(0, i + 1).join("/")] : []));
}

export type Rebased<D> = {
  schema: D;
  /** The text of my typing that has nowhere to go: somebody removed the
   *  section or row it was in. */
  lost: string[];
  /** Paths both of us changed: theirs is on the page, mine is not. */
  clashes: string[];
  /** The text of mine at the clashes, of a long text only its paragraphs that
   *  are not on the page. */
  clashed: Map<string, string[]>;
  /** With `mineStays`: texts we both changed that are on the page as I have
   *  them, and theirs. */
  offered: Offer[];
  /** Whether a change of mine was in a section or row somebody removed. */
  gone: boolean;
  /** Whether a section or row I removed is back, because they changed it. */
  kept: boolean;
};

const STRUCTURE = new Set(["op", "id", "component", "after", "order", "rows"]);

/** The words in a value, to show somebody what of theirs did not get in: no
 *  markup, image tokens, switches or numbers. */
function words(value: unknown): string[] {
  if (Array.isArray(value)) return value.flatMap(words);
  if (isObject(value)) return Object.entries(value).flatMap(([key, v]) => (STRUCTURE.has(key) ? [] : words(v)));
  if (typeof value !== "string" || /^media:\d+$/.test(value)) return [];
  const text = value.replace(/<[^>]+>/g, " ").replace(/\s+/g, " ").trim();
  return text === "" ? [] : [text];
}

/** The words at a path, none when the path is no content (an id, an order). */
export function textAt(path: string, value: unknown): string[] {
  const last = path.split("/").pop() ?? "";
  return last === "#" || STRUCTURE.has(last) ? [] : words(value);
}

/** The words typed in these operations. */
export function typedText(ops: DraftOp[]): string[] {
  return [...new Set(ops.flatMap(words))];
}

/** What is special about one kind of document. */
export type DocKind<D extends object> = {
  /** The format of the documents this editor reads and the changes it sends
   *  (docs/document-formats.md). Fixed here, not taken from the server: a tab
   *  from before an update must not send its old changes as new ones. */
  format: string;
  /** What people call it: "page". */
  noun: string;
  /** The operations that turn `before` into `after`: empty when nothing the
   *  server would store changed. */
  opsBetween: (before: D, after: D) => DraftOp[];
  /** `document` with operations of `opsBetween` done to it. */
  applyOps: (document: D, ops: DraftOp[]) => D;
  /** Whether a path holds a long text, which merges by paragraph (0651): the
   *  rule of the kind's `isLongText()` on the server. */
  isLongText: (path: string) => boolean;
  /** Whether two values differ only in what the server tidies up, spaces aside. */
  tidied?: (path: string, a: unknown, b: unknown) => boolean;
  /** Where the values are that were written for the one at `path` (a section's
   *  component), as the start of their paths. */
  governs?: (path: string) => string | null;
  /** Whether an object at `path` may be empty for now without that being a value. */
  isBag?: (path: string) => boolean;
  /** Keys at the top that are the same missing as empty. */
  optional?: readonly string[];
};

export type DocOps<D extends object> = Pick<DocKind<D>, "format" | "noun" | "opsBetween" | "applyOps"> & {
  same: (a: D, b: D) => boolean;
  sameButTidied: (a: D, b: D) => boolean;
  changedPaths: (before: D, after: D) => string[];
  textOf: (document: D, paths: string[]) => string[];
  /** Every value of the document by its path. */
  values: (document: D) => ReadonlyMap<string, unknown>;
  withOffers: (base: D, local: D, offers: Offer[], all?: Offer[]) => { page: D; mine: string[]; open: Offer[] };
  rebase: (sent: D, mine: D, theirs: D, how?: { known?: D; own?: string[]; before?: D; mineStays?: boolean; open?: Offer[] }) => Rebased<D>;
};

/** Comparing and carrying over documents of one kind. */
export function documentOps<D extends object>(kind: DocKind<D>): DocOps<D> {
  function flatten(document: D): Flat {
    const out: Flat = new Map();
    const walk = (value: unknown, prefix: string): void => {
      const join = (seg: string): string => (prefix === "" ? seg : `${prefix}/${seg}`);
      const ids = Array.isArray(value) ? keyedIds(value) : null;
      if (ids) {
        out.set(join("#"), ids);
        (value as unknown[]).forEach((item, i) => walk(item, join(`@${escape(ids[i])}`)));
        return;
      }
      if (!isObject(value) || Object.keys(value).length === 0) {
        out.set(prefix, value);
        return;
      }
      for (const [key, child] of Object.entries(value)) {
        if (child === undefined) continue;
        if (prefix === "" && kind.optional?.includes(key) && sameValue(child ?? [], [])) continue;
        walk(child, join(keySegment(key)));
      }
    };
    walk(document, "");
    return out;
  }

  /** Whether two values at a path differ only in what the server tidies up while
   *  a person is still typing. */
  const onlyTidied = (path: string, a: unknown, b: unknown): boolean => onlySpacing(a, b) || (!sameValue(a, b) && kind.tidied?.(path, a, b) === true);

  const isLongText = kind.isLongText;

  /** Whether two copies say the same, however they are written down. */
  const same = (a: D, b: D): boolean => changedPaths(a, b).length === 0;

  /** Whether two copies are the same but for what the server tidies up. */
  function sameButTidied(a: D, b: D): boolean {
    const [x, y] = [flatten(a), flatten(b)];
    return changedPaths(a, b).every((p) => onlyTidied(p, x.get(p), y.get(p)));
  }

  /** The paths whose value differs between two copies. */
  function changedPaths(before: D, after: D): string[] {
    return pathsBetween(flatten(before), flatten(after));
  }

  /** The words at these paths of a document. */
  function textOf(page: D, paths: string[]): string[] {
    const flat = flatten(page);
    return [...new Set(paths.flatMap((p) => (flat.has(p) ? textAt(p, flat.get(p)) : [])))];
  }

  /** An object without any values yet: filling one of them changes no other. */
  const noValues = (path: string, ...flats: Flat[]): boolean => kind.isBag?.(path) === true && flats.every((f) => !f.has(path) || sameValue(f.get(path), []));

  /** The document without the texts the person has yet to choose about: theirs is
   *  there, as in `base`. `mine`: what the person has instead; `open`: the offers
   *  that still stand. `all`: with those that are not asked about. */
  function withOffers(base: D, local: D, offers: Offer[], all = offers): { page: D; mine: string[]; open: Offer[] } {
    if (offers.length === 0) return { page: local, mine: [], open: [] };
    const [was, now] = [flatten(base), flatten(local)];
    const mine: string[] = [];
    const open: Offer[] = [];
    for (const path of new Set(offers.map((o) => o.path))) {
      const [theirs, my] = [was.get(path), now.get(path)];
      const here = offers.filter((o) => o.path === path);
      // The section went, or somebody replaced theirs since.
      if (typeof theirs !== "string" || !now.has(path) || sameValue(theirs, my)) continue;
      if (here.some((o) => o.was === undefined && o.theirs === theirs)) {
        open.push({ path, theirs });
        mine.push(...textAt(path, my));
        now.set(path, theirs);
      } else if (typeof my === "string" && isLongText(path)) {
        for (const offer of here) {
          const { text, instead } = withParagraphs(theirs, now.get(path) as string, paragraphs([offer], path), paragraphs(all, path));
          if (instead.length === 0) continue;
          open.push(offer);
          mine.push(...instead.flatMap(words));
          now.set(path, text);
        }
      }
    }
    return open.length === 0 ? { page: local, mine, open } : { page: unflatten<D>(now), mine, open };
  }

  /**
   * What the editor shows after fetching the page again: `theirs`, with what I
   * typed since `sent` on top. Where somebody else changed the same value theirs
   * stays: the next batch goes out on their version, so the server would take
   * mine over it without a word.
   *
   * `known` is the page as the server last had it (default `sent`); a value that
   * differs from it is somebody else's change, except at the paths in `own`,
   * which the server stored for me, perhaps tidied up; `before`: the page
   * they were typed on. In a long text only the paragraphs that were typed are mine:
   * the server puts somebody else's into the same version. `mineStays`: a text we
   * both wrote stays as I have it, and theirs is offered; `open`: what was offered
   * already.
   */
  function rebase(sent: D, mine: D, theirs: D, { known = sent, own = [], before, mineStays = false, open = [] }: { known?: D; own?: string[]; before?: D; mineStays?: boolean; open?: Offer[] } = {}): Rebased<D> {
    const was = flatten(sent);
    const now = flatten(mine);
    const out = flatten(theirs);
    const base = flatten(known);
    const start = before && flatten(before);
    alignEmptyLists([was, now, out, base]);
    const their = new Map(out);
    const lost: string[] = [];
    const clashes: string[] = [];
    const clashed = new Map<string, string[]>();
    const offered: Offer[] = [];
    let gone = false;
    const there = new Set([...out.keys()].flatMap(itemPaths));
    const had = new Set([...was.keys()].flatMap(itemPaths));
    const have = new Set([...now.keys()].flatMap(itemPaths));
    const empty = (v: unknown): boolean => v === undefined || v === null || v === "";
    const alike = (path: string, a: unknown, b: unknown): boolean => sameValue(a, b) || onlyTidied(path, a, b) || (empty(a) && empty(b));
    const isOrder = (path: string): boolean => path === "#" || path.endsWith("/#");
    const changed = pathsBetween(base, their).filter((p) => !alike(p, base.get(p), their.get(p)) && !own.some((o) => overlaps(o, p)) && !noValues(p, base, their));
    // Somebody put another component there, say: what I typed was for the old one.
    const replaced = changed.flatMap((p) => (their.has(p) && base.has(p) && now.get(p) !== their.get(p) ? [kind.governs?.(p) ?? ""] : [])).filter((p) => p !== "");
    // Of what I removed, they changed something inside: it stays.
    const back = new Set([...had].filter((item) => !have.has(item) && there.has(item) && changed.some((p) => p.startsWith(`${item}/`))));

    const clash = (path: string): boolean => {
      if (their.has(path) === now.has(path) && alike(path, their.get(path), now.get(path))) return false;
      if (replaced.some((p) => path.startsWith(p)) || (!isOrder(path) && changed.some((p) => overlaps(p, path)))) return true;
      // They took away the whole list this is in.
      const lists = isOrder(path) ? [path] : itemPaths(path).map((item) => `${item.slice(0, item.lastIndexOf("/"))}/#`);
      return lists.some((list) => changed.includes(list) && !their.has(list));
    };

    for (const path of new Set([...was.keys(), ...now.keys()])) {
      if (was.has(path) === now.has(path) && sameValue(was.get(path), now.get(path))) {
        // Keep the field as typed: the server only tidied it.
        if (out.has(path) && now.has(path) && onlyTidied(path, now.get(path), out.get(path))) out.set(path, now.get(path));
        continue;
      }
      const items = itemPaths(path);
      if (items.some((item) => back.has(item))) continue;
      // My change is inside an item that was there when I started and is not now.
      if (items.some((item) => had.has(item) && !there.has(item))) {
        // Not when I removed it too.
        if (items.every((item) => !had.has(item) || have.has(item))) gone = true;
        if (now.has(path)) lost.push(...textAt(path, now.get(path)));
        continue;
      }
      const stored = start !== undefined && isLongText(path) && own.some((o) => overlaps(o, path)) && [was, now, their].every((side) => typeof side.get(path) === "string") && (isWritten(was.get(path)) || !alike(path, was.get(path), their.get(path)));
      if (stored || clash(path)) {
        const [old, my, new_] = [was.get(path), now.get(path), their.get(path)];
        const fits = !replaced.some((p) => path.startsWith(p));
        const long = isLongText(path) && fits && typeof old === "string" && typeof my === "string" && typeof new_ === "string";
        // A text we both started is one choice, also when they went on in it.
        const whole = long && mineStays && open.some((o) => o.path === path && o.was === undefined);
        const text = long && !whole ? mergeText(old, my, new_, { mineStays, open: paragraphs(open, path), ...(stored ? { before: String(start.get(path) ?? "") } : {}) }) : null;
        if (text) offered.push(...text.offered.map((o) => ({ path, ...o })));
        else if (mineStays && fits && isText(path) && isWritten(my) && isWritten(new_)) {
          out.set(path, my);
          offered.push({ path, theirs: new_ });
          continue;
        }
        if (whole && isWritten(my)) {
          // They emptied theirs: nothing is left to choose about.
          out.set(path, my);
          continue;
        }
        if (text) out.set(path, text.text);
        if (!text || text.clashes.length > 0) {
          clashes.push(path);
          clashed.set(path, text ? text.clashes.flatMap(words) : now.has(path) ? textAt(path, now.get(path)) : []);
        }
        continue;
      }
      if (isOrder(path) && out.has(path) && now.has(path)) {
        const prefix = path.slice(0, -1);
        const stays = (id: string): boolean => back.has(`${prefix}@${escape(id)}`);
        const merged = mergeOrder((was.get(path) as string[] | undefined) ?? [], now.get(path) as string[], out.get(path) as string[], stays);
        out.set(path, merged.order);
        if (merged.clash) {
          clashes.push(path);
          clashed.set(path, []);
        }
      } else {
        put(out, path, now.has(path), now.get(path));
      }
    }
    // An item I removed must not come back as leftovers.
    const removed = [...had].filter((item) => !have.has(item) && !itemPaths(item).some((i) => back.has(i)) && !replaced.some((p) => item.startsWith(p)));
    for (const path of [...out.keys()]) if (removed.some((item) => path.startsWith(`${item}/`))) out.delete(path);
    return { schema: unflatten<D>(out), lost, clashes, clashed, offered, gone, kept: back.size > 0 };
  }

  const { format, noun, opsBetween, applyOps } = kind;
  return { format, noun, opsBetween, applyOps, same, sameButTidied, changedPaths, textOf, values: flatten, withOffers, rebase };
}
