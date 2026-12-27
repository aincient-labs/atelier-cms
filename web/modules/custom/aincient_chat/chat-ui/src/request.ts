import { loginStatusUrl } from "./console-config";
import { NoTokenError, sendWithToken } from "./csrf";

/**
 * Every request of the console to its own server goes through here
 * (docs/requests.md): the address, the session's token, JSON or a form, an end
 * to every wait, and one answer of four:
 *
 *  - `ok`       done, with what the server sent
 *  - `refused`  the server said no; `reason` is its own sentence when it gave one
 *  - `failed`   it did not happen: a read without an answer, or a write that
 *               never left
 *  - `unknown`  a write that left and has no answer of the console's own: it may
 *               have happened, also when the server broke down over it
 *
 * It never throws and never repeats a write by itself (but see
 * {@link sendWithToken} for a token that changed). Repeating belongs to what has
 * a number of its own.
 */

/** How long a kind of work may take, by name. */
export const LIMITS = {
  /** Showing something. */
  read: 20_000,
  /** Something small, or with a number to send it again under. */
  quick: 10_000,
  /** Saving something. */
  write: 30_000,
  /** A snapshot, a picture made by a model. */
  long: 300_000,
  /** A file: this long without any movement, however long the whole takes. */
  upload: 60_000,
} as const;
export type Limit = keyof typeof LIMITS;

export type Ok<T> = { kind: "ok"; status: number; data: T };
export type NotOk =
  | { kind: "refused"; status: number; reason: string; data: Record<string, unknown> | null; retryAfter: number | null; signedOut: boolean }
  | { kind: "failed"; reason: string; /** The caller's own signal ended it. */ gone: boolean; status?: number }
  | { kind: "unknown"; reason: string; gone: boolean; /** What came instead of an answer. */ status?: number };
export type Reply<T> = Ok<T> | NotOk;

export type RequestOptions = {
  method?: "GET" | "HEAD" | "POST" | "PUT" | "PATCH" | "DELETE";
  /** Sent as JSON; makes it a POST. */
  json?: unknown;
  /** Sent as a form (files); makes it a POST. */
  form?: FormData;
  /** What the answer is; default JSON. */
  as?: "json" | "text";
  /** Default: `read` for GET, `upload` for a form, else `write`. */
  limit?: Limit;
  signal?: AbortSignal;
  headers?: Record<string, string>;
  /** A POST that only asks (a preview, a check): without an answer nothing happened. */
  reads?: boolean;
  /** Arrives although the tab is closed (up to 64 KB). */
  keepalive?: boolean;
  /** A form's share that is sent, 0 to 1. */
  onProgress?: (share: number) => void;
};

/** A browser refuses to finish more than 64 KB for a page that is gone. */
const KEEPALIVE_BYTES = 60_000;

type Raw = { status: number; text: string; retryAfter: string | null };

/** Why a wait ended without an answer. */
class Ended extends Error {
  constructor(public readonly why: "late" | "gone" | "line") {
    super(why);
  }
}

const NO_ANSWER = "The server did not answer in time.";
const NO_LINE = "The server cannot be reached.";

