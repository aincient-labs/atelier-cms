import type { ConsoleMessage } from "./aui";
import { base, parseSse } from "./adapter";
import { request, signedIn, type Reply } from "./request";
import { fetchThreadPage } from "./threads-api";

/**
 * The way of one message, or of one answer to a card, to the server and back
 * (docs/chat-turns.md). Each has a number, and one number does at most one piece
 * of work, so sending it again is safe, and so is asking what became of it:
 *
 *   send ──► accepted ──► frames ──► end
 *    │ no answer: again, three times     │ the line breaks, or is silent
 *    ▼                                   ▼
 *   withdraw: "never started" is certain, any other state is followed by asking
 *
 * It ends in one of two ways: with the answer (live, or as the server kept it),
 * or `back`: the server certainly did nothing, and the words go back to the person.
 */
export type SseFrame = { event: string; data: Record<string, unknown> };

/** Why a message comes back. `busy` and `card` say that it may go by itself later. */
export type Back = { why: "busy" | "card" | "unsent" | "interrupted" | "stopped" | "refused"; reason?: string };
export type LineEnd = { how: "done" | "failed" | "cut" } | { how: "back"; back: Back };

export type Line = {
  url: string;
  number: string;
  conversation: string;
  /** None: another request carries it, and it is only followed. */
  body?: Record<string, unknown>;
  /** The card it answers. */
  card?: string;
  signal: AbortSignal;
  /** What to tell the person meanwhile. */
  say: (words: string) => void;
  /** Known to the server, and what it did so far is kept. */
  stored: () => void;
  accepted?: () => void;
  /** What arrives after the end: the conversation's name. */
  later?: (frame: SseFrame) => void;
};

export const LINE = {
  /** Pauses before the message is sent again. */
  again: [1_000, 3_000, 8_000],
  /** So long without a sign of life, and the server is asked beside it. */
  quiet: 20_000,
  /** What is in the pipe when the server says that it has ended. */
  late: 2_000,
  /** Pauses between asking: soon at first, then slower. */
  ask: (n: number): number => (n < 10 ? 3_000 : n < 30 ? 5_000 : 10_000),
  /** After this long without an answer it is said. */
  lost: 60_000,
};

export type TurnState = {
  state: "unknown" | "accepted" | "stored" | "working" | "stopping" | "done" | "needs_you" | "stopped" | "failed" | "broke_off" | "withdrawn" | "refused" | "busy" | "starting";
  number?: string;
  changed?: boolean;
  reason?: string;
  card?: unknown;
};

const turnUrl = (number: string, what = ""): string => `${base()}/turn/${encodeURIComponent(number)}${what}`;
export const askTurn = (number: string): Promise<Reply<TurnState>> => request<TurnState>(turnUrl(number), { limit: "quick" });
export const withdrawTurn = (number: string, conversation: string): Promise<Reply<TurnState>> => request<TurnState>(turnUrl(number, "/withdraw"), { json: { thread_id: conversation }, limit: "quick" });
export const stopNumber = (number: string, conversation: string): Promise<Reply<TurnState>> => request<TurnState>(turnUrl(number, "/stop"), { json: { thread_id: conversation }, limit: "quick" });

/* ---- Waking up ---- */

const nudges = new Map<string, Set<() => void>>();
/** Look now and not at the next pause. */
export const nudge = (number: string): void => nudges.get(number)?.forEach((wake) => wake());

/** A pause that ends early when the tab is shown, the line is back, or somebody knows more. */
export function pause(ms: number, number: string, signal?: AbortSignal): Promise<void> {
  return new Promise((resolve) => {
    const mine = nudges.get(number) ?? new Set();
    nudges.set(number, mine);
    const done = (): void => {
      clearTimeout(timer);
      mine.delete(done);
      if (mine.size === 0) nudges.delete(number);
      signal?.removeEventListener("abort", done);
      if (typeof window === "undefined") return resolve();
      window.removeEventListener("online", done);
      document.removeEventListener("visibilitychange", shown);
      resolve();
    };
    const shown = (): void => void (document.visibilityState === "visible" && done());
    const timer = setTimeout(done, ms);
    mine.add(done);
    signal?.addEventListener("abort", done);
    if (signal?.aborted) return done();
    if (typeof window === "undefined") return;
    window.addEventListener("online", done);
    document.addEventListener("visibilitychange", shown);
  });
}

/* ---- Stops that never reached the server ---- */

/** What the person gave up here while the server could not be asked. It must be
 *  settled before anything else goes there, or it may still begin. */
