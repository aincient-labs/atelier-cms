import { useSyncExternalStore } from "react";
import type { ConsoleChat, ConsoleThread } from "./aui";
import { forgetFile, onFile, returnAttachments, takeAttachments, upload, type PendingAttachment } from "./attachment-state";
import { brandRoom } from "./brand-shared";
import { isMock, settings } from "./adapter";
import { activeStudioKey } from "./flow";
import { docKey, isPageLoading, subscribeModeration, subscribePageNode, subscribeSharedDraft, watchOpenDoc } from "./page-state";
import { editsPending, subscribeEdits } from "./pending-edits";
import { agentsForStudio } from "./studios";
import { isThreadSealed } from "./thread-seal";
import { pendingChoiceOf } from "./thread-sync";
import { threadWorkingNode } from "./thread-working-node";
import { aboutNow, handOver, readyTurn, type About, type ReadyTurn } from "./turn-body";
import { askTurn, LINE, owe, pause, withdrawTurn, type Back } from "./turn-line";
import { claimTurn, dropBubble, isTending, tend, wantTail } from "./turn-pickup";
import { leaving, onTurnEnd, onWent, phaseOf, subscribeTurns } from "./turns";
import { NotYetError } from "./wait";

/**
 * The messages that have not left yet (docs/chat-turns.md).
 *
 * There is ONE door for words: the box, Enter, a suggestion, a card, Checks, a
 * pack. Each puts an entry here ({@link sendTurn}), and an entry leaves by itself
 * as soon as it may: with nothing in the way that is at once, and nobody sees the
 * queue. Until then it says why it waits, and the person can change or remove it.
 *
 *  - One list per conversation, in order, one at a time. Only one that asks the
 *    person, or whose page is not open, steps aside for those after it.
 *  - What a message is about is fixed on Send: the conversation, the assistant,
 *    the open document, its files. The document is read when it leaves.
 *  - All reasons are looked at again at the moment it leaves, and nothing can
 *    come in between: what is checked and what is sent is one step.
 *  - It stays here, out of sight, until the server keeps it. One that certainly
 *    did not get there comes back with its words and files.
 *  - Kept for this tab. After a reload nothing is sent by itself, and what was on
 *    its way is asked about. A copied tab leaves the entries to the first one.
 *
 * The chat library has a queue too. It does not fit: with nothing running it
 * sends at once, a new entry ends a pause, and an entry has no room for a reason.
 */

export type Entry = {
  /** Its own number, from the start. */
  number: string;
  /** The conversation: here the library's id, and the server's once it has one. */
  thread: string;
  conversation: string | null;
  text: string;
  files: PendingAttachment[];
  about: About;
  /** Said by a card or a studio, not typed: it cannot be edited. */
  made: "typed" | "pressed";
  /** What the transcript shows beside it (Checks' mark, say). */
  custom?: Record<string, unknown>;
  at: number;
  /** It asks before it leaves: the page was loaded again, the answer before it did not finish, it was moved here, or it came back. */
  paused?: "reload" | "ended" | "moved" | "unsent" | "interrupted" | "stopped" | "refused";
  /** What the server said when it came back. */
  said?: string;
  /** It left, and the server has not said yet that it keeps it. */
  away?: boolean;
  /** Not before then, and how often it was told so. */
  notBefore?: number;
  tries?: number;
  editing?: boolean;
  /** Nothing was said there yet: the server does not know the conversation. */
  fresh?: boolean;
  /** Do not wait for the draft. */
  anyway?: boolean;
  /** Send it although a card waits for an answer. */
  instead?: boolean;
};

/** Why an entry has not left. One is shown, the first of this order. */
export type Reason =
  | { why: "closed" | "no-assistant" | "reload" | "ended" | "moved" | "card" | "page" | "edits" | "elsewhere" | "stopping" | "upload" | "draft" | "slow" | "behind" | "checking" }
  | { why: "busy" | "unsent" | "interrupted" | "stopped" | "refused"; said?: string }
  | { why: "file"; file: PendingAttachment }
  | { why: "held"; reason: string };

/** Tried again this long after the draft was not ready. */
const AGAIN_MS = 1_000;
const KEY = "ain_chat_queue";

export type QueueHost = { chat: ConsoleChat; thread: ConsoleThread };
let host: QueueHost | null = null;

