import { useSyncExternalStore } from "react";
import type { TurnAdapter } from "./aui";
import { nudge, owe, stopNumber, type Back } from "./turn-line";

/**
 * What the assistant is doing in each conversation (docs/chat-turns.md):
 *
 *   idle → leaving → working → idle
 *                       └→ stopping → idle
 *
 * Whoever wants to know whether the next message may go asks here. When the
 * line breaks the run goes on: it asks the server what became of the message
 * (turn-line.ts), so `working` means that the server works, or that nobody knows.
 *
 * Stop is a request of its own: the server ends the turn at its next step and
 * says in the same stream what it did until then. So the stream stays open and
 * the button says "Stopping" meanwhile. Only when the server cannot be asked is
 * the run given up here.
 */
export type Phase = "idle" | "leaving" | "working" | "stopping";

/** How a turn ended: `cut` when the line broke, so nobody said how. */
export type End = "done" | "failed" | "cut" | "stopped";

export const PACE = {
  /** Asked to stop again this often, while the server cannot be reached. */
  again: 2_000,
  /** From the message to the start of the run, at most. */
  leaving: 15_000,
};

type State = { phase: Phase; /** The run it belongs to; none while leaving. */ run?: object; /** The number of its message. */ number?: string; /** When Stop was pressed. */ stopAt: number };
const IDLE: State = { phase: "idle", stopAt: 0 };

/** `known`: all that the turn did was heard here. */
type Ender = (conversation: string, how: End, stopAt: number, known: boolean) => void;

const states = new Map<string, State>();
const outcomes = new Map<string, End>();
const listeners = new Set<() => void>();
const enders = new Set<Ender>();

const of = (conversation: string): State => states.get(conversation) ?? IDLE;
function set(conversation: string, next: State): void {
  if (next === IDLE) states.delete(conversation);
  else states.set(conversation, next);
  for (const l of [...listeners]) l();
}

export function subscribeTurns(cb: () => void): () => void {
  listeners.add(cb);
  return () => void listeners.delete(cb);
}
/** Told when a turn is over, and when Stop was pressed for one that was stopped. */
export function onTurnEnd(cb: Ender): () => void {
  enders.add(cb);
  return () => void enders.delete(cb);
}

export const phaseOf = (conversation: string | undefined): Phase => (conversation === undefined ? "idle" : of(conversation).phase);
export const useTurnPhase = (conversation: string | undefined): Phase => useSyncExternalStore(subscribeTurns, () => phaseOf(conversation));

function over(conversation: string, how: End, known = how !== "cut"): void {
  const { stopAt } = of(conversation);
  set(conversation, IDLE);
  for (const tell of [...enders]) tell(conversation, how, stopAt, known);
}

/** A message leaves for this conversation: no other one does until its turn is over. */
export function leaving(conversation: string): void {
  const state: State = { phase: "leaving", stopAt: 0 };
  set(conversation, state);
  // The run never started, say because the conversation was closed.
  setTimeout(() => {
    if (states.get(conversation) === state) over(conversation, "cut");
  }, PACE.leaving);
}

/** What became of a message that left: kept by the server, or back with the person. */
const wents = new Set<(number: string, conversation: string, went: "stored" | Back) => void>();
export function onWent(cb: (number: string, conversation: string, went: "stored" | Back) => void): () => void {
  wents.add(cb);
  return () => void wents.delete(cb);
}
export function went(number: string, conversation: string, how: "stored" | Back): void {
  for (const tell of [...wents]) tell(number, conversation, how);
}

/** The server said how this conversation's turn ended. */
export function turnSaid(conversation: string, how: "done" | "failed"): void {
  outcomes.set(conversation, how);
}

/** Follow every run of `adapter`: when it begins, and how it ended. */
export function followed(adapter: TurnAdapter, getThreadId: () => Promise<string>, silent: End): TurnAdapter {
  return {
    async *run(options) {
      const id = await getThreadId();
      outcomes.delete(id);
      const run = {};
      // Stop may have been pressed while the message was leaving.
      set(id, of(id).phase === "stopping" ? { ...of(id), run } : { phase: "working", stopAt: 0, run });
      const own = new AbortController();
      cutters.set(run, own);
      const pass = (): void => own.abort();
      options.abortSignal.addEventListener("abort", pass);
      if (options.abortSignal.aborted) pass();
      let how: End = silent;
      try {
        const answer = adapter.run({ ...options, abortSignal: own.signal });
        if (Symbol.asyncIterator in answer) yield* answer;
        else yield await answer;
      } catch (e) {
        how = "cut";
        // Given up here, not broken: what is there stays, without an error.
        if (own.signal.aborted && !options.abortSignal.aborted) return;
        throw e;
      } finally {
        options.abortSignal.removeEventListener("abort", pass);
        cutters.delete(run);
        if (own.signal.aborted) how = "cut";
        how = outcomes.get(id) ?? how;
        outcomes.delete(id);
        ended(id, run, how);
      }
    },
  };
}

/** Ends the line of a run, whichever conversation is open by now. */
const cutters = new Map<object, AbortController>();

function ended(conversation: string, run: object, how: End): void {
  const now = of(conversation);
  // It was given up before, and the next one may be on its way.
  if (now.run !== run) return;
  if (now.phase !== "stopping") return over(conversation, how);
  // A Stop belongs to a number: one that arrives late ends nothing else.
  over(conversation, "stopped", how !== "cut");
}

/** Which number a conversation's run carries. */
export function carries(conversation: string, number: string): void {
  const now = of(conversation);
  if (now.phase !== "idle") set(conversation, { ...now, number });
}

/**
 * The person pressed Stop. The server notes it under the number and ends the turn
 * at its next step; how it ended is heard by the run itself, from the open line
 * or by asking. `giveUp`: stop listening, where there is nobody to ask.
 */
export async function stopTurn(conversation: string | undefined, giveUp: () => void): Promise<void> {
  if (conversation === undefined) return giveUp();
  if (of(conversation).phase === "stopping") return;
  set(conversation, { ...of(conversation), phase: "stopping", stopAt: Date.now() });
  const stopping = (): boolean => of(conversation).phase === "stopping";
  let failed = 0;
  while (stopping()) {
    const { number } = of(conversation);
    if (number !== undefined) {
      const said = await stopNumber(number, conversation);
      if (!stopping()) return;
      if (said.kind === "ok") return nudge(number);
      if (++failed > 1) {
        // Nobody to ask. It is stopped before anything else goes there.
        owe(conversation, number);
        const { run } = of(conversation);
        over(conversation, "stopped", false);
        if (run) cutters.get(run)?.abort();
        return;
      }
    }
    await new Promise((next) => setTimeout(next, PACE.again));
  }
}
