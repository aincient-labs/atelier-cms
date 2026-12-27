import { useEffect, useState, useSyncExternalStore } from "react";
import { Button } from "./kit/button";
import { Dialog } from "./kit/dialog";
import { Field, Select } from "./kit/field";
import { LoadingState } from "./kit/loading-state";
import { Notice } from "./kit/notice";
import { useDraftRoom } from "./draft-room";
import type { LockedDraft, LockedDraftContent } from "./page-state";
import { injectPreviewScrollbar, interceptPreviewLinks, neutralizePreviewTabbing } from "./preview-nav";

/** Which draft the view opens on; null = the newest, undefined = closed. */
let viewing: number | null | undefined;
const listeners = new Set<() => void>();
const setViewing = (next: number | null | undefined) => {
  viewing = next;
  listeners.forEach((l) => l());
};
const subscribe = (l: () => void) => {
  listeners.add(l);
  return () => void listeners.delete(l);
};

/** Show the open page's locked drafts, starting at `draft`. */
export function viewLockedDrafts(draft?: number): void {
  setViewing(draft ?? null);
}

/** How many locked drafts hold unsaved work; for the page's menu. */
export function useLockedDraftCount(): number {
  const room = useDraftRoom();
  return useSyncExternalStore(room.subscribeSharedDraft, room.getLockedDraftCount);
}

/**
 * Locked drafts, to read and copy from (0626): what was changed and never
 * saved as a version, and how the page looked. Nothing here can be edited or
 * put back.
 */
export function LockedDrafts() {
  const at = useSyncExternalStore(subscribe, () => viewing);
  // Left open while the page goes away: the next page must not inherit it.
  useEffect(() => () => setViewing(undefined), []);
  return at === undefined ? null : <LockedDraftsDialog start={at} />;
}

function LockedDraftsDialog({ start }: { start: number | null }) {
  const room = useDraftRoom();
  const [drafts, setDrafts] = useState<LockedDraft[] | null>(null);
  const [draft, setDraft] = useState<number | null>(null);
  const [content, setContent] = useState<LockedDraftContent | null>(null);
  const [html, setHtml] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const fail = (e: unknown) => setError(e instanceof Error ? e.message : String(e));

  useEffect(() => {
    let live = true;
    room.listLockedDrafts()
      .then((found) => {
        if (!live) return;
        setDrafts(found);
        setDraft((found.find((d) => d.draft === start) ?? found[0])?.draft ?? null);
      })
      .catch((e: unknown) => live && fail(e));
    return () => {
      live = false;
    };
  }, [start, room]);

  useEffect(() => {
    if (draft === null) return;
    let live = true;
    setContent(null);
    setHtml(null);
    setError(null);
    room.readLockedDraft(draft)
      .then(async (found) => {
        if (!live) return;
        setContent(found);
        // The texts are what matters; without a picture they still stand.
        const text = await room.picture?.(found.document);
        if (live && text) setHtml(text);
      })
      .catch((e: unknown) => live && fail(e));
    return () => {
      live = false;
    };
  }, [draft, room]);

  const close = () => setViewing(undefined);
  return (
    <Dialog
      open
      onOpenChange={(open) => !open && close()}
      className="ain-lockeddrafts"
      title="Locked drafts"
      description="Changes that were never saved as a version. You can read and copy them here; a locked draft can’t be edited or put back."
      closeButton
      actions={<Button onClick={close}>Close</Button>}
    >
      {drafts && drafts.length > 1 && (
        <Field label="Draft">
          <Select value={draft ?? ""} onChange={(e) => setDraft(Number(e.target.value))}>
            {drafts.map((d) => (
              <option key={d.draft} value={d.draft}>
                {d.reason}
              </option>
            ))}
          </Select>
        </Field>
      )}
      {drafts?.length === 1 && <p className="ain-lockeddrafts__reason">{drafts[0].reason}</p>}
      {drafts?.length === 0 && <p className="ain-lockeddrafts__reason">{`This ${room.noun} has no locked draft with unsaved changes.`}</p>}
      {error && <Notice tone="error">{error}</Notice>}
      {!error && draft !== null && !content && <LoadingState variant="fields" label="Reading the draft" />}
      {content && (
        <dl className="ain-lockeddrafts__changes" aria-label="Unsaved changes">
          {content.changes.map((c) => (
            <div key={c.label}>
              <dt>{c.label}</dt>
              <dd>{c.text || (c.label === "Section order" ? "Changed" : "Changed or removed, no new text")}</dd>
            </div>
          ))}
        </dl>
      )}
      {html && (
        <iframe
          className="ain-lockeddrafts__page"
          title="The page as it was in this draft"
          srcDoc={html}
          onLoad={(e) => {
            const doc = e.currentTarget.contentDocument;
            interceptPreviewLinks(doc);
            injectPreviewScrollbar(doc);
            neutralizePreviewTabbing(doc);
          }}
        />
      )}
    </Dialog>
  );
}