let entries: readonly Entry[] = [];
let reasons: ReadonlyMap<string, Reason> = new Map();
/** Whether the document an entry is about is the open one; only for this load. */
const about = new Map<string, () => boolean>();
/** Those that left: whoever made one can follow it. */
const gone = new Set<string>();
/** One that came back goes on under another number. */
const renamed = new Map<string, string>();
/** Shown to the person: not one that is on its way, unless nobody listens for it. */
const isHere = (e: Entry): boolean => !e.away || unsure.has(e.number);
let shown: readonly Entry[] = [];
const listeners = new Set<() => void>();

const viewer = (): string => settings().viewer?.email ?? settings().user ?? "";
function store(next: readonly Entry[]): void {
  entries = next;
  shown = entries.filter(isHere);
  try {
    const kept = entries.filter((e) => e.conversation !== null);
    if (kept.length > 0) sessionStorage.setItem(KEY, JSON.stringify({ who: viewer(), owner, entries: kept }));
    else sessionStorage.removeItem(KEY);
  } catch {
    /* no storage: the queue lives as long as the page does */
  }
  for (const l of [...listeners]) l();
}
const change = (number: string, with_: Partial<Entry>): void => store(entries.map((e) => (e.number === number ? { ...e, ...with_ } : e)));

/** Which tab the kept entries belong to; a copied tab copies this too. */
let owner = crypto.randomUUID() as string;
const me = crypto.randomUUID();
const bus = typeof BroadcastChannel === "undefined" ? null : new BroadcastChannel("ain_chat_queue");
(bus as { unref?: () => void } | null)?.unref?.();
bus?.addEventListener("message", (e: MessageEvent) => {
  if (e.data?.ask === owner && e.data.from !== me && host) bus.postMessage({ taken: owner, to: e.data.from });
});
const ANSWER_MS = 150;
const isTaken = (id: string): Promise<boolean> =>
  new Promise((resolve) => {
    if (!bus) return resolve(false);
    const done = (answer: boolean): void => {
      clearTimeout(late);
      bus.removeEventListener("message", hear);
      resolve(answer);
    };
    const hear = (e: MessageEvent): void => void (e.data?.taken === id && e.data.to === me && done(true));
    const late = setTimeout(() => done(false), ANSWER_MS);
    bus.addEventListener("message", hear);
    bus.postMessage({ ask: id, from: me });
  });

let recalling: Promise<void> | null = null;
/** Once at a time: the shell binds more than once while it starts. */
const recallOnce = (): void => void (recalling ??= recall().finally(() => (recalling = null)));

async function recall(): Promise<void> {
  let kept: { who: string; owner?: string; entries: Entry[] } | null = null;
  try {
    kept = JSON.parse(sessionStorage.getItem(KEY) ?? "null");
  } catch {
    /* nothing kept */
  }
  if (!kept || kept.who !== viewer() || !Array.isArray(kept.entries)) return;
  if (kept.owner !== undefined && kept.owner !== owner) {
    if (await isTaken(kept.owner)) return;
    owner = kept.owner;
  }
  const back = kept.entries.map((e): Entry => ({
    ...e,
    // The library gives a conversation that the server knows its own id. One it
    // does not know is gone, and the next new one takes its place.
    ...(e.away ? { thread: e.conversation! } : e.fresh ? { thread: "next", conversation: null } : { thread: e.conversation! }),
    paused: e.away ? undefined : "reload",
    notBefore: undefined,
    editing: false,
    files: e.files.map((f) => (f.state === "uploading" ? { ...f, state: "failed" as const } : f)),
  }));
  for (const e of back) if (e.away) unsure.add(e.number);
  store([...back, ...entries]);
  for (const e of back) if (e.away) void settle(e.number, e.conversation!, "reload");
  pump();
}

/** On their way when the page was loaded again, or the line was given up: nobody
 *  listens for these, so they are asked about. */
const unsure = new Set<string>();
async function settle(number: string, conversation: string, why: "reload" | "unsent"): Promise<void> {
  for (let n = 0; entries.some((e) => e.number === number); n++) {
    let said = await askTurn(number);
    // Not known alone is no proof: it may still be on its way.
    if (said.kind === "ok" && said.data.state === "unknown") said = await withdrawTurn(number, conversation);
    if (said.kind === "ok") {
      const { state, changed } = said.data;
      if (state === "unknown") {
        // Not even noted: it may still arrive.
        await pause(LINE.ask(n), number);
        continue;
      }
      if (changed) {
        if (phaseOf(conversation) === "idle") wantTail(conversation);
        unsure.delete(number);
        forget(number);
        return pump();
      }
      if (state !== "working" && state !== "stopping") {
        dropBubble(conversation, number);
        // After a reload a conversation that nobody else knows is gone.
        return comeBack(number, { why: state === "withdrawn" ? why : "interrupted" }, why === "reload");
      }
    }
    await pause(LINE.ask(n), number);
  }
}

