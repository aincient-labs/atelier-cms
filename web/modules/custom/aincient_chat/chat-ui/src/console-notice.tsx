import { useSyncExternalStore } from "react";
import { IconButton } from "./kit/button";
import { XIcon } from "./kit/icons";
import { TakenBack } from "./undo";

/**
 * One sentence for the person about something done from a place that is gone by
 * then: a menu, a conversation they left. What has a place of its own is said there.
 */
let said = "";
const listeners = new Set<() => void>();

export function tell(sentence: string): void {
  said = sentence;
  for (const fn of listeners) fn();
}

/** For a `catch`: "<what did not work>. <why>". */
export const tellFailed = (what: string) => (e: unknown): void => {
  if (e instanceof TakenBack) return void (e.message && tell(e.message));
  tell(`${what} ${e instanceof Error ? e.message : ""}`.trim());
};

export function ConsoleNotice() {
  const text = useSyncExternalStore((fn) => {
    listeners.add(fn);
    return () => listeners.delete(fn);
  }, () => said);
  return (
    <div role="alert">
      {text && (
        <div className="ain-signedout">
          <span>{text}</span>
          <IconButton label="Close" onClick={() => tell("")}>
            <XIcon />
          </IconButton>
        </div>
      )}
    </div>
  );
}
