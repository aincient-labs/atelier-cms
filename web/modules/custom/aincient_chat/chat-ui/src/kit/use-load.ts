import { useCallback, useEffect, useRef, useState } from "react";
import type { DependencyList } from "react";
import { NotDone } from "../ask";

/** Why something is not there, for a {@link FailedState}: `<FailedState {...missing}>`. */
export type Missing = { reason: string; onRetry?: () => void };

/** `again` is left out where the server refused: the same question gets the same answer. */
export function missingFor(e: unknown, again: () => void): Missing {
  const refused = e instanceof NotDone && e.said.kind === "refused" && !e.said.signedOut && e.said.status !== 429;
  return { reason: e instanceof Error ? e.message : String(e), ...(refused ? {} : { onRetry: again }) };
}

/**
 * Get what a pane, rail or list shows: `read` it, then `take` it. Only the last
 * reading counts, and none after the pane is gone. While `missing` is set the
 * content is not known: show a `FailedState`, never "nothing here yet". It is
 * read again when `deps` change, by "Try again", by `reload()`, and by itself
 * once the browser is back online.
 */
export function useLoad<T>(read: (signal: AbortSignal) => Promise<T>, take: (data: T) => void, deps: DependencyList, wait = 0): { missing: Missing | null; loading: boolean; reload: () => void } {
  const [missing, setMissing] = useState<Missing | null>(null);
  const [loading, setLoading] = useState(true);
  const [round, setRound] = useState(0);
  const reload = useCallback(() => setRound((n) => n + 1), []);
  const now = useRef({ read, take });
  now.current = { read, take };

  useEffect(() => {
    const gone = new AbortController();
    setLoading(true);
    setMissing((m) => m && { reason: "Trying again…" });
    const start = () =>
      now.current
        .read(gone.signal)
        .then((data) => {
          if (gone.signal.aborted) return;
          setMissing(null);
          setLoading(false);
          now.current.take(data);
        })
        .catch((e) => {
          if (gone.signal.aborted) return;
          setMissing(missingFor(e, reload));
          setLoading(false);
        });
    const timer = wait > 0 ? window.setTimeout(start, wait) : void start();
    return () => {
      window.clearTimeout(timer);
      gone.abort();
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [...deps, round]);

  const again = missing?.onRetry;
  useEffect(() => {
    if (!again) return;
    window.addEventListener("online", again);
    return () => window.removeEventListener("online", again);
  }, [again]);

  return { missing, loading, reload };
}
