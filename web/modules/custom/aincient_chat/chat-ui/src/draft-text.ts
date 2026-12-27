/**
 * Three-way merge of one long text, paragraph by paragraph (0651): the same
 * rule as `WorkingCopyText` (PHP), both held to `merge-examples.json`. A
 * paragraph ends at an empty line. Different paragraphs go together; new ones
 * at the same place both stay, theirs first. Where both sides changed one
 * paragraph, or one changed what the other removed, theirs stays and mine is a
 * clash.
 */

/** A paragraph and the empty lines before it. */
type Paragraph = readonly [text: string, before: string];

/** Compared paragraph by paragraph up to this many pairs; past it the text is
 *  one value again. */
const PAIRS = 1_000_000;
/** Which paragraph became which is looked at up to this many pairs of changed
 *  ones; past it they go together in the order they stand in. */
const LIKENESS_PAIRS = 2_500;

/** Somebody else's paragraph and the one it was before we both changed it. */
export type Offered = { theirs: string; was: string };

/** The merged text and my paragraphs that are not in it ("" for one I removed);
 *  null when the text cannot be taken apart. `mineStays`: a paragraph we both
 *  changed is there as I have it, and `offered` has theirs (0652); `open`: those
 *  offered already. `before`:
 *  `old` was made from this text by me, and `theirs` is what the server made of
 *  it: what differs in the paragraphs I wrote is only tidied up. */
export function mergeText(old: string, mine: string, theirs: string, { mineStays = false, before, open = [] }: { mineStays?: boolean; before?: string; open?: Offered[] } = {}): { text: string; clashes: string[]; offered: Offered[] } | null {
  const [o] = split(old);
  const [m, end] = split(mine);
  const [t] = split(theirs);
  if (o.length === 0) return null;
  const was = originals(open);
  const a = changes(o, m, was);
  const b = changes(o, t);
  if (!a || !b) return null;
  const out: Paragraph[] = [];
  const clashes: string[] = [];
  const offered: Offered[] = [];
  const others = before === undefined ? null : new Set(split(before)[0].map(([text]) => text));
  for (let i = 0; i <= o.length; i++) {
    const added = b.added.get(i) ?? [];
    out.push(...added, ...(a.added.get(i) ?? []).filter(([text]) => !added.some((p) => p[0] === text)));
    if (i === o.length) break;
    const [old, my, their] = [o[i], a.old[i], b.old[i]];
    const mineSame = my?.[0] === old[0];
    let pick = their;
    if (their?.[0] === old[0]) {
      if (!(mineSame && my![1] === old[1])) pick = my;
    } else if (!mineSame && others && !others.has(old[0])) {
      pick = my;
    } else if (!mineSame && my?.[0] !== their?.[0]) {
      if (mineStays && my && their) {
        pick = my;
        offered.push({ theirs: their[0], was: was.get(old[0]) ?? old[0] });
      } else clashes.push(my?.[0] ?? "");
    }
    if (pick) out.push(pick);
  }
  return { text: out.map(([text, before], i) => (i === 0 ? "" : before || "\n\n") + text).join("") + end, clashes, offered };
}

/** The paragraphs of a text, and its blank end. */
function split(text: string): [Paragraph[], string] {
  const body = text.replace(/[ \t\r\n]+$/, "");
  const parts = body === "" ? [] : body.split(/(\r?\n(?:[ \t]*\r?\n)+)/);
  const out: Paragraph[] = [];
  for (let i = 0; i < parts.length; i += 2) out.push([parts[i], i === 0 ? "" : parts[i - 1]]);
  return [out, text.slice(body.length)];
}

const originals = (open: Offered[]): Map<string, string> => new Map(open.map(({ theirs, was }) => [theirs, was]));

const wordsOf = (text: string): string[] => text.split(/[ \t\r\n]+/).filter((w) => w !== "");
const lengthOf = (text: string): number => [...text].length;

/** How much of a paragraph is in another: what they start and end with alike,
 *  and the words they share, counted in characters. */