/** A new number for what went by `old`. */
function another(old: string): string {
  const number = crypto.randomUUID() as string;
  renamed.set(old, number);
  const open = about.get(old);
  about.delete(old);
  if (open) about.set(number, open);
  return number;
}

/** What it says changes. One that left before gets another number: an earlier
 *  try may still arrive, and would be taken for this one. */
function reword(entry: Entry, with_: Partial<Entry>): void {
  change(entry.number, entry.tries ? { ...with_, number: another(entry.number), tries: 0 } : with_);
}

/** It certainly did nothing: here it is again. One that goes out by itself keeps
 *  its number, so an earlier try that is still on its way does nothing more. */
function comeBack(old: string, { why, reason }: Omit<Back, "why"> & { why: Back["why"] | "reload" }, lostThere = false): void {
  const entry = entries.find((e) => e.number === old);
  if (!entry) return;
  const again = why === "busy" || why === "card";
  const number = again ? old : another(old);
  const tries = again ? (entry.tries ?? 0) + 1 : 0;
  gone.delete(old);
  const lost = unsure.delete(old) && lostThere && entry.fresh ? { thread: "next", conversation: null } : {};
  store(entries.map((e) => (e === entry ? { ...e, ...lost, number, away: undefined, instead: undefined, tries, said: reason, paused: again ? undefined : why, notBefore: again ? Date.now() + Math.min(1_000 * 2 ** tries, 30_000) : undefined } : e)));
  pump();
}

export function subscribeQueue(cb: () => void): () => void {
  listeners.add(cb);
  return () => void listeners.delete(cb);
}
export const getQueue = (): readonly Entry[] => shown;
export const getReasons = (): ReadonlyMap<string, Reason> => reasons;
export const useQueue = (): readonly Entry[] => useSyncExternalStore(subscribeQueue, getQueue);
export const useReasons = (): ReadonlyMap<string, Reason> => useSyncExternalStore(subscribeQueue, getReasons);
/** The entries of a conversation, by either of its ids. */
export const queuedIn = (list: readonly Entry[], open: { id: string; remoteId?: string }): Entry[] => list.filter((e) => isHere(e) && isIn(e, open));
const isIn = (e: Entry, open: { id: string; remoteId?: string }): boolean => (e.conversation !== null && open.remoteId !== undefined ? e.conversation === open.remoteId : e.thread === open.id);

/** The number a message goes by now. */
export function numberNow(number: string): string {
  const next = renamed.get(number);
  return next === undefined ? number : numberNow(next);
}

/** Where a message is: still here, on its way or in the conversation, or removed. */
export function whereIs(number: string): "waiting" | "sent" | "removed" {
  const now = numberNow(number);
  return gone.has(now) ? "sent" : entries.some((e) => e.number === now) ? "waiting" : "removed";
}

/**
 * Say something in the open conversation, as its next message. Gives back its
 * number, or null where nothing can be said. `pressed`: a card or a studio
 * says it.
 */
export function sendTurn(text: string, { made = "pressed", custom }: { made?: Entry["made"]; custom?: Record<string, unknown> } = {}): string | null {
  const words = text.trim();
  if (!host || words === "") return null;
  const open = host.chat.activeThread();
  const entry: Entry = {
    number: crypto.randomUUID(),
    thread: open.id,
    conversation: open.remoteId ?? null,
    text: words,
    // Files wait beside the box for the words typed there.
    files: made === "typed" && open.remoteId !== undefined ? takeAttachments(open.remoteId) : [],
    about: aboutNow(open.remoteId),
    made,
    ...(custom ? { custom } : {}),
    ...(host.thread.getState().messages.length === 0 ? { fresh: true } : {}),
    at: Date.now(),
  };
  follow(entry.number, entry.about);
  store([...entries, entry]);
  claim(entry);
  pump();
  return entry.number;
}

/** An open document gets another key when it is saved for the first time. */
function follow(number: string, { doc }: About): void {
  if (doc === docKey()) about.set(number, watchOpenDoc());
  else about.delete(number);
}

