/**
 * "The redirects changed outside the room's own forms" — the chat card's Apply
 * (room:D-05) tells the open Redirects room to re-read its lists. One signal,
 * inside this studio's chunk.
 */
const listeners = new Set<() => void>();

export function notifyRedirectsChanged(): void {
  for (const fn of listeners) fn();
}

export function subscribeRedirectsChanged(fn: () => void): () => void {
  listeners.add(fn);
  return () => {
    listeners.delete(fn);
  };
}