function likeness(a: string, b: string): number {
  const [x, y] = [[...a], [...b]];
  const most = Math.min(x.length, y.length);
  let head = 0;
  while (head < most && x[head] === y[head]) head++;
  let tail = 0;
  while (tail < most - head && x[x.length - 1 - tail] === y[y.length - 1 - tail]) tail++;
  const left = new Map<string, number>();
  for (const w of wordsOf(b)) left.set(w, (left.get(w) ?? 0) + 1);
  let shared = 0;
  for (const w of wordsOf(a)) {
    const n = left.get(w) ?? 0;
    if (n === 0) continue;
    left.set(w, n - 1);
    shared += lengthOf(w);
  }
  return head + tail + shared;
}

/** Which of the more (`many`) paragraphs each of the fewer (`few`) belongs to,
 *  in order, so that most is alike; the first ones where nothing decides. */
function partners(few: number, many: number, like: (f: number, m: number) => number): number[] {
  if (few === many || few * many > LIKENESS_PAIRS) return Array.from({ length: few }, (_, k) => k);
  // The most that the rest can have alike, from each pair on; -1: no room.
  const best = Array.from({ length: few + 1 }, (_, f) => new Array<number>(many + 1).fill(f === few ? 0 : -1));
  const taking = Array.from({ length: few }, () => new Array<number>(many).fill(-1));
  for (let f = few - 1; f >= 0; f--) {
    for (let m = many - 1; m >= 0; m--) {
      if (best[f + 1][m + 1] >= 0) taking[f][m] = like(f, m) + best[f + 1][m + 1];
      best[f][m] = Math.max(taking[f][m], best[f][m + 1]);
    }
  }
  const out: number[] = [];
  for (let m = 0; out.length < few; m++) {
    const f = out.length;
    if (taking[f][m] >= 0 && taking[f][m] === best[f][m]) out.push(m);
  }
  return out;
}

/** What became of each old paragraph (null: removed), and the new ones by the
 *  old paragraph they stand before. `was`: what an old paragraph was before
 *  somebody else changed it; one of mine may be made from that. */
function changes(o: Paragraph[], n: Paragraph[], was: ReadonlyMap<string, string> = new Map()): { old: (Paragraph | null)[]; added: Map<number, Paragraph[]> } | null {
  const same = (i: number, j: number): boolean => o[i][0] === n[j][0];
  let [from, endO, endN] = [0, o.length, n.length];
  while (from < endO && from < endN && same(from, from)) from++;
  while (endO > from && endN > from && same(endO - 1, endN - 1)) [endO, endN] = [endO - 1, endN - 1];
  if ((endO - from) * (endN - from) > PAIRS) return null;
  // How many paragraphs two ends have in common, from each pair on.
  const common = Array.from({ length: endO - from + 1 }, () => new Array<number>(endN - from + 1).fill(0));
  const left = (i: number, j: number): number => common[i - from][j - from];
  for (let i = endO - 1; i >= from; i--) {
    for (let j = endN - 1; j >= from; j--) common[i - from][j - from] = same(i, j) ? left(i + 1, j + 1) + 1 : Math.max(left(i + 1, j), left(i, j + 1));
  }
  const old: (Paragraph | null)[] = n.slice(0, from);
  const added = new Map<number, Paragraph[]>();
  let [i, j] = [from, from];
  const meet = (): boolean => i < endO && j < endN && same(i, j);
  while (i < endO || j < endN) {
    if (meet()) {
      old.push(n[j]);
      [i, j] = [i + 1, j + 1];
      continue;
    }
    // Up to the next paragraph both have: as many as there are on both sides
    // were changed, the rest was removed or is new.
    const [i0, j0] = [i, j];
    while ((i < endO || j < endN) && !meet()) {
      if (j >= endN || (i < endO && left(i + 1, j) >= left(i, j + 1))) i++;
      else j++;
    }
    const like = (x: number, y: number): number => {
      const [a, b] = [o[i0 + x][0], n[j0 + y][0]];
      return Math.max(likeness(a, b), was.has(a) ? likeness(was.get(a)!, b) : 0);
    };
    if (i - i0 > j - j0) {
      const kept = partners(j - j0, i - i0, (f, m) => like(m, f));
      for (let k = 0; k < i - i0; k++) old.push(kept.includes(k) ? n[j0 + kept.indexOf(k)] : null);
      continue;
    }
    let next = j0;
    partners(i - i0, j - j0, like).forEach((m, k) => {
      if (j0 + m > next) added.set(i0 + k, n.slice(next, j0 + m));
      old.push(n[j0 + m]);
      next = j0 + m + 1;
    });
    if (j > next) added.set(i, n.slice(next, j));
  }
  return { old: [...old, ...n.slice(endN)], added };
}