/** A new conversation gets the id the server will know it by. */
function claim(entry: Entry): void {
  if (entry.conversation !== null || !host) return;
  void host.chat.claimThread().then((conversation) => {
    change(entry.number, { conversation });
    pump();
  });
}

const forget = (number: string): void => {
  about.delete(number);
  store(entries.filter((e) => e.number !== number));
};

export function removeEntry(number: string): void {
  const entry = entries.find((e) => e.number === number);
  entry?.files.forEach((f) => forgetFile(f.id));
  // Perhaps it did arrive: it is stopped before anything else goes there.
  if (unsure.delete(number)) owe(entry!.conversation!, number);
  forget(number);
  pump();
}
/** Everything that waits in a conversation that is closed for good. */
export function removeQueue(conversation: string): void {
  for (const e of entries.filter((x) => x.conversation === conversation)) removeEntry(e.number);
}
/** While it is edited it keeps its place and does not leave. */
export function editEntry(number: string, editing: boolean, text?: string): void {
  const words = text?.trim();
  const entry = entries.find((e) => e.number === number);
  if (words === "" || !entry) return;
  if (words === undefined || words === entry.text) change(number, { editing });
  else reword(entry, { editing, text: words });
  pump();
}
/** The person says: now. What asked is answered; what must be waited for is not. */
export function sendNow(number: string): void {
  const entry = entries.find((e) => e.number === number);
  if (!entry || !host) return;
  // In another conversation it is about what is open there.
  const again = entry.paused === "moved";
  const now = again ? aboutNow(host.chat.activeThread().remoteId) : undefined;
  if (now) follow(number, now);
  change(number, { paused: undefined, said: undefined, ...(now ? { about: now } : {}) });
  pump();
}
/** Do not wait for the draft. */
export function sendAnyway(number: string): void {
  change(number, { anyway: true });
  if (timer) clearTimeout(timer);
  timer = null;
  wake?.();
  pump();
}
/** Send it instead of answering the card. */
export function sendInstead(number: string): void {
  change(number, { instead: true });
  pump();
}
/** A file that did not arrive: again, or without it. */
export function retryFile(number: string, id: string): void {
  const entry = entries.find((e) => e.number === number);
  if (!entry) return;
  change(number, { files: entry.files.map((f) => (f.id === id ? { ...f, state: "uploading" } : f)) });
  void upload(id);
  pump();
}
export function dropFile(number: string, id: string): void {
  const entry = entries.find((e) => e.number === number);
  if (!entry) return;
  forgetFile(id);
  reword(entry, { files: entry.files.filter((f) => f.id !== id) });
  pump();
}
/** Its conversation is finished: take it along into the next new one. */
export function moveEntry(number: string): void {
  change(number, { thread: "next", conversation: null, paused: "moved" });
}
/** Take it into the open conversation, where it asks. */
export function bringHere(number: string): void {
  if (!host) return;
  const open = host.chat.activeThread();
  change(number, { thread: open.id, conversation: open.remoteId ?? null, paused: "moved" });
  const entry = entries.find((e) => e.number === number);
  if (entry) claim(entry);
  pump();
}
/** Everything that waits in a conversation that is being finished. */
export function takeAlong(conversation: string): void {
  for (const e of entries.filter((x) => isHere(x) && x.conversation === conversation)) moveEntry(e.number);
}
/** Give an entry back to the box it was typed in; its words, or null. */
export function takeBack(number: string): string | null {
  const entry = entries.find((e) => e.number === number);
  if (!entry) return null;
  if (entry.conversation !== null) returnAttachments(entry.conversation, entry.files);
  forget(number);
  pump();
  return entry.text;
}

/* ------------------------------------------------------------------ leaving */

let preparing: string | null = null;
/** Look again now instead of waiting on for the draft. */
let wake: (() => void) | null = null;
let timer: ReturnType<typeof setTimeout> | null = null;
let later: ReturnType<typeof setTimeout> | null = null;
/** The draft said no for good, or is slow: shown until it leaves. */
const drafts = new Map<string, Reason>();

/** The page a conversation belongs to, as its key without the language. */
function homeOf(conversation: string | null): string | null {
  const home = threadWorkingNode(conversation ?? undefined);
  return home ? `${home.doc ?? "page"}:${home.nid}:` : null;
}
const isNew = (key: string): boolean => key.startsWith("new:");

