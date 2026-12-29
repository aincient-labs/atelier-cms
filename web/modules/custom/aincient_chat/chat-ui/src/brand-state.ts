/**
 * Shared working-diff between the brand editor controls and the live preview.
 *
 * The studio rail sets a token override here; the preview iframe subscribes and
 * repaints by writing the value as an inline custom property on its <html> (which
 * beats the page's own :root brand block, so the reskin is instant + ephemeral).
 *
 * Keyed by CSS-var name WITHOUT the leading "--" (e.g. "button-radius"), which is
 * exactly what the manifest's `css_var` field carries and what the preview feeds
 * to style.setProperty("--" + key, value). Nothing here is persisted — this is
 * preview only; saving is a separate write path (the studio's Publish button).
 *
 * Web fonts ride along separately: a preset chosen in the quick picker carries
 * font families that can't be previewed as a CSS var, so they're held here as a
 * pending list and sent on Publish (see brand-studio.tsx). Cleared together with
 * the overrides on discard.
 */

import { createMemoryHistory } from "./sdk/commands";
import type { CommandHistory } from "./sdk/commands";

export type BrandOverrides = Record<string, string>;

/**
 * The whole draft as one value — what the Identity command surface
 * (brand-preview-ops.ts, plans/studio-commands.md P1) reads, replaces and keeps
 * history of. `fonts` is null when nothing is staged.
 */
export type BrandDraft = { tokens: BrandOverrides; fonts: string[] | null };

let current: BrandOverrides = {};
let pendingFonts: string[] | null = null;
const subscribers = new Set<(overrides: BrandOverrides) => void>();
const reloadSubscribers = new Set<() => void>();

function emit(): void {
  for (const cb of subscribers) cb(current);
}

/** Set (or clear, with "") one token override and notify the preview. */
export function setBrandOverride(cssVar: string, value: string): void {
  const next = { ...current };
  if (value === "") delete next[cssVar];
  else next[cssVar] = value;
  current = next;
  emit();
}

/** Drop every override + pending font (revert the preview to the saved brand). */
export function resetBrandOverrides(): void {
  current = {};
  pendingFonts = null;
  emit();
}

/**
 * Stage web fonts to publish alongside the override diff (null clears them).
 *
 * Silent when the list is unchanged: the studio calls this from an effect whose
 * listener copies the overrides into new state, so notifying on every call was a
 * render loop (thousands of commits a second, the logo picker starved — 0563 m0).
 */
export function setPendingFonts(fonts: string[] | null): void {
  const next = fonts && fonts.length ? [...fonts] : null;
  const same =
    next === null ? pendingFonts === null : pendingFonts !== null && next.length === pendingFonts.length && next.every((f, i) => f === pendingFonts![i]);
  if (same) return;
  pendingFonts = next;
  emit();
}

/** A copy of the whole draft (tokens + staged fonts). */
export function getBrandDraft(): BrandDraft {
  return { tokens: { ...current }, fonts: pendingFonts ? [...pendingFonts] : null };
}

/**
 * Replace the whole draft in one step (one notify). The command surface's
 * commit and undo go through here, so a batch repaints the preview once.
 */
export function setBrandDraft(draft: BrandDraft): void {
  current = { ...draft.tokens };
  pendingFonts = draft.fonts && draft.fonts.length ? [...draft.fonts] : null;
  emit();
}

/**
 * Undo history for the draft: one entry per mutating command BATCH (a whole
 * brand_preview apply is one batch), pushed by the Identity command surface.
 * Direct writes above (the rail's sliders, a discard) record nothing — undo
 * restores the draft from before the last batch.
 */
export const brandDraftHistory: CommandHistory<BrandDraft> = createMemoryHistory<BrandDraft>();

/**
 * Forget every undo entry. The studio calls it on Discard and after a
 * successful Publish: undo must never resurrect a draft from before either.
 */
export function clearBrandDraftHistory(): void {
  while (brandDraftHistory.pop() !== undefined) {
    /* drain */
  }
}

/**
 * What a turn that is still running has worked out so far. The preview paints it
 * over the draft; it is no edit, and is gone when the turn's result is in.
 */
let glimpse: BrandDraft | null = null;

export function addBrandGlimpse(next: BrandDraft): void {
  glimpse = { tokens: { ...glimpse?.tokens, ...next.tokens }, fonts: next.fonts ? [...new Set([...(glimpse?.fonts ?? []), ...next.fonts])] : (glimpse?.fonts ?? null) };
  emit();
}

export function clearBrandGlimpse(): void {
  if (glimpse === null) return;
  glimpse = null;
  emit();
}

/** What the preview paints: the draft, and what a running turn puts on it. */
export function getBrandPaint(): BrandDraft {
  return { tokens: { ...current, ...glimpse?.tokens }, fonts: glimpse?.fonts ? [...new Set([...(pendingFonts ?? []), ...glimpse.fonts])] : pendingFonts };
}

/** The starting preset somebody picked, and the draft it made. */
let picked: { label: string; tokens: BrandOverrides } | null = null;

/** Remember the pick; the caller puts `tokens` in the draft ({@link applyBrandPreset}). */
export function rememberBrandPreset(label: string, tokens: BrandOverrides): void {
  picked = { label, tokens: { ...tokens } };
}

/**
 * The picked preset while something of it is in the draft, and how many values
 * differ from it by now. Read from the draft, so that a discard, an undo or a
 * Publish needs no word here.
 */
export function getBrandPreset(): { label: string; changed: number } | null {
  if (!picked) return null;
  const { label, tokens } = picked;
  if (!Object.entries(tokens).some(([cssVar, value]) => current[cssVar] === value)) return null;
  const changed = Object.keys({ ...tokens, ...current }).filter((cssVar) => current[cssVar] !== tokens[cssVar]).length;
  return { label, changed };
}

/** The fonts staged for the next Publish, if any. */
export function getPendingFonts(): string[] | null {
  return pendingFonts;
}

/** The current working diff (used by the preview to re-apply after an iframe reload). */
export function getBrandOverrides(): BrandOverrides {
  return current;
}

/** Subscribe to override changes; returns an unsubscribe fn. */
export function subscribeBrandOverrides(cb: (overrides: BrandOverrides) => void): () => void {
  subscribers.add(cb);
  return () => {
    subscribers.delete(cb);
  };
}

/**
 * Ask the live preview iframe to reload so it re-pulls the saved brand from the
 * server. Fired after a successful Publish: the override diff has just become
 * the saved brand, so the inline overlay is dropped (see resetBrandOverrides)
 * and the iframe reloads to render the freshly-persisted brand from source —
 * no stale overlay, and getBrandOverrides() is empty so the per-turn agent
 * context no longer reports a published value as an unsaved draft.
 */
export function reloadPreview(): void {
  for (const cb of reloadSubscribers) cb();
}

/** Subscribe to preview-reload requests; returns an unsubscribe fn. */
export function subscribePreviewReload(cb: () => void): () => void {
  reloadSubscribers.add(cb);
  return () => {
    reloadSubscribers.delete(cb);
  };
}