/**
 * Where a caret in `old` belongs in `next`, the same text with somebody else's
 * changes in it; `same`: whether the paragraph around it is still as it was.
 */
export function caretIn(old: string, next: string, caret: number): { at: number; same: boolean } {
  const [o] = split(old);
  const [n] = split(next);
  const starts = (list: Paragraph[]): number[] => {
    let at = 0;
    return list.map(([text, before]) => (at += before.length + text.length) - text.length);
  };
  const [from, to] = [starts(o), starts(n)];
  // The paragraph it is in, or right behind.
  const i = from.filter((start) => start <= caret).length - 1;
  const now = changes(o, n);
  const became = i < 0 ? null : now?.old[i];
  const end = i < 0 ? 0 : from[i] + o[i][0].length;
  if (now && became && caret > end) {
    // On an empty line, about to write a paragraph: it stays right before the
    // next one, behind what somebody added there.
    const below = (old.slice(end, caret).match(/\n/g) ?? []).length > 1;
    const after = to[n.indexOf(became)] + became[0].length;
    if (below) {
      const below_ = now.old.findIndex((p, k) => k > i && p !== null);
      const then = from[i + 1] ?? old.length;
      const there = below_ < 0 ? next.length : to[n.indexOf(now.old[below_]!)];
      return { at: Math.max(after, there - (then - caret)), same: true };
    }
    if (now.added.has(i + 1)) return { at: after, same: became[0] === o[i][0] };
  }
  if (became && became[0] === o[i][0]) {
    // Two may read the same: it is the one with this place in the list.
    const at = to[n.indexOf(became)] + (caret - from[i]);
    return { at: Math.min(at, next.length), same: true };
  }
  let head = 0;
  while (head < caret && head < next.length && old[head] === next[head]) head++;
  if (head === caret) return { at: caret, same: old === next };
  let tail = 0;
  while (tail < old.length - caret && tail < next.length - head && old[old.length - 1 - tail] === next[next.length - 1 - tail]) tail++;
  return { at: tail === old.length - caret ? next.length - tail : Math.min(caret, next.length), same: false };
}

/** `text` with these paragraphs of `base` back in it as they were, and what
 *  stood there instead ("" where one was removed). `open`: all that are
 *  offered, to tell which paragraph is which. */
export function withParagraphs(base: string, text: string, offers: Offered[], open = offers): { text: string; instead: string[] } {
  const back = originals(offers);
  const [o] = split(base);
  const [n, end] = split(text);
  const became = changes(o, n, originals(open));
  if (!became) return back.size > 0 ? { text: base, instead: [text] } : { text, instead: [] };
  const out: Paragraph[] = [];
  const instead: string[] = [];
  for (let i = 0; i <= o.length; i++) {
    out.push(...(became.added.get(i) ?? []));
    if (i === o.length) break;
    const now = became.old[i];
    if (back.has(o[i][0]) && now?.[0] !== o[i][0]) {
      instead.push(now?.[0] ?? "");
      out.push(o[i]);
    } else if (now) out.push(now);
  }
  return instead.length === 0 ? { text, instead } : { text: out.map(([t, before], i) => (i === 0 ? "" : before || "\n\n") + t).join("") + end, instead };
}
