import { apiUrl } from "./console-config";
import { brandOps, type BrandDocument } from "./brand-ops";
import { sameValue, type DraftOp } from "./draft-ops";
import { clearBrandDraftHistory, clearBrandGlimpse, getBrandDraft, reloadPreview, setBrandDraft, subscribeBrandOverrides } from "./brand-state";
import { cloneChromeDraft, type ChromeManifest } from "./chrome-shared";
import { amendSavedChrome, getSavedChrome, takeSavedChrome } from "./chrome-saved";
import type { DraftRoom } from "./draft-room";
import { getChromeDraft, setChromeDraft, subscribeChromeDraft, type ChromeDraft } from "./globals-state";
import { notListed, type GoingLive, type Shown } from "./page-state";
import { request } from "./request";
import { sharedDraft } from "./shared-draft";

/**
 * The shared draft of the brand while the Identity studio is open (0671): the
 * design (tokens) and the identity (names, logos, the logo's place) as one
 * document, for everybody who works on it.
 *
 * The rail, the preview and the chat go on reading and writing the two stores
 * they always had: brand-state (tokens that differ from the saved brand, by CSS
 * variable) and the brand's part of globals-state. What comes from the draft is
 * written there. A changed token is an edit of the draft; names and logo are one
 * only through {@link changeBrand}, for other studios write whole copies of the
 * chrome draft, with the brand as it was when they read it.
 */

type Token = { name: string; css_var: string; default: string };
/** What the brand manifest says of the saved brand. */
export type SavedBrand = { tokens: Token[]; saved: { document: BrandDocument; page: string }; fonts_missing?: string[] };

const EMPTY: BrandDocument = { tokens: {}, identity: {}, layout: { header: {}, footer: {} } };
const GUIDELINES = ["name", "tagline", "description", "tone", "imagery_style", "imagery_avoid"] as const;
const IDENTITY = ["footer_note", "logo", "logo_dark", "favicon"] as const;

/** Counts up with every opening; 0 while the studio is closed. */
let opening = 0;
let isOpen = false;
let manifest: SavedBrand | null = null;
let current: BrandDocument | null = null;
/** The stores are being written from the draft: no edits. */
let showing = false;

const listeners = new Set<() => void>();
const emit = (): void => listeners.forEach((cb) => cb());
/** Told when the saved brand was read again. */
export function subscribeSavedBrand(cb: () => void): () => void {
  listeners.add(cb);
  return () => void listeners.delete(cb);
}
/** The brand manifest as last read, or null; the same object until then. */
export const getSavedBrand = (): SavedBrand | null => manifest;

const watchOpen = (): (() => boolean) => {
  const mine = opening;
  return () => isOpen && opening === mine;
};

async function readJson<T>(path: string): Promise<T> {
  const got = await request<T>(apiUrl(path));
  if (got.kind !== "ok") throw new Error(got.reason);
  return got.data;
}

/** A chrome draft with the brand's part as `brand` has it. */
export function withBrand(chrome: ChromeDraft, brand: BrandDocument): ChromeDraft {
  const next = cloneChromeDraft(chrome);
  for (const key of GUIDELINES) next.identity.guidelines[key] = brand.identity[key] ?? "";
  for (const key of IDENTITY) next.identity[key] = brand.identity[key] ?? "";
  next.chrome.header = { ...next.chrome.header, ...brand.layout.header };
  next.chrome.footer = { ...next.chrome.footer, ...brand.layout.footer };
  return next;
}

/** The document with the tokens as their store has them; what it cannot say stays as it is in `now`. */
function withTokens(now: BrandDocument, tokens: Token[], saved: BrandDocument): BrandDocument {
  const overrides = getBrandDraft().tokens;
  const next: BrandDocument = { ...now, tokens: { ...now.tokens } };
  for (const { name, css_var, default: shipped } of tokens) {
    const shown = overrides[css_var];
    if (shown === undefined) {
      // Back to the saved value. A draft from before an update does not have it yet.
      if (name in now.tokens || (saved.tokens[name] ?? "") !== "") next.tokens[name] = saved.tokens[name] ?? "";
    } else if ((shown || shipped) !== (now.tokens[name] || shipped)) {
      // An emptied field is the shipped value.
      next.tokens[name] = shown === shipped ? "" : shown;
    }
  }
  return next;
}

