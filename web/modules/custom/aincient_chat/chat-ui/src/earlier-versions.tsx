import { useEffect, useState, useSyncExternalStore } from "react";
import { Button } from "./kit/button";
import { Dialog } from "./kit/dialog";
import { Field, Select } from "./kit/field";
import { LoadingState } from "./kit/loading-state";
import { Notice } from "./kit/notice";
import { useDraftRoom } from "./draft-room";
import { moment } from "./draft-words";
import type { EarlierVersion, EarlierVersionContent } from "./shared-draft";
import { canWriteShared, useSharedDraft } from "./shared-draft-notices";
import { injectPreviewScrollbar, interceptPreviewLinks, neutralizePreviewTabbing } from "./preview-nav";

let open = false;
const listeners = new Set<() => void>();
const setOpen = (next: boolean) => {
  open = next;
  listeners.forEach((l) => l());
};
const subscribe = (l: () => void) => {
  listeners.add(l);
  return () => void listeners.delete(l);
};

/** Show the open document's saved versions before the current one. */
export const viewEarlierVersions = (): void => setOpen(true);

/** A version in one line: when, by whom, and what is known of it. */
export const versionLine = (v: EarlierVersion): string => [moment(v.saved), v.by, v.state, v.what].filter(Boolean).join(" · ");

/**
 * The way back (0675): an earlier version goes into the shared draft as an
 * ordinary change. What it would change is read first, and nothing is live
 * before Publish.
 */
export function EarlierVersions() {
  const shown = useSyncExternalStore(subscribe, () => open);
  // Left open while the document goes away: the next one must not inherit it.
  useEffect(() => () => setOpen(false), []);
  return shown ? <EarlierVersionsDialog /> : null;
}

function EarlierVersionsDialog() {
  const room = useDraftRoom();
  const draft = useSharedDraft();
  const [versions, setVersions] = useState<EarlierVersion[] | null>(null);
  const [version, setVersion] = useState<number | null>(null);
  const [content, setContent] = useState<EarlierVersionContent | null>(null);
  const [html, setHtml] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  // Read again: the draft changed since it was looked at.
  const [again, setAgain] = useState(0);
  const fail = (e: unknown) => setError(e instanceof Error ? e.message : String(e));

  useEffect(() => {
    let live = true;
    room.listVersions()
      .then((found) => {
        if (!live) return;
        setVersions(found);
        setVersion(found[0]?.version ?? null);
      })
      .catch((e: unknown) => live && fail(e));
    return () => {
      live = false;
    };
  }, [room]);

  useEffect(() => {
    if (version === null) return;
    let live = true;
    setContent(null);
    setHtml(null);
    room.readVersion(version)
      .then(async (found) => {
        if (!live) return;
        setContent(found);
        const text = await room.picture?.(found.document);
        if (live && text) setHtml(text);
      })
      .catch((e: unknown) => live && fail(e));
    return () => {
      live = false;
    };
  }, [version, room, again]);

  const close = () => setOpen(false);
  const use = () => {
    if (!content) return;
    setBusy(true);
    setError(null);
    room.takeVersion(content)
      .then(close)
      .catch((e: unknown) => {
        fail(e);
        setAgain((n) => n + 1);
      })
      .finally(() => setBusy(false));
  };
  const same = content !== null && content.changes.length === 0;
  return (
    <Dialog
      open
      onOpenChange={(next) => !next && close()}
      className="ain-lockeddrafts"
      title="Earlier versions"
      description={`Put an earlier version of the ${room.noun} into the draft. It replaces what the draft holds now, for everybody who works in it. Nothing goes live until you publish.`}
      closeButton
      actions={
        <>
          <Button onClick={close}>Close</Button>
          <Button variant="primary" onClick={use} disabled={busy || !content || same || !canWriteShared(draft)}>
            {busy ? "Putting it in…" : "Put this version into the draft"}
          </Button>
        </>
      }
    >
      {versions && versions.length > 0 && (
        <Field label="Version">
          <Select
            value={version ?? ""}
            disabled={busy}
            onChange={(e) => {
              setError(null);
              setVersion(Number(e.target.value));
            }}
          >
            {versions.map((v) => (
              <option key={v.version} value={v.version}>
                {versionLine(v)}
              </option>
            ))}
          </Select>
        </Field>
      )}
      {versions?.length === 0 && <p className="ain-lockeddrafts__reason">{`This ${room.noun} has no earlier version yet.`}</p>}
      {error && <Notice tone="error">{error}</Notice>}
      {!canWriteShared(draft) && <p className="ain-lockeddrafts__reason">You can only look right now: somebody else is writing, or the draft is closed.</p>}
      {!error && !content && versions?.length !== 0 && <LoadingState variant="fields" label="Reading the version" />}
      {same && <p className="ain-lockeddrafts__reason">The draft already says the same as this version.</p>}
      {content && !same && (
        <dl className="ain-lockeddrafts__changes" aria-label="What changes in the draft">
          {content.changes.map((c) => (
            <div key={c.label}>
              <dt>{c.label}</dt>
              <dd>{c.text || (c.label === "Section order" ? "Changed" : "Removed or emptied")}</dd>
            </div>
          ))}
        </dl>
      )}
      {html && (
        <iframe
          className="ain-lockeddrafts__page"
          title="The page as it was in this version"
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
