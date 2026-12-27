import { MessageRepository, type ConsoleChat, type ConsoleMessage, type ConsoleThread } from "./aui";
import { fetchThreadPage, type ThreadPage } from "./threads-api";
import { fetchNewestPage, seedWindow } from "./thread-pages";
import { pause } from "./turn-line";
import { leaving, phaseOf } from "./turns";

/**
 * What a conversation on the screen still needs after something went another way
 * than usual: a turn that runs on the server is followed again, a message that
 * came back leaves the transcript, and what happened elsewhere is loaded.
 *
 * All of it changes the messages of the OPEN conversation, and none of it may do
 * that while an answer is being written, so it is noted here and done by
 * {@link tend} as soon as it can.
 */
export type PickUp = { number: string; card?: string; /** Sent from this tab. */ mine: boolean };

const found = new Map<string, PickUp>();
const starting = new Map<string, PickUp>();
const bubbles = new Map<string, Set<string>>();
const tails = new Map<string, "wanted" | "loading">();

/* ---- Whose turn it is ---- */

const MINE = "ain_chat_mine";
/** Number → the card it answers, or null. */
function mine(change?: (list: Map<string, string | null>) => void): Map<string, string | null> {
  let list: Map<string, string | null>;
  try {
    list = new Map(JSON.parse(sessionStorage.getItem(MINE) ?? "[]") as [string, string | null][]);
  } catch {
    list = new Map();
  }
  if (change) {
    change(list);
    try {
      if (list.size > 0) sessionStorage.setItem(MINE, JSON.stringify([...list].slice(-20)));
      else sessionStorage.removeItem(MINE);
    } catch {
      /* no storage: after a reload it is somebody else's */
    }
  }
  return list;
}
/** What a turn changes is applied in the tab that asked for it. */
export const claimTurn = (number: string, card?: string): void => void mine((l) => l.set(number, card ?? null));
export const releaseTurn = (number: string): void => void mine((l) => l.delete(number));

/* ---- Noting ---- */

type Part = { type: string; toolName?: string; args?: { uuid?: string } };
const cardOf = (m: ConsoleMessage): string | undefined => (Array.isArray(m.content) ? (m.content as readonly Part[]) : []).find((p) => p.toolName === "flowdrop_choice")?.args?.uuid;

/** The last turn of a page, when this tab asked for it and never heard its end:
 *  it ended during a reload, say. What it changed is still to be applied here. */
function unheard(messages: readonly ConsoleMessage[]): { number: string; card?: string } | null {
  const own = mine();
  const last = [...messages].reverse().find((m) => m.role === "user");
  const number = last?.metadata?.custom?.turn;
  if (typeof number === "string") return own.has(number) ? { number } : null;
  if (!last?.metadata?.custom?.hitlAction) return null;
  const card = messages.slice(0, messages.indexOf(last)).map(cardOf).filter(Boolean).pop();
  const answer = [...own].find(([, of]) => of !== null && of === card);
  return answer ? { number: answer[0], card } : null;
}

/** A page of the conversation was loaded: a turn the server works on there, or
 *  one whose end was not heard. */
export function foundIn(conversation: string, { turn, messages }: Pick<ThreadPage, "turn" | "messages">): void {
  const next = turn ?? unheard(messages);
  if (next && phaseOf(conversation) === "idle") found.set(conversation, { ...next, mine: mine().has(next.number) });
}
export function takePickUp(conversation: string): PickUp | undefined {
  const turn = starting.get(conversation);
  starting.delete(conversation);
  return turn;
}
/** This message came back: it is not part of the conversation. */
export function dropBubble(conversation: string, number: string): void {
  bubbles.set(conversation, (bubbles.get(conversation) ?? new Set()).add(number));
}
/** Something happened there that is not on the screen. */
export const wantTail = (conversation: string): void => void tails.set(conversation, "wanted");
/** Nothing of it could be loaded: what is on the screen is only what was said since. */
export function wantAll(conversation: string): void {
  bare.add(conversation);
  wantTail(conversation);
}
const bare = new Set<string>();

/** How often it could not be loaded, one after the other. */
const failures = new Map<string, number>();
/** After so many, messages go again although it is not on the screen. */
const ENOUGH = 4;