/** Whether what an entry is about is open. A page nobody saved is its
 *  conversation's: it gets another key when that is opened again, and a node
 *  with its first save. */
function isOpen({ number, about: { doc }, conversation }: Entry): boolean {
  if (doc === undefined || about.get(number)?.() === true) return true;
  const key = docKey();
  if (!isNew(doc)) return key === doc;
  const home = homeOf(conversation);
  return isNew(key) || (home !== null && key.startsWith(home));
}

/** Why this entry, the first of the open conversation, may not leave now. */
function reasonFor(e: Entry, { chat, thread }: QueueHost): Reason | null {
  const open = chat.activeThread();
  if (isThreadSealed(open.remoteId) || open.status === "archived") return { why: "closed" };
  if (unsure.has(e.number)) return { why: "checking" };
  if (agentsForStudio(activeStudioKey()).length === 0) return { why: "no-assistant" };
  if (e.paused) return { why: e.paused, ...(e.said ? { said: e.said } : {}) };
  const phase = phaseOf(open.remoteId);
  const idle = phase === "idle" && !thread.getState().isRunning;
  // The conversation is not on the screen as the server has it.
  if (idle && isTending(open.remoteId)) return { why: "page" };
  if (idle && !e.instead && pendingChoiceOf(thread.getState().messages)) return { why: "card" };
  // Its earlier messages are not here yet, nor the document.
  if (thread.getState().isLoading || (e.about.doc !== undefined && isPageLoading())) return { why: "page" };
  if (!isOpen(e)) return { why: "elsewhere" };
  if (!idle) return { why: phase === "stopping" ? "stopping" : "busy" };
  if (e.notBefore !== undefined && e.notBefore > Date.now()) return { why: "busy", said: e.said ?? "The assistant is busy. This goes out in a moment." };
  const failed = e.files.find((f) => f.state === "failed");
  if (failed) return { why: "file", file: failed };
  if (e.files.some((f) => f.state === "uploading")) return { why: "upload" };
  if (e.about.doc !== undefined && editsPending(open.remoteId)) return { why: "edits" };
  return null;
}

const same = (a: Reason | undefined, b: Reason | undefined): boolean => JSON.stringify(a) === JSON.stringify(b);
function show(next: Map<string, Reason>): void {
  if (next.size === reasons.size && [...next].every(([n, r]) => same(reasons.get(n), r))) return;
  reasons = next;
  for (const l of [...listeners]) l();
}

/** Send what may leave, and say of the rest why it waits. */
export function pump(): void {
  if (!host) return;
  const open = host.chat.activeThread();
  if (open.status === "new") {
    const moved = entries.filter((e) => e.thread === "next");
    if (moved.length > 0) {
      store(entries.map((e) => (e.thread === "next" ? { ...e, thread: open.id } : e)));
      return moved.forEach((e) => claim({ ...e, thread: open.id }));
    }
  }
  tend(host.chat, host.thread, pump);
  const here = queuedIn(entries, open);
  const first = nextOf(here);
  const wait = (first?.notBefore ?? 0) - Date.now();
  if (wait > 0) {
    if (later) clearTimeout(later);
    later = setTimeout(pump, wait + 10);
  }
  // Another conversation is open: the wait for the draft of the last one is over.
  if (preparing !== null && preparing !== first?.number) wake?.();
  const why = first ? reasonFor(first, host) : null;
  show(new Map(here.map((e) => [e.number, e === first ? (why ?? drafts.get(e.number) ?? { why: "draft" }) : whyBehind(e, host!)] as const)));
  if (!first || why || first.editing || first.conversation === null || preparing !== null) return;
  if (timer) return;
  void prepare(first, first.conversation);
}

/** One that asks, or whose page is not open, does not hold up the others. */
const nextOf = (here: readonly Entry[]): Entry | undefined => here.find((e) => unsure.has(e.number) || (!e.paused && (isPageLoading() || isOpen(e))));

/** An entry behind another one waits for that, or for good. */
function whyBehind(e: Entry, at: QueueHost): Reason {
  const why = reasonFor(e, at);
  return why && ["closed", "no-assistant", "reload", "ended", "moved", "file", "elsewhere", "unsent", "interrupted", "stopped", "refused", "checking"].includes(why.why) ? why : { why: "behind" };
}

