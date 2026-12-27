import { Button } from "./kit/button";
import { Dialog } from "./kit/dialog";
import type { GoingLive } from "./page-state";

/**
 * The step before a page goes live or to review (0653, 0654): what changes for
 * visitors, who changed it, and yes or not yet. The studio reads the list; this
 * shows it. While it is read the promise is off, so nobody says yes unseen.
 */
export function GoingLiveDialog({
  asking,
  docNoun,
  verb,
  live,
  list,
  waiting = null,
  advice = [],
  again,
  onYes,
  onClose,
}: {
  asking: boolean;
  docNoun: "page" | "block" | "brand";
  /** What the button says: "Publish", "Submit for review". */
  verb: string;
  /** It lands on the live site; else somebody looks at it first. */
  live: boolean;
  /** Null while it is read. */
  list: GoingLive | null;
  /** Why reading it takes long. */
  waiting?: string | null;
  /** What to think of before it goes live. */
  advice?: string[];
  /** Shown before, and changed since. */
  again: boolean;
  onYes: () => void;
  onClose: () => void;
}) {
  const heading = !list
    ? (waiting ?? "Comparing with the live version…")
    : list.first
      ? `Nothing of this ${docNoun} is live yet.${list.changes.length === 0 ? "" : live ? " This goes live:" : " This is on it:"}`
      : list.changes.length === 0
        ? "Visitors see no difference: nothing on it changed since it went live."
        : live
          ? `This changes on the live ${docNoun}:`
          : `This goes to review. What changes on the live ${docNoun} once it is approved:`;
  return (
    <Dialog
      open={asking}
      onOpenChange={(open) => !open && onClose()}
      className="ain-goinglive"
      title={`${verb}?`}
      description={heading}
      actions={
        <>
          <Button onClick={onClose}>Not yet</Button>
          <Button variant="primary" onClick={onYes} disabled={!list}>
            {verb}
          </Button>
        </>
      }
    >
      {again && <p className="ain-goinglive__again" role="status">It was changed while you looked. This is the list as it is now.</p>}
      {list && list.changes.length > 0 && (
        <ul className="ain-goinglive__list" tabIndex={0} aria-label="Changes">
          {list.changes.map((change, i) => (
            <li key={i}>
              <span className="ain-goinglive__label">{change.label}</span>
              {change.text && <span className="ain-goinglive__text">{change.text}</span>}
              {change.gone && (
                <span className="ain-goinglive__gone">
                  <span>Removed:</span> <del>{change.gone}</del>
                </span>
              )}
              {change.by.length > 0 && <span className="ain-goinglive__by">{change.by.join(", ")}</span>}
            </li>
          ))}
        </ul>
      )}
      {advice.length > 0 && (
        <div className="ain-goinglive__advice" role="note">
          <strong>Hard to read</strong>
          <ul>
            {advice.map((line) => (
              <li key={line}>{line}</li>
            ))}
          </ul>
        </div>
      )}
      {list && list.others.length > 0 && <p className="ain-goinglive__by">Also took part: {list.others.join(", ")}</p>}
    </Dialog>
  );
}