export async function request<T = Record<string, unknown>>(url: string, options: RequestOptions = {}): Promise<Reply<T>> {
  const method = options.method ?? (options.json !== undefined || options.form ? "POST" : "GET");
  const isRead = method === "GET" || method === "HEAD" || options.reads === true;
  const limit = options.limit ?? (isRead ? "read" : options.form ? "upload" : "write");
  const nothing = (reason: string, left: boolean, gone = false): NotOk => ({ kind: left && !isRead ? "unknown" : "failed", reason, gone });
  if (options.signal?.aborted) return nothing(NO_ANSWER, false, true);

  // Whether the request is on its way: before that nothing can have happened.
  let left = false;
  const onWay = (is: boolean): void => void (left = is);
  const until = Date.now() + LIMITS[limit];
  let raw: Raw;
  try {
    raw = options.form ? await sendForm(url, method, options, limit, onWay) : await sendPlain(url, method, options, limit, onWay);
  } catch (e) {
    if (e instanceof NoTokenError) return nothing(NO_LINE, false);
    if (e instanceof Ended) return nothing(e.why === "line" ? NO_LINE : NO_ANSWER, left, e.why === "gone");
    return nothing(NO_LINE, left);
  }

  const { status, text } = raw;
  const data = options.as === "text" && status < 400 ? text : parsed(text);
  if (status >= 200 && status < 300) {
    // A page where JSON was due: a proxy's own, or an answer that was cut off.
    if (data === undefined) {
      const mayBeEmpty = !isRead || method === "HEAD" || status === 204;
      return text === "" && mayBeEmpty ? { kind: "ok", status, data: null as T } : nothing("The server’s answer was not readable.", true);
    }
    return { kind: "ok", status, data: data as T };
  }
  // Something between here and the server gave up waiting, or the server broke
  // down: the work may be done, or go on. Only the console's own `error` says no.
  if (status >= 500 && !(isRecord(data) && typeof data.error === "string")) {
    const none = nothing([502, 504, 522, 524].includes(status) ? NO_ANSWER : `The server has a problem right now (HTTP ${status}).`, true);
    return { ...none, status } as NotOk;
  }
  const signedOut = status === 401 || (status === 403 && sentence(data) === "" && (await signedIn(until - Date.now(), options.signal)) === false);
  if (signedOut) tellSignedOut();
  const wait = Number(raw.retryAfter);
  return {
    kind: "refused",
    status,
    reason: signedOut ? "You are signed out. Sign in again to go on." : sentence(data) || inWords(status),
    data: isRecord(data) ? data : null,
    retryAfter: wait > 0 ? wait : null,
    signedOut,
  };
}

/** Nobody is there, or something in between says so: worth asking again by itself.
 *  A server that breaks down over the question (500) does so again. */
export const isAway = (said: Reply<unknown>): boolean =>
  (said.kind === "failed" || said.kind === "unknown") && (said.status === undefined || [502, 503, 504].includes(said.status));

const isRecord = (v: unknown): v is Record<string, unknown> => typeof v === "object" && v !== null && !Array.isArray(v);

/** undefined: not JSON. */
function parsed(text: string): unknown {
  try {
    return JSON.parse(text);
  } catch {
    return undefined;
  }
}

/** The server's own sentence about a refusal. */
function sentence(data: unknown): string {
  if (!isRecord(data)) return "";
  const said = [data.error, data.reason, data.message].find((v) => typeof v === "string" && v.trim() !== "");
  return typeof said === "string" ? said : "";
}

function inWords(status: number): string {
  if (status === 403) return "You are not allowed to do this.";
  if (status === 404) return "This is not there any more.";
  if (status === 413) return "This is too large for the server.";
  if (status === 429) return "Too many requests at once. Wait a moment, then try again.";
  return `The server did not accept this (HTTP ${status}).`;
}

/** A wait that really ends: at the limit, or when the caller has moved on. */
async function within<R>(ms: number, signal: AbortSignal | undefined, work: (cut: AbortSignal, moved: () => void) => Promise<R>): Promise<R> {
  const cut = new AbortController();
  let end: (why: "late" | "gone") => void = () => {};
  const ended = new Promise<never>((_, reject) => {
    end = (why) => {
      reject(new Ended(why));
      cut.abort();
    };
  });
  let timer: ReturnType<typeof setTimeout> | undefined;
  const moved = (): void => {
    clearTimeout(timer);
    timer = setTimeout(() => end("late"), ms);
  };
  const gone = (): void => end("gone");
  signal?.addEventListener("abort", gone);
  if (signal?.aborted) gone();
  moved();
  try {
    return await Promise.race([work(cut.signal, moved), ended]);
  } finally {
    clearTimeout(timer);
    signal?.removeEventListener("abort", gone);
  }
}

