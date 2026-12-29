import { useCallback, useEffect, useRef, useState, useSyncExternalStore } from "react";
import type { ChangeEvent } from "react";
import { ArrowLeftIcon, Button, CheckIcon, PanelBar, RotateCcwIcon, SpinnerIcon, TrashIcon, UploadIcon, Notice, LoadingState, useRailInert } from "@console/kit";
import {
  agentsForStudio,
  capabilityAvailable,
  clearPendingAlt,
  clearPendingName,
  consoleNav,
  deleteMedia,
  mediaUsage,
  getEditSource,
  getMediaDetail,
  getPendingAlt,
  getPendingName,
  mediaVersion,
  replaceMediaFile,
  replaceOriginalWithCurrent,
  roomVersion,
  saveMediaMetadata,
  subscribeMedia,
  subscribeRoom,
  acceptOf,
  guardedLeave,
  setPageDirty,
} from "@console/sdk";
import { FocalPicker, type Focal } from "./focal-picker";

/**
 * The Media studio's editor rail — the NON-AI way to edit one image-media item.
 *
 * The right-hand rail of the split-pane (the image preview is the centre canvas):
 * a plain form to rename, retitle its alt text, and replace the underlying file.
 * No agent required — this is the always-available human path, exactly as
 * PageStudio is for pages (DECISIONS 0144). The OPTIONAL Nano Banana chat rail
 * (Phase 2) attaches as the studio's left rail once an image provider is
 * configured; this rail is unchanged by it.
 *
 * Reads/writes the open item through media-state; name and alt save independently
 * (matching the backend, which only writes the keys it's sent). Replacing the file
 * keeps the same `media:<id>` token, so every page embedding it updates in place.
 */