const owed = new Map<string, Set<string>>();
export const owe = (conversation: string, number: string): void => void owed.set(conversation, (owed.get(conversation) ?? new Set()).add(number));

async function settleOwed(conversation: string): Promise<boolean> {
  const numbers = owed.get(conversation) ?? new Set();
  for (const number of [...numbers]) {
    if ((await stopNumber(number, conversation)).kind !== "ok") return false;
    numbers.delete(number);
  }
  return true;
}

/* ---- The line ---- */

const ENDS = ["done", "needs_you", "stopped", "failed", "broke_off"];
/** What a state says about a message we do not hear of any more; null: go on asking. */
function endOf({ state, changed, reason }: TurnState): LineEnd | "load" | null {
  if (state === "withdrawn") return { how: "back", back: { why: "stopped" } };
  if (ENDS.includes(state)) return changed === false ? { how: "back", back: { why: "interrupted" } } : "load";
  if (state === "refused") return { how: "back", back: { why: "refused", reason } };
  return null;
}

/** The frames of a turn, and `history` with what the server kept of it. */
export async function* turnLine(line: Line): AsyncGenerator<SseFrame, LineEnd> {
  const { signal, say } = line;
  if (!line.body) return yield* follow(line, true);
  for (const [n, wait] of [...LINE.again, null].entries()) {
    const said = yield* send(line, n === 0);
    if (signal.aborted) return { how: "cut" };
    if (said !== "nothing") return said === "follow" ? yield* follow(line, true) : said;
    if (wait === null) break;
    await pause(wait, line.number, signal);
  }
  // Nobody knows whether it arrived. After this it certainly never starts, or it
  // did and is followed.
  for (let n = 0; !signal.aborted; n++) {
    say("We don’t know yet if your message arrived. Checking when the connection is back.");
    const said = await withdrawTurn(line.number, line.conversation);
    // Not even noted: that says nothing about the message.
    if (said.kind === "ok" && said.data.state !== "unknown") return said.data.state === "withdrawn" ? { how: "back", back: { why: "unsent" } } : yield* follow(line, true);
    await pause(LINE.ask(n), line.number, signal);
  }
  return { how: "cut" };
}

/** One try. `nothing`: no sign of the server, so it may go again. */
async function* send(line: Line, first: boolean): AsyncGenerator<SseFrame, LineEnd | "nothing" | "follow"> {
  const { signal, number, conversation } = line;
  if (!(await settleOwed(conversation))) return "nothing";
  const own = new AbortController();
  const cut = (): void => own.abort();
  signal.addEventListener("abort", cut);
  let accepted = false;
  let failed: string | null = null;
  let end: LineEnd | null = null;
  let handed = false;
  try {
    let res: Response | null = null;
    const answer = fetch(line.url, {
      method: "POST",
      headers: { "Content-Type": "application/json", Accept: "text/event-stream" },
      credentials: "same-origin",
      body: JSON.stringify({ ...line.body, number }),
      signal: own.signal,
    });
    answer.catch(() => undefined);
    const late = Date.now() + LINE.quiet;
    while (res === null) {
      const head = await Promise.race([answer, pause(late - Date.now(), number, signal)]);
      if (signal.aborted) return "nothing";
      if (head) res = head;
      else if (Date.now() >= late || (await gone(number))) return "nothing";
    }
    if (!res.ok || !res.body) {
      // Somebody's own page, or the server broke down: the number says more.
      if (res.status >= 500 || res.status === 408) return "nothing";
      // No to this try says nothing about the ones before it.
      if (!first) return "nothing";
      const out = res.status === 401 || (res.status === 403 && (await signedIn()) === false);
      return { how: "back", back: { why: "refused", reason: out ? "You are signed out. Sign in in a new tab, then send this again." : `The server did not accept this (HTTP ${res.status}).` } };
    }

    const frames = parseSse(res.body, own.signal);
    let next = frames.next();
    next.catch(() => undefined);
    let known: TurnState | null = null;
    while (true) {
      const got = await Promise.race([next, pause(known ? LINE.late : LINE.quiet, number, signal)]);
      if (signal.aborted) return "nothing";
      if (!got) {
        // It ended, but this line does not say so: it is dead.
        if (known) return "follow";
        const said = await askTurn(number);
        if (said.kind === "ok" && endOf(said.data) !== null) known = said.data;
        else if (said.kind === "ok" && accepted) line.say("Still working");
        continue;
      }
      if (got.done) break;
      const frame = got.value;
      next = frames.next();
      next.catch(() => undefined);
      if (frame.event === "turn") {
        const said = frame.data as TurnState;
        if (said.state === "accepted") {
          accepted = true;
          line.accepted?.();
        } else if (said.state === "stored") line.stored();
        else if (said.state === "busy" || said.state === "starting") return { how: "back", back: { why: "busy", reason: said.reason } };
        else if (said.state === "needs_you" && !accepted && said.card) return { how: "back", back: { why: "card" } };
        else {
          const how = endOf(said);
          // It is known already: an earlier try did arrive.
          if (!accepted && (how === "load" || how === null)) return "follow";
          if (how !== "load" && how !== null) return how.how === "back" && failed ? { how: "back", back: { ...how.back, reason: failed } } : how;
          if (how === "load") {
            line.stored();
            end = { how: said.state === "failed" ? "failed" : "done" };
          }
        }
        continue;
      }
      if (frame.event === "error") failed = String(frame.data.message ?? "");
      if (frame.event === "done") {
        // It failed before it was let in: asking says what became of it.
        if (failed !== null && !accepted && !end) return "follow";
        // The conversation's name comes after it: nobody waits for that.
        handed = true;
        void drain(frames, next, line.later);
        return end ?? { how: failed !== null ? "failed" : "done" };
      }
      yield frame;
    }
    return end ?? (accepted ? "follow" : "nothing");
  } catch {
    return end ?? (accepted ? "follow" : "nothing");
  } finally {
    signal.removeEventListener("abort", cut);
    if (!handed) own.abort();
  }
}