function sendPlain(url: string, method: string, { json, headers, signal, keepalive }: RequestOptions, limit: Limit, onWay: (is: boolean) => void): Promise<Raw> {
  return within(LIMITS[limit], signal, async (cut) => {
    const body = json !== undefined ? JSON.stringify(json) : undefined;
    const res = await sendWithToken(
      url,
      {
        method,
        credentials: "same-origin",
        headers: { ...(json !== undefined ? { "Content-Type": "application/json" } : {}), ...headers },
        ...(body !== undefined ? { body } : {}),
        ...(keepalive && new TextEncoder().encode(body).length <= KEEPALIVE_BYTES ? { keepalive } : {}),
        signal: cut,
      },
      async (...args) => {
        if (args[1]?.method !== method) return fetch(...args);
        onWay(true);
        const res = await fetch(...args);
        // Refused before any work. It may go once more, with a new token.
        if (res.status === 403) onWay(false);
        return res;
      },
    );
    return { status: res.status, text: await res.text(), retryAfter: res.headers.get("Retry-After") };
  });
}

/** `fetch` does not say how much of a file is sent, and without that a slow
 *  line cannot be told from a dead one. */
function sendForm(url: string, method: string, { form, headers, signal, onProgress }: RequestOptions, limit: Limit, onWay: (is: boolean) => void): Promise<Raw> {
  return within(LIMITS[limit], signal, async (cut, moved) => {
    let raw: Raw | null = null;
    // The same token rules as every write; only the way out differs.
    await sendWithToken(url, { method, headers, signal: cut }, async (target, init) => {
      if (init?.method !== method) return fetch(target, init);
      raw = await viaXhr(String(target), method, new Headers(init.headers), form as FormData, cut, moved, onProgress, () => onWay(true));
      if (raw.status === 403) onWay(false);
      return new Response(null, { status: raw.status === 403 ? 403 : 200 });
    });
    if (raw === null) throw new Ended("line");
    return raw;
  });
}

function viaXhr(url: string, method: string, headers: Headers, form: FormData, cut: AbortSignal, moved: () => void, onProgress: RequestOptions["onProgress"], onLeave: () => void): Promise<Raw> {
  return new Promise((resolve, reject) => {
    if (cut.aborted) return reject(new Ended("gone"));
    const xhr = new XMLHttpRequest();
    xhr.open(method, url);
    headers.forEach((value, name) => xhr.setRequestHeader(name, value));
    xhr.upload.onprogress = (e) => {
      moved();
      if (e.lengthComputable && e.total > 0) onProgress?.(e.loaded / e.total);
    };
    xhr.onprogress = moved;
    xhr.onload = () => resolve({ status: xhr.status, text: xhr.responseText, retryAfter: xhr.getResponseHeader("Retry-After") });
    xhr.onerror = () => reject(new Ended("line"));
    xhr.onabort = () => reject(new Ended("late"));
    cut.addEventListener("abort", () => xhr.abort());
    onLeave();
    xhr.send(form);
  });
}

/* ---- Signed out ---- */

const listeners = new Set<() => void>();

/** Called when the server says that nobody is signed in any more. */
export function onSignedOut(fn: () => void): () => void {
  listeners.add(fn);
  return () => listeners.delete(fn);
}

function tellSignedOut(): void {
  for (const fn of listeners) fn();
}

/** Drupal's 403 page does not say why; this asks whether anybody is signed in.
 *  null: no answer, so nothing is known. */
export async function signedIn(ms: number = LIMITS.read, signal?: AbortSignal): Promise<boolean | null> {
  const url = loginStatusUrl();
  if (!url) return null;
  try {
    return await within(ms, signal, async (cut) => {
      const res = await fetch(url, { credentials: "same-origin", signal: cut });
      const said = res.ok ? (await res.text()).trim() : "";
      return said === "1" ? true : said === "0" ? false : null;
    });
  } catch {
    return null;
  }
}