function toStores(): void {
  if (!manifest || !current) return;
  const { tokens, saved } = manifest;
  const overrides: Record<string, string> = {};
  for (const { name, css_var, default: shipped } of tokens) {
    const value = current.tokens[name] ?? "";
    if (value !== (saved.document.tokens[name] ?? "")) overrides[css_var] = value || shipped;
  }
  const chrome = getChromeDraft();
  showing = true;
  try {
    setBrandDraft({ tokens: overrides, fonts: getBrandDraft().fonts });
    if (chrome) setChromeDraft(withBrand(chrome, current));
  } finally {
    showing = false;
  }
}

function edited(): void {
  if (showing || !isOpen || !manifest || !current) return;
  const next = withTokens(current, manifest.tokens, manifest.saved.document);
  if (brandOps.same(next, current)) return;
  current = next;
  draft.edit(next);
}
subscribeBrandOverrides(edited);

/** Somebody wrote the chrome draft, brand and all: the brand's part stays the draft's. */
subscribeChromeDraft((chrome) => {
  if (showing || !isOpen || !chrome || !current) return;
  const next = withBrand(chrome, current);
  if (!sameValue(next, chrome)) toStores();
});

/** Names, logos and the logo's place, as somebody changes them. */
export type BrandPart = { identity?: Record<string, string>; layout?: { header?: Record<string, unknown>; footer?: Record<string, unknown> } };

const asOps = ({ identity = {}, layout = {} }: BrandPart): DraftOp[] => {
  const logo = (settings: Record<string, unknown> = {}) => Object.fromEntries(Object.entries(settings).filter(([key, value]) => key.startsWith("logo_") && typeof value === "string"));
  return [
    { op: "set_identity", fields: identity },
    { op: "set_layout", header: logo(layout.header), footer: logo(layout.footer) },
  ];
};

/** What a chat agent changed of it while Identity was closed. */
let staged: DraftOp[] = [];

/** Change the brand: an edit of its draft, or one that waits for Identity to open. */
export function changeBrand(part: BrandPart): void {
  if (!isOpen || !manifest || !current) {
    staged.push(...asOps(part));
    return;
  }
  current = brandOps.applyOps(current, asOps(part));
  toStores();
  draft.edit(current);
}

/** Say that what somebody typed is not in the draft, with the text to copy. */
export const brandNotTaken = (reason: string, text: string): void => draft.refuse({ reason, text: [text] });

/** Forget what waits: the draft it was meant for was thrown away. */
export const dropBrandChanges = (): void => void (staged = []);

function setSaved(next: SavedBrand): void {
  const before = manifest?.saved.page;
  manifest = next;
  amendSavedChrome((site) => withBrand(site, next.saved.document));
  toStores();
  emit();
  if (before !== undefined && before !== next.saved.page) reloadPreview();
}

const draft = sharedDraft<BrandDocument>({
  ops: brandOps,
  title: () => "the brand",
  target: () => (isOpen ? { kind: "brand", name: "site", variant: "" } : null),
  watch: watchOpen,
  current: () => current,
  saved: () => manifest?.saved.document ?? null,
  empty: EMPTY,
  show: (document) => {
    // Undo puts a whole draft back: it would take the others' changes with it.
    if (current && !brandOps.same(document, current)) clearBrandDraftHistory();
    current = document;
    toStores();
  },
  agentEdited: () => undefined,
  agentWrote: () => undefined,
  adopt: async (sync, here) => {
    const next = await readJson<SavedBrand>("/brand/manifest");
    if (!here()) return;
    setSaved(next);
    sync.saved(next.saved.document);
  },
  isShown: (version) => version === "" || version === manifest?.saved.page,
});

/** The Identity studio opens: read the saved brand, then join its draft. */
export async function openBrand(): Promise<void> {
  opening++;
  isOpen = true;
  const here = watchOpen();
  const [brand, chrome] = await Promise.all([readJson<SavedBrand>("/brand/manifest"), getChromeDraft() ? null : readJson<ChromeManifest>("/chrome/manifest")]);
  if (!here()) return;
  // Picked in the chat before the studio was there: edits like any other. The
  // tokens are in their store already.
  const picked = staged;
  staged = [];
  const saved = brand.saved.document;
  manifest = brand;
  current = saved;
  showing = true;
  if (chrome) takeSavedChrome(chrome);
  amendSavedChrome((site) => withBrand(site, saved));
  setChromeDraft(withBrand(getChromeDraft() ?? getSavedChrome()!, saved));
  showing = false;
  const next = withTokens(saved, brand.tokens, saved);
  current = brandOps.applyOps(next, picked);
  // The very same object says that nothing was typed.
  if (brandOps.same(current, saved)) current = saved;
  toStores();
  emit();
  await draft.join(draft.enter());
}

