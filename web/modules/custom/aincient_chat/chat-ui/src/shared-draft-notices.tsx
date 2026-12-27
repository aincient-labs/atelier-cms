import { useState, useSyncExternalStore } from "react";
import { Button } from "./kit/button";
import { viewLockedDrafts } from "./locked-drafts";
import { useDraftRoom } from "./draft-room";
import { getPageDraft, hasTitle, type SharedRecordError } from "./page-state";
import { isOldTab, passes } from "./draft-words";
import { StudioMessages } from "./kit/studio-ui";
import { WatchingNotice } from "./who-is-writing";
import { textAt, type Offer } from "./draft-ops";
import type { DraftRefusal, DraftState } from "./draft-sync";

/** Where the open document's shared draft stands; null when it has none here. */
export function useSharedDraft(): DraftState | null {
  const room = useDraftRoom();
  return useSyncExternalStore(room.subscribeSharedDraft, room.getSharedDraft);
}

/** Whether the person may change the page in it now. */
export function canWriteShared(draft: DraftState | null): boolean {
  return draft === null || (draft.status !== "stopped" && draft.status !== "watching");
}

/** Why nothing goes on: the last changes do not get through. Else null. */
export const notThrough = (draft: DraftState | null): string | null =>
  draft?.status === "retrying" ? draft.reason || "Your last changes are not shared yet. Trying again…" : null;

/** The shared draft in one line, for the studio's status row; null when there
 *  is nothing to add to what the row says anyway (nothing changed, or a notice
 *  below says it). `untitled`: a page whose title was emptied. */
export function sharedDraftLine(draft: DraftState, dirty: boolean, untitled = !hasTitle(getPageDraft())): string | null {
  if (draft.status === "stopped") return "Editing is paused, see above";
  if (draft.status === "watching") return "You can only watch right now";
  if (draft.status === "saving") return "Sharing your changes…";
  if (draft.status === "refused" && draft.code === "choose") return "One of your texts is not shared yet, see above";
  if (draft.status === "retrying") return notThrough(draft);
  if (draft.status === "saved" && dirty && untitled) return "A page needs a title: the last one stays until you type a new one";
  if (draft.status === "saved" && dirty) return "All changes shared · not saved as a version yet";
  return null;
}

/** A refused edit in the person's own words, all of them: this is the last place
 *  they can be copied from. */
function refusedText({ reason, text, page, lead = "Not in the draft:" }: DraftRefusal, noun: string): string {
  const where = page === undefined ? "" : noun !== "page" ? `On the ${noun} you left: ` : page ? `On “${page}”: ` : "On the page you left: ";
  return `${where}${reason}${text.length > 0 ? `${lead && " "}${lead} “${text.join("”, “")}”.` : ""}`;
}

/** Somebody else's text where the person has their own (0652). */
function offeredText({ path, theirs, by }: Offer): string {
  const words = textAt(path, theirs).join(" ");
  return `${by ?? "Somebody else"} changed this text while you did. Yours is not shared until you choose. ${words ? `Theirs: “${words}”` : "Theirs is another choice or picture."}`;
}

/**
 * What needs the person's attention on a shared draft: edits that did not get
 * in, a draft that stopped (locked, paused, not in this language), and a page
 * that was also changed outside the draft. Both page studios show it above the
 * editor; nothing while all is well.
 */
export function SharedDraftNotices({
  recordError,
  onUpdated,
}: {
  /** Why the draft could not be saved as a version. */
  recordError: SharedRecordError | null;
  /** The page's newer values are in the draft now; `dropped` replaced the draft's. */
  onUpdated: (dropped: number) => void;
}) {
  const room = useDraftRoom();
  const draft = useSharedDraft();
  const refusals = useSyncExternalStore(room.subscribeSharedDraft, room.getDraftRefusals);
  const offers = useSyncExternalStore(room.subscribeSharedDraft, room.getOffers);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  if (!draft && refusals.length === 0) return null;

  const run = (work: () => Promise<unknown>) => () => {
    setBusy(true);
    setError(null);
    work()
      .catch((e: unknown) => setError(e instanceof Error ? e.message : String(e)))
      .finally(() => setBusy(false));
  };
  const row = (key: string, message: string, action?: { label: string; run: () => void }, extra?: { label: string; run: () => void }) => (
    <div key={key} className="ain-studio__conflict" role="alert">
      <span className="ain-studio__conflictmsg">{message}</span>
      <div className="ain-studio__confirmbtns">
        {action && (
          <Button variant="primary" onClick={action.run} disabled={busy}>
            {action.label}
          </Button>
        )}
        {extra && <Button onClick={extra.run}>{extra.label}</Button>}
      </div>
    </div>
  );

  return (
    <StudioMessages>
      {draft?.status === "stopped" &&
        (draft.code === "unwritten"
          ? row("stopped", "This page has no version in this language yet.", { label: "Create translation", run: run(room.translate) })
          : row(
              "stopped",
              draft.code === "locked" ? `${draft.reason} What was written in it is not in the current draft, but you can still read and copy it.` : `${draft.reason || "This draft can’t be edited right now."}${passes(draft.code) && room.sharedEditsPending() ? " What you typed last is not in it yet. It is kept here, and goes into the draft then." : ""}`,
              draft.code === "locked"
                ? { label: "Open the current draft", run: run(room.reopenSharedDraft) }
                : draft.code === "unreadable"
                  ? { label: "Start a new draft", run: run(room.replaceUnreadableDraft) }
                : isOldTab(draft.code)
                  ? { label: "Load the page again", run: () => window.location.reload() }
                  : { label: "Try again", run: run(room.reopenSharedDraft) },
              draft.code === "locked" ? { label: "View this draft", run: () => viewLockedDrafts(draft.draft) } : undefined,
            ))}
      {draft?.status === "watching" && <WatchingNotice unsent={room.sharedEditsPending()} />}
      {draft?.status === "refused" && draft.code !== "choose" && row("refused", `Your last change is not in the shared draft: ${draft.reason}`)}
      {offers.map((offer) =>
        row(
          `offer${offer.path}${offer.theirs}`,
          offeredText(offer),
          { label: "Keep mine", run: () => room.chooseText(offer, true) },
          { label: "Use theirs", run: () => room.chooseText(offer, false) },
        ),
      )}
      {refusals.map((refusal, i) => row(`lost${i}`, refusedText(refusal, room.noun), undefined, { label: "Dismiss", run: () => room.dismissDraftRefusal(refusal) }))}
      {recordError &&
        draft &&
        draft.status !== "stopped" &&
        row(
          "record",
          recordError.message,
          recordError.updateHelps ? { label: `Update from ${room.noun}`, run: run(async () => onUpdated(await room.updateFromPage())) } : undefined,
        )}
      {error && row("error", error)}
    </StudioMessages>
  );
}
