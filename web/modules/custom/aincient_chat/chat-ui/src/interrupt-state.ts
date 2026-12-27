import { useSyncExternalStore } from "react";
import type { Back } from "./turn-line";

/**
 * Hand-off between the HITL choice widget and the send adapter.
 *
 * Answering an interrupt IS a user turn: the widget stages the structured
 * answer here, then appends a plain user message ("Approve") to the thread.
 * The adapter's next run finds the staged answer and POSTs it to the
 * interrupt-resolve endpoint instead of the chat endpoint, so the resumed
 * workflow streams into a brand-new assistant message (thinking indicator,
 * collapsible node trail, result text), exactly like any other turn.
 *
 * One staged answer per thread: FlowDrop allows a single pending interrupt
 * per session, and the stage is consumed by the very next run.
 *
 * What became of it is kept per card: "Approved" is only said once the server
 * has it, and an answer that did not get there opens the card again.
 */

export type StagedInterruptAnswer = {
  uuid: string;
  response: string | string[] | boolean;
  number: string;
};

const staged = new Map<string, StagedInterruptAnswer>();

export type AnswerState = { state: "sending" | "accepted"; label: string; declined: boolean } | { state: "back"; reason: string };
const answers = new Map<string, AnswerState>();
const listeners = new Set<() => void>();
function note(uuid: string, state: AnswerState): void {
  answers.set(uuid, state);
  for (const l of [...listeners]) l();
}

/** Stage an answer for the thread's next run (called by the widget on click). */
export function stageInterruptAnswer(threadId: string, answer: StagedInterruptAnswer, shown: { label: string; declined: boolean }): void {
  staged.set(threadId, answer);
  note(answer.uuid, { state: "sending", ...shown });
}

/** Consume the staged answer, if any (called by the adapter at run start). */
export function takeStagedInterruptAnswer(threadId: string): StagedInterruptAnswer | undefined {
  const answer = staged.get(threadId);
  staged.delete(threadId);
  return answer;
}

/** The server has it, it came back, or nobody knows. */
export function answerWent(uuid: string, how: "accepted" | "unsure" | Back): void {
  const now = answers.get(uuid);
  if (how === "accepted") return void (now?.state === "sending" && note(uuid, { ...now, state: "accepted" }));
  if (how === "unsure") return note(uuid, { state: "back", reason: "We don’t know if your answer arrived. Answer again if the question is still open." });
  const why = how.reason ?? (how.why === "busy" ? "The assistant is still busy. Answer again in a moment." : how.why === "stopped" ? "Stopped before it began." : "Your answer did not reach the server.");
  note(uuid, { state: "back", reason: `Not sent. ${why}` });
}

export const useAnswer = (uuid: string): AnswerState | undefined =>
  useSyncExternalStore(
    (cb) => {
      listeners.add(cb);
      return () => void listeners.delete(cb);
    },
    () => answers.get(uuid),
  );