/** It closes: what was typed still arrives, then the stores show the saved brand. */
export function closeBrand(): void {
  if (!isOpen) return;
  isOpen = false;
  // Changed, and never in the draft: its studio was closed too soon, or at the
  // question about somebody else's work.
  const lost = !draft.leave("the brand", "the brand") && manifest && current ? brandOps.opsBetween(manifest.saved.document, current) : [];
  const text = lost.flatMap((op) => Object.values((op.tokens ?? op.fields ?? op.header ?? op.footer) as Record<string, string>)).filter((value) => value !== "");
  if (lost.length > 0) draft.refuse({ reason: "The brand was closed before its draft was open, so your changes are not in it.", text, page: "the brand" });
  clearBrandDraftHistory();
  if (manifest) {
    current = manifest.saved.document;
    toStores();
  }
  current = null;
  manifest = null;
}

export type BrandGoingLive = GoingLive & { advice: string[] };

/** What a Publish of the draft would change on the site, with everything typed. */
export async function brandGoingLive(): Promise<BrandGoingLive> {
  await draft.entering();
  if (draft.getDraftGate()) throw new Error("Choose first what to do with the draft in progress.");
  await draft.settled();
  const said = await request<BrandGoingLive>(apiUrl("/brand/going-live"), { method: "POST", limit: "read" });
  if (said.kind !== "ok") throw notListed(said, "brand");
  return said.data;
}

/** Put the draft live, as it was shown. Returns why a font did not arrive, one sentence each. */
export async function publishBrand(shown: Shown): Promise<string[]> {
  if (!draft.sync()) throw new Error("The brand’s draft is not open. Load the page again.");
  const here = watchOpen();
  const { sync } = await draft.act("record", { shown: { version: shown.version, page: shown.page } });
  // It is live, whatever comes of reading it again.
  const next = await readJson<SavedBrand>("/brand/manifest").catch(() => null);
  const missing = next?.fonts_missing ?? [];
  if (!here() || draft.sync() !== sync) return missing;
  clearBrandDraftHistory();
  if (!next) return missing;
  setSaved(next);
  sync.saved(next.saved.document);
  return missing;
}

/** Whose work is in the draft; `ask`: somebody else's too, so Discard would take it. */
export const brandProgress = () => draft.progress();

/** Back to the saved brand: my changes when nobody else has any in the draft. */
export function discardBrand(): void {
  if (!manifest) return;
  current = manifest.saved.document;
  clearBrandDraftHistory();
  toStores();
  draft.edit(current, true);
}

/** Lock the draft for everybody and start again from the saved brand (0672). */
export const startNewBrand = (reason?: string): Promise<void> => draft.startNewDraft(reason);

export const brandRoom: DraftRoom = {
  ...draft,
  noun: "brand",
  sectionName: () => "",
  translate: async () => undefined,
  picture: null,
};

/** The shared draft a chat turn is about, with everything typed in it (as
 *  `draftForChat` for pages). Null: the studio is not open, so the browser
 *  applies what the assistant changes. */
export async function brandForChat(patience: "wait" | "ask" | "now" = "wait"): Promise<{ draft: number; draft_version: number } | { draft_undecided: true } | null> {
  if (!isOpen) return null;
  await draft.readyForChat(patience);
  if (draft.getDraftGate()) return { draft_undecided: true };
  const now = draft.sync()?.getState();
  return now?.draft ? { draft: now.draft, draft_version: now.version } : null;
}

/** Show what the assistant wrote into the draft. */
export async function brandAgentWrote(id: number): Promise<void> {
  try {
    await draft.agentWrote(id, []);
  } finally {
    clearBrandGlimpse();
  }
}

/** Why the assistant can change nothing on the brand now, or "". */
export const brandAssistantRefusal = draft.assistantRefusal;
