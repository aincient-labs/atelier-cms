/**
 * Edits of an answer that are on their way onto a page nobody saved yet
 * (docs/chat-turns.md). The page studio applies them with a request of its own
 * after the answer has ended; a message that leaves before would show the
 * assistant the page without them. The same when a conversation is opened again
 * and its page is built from the edits it holds.
 */

/** Whoever should apply them may never come, say because the person left. */
const AT_MOST_MS = 15_000;

const waiting = new Map<string, { conversation: string; timer: ReturnType<typeof setTimeout> }>();
const listeners = new Set<() => void>();

/** An answer in this conversation brought edits, under the id of their card. */
export function expectEdits(card: string, conversation: string): void {
  clearTimeout(waiting.get(card)?.timer);
  waiting.set(card, { conversation, timer: setTimeout(() => editsLanded(card), AT_MOST_MS) });
}

/** They are on the page, or never will be. */
export function editsLanded(card: string): void {
  const edits = waiting.get(card);
  if (!edits) return;
  clearTimeout(edits.timer);
  waiting.delete(card);
  for (const l of [...listeners]) l();
}

export const editsPending = (conversation: string | undefined): boolean => [...waiting.values()].some((w) => w.conversation === conversation);

export function subscribeEdits(cb: () => void): () => void {
  listeners.add(cb);
  return () => void listeners.delete(cb);
}
