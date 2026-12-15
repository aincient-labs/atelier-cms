/**
 * Swap-all (release B, D-07): the pure logic behind the Components studio's
 * "N pages use … Swap all…" line and its preview dialog. The server shapes
 * are documented on `SwapController`; everything here is plain data in, plain
 * data out, so it is unit-tested without a browser.
 */

/** Pages a single apply call may carry (the server rejects more). */
export const SWAP_BATCH = 50;

export type SwapUsage = {
  name: string;
  pair: string[];
  members: Record<string, { pages: number; to_switch: number }>;
  to_switch: number;
  kinds: Record<string, string | null>;
};

export type SwapMessage = { code: string; message: string };

export type SwapPage = {
  nid: number;
  title?: string;
  kind?: string;
  langcodes?: string[];
  vid?: number;
  /** Slot id → props lost, per language. */
  dropped?: Record<string, Record<string, string[]>>;
  blockers?: SwapMessage[];
  notes?: SwapMessage[];
  can_apply: boolean;
  error?: string;
};

export type SwapPreview = { name: string; total: number; offset: number; limit: number; pages: SwapPage[] };

export type SwapSkipped = { nid: number; reason: string; message: string };
export type SwapFailed = { nid: number; error: string };
export type SwapApplyResult = { done: { nid: number }[]; skipped: SwapSkipped[]; failed: SwapFailed[] };

export function emptyResult(): SwapApplyResult {
  return { done: [], skipped: [], failed: [] };
}

/** Fold one batch's answer into the running total. */
export function mergeResults(a: SwapApplyResult, b: SwapApplyResult): SwapApplyResult {
  return { done: [...a.done, ...b.done], skipped: [...a.skipped, ...b.skipped], failed: [...a.failed, ...b.failed] };
}

/** The pages the confirm button sends: only those the server said can be applied, and that carry a revision. */
export function applicablePages(pages: SwapPage[]): SwapPage[] {
  return pages.filter((p) => p.can_apply && !p.error && typeof p.vid === "number");
}

export function chunk<T>(items: T[], size = SWAP_BATCH): T[][] {
  const out: T[][] = [];
  for (let i = 0; i < items.length; i += size) out.push(items.slice(i, i + size));
  return out;
}

/** The apply body for one batch: each page with the revision its preview showed. */
export function applyBody(batch: SwapPage[]): { pages: Record<string, number> } {
  const pages: Record<string, number> = {};
  for (const p of batch) pages[String(p.nid)] = p.vid as number;
  return { pages };
}

export function plural(n: number, one: string, many: string): string {
  return `${n} ${n === 1 ? one : many}`;
}

function humanizeProp(prop: string): string {
  return prop.replace(/[_-]+/g, " ").trim();
}

function languageName(code: string): string {
  try {
    return new Intl.DisplayNames(["en"], { type: "language" }).of(code) ?? code;
  } catch {
    return code;
  }
}

/**
 * What a page loses, one sentence per language that loses something — "Loses:
 * quote, author", or "English loses: quote; Deutsch loses: author" when
 * several languages are touched. Empty when nothing is lost.
 */
export function lostSentences(page: SwapPage): string[] {
  const perLang: [string, string[]][] = [];
  for (const [lang, slots] of Object.entries(page.dropped ?? {})) {
    const props = [...new Set(Object.values(slots ?? {}).flat().map(humanizeProp))];
    if (props.length > 0) perLang.push([lang, props]);
  }
  if (perLang.length === 0) return [];
  if (perLang.length === 1 && (page.langcodes?.length ?? 1) <= 1) return [`Loses: ${perLang[0][1].join(", ")}`];
  return perLang.map(([lang, props]) => `${languageName(lang)} loses: ${props.join(", ")}`);
}

/** The line under the pair: "3 pages use Atelier’s testimonials and now offer the other one." null for none. */
export function usageSentence(usage: SwapUsage | null, whose: (id: string) => string, label: string): string | null {
  if (!usage || usage.to_switch <= 0) return null;
  const holders = Object.entries(usage.members).filter(([, m]) => m.to_switch > 0).map(([id]) => id);
  const n = plural(usage.to_switch, "page uses", "pages use");
  if (holders.length === 1) return `${n} ${whose(holders[0])} ${label.toLowerCase()} and now ${usage.to_switch === 1 ? "offers" : "offer"} the other one.`;
  return `${n} a ${label.toLowerCase()} that is not the one their page type offers now.`;
}

/** The headline for a finished run: "Swapped 3 pages. 1 skipped. 2 failed." */
export function resultSummary(r: SwapApplyResult): string {
  const parts = [`Swapped ${plural(r.done.length, "page", "pages")}.`];
  if (r.skipped.length > 0) parts.push(`${r.skipped.length} skipped.`);
  if (r.failed.length > 0) parts.push(`${r.failed.length} failed.`);
  return parts.join(" ");
}

/** One line per skipped or failed page, in the owner's words: "Home: Being edited by Anna." */
export function problemLines(r: SwapApplyResult, titles: Record<number, string>): string[] {
  const name = (nid: number) => titles[nid] ?? `Page ${nid}`;
  return [
    ...r.skipped.map((s) => `${name(s.nid)}: ${s.message}`),
    ...r.failed.map((f) => `${name(f.nid)}: could not be saved (${f.error}).`),
  ];
}

/** Pages worth another preview: changed since the preview, or failed. */
export function retryable(r: SwapApplyResult): number[] {
  return [...r.skipped.filter((s) => s.reason === "changed").map((s) => s.nid), ...r.failed.map((f) => f.nid)];
}

/** Title lookup for a result's lines. */
export function titleMap(pages: SwapPage[]): Record<number, string> {
  return Object.fromEntries(pages.filter((p) => p.title).map((p) => [p.nid, p.title as string]));
}