const isDue = (conversation: string): boolean => found.has(conversation) || bubbles.has(conversation) || tails.has(conversation);
/** Whether the open conversation is not as it should be yet. */
export const isTending = (conversation: string | undefined): boolean => conversation !== undefined && isDue(conversation) && (failures.get(conversation) ?? 0) < ENOUGH;

/* ---- Doing ---- */

const numberOf = (m: ConsoleMessage): unknown => m.metadata?.custom?.turn;

/** The messages with the server's newest ones instead of the last of ours; null
 *  when the two have nothing in common. */
export function withTail(live: readonly ConsoleMessage[], stored: readonly ConsoleMessage[]): ConsoleMessage[] | null {
  for (const m of [...live].reverse()) {
    const number = numberOf(m);
    const at = number === undefined ? -1 : stored.findIndex((s) => numberOf(s) === number);
    if (at >= 0) return [...live.slice(0, live.findIndex((l) => numberOf(l) === number)), ...stored.slice(at)];
  }
  return null;
}

/** Load it after a pause. Until then it counts as not on the screen. */
async function later(conversation: string, ms: number, again: () => void): Promise<void> {
  tails.set(conversation, "loading");
  await pause(ms, conversation);
  wantTail(conversation);
  again();
}

async function loadTail(thread: ConsoleThread, chat: ConsoleChat, conversation: string, again: () => void): Promise<void> {
  tails.set(conversation, "loading");
  const page = await (thread.messages().length === 0 || bare.has(conversation) ? fetchNewestPage(conversation) : fetchThreadPage(conversation, { limit: 50 }));
  if (page.failed === "lost") {
    const failed = (failures.get(conversation) ?? 0) + 1;
    failures.set(conversation, failed);
    again();
    return later(conversation, Math.min(3_000 * 2 ** (failed - 1), 60_000), again);
  }
  failures.delete(conversation);
  // Another one was opened meanwhile, or an answer began: later.
  if (chat.activeThread().remoteId !== conversation || thread.getState().isRunning) {
    wantTail(conversation);
    return again();
  }
  tails.delete(conversation);
  if (page.messages.length > 0) {
    const all = bare.has(conversation) ? null : withTail(thread.messages(), page.messages);
    bare.delete(conversation);
    if (all === null) seedWindow(conversation, page);
    thread.import(MessageRepository.fromArray(all ?? page.messages));
  }
  foundIn(conversation, page);
  again();
}

/** Do what is due in the open conversation; `again` when there may be more. */
export function tend(chat: ConsoleChat, thread: ConsoleThread, again: () => void): void {
  const conversation = chat.activeThread().remoteId;
  if (conversation === undefined || !isDue(conversation)) return;
  const { isRunning, isLoading } = thread.getState();
  if (isRunning || isLoading || phaseOf(conversation) !== "idle") return;
  const back = bubbles.get(conversation);
  if (back) {
    bubbles.delete(conversation);
    // With the empty answer after it.
    const at = thread.messages().findIndex((m) => back.has(String(numberOf(m))));
    if (at >= 0) {
      thread.import(MessageRepository.fromArray([...thread.messages().slice(0, at)]));
      return again();
    }
  }
  if (tails.get(conversation) === "wanted") return void loadTail(thread, chat, conversation, again);
  if (tails.has(conversation)) return;
  const turn = found.get(conversation);
  if (!turn) return;
  // Its answer is written below its message, all of it.
  const live = thread.messages();
  const card = turn.card === undefined ? -1 : live.findIndex((m) => cardOf(m) === turn.card);
  const at = turn.card === undefined ? live.findIndex((m) => numberOf(m) === turn.number) : live[card + 1]?.metadata?.custom?.hitlAction ? card + 1 : card;
  if (at < 0) {
    // Let in, but its message is not stored yet: soon.
    found.delete(conversation);
    return void later(conversation, 2_000, again);
  }
  if (at < live.length - 1) {
    thread.import(MessageRepository.fromArray([...thread.messages().slice(0, at + 1)]));
    return again();
  }
  found.delete(conversation);
  starting.set(conversation, turn);
  leaving(conversation);
  thread.follow();
}
