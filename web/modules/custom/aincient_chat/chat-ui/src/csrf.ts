import { csrfTokenUrl } from "./console-config";

/**
 * Every console write carries Drupal's `X-CSRF-Token` (DECISIONS 0511): the
 * server requires it on every Atelier route that accepts an unsafe method
 * (aincient_core's CsrfHeaderRouteSubscriber).
 *
 * {@link sendWithToken} is the one place that adds it. The request service, the
 * drafts and pack studios use it; `installCsrfFetch()` puts it around
 * `window.fetch` for code that calls that itself. Only same-origin writes get
 * the token, so it never leaves the origin.
 *
 * The token is fetched once per page. That request has an end, and one that
 * failed is not kept: the next write asks again. Should a write come
 * back 403, the token is fetched again: if it changed (the session moved on
 * under the page), the request is retried once with the new one. A refusal
 * happens in the access check, before any controller runs, so the retry cannot
 * double a write; a plain permission 403 keeps the same token and is not
 * retried. (Drupal's 403 page doesn't say which check failed, hence the
 * comparison rather than reading the body.)
 */

const SAFE = new Set(["GET", "HEAD", "OPTIONS", "TRACE"]);
const HEADER = "X-CSRF-Token";
const TOKEN_LIMIT = 10_000;

/** What the page holds; "" where the server uses none. */
let held: string | null = null;
let asking: Promise<string> | null = null;
let installed = false;

/** The write never left: there was no token to send with it. */
export class NoTokenError extends Error {
  constructor() {
    super("The server did not answer.");
    this.name = "NoTokenError";
  }
}

async function askForToken(doFetch: typeof fetch): Promise<string> {
  const url = csrfTokenUrl();
  if (!url) return "";
  const cut = new AbortController();
  let timer: ReturnType<typeof setTimeout> | undefined;
  const late = new Promise<never>((_, reject) => {
    timer = setTimeout(() => {
      reject(new NoTokenError());
      cut.abort();
    }, TOKEN_LIMIT);
  });
  const answer = async (): Promise<string> => {
    const res = await doFetch(url, { credentials: "same-origin", signal: cut.signal });
    const text = res.ok ? (await res.text()).trim() : "";
    if (text === "") throw new NoTokenError();
    return text;
  };
  try {
    return await Promise.race([answer(), late]);
  } catch {
    throw new NoTokenError();
  } finally {
    clearTimeout(timer);
  }
}

/** All writes that wait at the same time wait for one request. */
function sessionToken(doFetch: typeof fetch): Promise<string> {
  asking ??= askForToken(doFetch)
    .then((token) => (held = token))
    .finally(() => (asking = null));
  return asking;
}

/** The same wait, over at once for whoever has moved on. */
function unlessGone<T>(work: Promise<T>, signal: AbortSignal | null | undefined): Promise<T> {
  if (!signal) return work;
  return new Promise((resolve, reject) => {
    const gone = (): void => reject(signal.reason);
    if (signal.aborted) gone();
    signal.addEventListener("abort", gone, { once: true });
    work.then(resolve, reject).finally(() => signal.removeEventListener("abort", gone));
  });
}

/** Test seam: forget the token and allow a fresh install. */
export function resetCsrf(): void {
  held = null;
  asking = null;
  installed = false;
}

function requestMethod(input: RequestInfo | URL, init?: RequestInit): string {
  if (init?.method) return init.method.toUpperCase();
  if (input instanceof Request) return input.method.toUpperCase();
  return "GET";
}

function requestUrl(input: RequestInfo | URL): string {
  if (typeof input === "string") return input;
  if (input instanceof URL) return input.href;
  return input.url;
}

function sameOrigin(url: string, page: Location): boolean {
  try {
    return new URL(url, page.href).origin === page.origin;
  } catch {
    return false;
  }
}

/**
 * `fetch`, with the session's token on a same-origin write. With the token at
 * hand the request leaves at once, in the same step: a closing tab waits for nothing.
 */
export async function sendWithToken(input: RequestInfo | URL, init?: RequestInit, doFetch: typeof fetch = (...args) => fetch(...args), page: Location = window.location): Promise<Response> {
  if (SAFE.has(requestMethod(input, init)) || !sameOrigin(requestUrl(input), page)) return doFetch(input, init);
  const given = new Headers(init?.headers ?? (input instanceof Request ? input.headers : undefined));
  if (given.has(HEADER)) return doFetch(input, init);

  const send = (value: string): Promise<Response> => {
    const headers = new Headers(given);
    if (value) headers.set(HEADER, value);
    return doFetch(input, { ...init, headers });
  };

  const sent = held ?? (await unlessGone(sessionToken(doFetch), init?.signal));
  init?.signal?.throwIfAborted();
  const res = await send(sent);
  // A Request's body is single-use, so only a (url, init) call is retried.
  if (res.status !== 403 || !sent || input instanceof Request) return res;
  // Another write may have fetched the new one already.
  const fresh = held !== sent && held !== null ? held : await unlessGone(sessionToken(doFetch).catch(() => sent), init?.signal);
  init?.signal?.throwIfAborted();
  return fresh !== sent ? send(fresh) : res;
}

/**
 * Wraps `target.fetch` so same-origin writes carry the session CSRF token.
 * Idempotent: a second call is a no-op.
 */
export function installCsrfFetch(target: Window & typeof globalThis = window): void {
  if (installed) return;
  installed = true;
  const original = target.fetch.bind(target);
  target.fetch = (input: RequestInfo | URL, init?: RequestInit) => sendWithToken(input, init, original, target.location);
}
