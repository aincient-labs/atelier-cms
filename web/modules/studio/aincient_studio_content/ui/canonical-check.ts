/**
 * What the Canonical URL field should warn about (atelier-cms #41).
 *
 * The field only sets `<link rel="canonical">`: it tells search engines which
 * address holds the original. It never changes this page's own address (that
 * comes from the title). Typing `/section/page` there therefore does not move
 * the page; it sends search engines to `/section/page`, which usually does not
 * exist. The field explains this, and warns when the value points at another
 * address on this site — firmly when nothing lives there.
 */

/** The same-site path a canonical value points at, or null when the value is
 *  blank, another site, or this page's own address (nothing to warn about). */
export function canonicalTarget(value: string, pageUrl: string | null, origin: string): string | null {
  const raw = value.trim();
  if (!raw) return null;
  let target: URL;
  try {
    target = new URL(raw, origin + "/");
  } catch {
    return null;
  }
  if (target.origin !== origin) return null;
  const path = normalize(target.pathname);
  if (pageUrl) {
    let own: string;
    try {
      own = normalize(new URL(pageUrl, origin + "/").pathname);
    } catch {
      own = "";
    }
    if (path === own) return null;
  }
  return path;
}

/** Trailing slashes don't make a different page ("/" itself stays "/"). */
function normalize(path: string): string {
  return path.length > 1 ? path.replace(/\/+$/, "") : path;
}

export type CanonicalStatus = "missing" | "elsewhere";

/**
 * Ask the site whether a page lives at `path`: a 404 is "missing", anything
 * else (including a network failure) is "elsewhere" — never claim a page is
 * missing without the site saying so.
 */
export async function checkCanonicalTarget(
  path: string,
  signal?: AbortSignal,
  fetcher: typeof fetch = fetch,
): Promise<CanonicalStatus> {
  try {
    const res = await fetcher(path, { method: "HEAD", credentials: "same-origin", redirect: "follow", signal });
    return res.status === 404 ? "missing" : "elsewhere";
  } catch (e) {
    if ((e as { name?: string })?.name === "AbortError") throw e;
    return "elsewhere";
  }
}
