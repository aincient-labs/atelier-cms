/**
 * Whether the open page/block draft has unsaved edits — the page studio's local
 * `dirty` verdict, lifted to a module so the SHELL can guard against losing it.
 *
 * A thread switch drops the open document (url-sync clear-on-switch), which throws
 * away an unsaved draft. The switch commits *before* url-sync sees it, so the guard
 * has to run at the switch INITIATORS (the room tree, the thread list, the New/
 * agent-picker buttons) — which live outside the studio and can't read its local
 * `dirty`. So the studio pushes its verdict here and the shell reads it
 * synchronously before switching (studio-navigation.md — dirty-guard follow-up).
 *
 * Deliberately a bare getter/setter, not reactive: the guard consults it once, at
 * click time. The confirm dialog it drives is ordinary React state in the shell.
 * Scope is the page/block studio, the picture open in the Library and a pack's studio (`ctx.setDirty()`, 0647); the
 * brand/globals studios carry their own dirty-confirm on close and are out of scope
 * here.
 */

import { hasUnsavedChrome } from "./chrome-saved";
import { hasQueue } from "./turn-queue";

let dirty = false;
let place: string | null = null;

/** The studio publishes its dirty verdict (and resets to false when it unmounts).
 *  `name`: what has the unsaved changes, when it is not a page. */
export function setPageDirty(next: boolean, name: string | null = null): void {
  dirty = next;
  place = next ? name : null;
}

/** What the question says is about to be lost. */
export function dirtyWords(): string {
  return `${place ?? "This page"} has unsaved changes. ${place ? "Leaving it may lose them: save them" : "Leaving it will discard them: save or publish"} first to keep them.`;
}

/** The shell's question, for the ways off a page that are not a component. */
let guard = (leave: () => void): void => leave();
export function setLeaveGuard(next: (leave: () => void) => void): void {
  guard = next;
}
export function guardedLeave(leave: () => void): void {
  guard(leave);
}

/** Go to another studio from a card in the chat. A custom studio with unsaved
 *  changes is asked about first; `unasked` (the assistant did it, nobody
 *  clicked): it stays open, `go` does not run, and the answer is false. */
export function leaveCustomStudio(go: () => void, unasked = false): boolean {
  const held = holdsCustomStudio();
  if (!held) go();
  else if (!unasked) guardedLeave(go);
  return !held;
}

/** Whether a custom studio with unsaved changes is open. */
export function holdsCustomStudio(): boolean {
  return dirty && place !== null;
}

/** Closing or reloading the tab asks while the open draft, Navigation or Settings
 *  have unsaved edits, or a message has not left; moving about in the console keeps the latter two. The
 *  words are the browser's own. Returns the way to stop asking. */
export function askBeforeUnload(): () => void {
  const ask = (e: BeforeUnloadEvent): void => {
    if (dirty || hasUnsavedChrome() || hasQueue()) e.preventDefault();
  };
  window.addEventListener("beforeunload", ask);
  return () => window.removeEventListener("beforeunload", ask);
}

/** Read synchronously at switch time — true iff the open draft has unsaved edits. */
export function isPageDirty(): boolean {
  return dirty;
}
