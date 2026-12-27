import { apiUrl } from "./console-config";
import { refusedBy, type Refused } from "./draft-words";
import { request } from "./request";

/**
 * This tab's line to the shared drafts (docs/shared-drafts.md): JSON requests
 * with Drupal's session token, and the channel its batches are numbered on.
 */

/** The version of the requests and answers this code speaks, named in every
 *  request (`DraftsController::PROTOCOL`): a tab from before an update that
 *  changed them is told to load again. */
export const DRAFTS_PROTOCOL = "1";

export type DraftResponse = { status: number; body: Record<string, any> | null; retryAfter: number | null };
export type DraftRequest = (method: "GET" | "POST", path: string, body?: unknown) => Promise<DraftResponse>;
export type DraftChannel = {
  /** This tab's channel, opened when it has none. */
  id(): Promise<string>;
  /** The next batch number on it. */
  next(): number;
  /** Forget this one: the next {@link id} opens another. Named, as a page that
   *  was left may be late, and the tab has a new one by then. */
  drop(id: string): void;
};

/** No channel could be opened. Carries why. */
export class DraftRequestError extends Error {
  constructor(public readonly status: number, public readonly refused: Refused, public readonly retryAfter: number | null = null) {
    super(refused.reason);
    this.name = "DraftRequestError";
  }
}

/** Without an answer it throws, with the reason in words: what has a number is
 *  sent again under the same one. */
export function draftRequest(): DraftRequest {
  return async (method, path, body) => {
    const writes = path === "/push" || path === "/pen" || path === "/translate";
    const said = await request<Record<string, any> | null>(apiUrl(`/drafts${path}`), {
      method,
      headers: { "X-Atelier-Drafts": DRAFTS_PROTOCOL },
      ...(method === "POST" ? { json: body ?? {} } : {}),
      limit: writes ? "quick" : "read",
      // What was typed arrives also when the tab is closed right after (0661).
      keepalive: path === "/push",
    });
    if (said.kind === "ok") return { status: said.status, body: said.data, retryAfter: null };
    if (said.kind !== "refused") throw new Error(said.reason);
    return { status: said.status, body: said.signedOut ? { error: said.reason, code: "signed_out" } : said.data, retryAfter: said.retryAfter };
  };
}

/** An answer that takes this long is no refused line. */
const SILENT_MS = 5_000;

type Kept = { id: string; seq: number };

/**
 * One channel per tab, and a second one for the chat agent's edits. It is kept for this tab only (sessionStorage), so a
 * reload goes on numbering; opening one per load would run into the hourly
 * limit. A duplicated tab starts with a copy of it: it asks whether another
 * tab answers to that channel, and opens its own when one does. Where the
 * browser cannot ask, the server refuses the second user of a number.
 */
export function draftChannel(
  ask: DraftRequest,
  opts: { /** Whose edits go over it: the person's own, or the chat agent's. */ who?: "editor" | "chat"; storage?: Pick<Storage, "getItem" | "setItem" | "removeItem"> | null; bus?: () => BroadcastChannel | null; wait?: number } = {},
): DraftChannel {
  const who = opts.who ?? "editor";
  const KEY = who === "editor" ? "ain_draft_channel" : `ain_draft_channel_${who}`;
  const storage = opts.storage !== undefined ? opts.storage : tabStorage();
  const me = Math.random().toString(36).slice(2);
  let kept: Kept | null = null;
  let opening: Promise<string> | null = null;
  /** Asked for so many times without an answer. */
  let silent = 0;
  const bus = (opts.bus ?? (() => (typeof BroadcastChannel === "undefined" ? null : new BroadcastChannel(KEY))))();
  bus?.addEventListener("message", (e: MessageEvent) => {
    if (e.data?.ask && e.data.ask === kept?.id && e.data.from !== me) bus.postMessage({ taken: kept!.id, to: e.data.from });
  });

  const save = (): void => {
    try {
      if (kept) storage?.setItem(KEY, JSON.stringify(kept));
      else storage?.removeItem(KEY);
    } catch {
      /* no storage: the channel lives as long as the page does */
    }
  };
  const recall = (): Kept | null => {
    try {
      const v = JSON.parse(storage?.getItem(KEY) ?? "null") as Kept | null;
      return v && typeof v.id === "string" && Number.isInteger(v.seq) ? v : null;
    } catch {
      return null;
    }
  };
  const taken = (id: string): Promise<boolean> =>
    new Promise((resolve) => {
      if (!bus) return resolve(false);
      const done = (answer: boolean): void => {
        clearTimeout(timer);
        bus.removeEventListener("message", hear);
        resolve(answer);
      };
      const hear = (e: MessageEvent): void => {
        if (e.data?.taken === id && e.data.to === me) done(true);
      };
      const timer = setTimeout(() => done(false), opts.wait ?? 150);
      bus.addEventListener("message", hear);
      bus.postMessage({ ask: id, from: me });
    });

  const open = async (): Promise<string> => {
    const old = recall();
    if (old && !(await taken(old.id))) {
      kept = old;
      return old.id;
    }
    const from = Date.now();
    const res = await ask("POST", "/channel", { kind: who === "editor" ? "person" : "machine", type: who }).catch((e: Error) => {
      // One that got no answer may be open all the same, and an account has 30
      // an hour. A line that is down fails at once and costs none.
      const pause = Date.now() - from < SILENT_MS ? null : Math.min(10 * 2 ** silent++, 150);
      throw new DraftRequestError(0, { code: "", reason: e.message }, pause);
    });
    silent = 0;
    if (res.status !== 201 || typeof res.body?.channel !== "string") {
      throw new DraftRequestError(res.status, refusedBy(res), res.retryAfter);
    }
    kept = { id: res.body.channel, seq: 0 };
    save();
    return kept.id;
  };

  return {
    id: () => (kept ? Promise.resolve(kept.id) : (opening ??= open().finally(() => (opening = null)))),
    next: () => {
      if (!kept) throw new Error("Open the channel first.");
      kept = { ...kept, seq: kept.seq + 1 };
      save();
      return kept.seq;
    },
    drop: (id) => {
      if (kept?.id !== id) return;
      kept = null;
      save();
    },
  };
}

function tabStorage(): Storage | null {
  try {
    return window.sessionStorage;
  } catch {
    return null;
  }
}
