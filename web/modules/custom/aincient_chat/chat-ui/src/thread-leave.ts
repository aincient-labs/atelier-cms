import { useEffect, useSyncExternalStore } from "react";

/**
 * The thread a committed navigation is leaving, until the runtime opens the next
 * one (motion system 0579): what doesn't continue onto the next screen leaves
 * with the click instead of lingering.
 *
 * A room change commits at once, but assistant-ui only moves its main thread
 * after it has mounted the next thread's runtime — a few hundred ms in which the
 * transcript still shows the conversation we left, then drops it. The console
 * marks the old thread as leaving at commit (console-nav `commitThreadSwitch`,
 * and the panel's New chat button) and the chat panel hides its transcript and
 * title, in the click's own frame, while the runtime still points at it. The
 * next thread then arrives into an empty panel.
 *
 * The mark compares local ids, so it ends by itself the moment the runtime moves;
 * the timeout only covers a switch that never lands (a failed switch is
 * swallowed in the facade), so the panel can never stay blank.
 */

/** Long past any real switch; only a lost one waits this out. */
export const LEAVE_TIMEOUT_MS = 3000;

let leaving: string | null = null;
let timer: ReturnType<typeof setTimeout> | null = null;
const listeners = new Set<() => void>();

function set(next: string | null): void {
  if (leaving === next) return;
  leaving = next;
  if (timer) clearTimeout(timer);
  timer = next === null ? null : setTimeout(() => set(null), LEAVE_TIMEOUT_MS);
  for (const l of listeners) l();
}

/**
 * Mark `id` (the open thread's LOCAL id) as leaving. Call it only when the switch
 * really moves to another thread: a switch to the open thread, or to a fresh one
 * from a fresh one, is a no-op in the runtime and would leave the mark to time out.
 */
export function markThreadLeaving(id: string): void {
  set(id);
}

/** Drop the mark (the runtime has moved, or a test resets). */
export function clearThreadLeaving(): void {
  set(null);
}

/** The thread being left, read now. */
export function threadLeaving(): string | null {
  return leaving;
}

function subscribe(cb: () => void): () => void {
  listeners.add(cb);
  return () => listeners.delete(cb);
}

/**
 * Whether the switch a navigation committed is the thread to go to, given where
 * the runtime is now: false when it would stay put (same thread, or new → new).
 */
export function switchMoves(
  current: { id: string; remoteId?: string | undefined; status: string },
  target: string | null,
): boolean {
  if (target === null) return current.status !== "new";
  return target !== current.id && target !== current.remoteId;
}

/**
 * True while the panel still shows the thread a navigation is leaving. Clears
 * the mark once the runtime's active thread is another one.
 */
export function useThreadLeaving(activeId: string): boolean {
  const l = useSyncExternalStore(subscribe, threadLeaving, threadLeaving);
  const isLeaving = l !== null && l === activeId;
  useEffect(() => {
    if (l !== null && l !== activeId) set(null);
  }, [l, activeId]);
  return isLeaving;
}
