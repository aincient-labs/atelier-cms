import { useSyncExternalStore } from "react";
import { missingFor, type Missing } from "./kit/use-load";
import { fetchThreads, type ThreadSummary } from "./threads-api";

/**
 * The list of conversations, however long it takes: the chat library asks once,
 * and takes "no answer" for "there are none". So it is not told of a failure; for
 * it the list is still loading, and whoever waits for the list (a link to a
 * conversation) goes on when it is there. The sidebar says what is wrong.
 */
const AGAIN_MS = 10_000;

let missing: Missing | null = null;
const listeners = new Set<() => void>();
function set(next: Missing | null): void {
  missing = next;
  for (const fn of listeners) fn();
}

export async function loadThreads(): Promise<ThreadSummary[]> {
  for (;;) {
    try {
      const threads = await fetchThreads();
      set(null);
      return threads;
    } catch (e) {
      await new Promise<void>((next) => {
        const why = missingFor(e, () => go());
        // Refused: only somebody signing in, or a change of rights, helps.
        const timer = why.onRetry ? setTimeout(() => go(), AGAIN_MS) : undefined;
        const go = (): void => {
          clearTimeout(timer);
          window.removeEventListener("online", go);
          window.removeEventListener("focus", go);
          next();
        };
        window.addEventListener("online", go);
        window.addEventListener("focus", go);
        set(why);
      });
    }
  }
}

/** Why the list is not there, or null. */
export const useThreadsMissing = (): Missing | null =>
  useSyncExternalStore((fn) => {
    listeners.add(fn);
    return () => listeners.delete(fn);
  }, () => missing);
