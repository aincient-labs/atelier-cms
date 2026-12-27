/** How long a person waits for something of the shared draft. What they wait
 *  for goes on: typed words are sent until the server has them. */
export const WAITS = {
  /** Leaving a page, for its last words: they arrive all the same. */
  leave: 5_000,
  /** The way into a draft. */
  open: 10_000,
  /** Typed words that something else needs in the draft first. */
  words: 15_000,
  /** An action: save, publish, the pen. */
  action: 30_000,
};

/** The wait is over, and what was waited for is not done yet. */
export class NotYetError extends Error {
  constructor(message = "The server has not answered yet.") {
    super(message);
    this.name = "NotYetError";
  }
}

/**
 * Waits no longer than `ms`. The signal tells the work that nobody waits any
 * more: what has not left by then must not leave later.
 */
export function within<T>(work: (gone: AbortSignal) => Promise<T>, ms: number): Promise<T> {
  const cut = new AbortController();
  return new Promise<T>((resolve, reject) => {
    const timer = setTimeout(() => {
      cut.abort();
      reject(new NotYetError());
    }, ms);
    work(cut.signal)
      .then(resolve, reject)
      .finally(() => clearTimeout(timer));
  });
}

/** Typed words stay out of the shared draft until the person does something. */
export class HeldBackError extends Error {
  constructor(message: string) {
    super(message);
    this.name = "HeldBackError";
  }
}
