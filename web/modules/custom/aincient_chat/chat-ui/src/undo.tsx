import { useSyncExternalStore } from "react";
import { Button, IconButton } from "./kit/button";
import { XIcon } from "./kit/icons";

/** How long something can be taken back. */
export const UNDO_MS = 10_000;

/** Taken back by the person: nothing was done. With words, something about that went wrong. */
export class TakenBack extends Error {}

type Offer = { sentence: string; go: () => void; back: () => void };
let offer: Offer | null = null;
let timer: ReturnType<typeof setTimeout> | undefined;
const listeners = new Set<() => void>();

function show(next: Offer | null): void {
  clearTimeout(timer);
  offer = next;
  Object.assign(at, { pointer: false, focus: false });
  if (next) run();
  for (const fn of listeners) fn();
}

/** Nobody loses the button while the pointer or the keyboard is on it. */
const at = { pointer: false, focus: false };
function run(): void {
  clearTimeout(timer);
  if (!at.pointer && !at.focus) timer = setTimeout(() => offer?.go(), UNDO_MS);
}
const is = (what: keyof typeof at, here: boolean) => (): void => {
  at[what] = here;
  run();
};

/**
 * Says that something is done and waits before it really is. Resolves when it is
 * to be done, throws {@link TakenBack} when the person presses Undo.
 *
 * One at a time: the next one settles the one before. So does leaving the page.
 * What must happen in any case is noted at the server before this is called: a
 * page that closes may not get another word out.
 */
export function undoable(sentence: string): Promise<void> {
  offer?.go();
  return new Promise((resolve, reject) => {
    const end = (settle: () => void) => (): void => {
      window.removeEventListener("pagehide", go);
      show(null);
      settle();
    };
    const go = end(resolve);
    window.addEventListener("pagehide", go);
    show({ sentence, go, back: end(() => reject(new TakenBack())) });
  });
}

export function UndoNotice() {
  const now = useSyncExternalStore((fn) => {
    listeners.add(fn);
    return () => listeners.delete(fn);
  }, () => offer);
  return (
    <div role="status">
      {now && (
        <div className="ain-signedout ain-undo" onPointerEnter={is("pointer", true)} onPointerLeave={is("pointer", false)} onFocus={is("focus", true)} onBlur={is("focus", false)}>
          <span>{now.sentence}</span>
          <Button size="sm" onClick={now.back}>Undo</Button>
          <IconButton label="Close" onClick={now.go}>
            <XIcon />
          </IconButton>
        </div>
      )}
    </div>
  );
}