/** Everything typed goes into the draft first; then it leaves. */
async function prepare(entry: Entry, conversation: string): Promise<void> {
  preparing = entry.number;
  const woken = new Promise<null>((resolve) => (wake = () => resolve(null)));
  const refs = entry.files.map((f) => f.ref);
  const build = await Promise.race([
    readyTurn({ message: entry.text, about: entry.about, refs }, conversation, entry.anyway ? "now" : "ask").catch((e: unknown) => (e instanceof Error ? e : new Error(String(e)))),
    woken,
  ]);
  preparing = wake = null;
  const now = entries.find((e) => e.number === entry.number);
  if (build instanceof Error) {
    drafts.set(entry.number, build instanceof NotYetError ? { why: "slow" } : { why: "held", reason: build.message });
    timer = setTimeout(() => {
      timer = null;
      pump();
    }, AGAIN_MS);
    return pump();
  }
  // Changed, removed, or something came in between: from the start.
  if (build === null || now !== entry || !host) return pump();
  if (nextOf(queuedIn(entries, host.chat.activeThread())) !== entry || reasonFor(entry, host) !== null) return pump();
  leave(entry, conversation, build());
}

/** From here on there is only Stop. */
function leave(entry: Entry, conversation: string, turn: ReadyTurn): void {
  drafts.delete(entry.number);
  gone.add(entry.number);
  // Replacing the card the person sees, and no other.
  const card = entry.instead ? pendingChoiceOf(host!.thread.getState().messages)?.args?.uuid : undefined;
  handOver(entry.number, { ...turn, body: { ...turn.body, ...(card ? { instead_of_card: card } : {}) } });
  leaving(conversation);
  claimTurn(entry.number);
  // Without a server nobody will ever say that it is kept.
  if (isMock()) forget(entry.number);
  else change(entry.number, { away: true });
  host!.thread.append({ role: "user", content: [{ type: "text", text: entry.text }], metadata: { custom: { ...entry.custom, turn: entry.number } } });
}

/* ------------------------------------------------------------------ binding */

/** Connect the queue to the running console. */
export function bindQueue(next: QueueHost): () => void {
  host = next;
  if (entries.length === 0) recallOnce();
  let asked = false;
  // Not inside somebody else's update: what leaves changes the conversation.
  const soon = (): void => {
    if (asked) return;
    asked = true;
    setTimeout(() => {
      asked = false;
      if (host === next) pump();
    });
  };
  const off = [
    next.chat.subscribe(soon),
    subscribeTurns(soon),
    subscribeSharedDraft(soon),
    brandRoom.subscribeSharedDraft(soon),
    subscribePageNode(soon),
    subscribeEdits(soon),
    subscribeModeration(soon),
    onFile((file) => {
      if (!entries.some((e) => e.files.some((f) => f.id === file.id))) return;
      store(entries.map((e) => (e.files.some((f) => f.id === file.id) ? { ...e, files: e.files.map((f) => (f.id === file.id ? file : f)) } : e)));
      soon();
    }),
    onWent((number, conversation, how) => {
      if (how === "stored") return forget(number);
      dropBubble(conversation, number);
      // What it met there is not on this screen.
      if (how.why === "card" || how.why === "busy") wantTail(conversation);
      comeBack(number, how);
      soon();
    }),
    onTurnEnd((conversation, how, stopAt, known) => {
      // The rest of the answer, and perhaps the turn that still runs.
      if (!known && !isMock()) wantTail(conversation);
      const away = entries.filter((e) => e.away && !unsure.has(e.number) && e.conversation === conversation);
      if (how === "done" || how === "failed") away.forEach((e) => forget(e.number));
      else if (away.length > 0) {
        for (const e of away) unsure.add(e.number);
        store(entries);
        for (const e of away) void settle(e.number, conversation, "unsent");
      }
      if (how === "done") return;
      // What was said without knowing how this answer ends asks first. After
      // Stop, only what was there before it: the rest was typed because of it.
      const before = how === "stopped" ? stopAt : Date.now();
      if (entries.some((e) => !e.away && e.conversation === conversation && e.at <= before && !e.paused)) {
        store(entries.map((e) => (!e.away && e.conversation === conversation && e.at <= before && !e.paused ? { ...e, paused: "ended" } : e)));
      }
      soon();
    }),
  ];
  soon();
  return () => {
    off.forEach((stop) => stop());
    if (host === next) host = null;
  };
}

/** Closing the tab loses these. */
export const hasQueue = (): boolean => entries.some(isHere);
export const countIn = (conversation: string): number => entries.filter((e) => isHere(e) && e.conversation === conversation).length;