async function drain(frames: AsyncGenerator<SseFrame>, next: Promise<IteratorResult<SseFrame>>, later: Line["later"]): Promise<void> {
  try {
    for (let got = await next; !got.done; got = await frames.next()) later?.(got.value);
  } catch {
    /* the name is on the list the next time it is loaded */
  }
}

/** Whether the server says that this one never starts. */
async function gone(number: string): Promise<boolean> {
  const said = await askTurn(number);
  return said.kind === "ok" && said.data.state === "withdrawn";
}

/** Ask until it has ended, then show what the server kept. */
async function* follow(line: Line, soon: boolean): AsyncGenerator<SseFrame, LineEnd> {
  const { number, conversation, signal, say } = line;
  let heard = Date.now();
  for (let n = soon ? -1 : 0; !signal.aborted; n++) {
    if (n >= 0) await pause(LINE.ask(n), number, signal);
    if (signal.aborted) break;
    const said = await askTurn(number);
    if (said.kind !== "ok") {
      if (said.kind === "refused" && said.signedOut) say("You are signed out. Sign in in a new tab. Your request may still be running.");
      else if (Date.now() - heard > LINE.lost) say("No connection. Your request may still be running.");
      continue;
    }
    heard = Date.now();
    if (said.data.changed) line.stored();
    const how = said.data.state === "unknown" ? "load" : endOf(said.data);
    if (how === null) {
      say("Still working");
      continue;
    }
    if (how !== "load") return how;
    const page = await fetchThreadPage(conversation, { limit: 50 });
    if (page.failed) continue;
    const messages = keptOf(page.messages, line);
    // Never known, and not there either: it came to nothing.
    if (messages === null && said.data.state === "unknown") return { how: "back", back: { why: "unsent" } };
    line.stored();
    yield { event: "history", data: { messages: messages ?? [], missing: messages === null } };
    return { how: said.data.state === "failed" || said.data.state === "broke_off" ? "failed" : "done" };
  }
  return { how: "cut" };
}

type Part = { type: string; toolName?: string; args?: Record<string, unknown> };
/** The answers that belong to a number: what follows its message, or its card. */
export function keptOf(messages: readonly ConsoleMessage[], { number, card }: { number: string; card?: string }): ConsoleMessage[] | null {
  const at = card
    ? messages.findIndex((m) => (m.content as readonly Part[]).some((p) => p.toolName === "flowdrop_choice" && p.args?.uuid === card))
    : messages.findIndex((m) => m.role === "user" && m.metadata?.custom?.turn === number);
  if (at < 0) return null;
  const after = messages.slice(at + 1);
  const from = after.findIndex((m) => !m.metadata?.custom?.hitlAction);
  if (from < 0) return [];
  const next = after.findIndex((m, i) => i >= from && m.role === "user");
  return after.slice(from, next < 0 ? undefined : next);
}