export function MediaStudio({ onClose: _onClose }: { onClose: () => void }) {
  // Off-screen sheet (≤1099px, closed) → out of the tab order (audit N1).
  const railInert = useRailInert();
  const detail = useSyncExternalStore(subscribeMedia, getMediaDetail);
  // Also track a monotonic store version so an out-of-band store change that leaves
  // `detail`'s reference intact — e.g. an AI alt suggestion staged for the open item
  // — still re-renders this rail (getMediaDetail alone would bail on the same ref).
  const version = useSyncExternalStore(subscribeMedia, mediaVersion);
  // Room-reactive: shelf ↔ item navigation keeps the same studio (no remount),
  // so the shelf/new-image hint branches must re-read the room when it changes.
  useSyncExternalStore(subscribeRoom, roomVersion);
  const [name, setName] = useState(detail?.name ?? "");
  const [alt, setAlt] = useState(detail?.alt ?? "");
  const [focal, setFocal] = useState<Focal | null>(detail?.focal ?? null);
  const [saving, setSaving] = useState(false);
  const [replacing, setReplacing] = useState(false);
  const [saved, setSaved] = useState(false);
  const [busy, setBusy] = useState<null | "delete" | "replace-original">(null);
  const [error, setError] = useState<string | null>(null);
  const fileInput = useRef<HTMLInputElement>(null);
  // Reset the form baseline when a DIFFERENT item loads (not on same-item saves).
  const loadedId = useRef(detail?.id);

  useEffect(() => {
    // Closed: what was typed and not saved is gone, also when the same item opens again.
    if (!detail) loadedId.current = undefined;
    if (detail && detail.id !== loadedId.current) {
      loadedId.current = detail.id;
      setName(detail.name);
      setAlt(detail.alt);
      setFocal(detail.focal ?? null);
      setSaved(false);
      setError(null);
    }
  }, [detail]);

  // A replaced file comes back with its own focus point (the new picture starts
  // centred); follow it rather than keep the old picture's point as an edit.
  const loadedPreview = useRef(detail?.preview);
  useEffect(() => {
    if (detail && detail.preview !== loadedPreview.current) {
      loadedPreview.current = detail.preview;
      setFocal(detail.focal ?? null);
    }
  }, [detail]);

  // Apply an AI alt-text suggestion staged for the OPEN item: drop it into the alt
  // field (which makes the form dirty → Save lights up), then consume it. The human
  // reviews and Saves — the AI never persists it. Keyed on `version` so it fires when
  // the suggestion arrives, not only when a new item loads.
  useEffect(() => {
    const pending = getPendingAlt();
    if (pending && detail && pending.id === String(detail.id)) {
      setAlt(pending.alt);
      setSaved(false);
      clearPendingAlt();
    }
  }, [version, detail]);

  // The naming twin: an AI name suggestion staged for the OPEN item drops into the
  // Name field (dirty, unsaved) for the human to review + Save — never persisted.
  useEffect(() => {
    const pending = getPendingName();
    if (pending && detail && pending.id === String(detail.id)) {
      setName(pending.name);
      setSaved(false);
      clearPendingName();
    }
  }, [version, detail]);

  // "Replace original" is offered only when the open item is a generated EDIT result
  // (it was made by editing another image) — that source is what gets overwritten.
  const editSource = getEditSource();
  const canReplaceOriginal = !!detail && !!editSource && editSource.id === detail.id;

  const focalMoved =
    !!detail && !!focal && !!detail.focal && (focal.x !== detail.focal.x || focal.y !== detail.focal.y);
  const dirty = !!detail && (name.trim() !== detail.name.trim() || alt.trim() !== detail.alt.trim() || focalMoved);
  // What is typed lives only in this form: every way off it asks first.
  const leaves = detail?.name || "This picture";
  useEffect(() => setPageDirty(dirty, dirty ? `“${leaves}”` : null), [dirty, leaves]);
  useEffect(() => () => setPageDirty(false), []);
  // The SHELF (browse) room and the id-less "new image" room have nothing loaded
  // yet — their hints invite a pick / a prompt rather than a skeleton that
  // never fills.
  const room = consoleNav.room();
  const isShelfRoom = room.kind === "shelf";
  const isNewImageRoom = room.kind === "media" && room.id == null;
  // The shelf hint only offers "ask the chat for a new image" when this install
  // can actually DRAW. It used to ask whether the media agent existed at all —
  // true while the server dropped that agent for an unbound image role, and
  // wrong the moment it stopped (the room is now always in the catalog: a rail
  // whose only capability is words still earns its place). The capability answer
  // is the same one `generate_image` checks, so the invitation cannot outlive the
  // tool.
  const canGenerate =
    agentsForStudio("media").length > 0 && capabilityAvailable("draw");

  // What an answer says belongs to the picture it was asked for, not to the one
  // opened meanwhile.
  const isOpen = (id: string | undefined) => getMediaDetail()?.id === id;

  const save = useCallback(async () => {
    if (!detail || !dirty) return;
    setSaving(true);
    setError(null);
    try {
      await saveMediaMetadata({ name: name.trim(), alt: alt.trim(), ...(focalMoved ? { focal } : {}) });
      if (!isOpen(detail.id)) return;
      setSaved(true);
      window.setTimeout(() => setSaved(false), 1400);
    } catch (e) {
      if (isOpen(detail.id)) setError(e instanceof Error ? e.message : String(e));
    } finally {
      setSaving(false);
    }
  }, [detail, dirty, name, alt, focal, focalMoved]);

  const onReplace = useCallback(async (file: File) => {
    const id = getMediaDetail()?.id;
    setReplacing(true);
    setError(null);
    try {
      await replaceMediaFile(file);
    } catch (e) {
      if (isOpen(id)) setError(e instanceof Error ? e.message : String(e));
    } finally {
      setReplacing(false);
    }
  }, []);

  const onFile = (e: ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    if (file) void onReplace(file);
    e.target.value = "";
  };

  const onDelete = useCallback(async () => {
    if (!detail) return;
    setBusy("delete");
    setError(null);
    try {
      const { placements, lockedDrafts } = await mediaUsage();
      // Another image may have been opened while this was asked.
      if (!isOpen(detail.id)) return;
      if (placements.length > 0) {
        throw new Error(`This image is still used, so it can’t be deleted. Remove it from these first: ${placements.join(", ")}.`);
      }
      const locked = lockedDrafts.length > 0 ? ` It also disappears from locked drafts of: ${lockedDrafts.join(", ")}.` : "";
      if (!window.confirm(`Delete “${detail.name}”? This can’t be undone.${locked}`)) return;
      if (!(await deleteMedia())) return;
      // The item is gone — back to the shelf (the family's browse room).
      consoleNav.enterRoom({ kind: "shelf" });
    } catch (e) {
      if (isOpen(detail.id)) setError(e instanceof Error ? e.message : String(e));
    } finally {
      // The rail stays mounted: the next image opened must not find it busy.
      setBusy(null);
    }
  }, [detail]);

  const onReplaceOriginal = useCallback(async () => {
    if (!canReplaceOriginal) return;
    if (!window.confirm("Replace the original image with this edit? Every page using the original updates.")) return;
    const id = getMediaDetail()?.id;
    setBusy("replace-original");
    setError(null);
    try {
      await replaceOriginalWithCurrent();
      if (!isOpen(id)) return;
      setSaved(true);
      window.setTimeout(() => setSaved(false), 1400);
    } catch (e) {
      if (isOpen(id)) setError(e instanceof Error ? e.message : String(e));
    } finally {
      setBusy(null);
    }
  }, [canReplaceOriginal]);

  return (
    <section
      className="ain-studio__rail ain-media-studio"
      aria-label="Edit media"
      data-testid="studio-rail"
      inert={railInert}
      data-studio="media"
    >
      <PanelBar
        title="Edit image"
        actions={
          <>
            {/* On the shelf the Library IS the centre canvas — no way "back". */}
            {!isShelfRoom && (
              <Button
                type="button"
                onClick={() => guardedLeave(() => consoleNav.enterRoom({ kind: "shelf" }))}
                title="Back to the Library"
              >
                <ArrowLeftIcon />
                Library
              </Button>
            )}
            <Button
              type="button"
              variant="primary"
              onClick={() => void save()}
              disabled={!dirty || saving}
              title={dirty ? "Save your changes" : "No unsaved changes"}
            >
              {saving ? <SpinnerIcon className="ain-spin" /> : saved ? <CheckIcon /> : null}
              <span>{saved ? "Saved" : "Save"}</span>
            </Button>
          </>
        }
      />

      {!detail ? (
        isShelfRoom || isNewImageRoom ? (
          <p className="ain-studio__hint">
            {isShelfRoom
              ? `Pick something from the shelf — it opens here to rename, describe, or replace.${
                  canGenerate ? " Or ask the chat for a new image." : ""
                }`
              : "Generate an image in the chat, then rename it, edit its alt text, or replace the file here."}
          </p>
        ) : (
          <LoadingState variant="fields" label="Loading the image" />
        )
      ) : (
        <div className="ain-media-studio__body">
          {error && <Notice tone="error" panel>{error}</Notice>}

          <label className="ain-field">
            <span className="ain-field__label">Name</span>
            <input
              className="ain-field__input"
              value={name}
              onChange={(e) => setName(e.target.value)}
              placeholder="A short name for this image"
            />
          </label>

          <label className="ain-field">
            <span className="ain-field__label">Alt text</span>
            <textarea
              className="ain-field__input ain-field__textarea"
              value={alt}
              onChange={(e) => setAlt(e.target.value)}
              rows={3}
              placeholder="Describe the image for screen readers and SEO"
            />
          </label>

          {detail.may_change && focal && (
            <FocalPicker src={detail.preview} value={focal} onChange={(next) => { setFocal(next); setSaved(false); }} />
          )}

          {detail.may_change ? (
            <div className="ain-field">
              <span className="ain-field__label">File</span>
              <Button
                type="button"
                className="ain-media-studio__replace"
                onClick={() => fileInput.current?.click()}
                disabled={replacing}
                title="Replace the image file (keeps the same token — every page using it updates)"
              >
                {replacing ? <SpinnerIcon className="ain-spin" /> : <UploadIcon />}
                <span>{replacing ? "Replacing…" : "Replace file"}</span>
              </Button>
              <span className="ain-field__hint">
                Swaps the picture while keeping the same reference, so pages using it update automatically.
              </span>
            </div>
          ) : (
            <p className="ain-field__hint">
              You can change the name and alt text. Replacing the picture needs more rights than your account has.
            </p>
          )}

          {detail.may_change && canReplaceOriginal && (
            <div className="ain-field">
              <span className="ain-field__label">Original image</span>
              <Button
                type="button"
                className="ain-media-studio__replace"
                onClick={() => void onReplaceOriginal()}
                disabled={busy !== null}
                title="Overwrite the image this was edited from with this version (keeps its token)"
              >
                {busy === "replace-original" ? <SpinnerIcon className="ain-spin" /> : <RotateCcwIcon />}
                <span>{busy === "replace-original" ? "Replacing…" : "Replace original with this"}</span>
              </Button>
              <span className="ain-field__hint">
                Applies this edit onto the image you started from, so pages already using it update in place.
              </span>
            </div>
          )}

          {detail.may_delete && (
            <div className="ain-field ain-media-studio__danger">
              <span className="ain-field__label">Delete</span>
              <Button
                type="button"
                className="ain-media-studio__delete"
                onClick={() => void onDelete()}
                disabled={busy !== null}
                title="Delete this image"
              >
                {busy === "delete" ? <SpinnerIcon className="ain-spin" /> : <TrashIcon />}
                <span>{busy === "delete" ? "Deleting…" : "Delete image"}</span>
              </Button>
              <span className="ain-field__hint">
                Removes this image for good. Not possible while a page, block, the logo or the header and footer still use it.
              </span>
            </div>
          )}
        </div>
      )}

      <input ref={fileInput} type="file" accept={acceptOf("picture")} hidden onChange={onFile} />
    </section>
  );
}
