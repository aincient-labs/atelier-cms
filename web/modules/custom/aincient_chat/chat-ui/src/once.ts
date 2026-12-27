import { apiUrl } from "./console-config";
import { request, type NotOk, type Reply, type RequestOptions } from "./request";

/**
 * A request for work that must not happen twice: a new page, a picture, going
 * live (docs/requests.md). It has a number, and the server gives the first
 * answer again for one it has done. So a lost answer is asked for here, for about
 * a minute, and the console says so meanwhile. After that it is `unknown`. Asked
 * for again by the person soon after, it goes under the same number.
 *
 * Only for routes with the option `_aincient_once`.
 */

/** The pauses between looking, and how long after the start one may begin. */
const PAUSES = [1_000, 2_000, 4_000, 8_000, 15_000, 30_000];
const UNTIL = 60_000;
/** The person's own next try after this long means something new. */
const SAME = 5 * 60_000;

/** Work whose end nobody knows, or that is being done. */
type Open = { url: string; number: string; at: number; sent: unknown; name?: string; running?: Promise<Reply<unknown>> };
/** What is asked for → that. */
const open = new Map<string, Open>();
/** The name of a piece of work → what was last asked for under it. */
const named = new Map<string, string>();
function drop(what: string): void {
  const name = open.get(what)?.name;
  if (name && named.get(name) === what) named.delete(name);
  open.delete(what);
}

function whatOf(url: string, { json, form }: RequestOptions): string {
  const parts = form ? [...form].map(([name, v]) => [name, v instanceof File ? [v.name, v.size, v.lastModified] : v]) : json;
  return JSON.stringify([url, parts ?? null]);
}

const isWorking = (said: Reply<unknown>): boolean => said.kind === "refused" && said.data?.code === "working";
/** Refused at the door: says nothing about an earlier try. */
const atTheDoor = (said: Reply<unknown>): boolean => said.kind === "refused" && [401, 403, 429].includes(said.status);
/** The server broke down over it, and said so: the request is over. */
const brokeDown = (said: Reply<unknown>): boolean => said.kind === "unknown" && said.status === 500;

type State<T> = { state: "unknown" | "working" | "done"; answer?: T };
const stateOf = <T>(number: string, signal?: AbortSignal): Promise<Reply<State<T>>> => request<State<T>>(apiUrl(`/once/${number}`), { limit: "quick", signal });

/**
 * @param name Says that a later request is for the same work although its
 *   contents changed, as one more save of a page nobody saved ({@link earlier}).
 */
export function requestOnce<T = Record<string, unknown>>(url: string, options: RequestOptions, name?: string): Promise<Reply<T>> {
  const what = whatOf(url, options);
  const before = open.get(what);
  // Clicked twice: it is one.
  if (before?.running) return before.running as Promise<Reply<T>>;
  const again = before !== undefined && Date.now() - before.at < SAME;
  const entry: Open = { url, number: again ? before.number : crypto.randomUUID(), at: Date.now(), sent: options.json, ...(name ? { name } : {}) };
  open.set(what, entry);
  if (name) named.set(name, what);
  const running = trying<T>(url, options, entry.number, again).then((said) => {
    delete entry.running;
    entry.at = Date.now();
    if (said.kind !== "unknown" && open.get(what) === entry) drop(what);
    return said;
  });
  entry.running = running;
  return running;
}

async function trying<T>(url: string, options: RequestOptions, number: string, again: boolean): Promise<Reply<T>> {
  // Known from before: an earlier try may be done.
  let maybe: NotOk | null = again ? { kind: "unknown", reason: "The server did not answer in time.", gone: false } : null;
  // Of all that were sent, how many the server broke down over.
  let [sent, broke] = [0, 0];
  const send = async (more: RequestOptions = {}): Promise<Reply<T>> => {
    const said = await request<T>(url, { ...options, ...more, headers: { ...options.headers, "X-Atelier-Once": number } });
    sent++;
    if (brokeDown(said)) broke++;
    return said;
  };

  let said = await send();
  // From here on: a large file may have taken longer than that by itself.
  const end = Date.now() + UNTIL;
  let waits = false;
  try {
    for (const ms of PAUSES) {
      if (said.kind === "unknown") maybe = said;
      else if (isWorking(said)) maybe = { kind: "unknown", reason: "This takes longer than usual.", gone: false };
      else if (!maybe || said.kind === "ok" || !(said.kind === "failed" || atTheDoor(said))) break;
      if (options.signal?.aborted || (said.kind === "refused" && said.signedOut) || Date.now() + ms > end) break;
      if (!waits) tellWaiting((waits = true));
      await new Promise((r) => setTimeout(r, ms));
      // A file is not sent again for nothing.
      const now = await stateOf<T>(number, options.signal);
      if (now.kind === "refused" && now.signedOut) said = now;
      else if (now.kind === "ok" && now.data.state === "done") said = { kind: "ok", status: 200, data: now.data.answer as T };
      else if (now.kind === "ok" && now.data.state === "unknown") {
        // Broken down over each of them, and nothing is left: it is not done.
        if (broke > 1 && broke === sent && !again) return { kind: "failed", reason: maybe?.reason ?? "", gone: false };
        said = await send(options.form ? {} : { limit: "quick" });
      }
      if (said.kind === "ok") break;
    }
  } finally {
    if (waits) tellWaiting(false);
  }
  if (maybe && (said.kind === "failed" || atTheDoor(said) || isWorking(said))) {
    return said.kind === "refused" && said.signedOut ? { ...maybe, reason: said.reason } : maybe;
  }
  return said;
}

/**
 * What became of the last request under a name, when nobody knew: its answer,
 * with what was sent; null when there is none, or it is not done. Throws while
 * it is still being done.
 */
export async function earlier<T, S>(name: string): Promise<{ answer: T; sent: S } | null> {
  const what = named.get(name);
  const before = what === undefined ? undefined : open.get(what);
  if (!what || !before) return null;
  const ended = await before.running;
  if (ended && ended.kind !== "unknown") return ended.kind === "ok" ? { answer: ended.data as T, sent: before.sent as S } : null;
  const now = await stateOf<T>(before.number);
  if (now.kind !== "ok") throw new Error(now.reason);
  if (now.data.state === "working") throw new Error("The earlier one is still being done. Try again in a moment.");
  drop(what);
  return now.data.state === "done" ? { answer: now.data.answer as T, sent: before.sent as S } : null;
}

/** Something made by `url` was deleted: made again, it is a new one. */
export function forgetOnce(url: string): void {
  for (const [what, entry] of open) if (entry.url === url && !entry.running) drop(what);
}

/** For the person, after `unknown`. */
export const safeAgain = (e: NotOk): string => (e.kind === "unknown" ? `${e.reason} It may be done all the same. Try again in a moment: it is not done twice.` : e.reason);

/* ---- "Still trying", said once for the console ---- */

let waiting = 0;
const listeners = new Set<() => void>();
export const isWaiting = (): boolean => waiting > 0;
export function onWaiting(fn: () => void): () => void {
  listeners.add(fn);
  return () => listeners.delete(fn);
}
function tellWaiting(is: boolean): void {
  waiting += is ? 1 : -1;
  for (const fn of listeners) fn();
}
