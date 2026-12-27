import type { StudioPhase } from "./contract";

/** How long the console believes `loading: true` without a `ctx.ready()` (named in the contract). */
export const GIVE_UP_MS = 10_000;

/**
 * How far the pack studio on screen is (0647), as it says itself: `mount()` may
 * return `loading: true` and call `ctx.ready()` later. The console reads it into
 * its own phase; nothing waits for it, and a studio that never says it is ready
 * is taken for ready after {@link GIVE_UP_MS}.
 */
let loading = false;
let timer: ReturnType<typeof setTimeout> | undefined;
const listeners = new Set<() => void>();

export function setPackLoading(next: boolean, name = ""): void {
  clearTimeout(timer);
  if (next) {
    timer = setTimeout(() => {
      console.warn(`[atelier] The ${name} studio said it is loading and never called ctx.ready().`);
      setPackLoading(false);
    }, GIVE_UP_MS);
  }
  if (next === loading) return;
  loading = next;
  listeners.forEach((cb) => cb());
}

export function isPackLoading(): boolean {
  return loading;
}

export function subscribePackLoading(cb: () => void): () => void {
  listeners.add(cb);
  return () => void listeners.delete(cb);
}

/** The phase, in the words of a studio that is already mounted. `leaving`: for
 *  another room; the console also navigates when a room gets its conversation. */
export function packPhase(leaving: boolean): StudioPhase {
  if (leaving) return "leaving";
  return loading ? "loading" : "ready";
}
