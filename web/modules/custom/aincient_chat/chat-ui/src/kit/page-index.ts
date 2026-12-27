import { request } from "../request";
import { useEffect, useState } from "react";
import { apiUrl } from "../console-config";

/**
 * The ONE page index every page picker reads (0563 m7): every page once, in
 * site-structure order (0556), drafts included, from GET /atelier/reference/pages.
 *
 * Fetched once per console session and filtered in the browser, so a page
 * picker opens with no round trip. An entry older than {@link FRESH_MS} is
 * refetched on the next use (a page added or renamed in another room shows up
 * within seconds); `invalidatePageIndex()` forces that after a publish that
 * changed the structure.
 */
export type PageIndexEntry = {
  page: number;
  token: string;
  title: string;
  address: string;
  published: boolean;
  /** Titles of the pages above this one, top first. */
  parents: string[];
};

const PAGES_URL = apiUrl("/reference/pages");
const FRESH_MS = 30_000;

let cache: PageIndexEntry[] | null = null;
let fetchedAt = 0;
let inflight: Promise<PageIndexEntry[] | null> | null = null;

/** The index, from the session cache while fresh. NULL = this person cannot read it. */
export function loadPageIndex(): Promise<PageIndexEntry[] | null> {
  if (cache && Date.now() - fetchedAt < FRESH_MS) return Promise.resolve(cache);
  if (inflight) return inflight;
  inflight = request<{ pages?: PageIndexEntry[] }>(PAGES_URL).then((said) => {
    if (said.kind === "ok" && Array.isArray(said.data?.pages)) {
      cache = said.data.pages;
      fetchedAt = Date.now();
    }
    inflight = null;
    // Not reached: the one from before, and asked again next time.
    return cache;
  });
  return inflight;
}

/** Refetch on next use: a publish moved, added or renamed pages. */
export function invalidatePageIndex(): void {
  fetchedAt = 0;
}

/** Forget the index entirely (tests). */
export function clearPageIndex(): void {
  cache = null;
  fetchedAt = 0;
  inflight = null;
}

/**
 * The index for a component: the cached list at once, refreshed in the
 * background. `undefined` while the first load runs; NULL when unavailable.
 */
export function usePageIndex(): PageIndexEntry[] | null | undefined {
  const [pages, setPages] = useState<PageIndexEntry[] | null | undefined>(cache ?? undefined);
  useEffect(() => {
    let live = true;
    void loadPageIndex().then((p) => live && setPages(p));
    return () => {
      live = false;
    };
  }, []);
  return pages;
}

const fold = (s: string): string => s.normalize("NFD").replace(/\p{Diacritic}/gu, "").toLowerCase();

/**
 * Pages matching every word of `query` in their title, address or parents
 * (accents and case ignored). A title that starts with the query comes first;
 * otherwise structure order is kept.
 */
export function filterPages(pages: PageIndexEntry[], query: string): PageIndexEntry[] {
  const q = fold(query.trim());
  if (q === "") return pages;
  const words = q.split(/\s+/);
  const hits = pages.filter((p) => {
    const hay = fold(`${p.title} ${p.address} ${p.parents.join(" ")}`);
    return words.every((w) => hay.includes(w));
  });
  const first = (p: PageIndexEntry) => (fold(p.title).startsWith(q) || fold(p.address).startsWith(q) ? 0 : 1);
  return hits.map((p, i) => [p, i] as const).sort((a, b) => first(a[0]) - first(b[0]) || a[1] - b[1]).map(([p]) => p);
}
