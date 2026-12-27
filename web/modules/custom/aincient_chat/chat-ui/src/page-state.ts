/**
 * Shared working draft between the page studio editor, the live preview, and the
 * page agent's preview tool — the page parallel of brand-state.ts.
 *
 * Where the brand draft is a thin token-override DIFF (the saved brand is the
 * baseline, applied live as inline CSS vars), a page draft is the WHOLE
 * page-schema: pages need a full re-render, not a CSS patch, so there's no
 * stable "base page" to overlay on. The browser holds the authoritative draft
 * here; the studio rail and the agent both mutate it:
 *   - the studio's section controls call setPageDraft() on every edit;
 *   - the `page_preview` tool POSTs the agent's ops to /atelier/page/apply and
 *     writes the returned (validated) schema back with setPageDraft().
 * The preview iframe subscribes and re-renders by POSTing the schema to the
 * stateless /atelier/page/preview endpoint.
 *
 * Nothing here is persisted — this is preview only. The one deliberate write is
 * the studio's Publish button (POST /atelier/page/save), exactly as brand's is.
 */

/** One placed section in a landing page-schema. `id` is the stable slot
 *  identity stamped by PageStore::validate() — it survives reordering, so ops
 *  (and the future per-language content overlay) address a slot by id, not by
 *  its shifting array position. */
export type PageSection = { id?: string; component: string; props: Record<string, unknown> };

/** A page's SEO/meta override block — per-page overrides that flow through the
 *  same staged-draft → Publish loop as sections (keys are Metatag plugin ids;
 *  the page <title> lives in `PageSchema.title`, not here). An absent key
 *  inherits the site default; the studio's SEO editor and the repair agent's
 *  `set_meta` op both stage into it. */
export type PageMeta = {
  description?: string;
  canonical_url?: string;
  og_title?: string;
  og_description?: string;
  og_image?: string;
};

/** A page's teaser block — how it presents when referenced as a card
 *  (title/description/image), distinct from both the page body and the SEO/meta
 *  block. `image` is a `media:<id>` token (resolved like every other image in
 *  the schema), not a URL. Flows through the same staged-draft → Publish loop;
 *  the Presence editor and the agent's `set_teaser` op both stage into it. Each
 *  key maps to a dedicated `field_teaser_*` field (see PageContent::TEASER_KEYS). */
export type PageTeaser = {
  title?: string;
  description?: string;
  image?: string;
};

/** A page-schema as the validator (PageStore) returns it. */
export type PageSchema = {
  type: string;
  title: string;
  /** Landing sections (absent/ignored for the locked blog recipe). */
  sections?: PageSection[];
  /** Per-page SEO/meta overrides (absent when the page inherits every default). */
  meta?: PageMeta;
  /** Teaser/presence block (absent when the page carries no teaser). */
  teaser?: PageTeaser;
  /** Blog recipes carry their own flat body fields (see PageBlog); pass-through
   *  alongside the typed keys above. */
  [key: string]: unknown;
};

/** A blog post's flat body fields (the locked blog recipe's content). `body_md`
 *  is the article body as Markdown SOURCE — compiled to sanitised HTML and
 *  rendered through the branded `prose` component. `cover` is a `media:<id>`
 *  token. These live directly on the PageSchema (not nested) and are staged by
 *  the studio's blog editor and the agent's `set_content` op alike; they map to
 *  PageContent::BLOG_CONTENT_KEYS. */
export type PageBlog = {
  category?: string;
  lead?: string;
  author?: string;
  author_bio?: string;
  date?: string;
  cover?: string;
  body_md?: string;
};

export { BLOG_FIELDS };

/** The empty landing draft a fresh studio session starts from. Matches the
 *  shape PageStore::validate() normalises to, so a blank draft round-trips. */
export const EMPTY_PAGE: PageSchema = {
  type: "landing",
  title: "Untitled page",
  sections: [],
};

/** A fresh global-block draft (a sections-only fragment authored in the studio). */
export const EMPTY_BLOCK: PageSchema = {
  type: "landing",
  title: "Untitled block",
  sections: [],
};

/** What the studio is editing — a full page, or a reusable global block (a
 *  fragment placed on pages via a `block` slot). A block has no blog regime and
 *  no translation governance; otherwise the editor is the same. */
export type StudioKind = "page" | "block";

import { homeThread } from "./thread-working-node";
import { ensureStudio, activeStudioKey } from "./flow";
import type { StudioKey } from "./studios";
import { clearDocEnd } from "./doc-end-state";
import { changedPaths, fieldValue } from "./page-fields";
import { apiUrl } from "./console-config";
import { typedText, type DraftOp } from "./draft-ops";
import { BLOG_FIELDS, pageOps } from "./page-ops";
import type { DraftSync } from "./draft-sync";
import { draftWords, type Refused } from "./draft-words";
import { earlier, requestOnce, safeAgain } from "./once";
import { request, type NotOk, type Reply } from "./request";
import { NotYetError, WAITS, within } from "./wait";
import { leaveReplacedField, sharedDraft, SharedRecordError } from "./shared-draft";

export { PAGE_LEFT, SharedRecordError, type DraftProgress, type LockedDraft, type LockedDraftContent, type WhoIsHere } from "./shared-draft";

/**
 * Thrown by the deep-link loaders when the schema endpoint refuses the node, so
 * callers can tell an access denial (403) / missing page (404) — which surface
 * the {@link ThreadEndState} pane — from a transient network error (swallowed,
 * as before, so a blip never strands the console). Carries the HTTP status.
 */
export class DocLoadError extends Error {
  constructor(public readonly status: number, message: string) {
    super(message);
    this.name = "DocLoadError";
  }
}

/** One editorial transition the current user may legally perform from the doc's
 *  current state — the source of truth for which workflow buttons the studio
 *  shows (read straight from content_moderation, never a hand-rolled map). The
 *  weights and target-state flags order it in the lifecycle bar (DECISIONS
 *  0454); optional so a thin envelope still parses. */
export type Transition = {
  id: string;
  label: string;
  to: string;
  to_label: string;
  weight?: number;
  to_weight?: number;
  to_published?: boolean;
  to_default_revision?: boolean;
};

/**
 * The editorial-state envelope every studio read/write returns (DECISIONS 0094).
 * `baseVid` pins the next write to the revision the studio is editing (optimistic
 * concurrency); `canEdit` is the surfaced result of the server's update-access
 * call on that exact revision (no parallel client policy). The studio renders its
 * action set, status badge, read-only mode and legibility notes from this.
 */
export type Moderation = {
  state: string;
  stateLabel: string;
  /** The current state's weight in its workflow — "forward" vs "back" (0454). */
  stateWeight: number;
  /** The current state is a published one (the page is live in it). */
  statePublished: boolean;
  hasPendingDraft: boolean;
  /** Visitors who open the site land on this page. */
  frontPage?: boolean;
  canEdit: boolean;
  transitions: Transition[];
  baseVid: number | null;
};

/** A fresh, never-saved draft: editable, no node/revision yet (the first Publish
 *  creates the node), no server transitions until it exists. */
export const NEW_DRAFT: Moderation = {
  state: "draft",
  stateLabel: "Draft",
  stateWeight: 0,
  statePublished: false,
  hasPendingDraft: false,
  canEdit: true,
  transitions: [],
  baseVid: null,
};

/**
 * Thrown on an HTTP 409 from a save/publish/transition: the doc advanced past the
 * revision the studio loaded, so the write would clobber newer work. Carries the
 * server's current head vid so the studio can offer "Reload latest" (rebase).
 */
export class RevisionConflictError extends Error {
  constructor(public readonly currentVid: number | null) {
    super("This page changed since you opened it.");
    this.name = "RevisionConflictError";
  }
}

let current: PageSchema | null = null;
/**
 * Which document the studio has open: one value, replaced whole when another
 * one opens ({@link openDoc}). Lives here, not in the studio component, so that
 * a deep link or a row action can open a page before the studio mounts.
 */
type OpenDoc = {
  /** Its aincient_page node (a block: its media id), once it has one: from
   *  loading it, or from its first save, so the next save makes a version of it
   *  instead of a second page. */
  node: string | null;
  /** A page, or a reusable block. Says which endpoints are used and which
   *  chrome the studio shows. */
  kind: StudioKind;
  /** The live URL of the page, for the preview's "Open ↗"; null for a new page
   *  and for blocks, which are no page of their own. */
  url: string | null;
  /** The language it is open in: null = the source (the canonical page). Says
   *  which translation Publish writes and whether the structure is locked. */
  lang: string | null;
  /** The translation's layout mode: 'symmetric' inherits the source's structure
   *  (locked here), 'asymmetric' owns its layout; null for the source. */
  mode: string | null;
  /** The non-source langcodes the page already has a translation for. */
  translations: string[];
  /**
   * Whether the person started a fresh document on purpose ("New page", "New
   * block"), against an idle studio with nothing open: both have no node and an
   * empty draft. Idle shows the content browser, this the "build it" placeholder.
   */
  authoring: boolean;
};
const NOTHING_OPEN: OpenDoc = { node: null, kind: "page", url: null, lang: null, mode: null, translations: [], authoring: false };
let doc: OpenDoc = NOTHING_OPEN;
/** The read of a page or block somebody still waits for, or 0. An abandoned one
 *  goes on in the background and is not loading any more. */
let pageLoading = 0;
/** Numbers the reads. */
let reads = 0;
/**
 * The editorial-state of the doc the studio currently edits. Seeded from
 * {@link loadPageIntoStudio}/{@link loadBlockIntoStudio}, reset to {@link NEW_DRAFT}
 * by New, and replaced by the envelope every save/publish/transition returns.
 * Owned here (not the component) so the deep-link entry point seeds it before the
 * studio mounts and the write helpers below can update it from one place.
 */
let currentModeration: Moderation = { ...NEW_DRAFT };
/**
 * The section slot-id the user last clicked in the live preview (click-to-focus),
 * or null. It's a transient UI signal, not part of the draft: the preview paints
 * a selection outline on the matching band and the studio expands + scrolls that
 * section's card into view. Cleared whenever the open document changes. Every set
 * re-emits (even to the same id) so a repeat click re-runs the scroll.
 */
let selectedSection: string | null = null;
/**
 * The last SAVED schema of the open doc — what "unsaved changes" are measured
 * against. Set on every load / New / close and after a successful save or
 * publish; null before anything is open (reads as the empty page). One source
 * for both page studios (DECISIONS 0453): Content's dirty markers and revert,
 * Checks' diff and "Fixed in draft".
 */
let baseline: PageSchema | null = null;
/** Who staged a draft change: the agent ("Atelier") or the person ("You"). */
export type DraftSource = "agent" | "user";
/**
 * Field path → who last changed it since the baseline (paths: page-fields.ts).
 * Session state only: it clears whenever the baseline resets, and on Save it
 * becomes one line of the revision message (`origin` on the write).
 */
let origins = new Map<string, DraftSource>();
const baselineSubscribers = new Set<() => void>();
const subscribers = new Set<(schema: PageSchema | null) => void>();
const selectSubscribers = new Set<(id: string | null) => void>();
const reloadSubscribers = new Set<() => void>();
const loadSubscribers = new Set<(node: string | null) => void>();
const nodeSubscribers = new Set<() => void>();
const moderationSubscribers = new Set<() => void>();

function emit(): void {
  for (const cb of subscribers) cb(current);
}

/**
 * Notify "the open-document IDENTITY changed" — a load, a New, or the first
 * Publish minting a node id. Distinct from {@link loadSubscribers} (which tells
 * the studio to reset its baseline): this one is for url-sync, which reflects
 * the open node into the URL as ?page=/?block=, so it must also fire on Publish
 * (setPageNode), where the baseline reset must NOT.
 */
function emitNode(): void {
  for (const cb of nodeSubscribers) cb();
}

function emitModeration(): void {
  for (const cb of moderationSubscribers) cb();
}

/** The current editorial-state envelope (read by the studio's action set + badge). */
export function getModeration(): Moderation {
  return currentModeration;
}

/** Replace the editorial-state envelope and notify the studio. */
function setModeration(m: Moderation): void {
  currentModeration = m;
  emitModeration();
}

/** Subscribe to editorial-state changes (load / New / save / publish / transition);
 *  returns an unsubscribe fn. */
export function subscribeModeration(cb: () => void): () => void {
  moderationSubscribers.add(cb);
  return () => {
    moderationSubscribers.delete(cb);
  };
}

/** Parse a server envelope into a {@link Moderation} (forgiving defaults so a thin
 *  legacy response still yields an editable draft). */
function readModeration(data: unknown): Moderation {
  const d = (data ?? {}) as Record<string, unknown>;
  return {
    state: typeof d.moderation_state === "string" ? d.moderation_state : "draft",
    stateLabel: typeof d.state_label === "string" ? d.state_label : "Draft",
    stateWeight: typeof d.state_weight === "number" ? d.state_weight : 0,
    statePublished: typeof d.state_published === "boolean" ? d.state_published : d.moderation_state === "published",
    hasPendingDraft: d.has_pending_draft === true,
    frontPage: d.front_page === true,
    canEdit: d.can_edit !== false,
    transitions: Array.isArray(d.transitions) ? (d.transitions as Transition[]) : [],
    baseVid: typeof d.base_vid === "number" ? d.base_vid : null,
  };
}

/**
 * Replace the working draft and notify the preview + studio. `source` says who
 * made the change (the agent's staged ops pass "agent"); each field it touches
 * is recorded in the origin map — or dropped from it when the field is back at
 * its baseline value, so a revert removes the origin. `discard`: everything
 * since the last saved version goes, or nothing ({@link DraftSync.discard}).
 */
export function setPageDraft(schema: PageSchema | null, opts: { source?: DraftSource; discard?: boolean } = {}): void {
  if (schema && current) recordOrigins(current, schema, opts.source ?? "user");
  const by = doc.node === null ? conversation() : null;
  if (by) composedKinds.set(by, doc.kind);
  current = schema;
  if (schema) draft.edit(schema, opts.discard);
  emit();
}

/**
 * The agent's edits on a page without a shared draft: `edited` is `sent` with
 * them done to it. What the person changed since `sent` stays; where both
 * changed the same the agent's stays, and the person is told what they lost,
 * as on a shared draft. `base` is `sent` as the server tidies it: what differs
 * from that is the agent's, what differs from `sent` may be only tidied.
 */
export function stageAgentEdit(sent: PageSchema, edited: PageSchema, base: PageSchema = sent): void {
  const typed = current ?? EMPTY_PAGE;
  if (typed === sent) {
    setPageDraft(edited, { source: "agent" });
    return;
  }
  const { schema, lost, clashes, clashed, gone, kept } = pageOps.rebase(sent, typed, edited, { known: base });
  if (clashes.length > 0 || gone) leaveReplacedField();
  setPageDraft(schema, { source: "agent" });
  if (clashes.length > 0) draft.refuse({ reason: "The assistant changed the same part of the page while you did.", text: [...new Set([...clashed.values()].flat())] });
  if (kept) draft.refuse({ reason: "The assistant changed a part of the page you removed, so it is still there.", text: [] });
  if (gone) draft.refuse({ reason: `The assistant removed the part of the page you were ${lost.length > 0 ? "typing in" : "changing"}.`, text: lost });
}

function recordOrigins(before: PageSchema, after: PageSchema, source: DraftSource): void {
  for (const path of changedPaths(before, after)) {
    if (fieldValue(after, path) === fieldValue(baseline, path)) origins.delete(path);
    else origins.set(path, source);
  }
}

/** The last saved schema of the open doc (null = nothing loaded: the empty page). */
export function getPageBaseline(): PageSchema | null {
  return baseline;
}

/** Field path → who changed it since the baseline (read-only view). */
export function getPageOrigins(): ReadonlyMap<string, DraftSource> {
  return origins;
}

/** Subscribe to baseline resets (load / New / close / save / publish); returns an
 *  unsubscribe fn. The origin map clears at the same moments. */
export function subscribePageBaseline(cb: () => void): () => void {
  baselineSubscribers.add(cb);
  return () => {
    baselineSubscribers.delete(cb);
  };
}

/**
 * Adopt `schema` as the saved baseline. Origins of fields that now match it are
 * forgotten; a field the draft changed again while a save was in flight keeps
 * its origin (on a load the draft IS the baseline, so every origin clears).
 */
function resetBaseline(schema: PageSchema | null): void {
  baseline = schema;
  origins = new Map([...origins].filter(([path]) => fieldValue(current, path) !== fieldValue(schema, path)));
  for (const cb of baselineSubscribers) cb();
}

/**
 * The write's `origin` fragment: the changed fields grouped by who changed
 * them, for the revision message ("Atelier: … · You: …"). Absent when nothing
 * has an origin.
 */
function originArg(): Record<string, unknown> {
  if (origins.size === 0) return {};
  const agent: string[] = [];
  const user: string[] = [];
  for (const [path, source] of origins) (source === "agent" ? agent : user).push(path);
  return { origin: { agent, user } };
}

/** The current working draft (read by the adapter context + the preview tool). */
export function getPageDraft(): PageSchema | null {
  return current;
}

/** Whether the studio is editing a page or a global block. */
export function getPageKind(): StudioKind {
  return doc.kind;
}

/** Another document takes the place of the open one, whose draft was left
 *  ({@link leaveShared}). The one place that sets it. */
function openDoc(next: OpenDoc, schema: PageSchema, moderation: Moderation = { ...NEW_DRAFT }): void {
  opened++;
  doc = next;
  current = schema;
  setModeration(moderation);
  resetBaseline(current);
  for (const cb of loadSubscribers) cb(doc.node);
  emitNode();
  emit();
}

/**
 * Start a fresh, empty page in the studio: a blank landing draft with no node
 * identity yet (the first Publish creates the aincient_page node). Switches the
 * console to the Page studio. Used by the "New" action — which opens it in a new
 * browser tab, so each unsaved draft lives in its own independent JS context.
 */
export function startNewPage(): void {
  dropWanted();
  leaveShared();
  openDoc({ ...NOTHING_OPEN, kind: "page", authoring: true }, { ...EMPTY_PAGE, sections: [] });
  ensureStudio("content");
}

/**
 * Start a fresh global block in the studio (block-authoring mode): a blank
 * sections-only fragment with no node identity yet. The first Publish creates
 * the `block` media item. Switches the console to the (shared) Page studio.
 */
export function startNewBlock(): void {
  dropWanted();
  leaveShared();
  openDoc({ ...NOTHING_OPEN, kind: "block", authoring: true }, { ...EMPTY_BLOCK, sections: [] });
  ensureStudio("content");
  // Release any prior page lock (blocks aren't lock-scoped in v1).
}

/**
 * Close the open document WITHOUT leaving the studio: drop the node identity and
 * draft back to the idle state so the preview shows the content browser (the
 * "back to the listing" step of the studio's X — distinct from {@link startNewPage},
 * which is a deliberate New and keeps the build placeholder). Unlike New it sets
 * `authoring` FALSE, which is what surfaces the directory. `left`: it
 * could be changed while another one loaded ({@link leaveShared}). Stays on the
 * current studio (no {@link ensureStudio}); url-sync drops ?page=/?block= when
 * the node clears.
 */
export function closeDocToListing(left?: LeftDoc): void {
  dropWanted();
  // Nothing open (idle studio, no node, no draft being composed) → no-op. The
  // console machine's close-on-leave (commitSwitch) may call this on any switch
  // that isn't a node/audit room; without this guard it would reset state + fire
  // every subscriber on studio→studio hops that never had a doc.
  // Uses the shared composing test, not a bare `authoring` check: an
  // agent-built draft (sections, no node, authoring=false) MUST clear here,
  // else it lingers in memory and the next New builds on top of its sections.
  if (doc.node === null && !isComposingDraft()) {
    // Edits on their way into it (a page being built again) are not wanted.
    opened++;
    return;
  }
  leaveShared(left);
  // The next thing composed is a page, unless it is started as a block.
  openDoc(NOTHING_OPEN, { ...EMPTY_PAGE, sections: [] });
}

/**
 * The conversation is left for another one in the same room: the page or block
 * being composed in it, never saved, is not the next one's. In the draft room
 * (`again`) an empty one of the same kind takes its place; elsewhere it closes.
 */
export function startUnsavedDocOver(again: boolean): void {
  if (doc.node !== null) return;
  if (!again) closeDocToListing();
  else if (doc.kind === "block") startNewBlock();
  else startNewPage();
}

/** {@link closeDocToListing} for a saved document; a page being composed
 *  stays, and so does unsaved text that no shared draft holds. */
export function closeSavedDoc(): void {
  if (doc.node === null) return;
  if (!draft.sync() && current && baseline && changedPaths(baseline, current).length > 0) return;
  closeDocToListing();
}

/**
 * Open an existing global block in the studio for editing — the parallel of
 * loadPageIntoStudio for a `block` media item (`node` is its media id). Editing + Publishing the
 * block updates every page that references it. `langcode` opens one translation
 * (null = the source); a block translation always inherits the source layout.
 */
export async function loadBlockIntoStudio(node: string, langcode?: string | null): Promise<void> {
  const over = startReading();
  try {
    await fetchBlockIntoStudio(node, langcode);
  } finally {
    over();
  }
}

async function fetchBlockIntoStudio(node: string, langcode?: string | null): Promise<void> {
  const qs = langcode ? `?langcode=${encodeURIComponent(langcode)}` : "";
  const asked = `block:${node}:${langcode ?? ""}`;
  wanted = asked;
  const left = leftDoc();
  const got = await request(apiUrl(`/block/${encodeURIComponent(node)}/schema${qs}`));
  if (wanted !== asked) return;
  const data = readable(got);
  // Loaded — any prior deep-link dead-end no longer applies.
  leaveShared(left);
  clearDocEnd();
  // A global block has no standalone page to open.
  openDoc({ ...loadedDoc(data, node, langcode), kind: "block" }, data.schema as PageSchema, readModeration(data));
  ensureStudio("content");
}

/** What a read of a stored page or block says about it. */
function loadedDoc(data: Record<string, unknown>, node: string, langcode?: string | null): OpenDoc {
  return {
    ...NOTHING_OPEN,
    node: String(data.node_id ?? node),
    lang: langcode ?? null,
    mode: (data.layout_mode as string | null) ?? null,
    translations: Array.isArray(data.translations) ? (data.translations as string[]) : [],
  };
}

/** The language the draft is edited in (null = source/default). */
export function getPageLang(): string | null {
  return doc.lang;
}

/** The loaded translation's layout mode ('symmetric'|'asymmetric'|null=source). */
export function getPageMode(): string | null {
  return doc.mode;
}

/** The non-source langcodes this page already has translations for. */
export function getPageTranslations(): string[] {
  return doc.translations;
}

/** The node this draft edits, or null for an unsaved/new page. */
export function getPageNode(): string | null {
  return doc.node;
}

/** Whether the user deliberately started a fresh doc (vs an idle studio with
 *  nothing open). `authoring` — the Content preview reads this to choose
 *  the "build it" placeholder over the content browser. */
export function getAuthoringNew(): boolean {
  return doc.authoring;
}

/**
 * Whether the studio holds an in-flight, node-less draft — a deliberate New
 * (`authoring`) OR an agent-built page that already has composed
 * sections but no node yet (the agent's `page_preview` tool stages content
 * without ever setting `authoring`), or only a title or other settings. This is the SINGLE definition of "a
 * draft is being composed", shared by the draft-room derivation
 * (`deriveRoomFromStores`), the studio's back/close affordance (`backOrClose`),
 * and {@link closeDocToListing}'s no-op guard — so all three agree on when
 * something is open. When they disagreed, an agent-built draft was treated as
 * "nothing open": the X left the studio to General instead of the listing, and
 * the close left the stale draft in memory to corrupt the next New. */
export function isComposingDraft(): boolean {
  if (doc.authoring || (current?.sections?.length ?? 0) > 0) return true;
  return doc.node === null && current !== null && changedPaths(baseline ?? EMPTY_PAGE, current).length > 0;
}

/**
 * Remember the node this draft edits (no preview repaint — identity only).
 * Called by the studio after a first Publish so the next Publish revisions it.
 */
export function setPageNode(node: string | null): void {
  if (node === null) dropWanted();
  if (node === doc.node) return;
  doc = { ...doc, node };
  emitNode();
}

/** The live URL of the page this draft edits, or null (unsaved/new, or a block). */
export function getPageUrl(): string | null {
  return doc.url;
}

/** Remember the live URL of the page this draft edits (the preview's "Open ↗"). */
export function setPageUrl(url: string | null): void {
  doc = { ...doc, url: url || null };
}

/** True while a page or block is being fetched into the studio — the preview shows the
 *  composing wireframe instead of the listing or an empty placeholder. Changes
 *  are announced through {@link subscribePageNode}. */
export function isPageLoading(): boolean {
  return pageLoading !== 0;
}

/** A read begins, in place of any other; call the result when it is over. */
function startReading(): () => void {
  const mine = (pageLoading = ++reads);
  emitNode();
  return () => {
    if (pageLoading === mine) stopReading();
  };
}

function stopReading(): void {
  if (pageLoading === 0) return;
  pageLoading = 0;
  emitNode();
}

/** Whatever is on its way in comes too late now. */
function dropWanted(): void {
  wanted = "";
  stopReading();
}

/** Subscribe to "an existing page was loaded" — the studio resets its baseline
 *  to the loaded schema so it opens clean (not dirty). Returns an unsubscribe fn. */
export function subscribePageLoad(cb: (node: string | null) => void): () => void {
  loadSubscribers.add(cb);
  return () => {
    loadSubscribers.delete(cb);
  };
}

/** Subscribe to open-document identity changes (load / New / first Publish) —
 *  url-sync uses this to keep ?page=/?block= in the URL in sync. Returns an
 *  unsubscribe fn. */
export function subscribePageNode(cb: () => void): () => void {
  nodeSubscribers.add(cb);
  return () => {
    nodeSubscribers.delete(cb);
  };
}

/**
 * Open an existing page in the page studio: fetch its stored schema, seed it as
 * the working draft + node identity, and switch to the Page studio. The single
 * "edit this page" entry point — the deep-link (`?page=<nid>`) and the datatable
 * row-action both call this. The studio then drives the agent/preview loop
 * against the loaded page; Publish revisions the same node.
 *
 * Sets store state BEFORE switching studio so a not-yet-mounted PageStudio reads
 * the loaded page in its initializers (opens clean); an already-mounted one is
 * told via the load subscription to reset its baseline.
 *
 * `studio` is which workspace owns the loaded draft — "content" (the editor,
 * default) or "checks" (the fix-loop preview). It drives both the workspace
 * switch and the editor-lock's `studio` provenance, so the shared page-state
 * draft is single-writer-safe across the two studios (Plan A lock).
 */
export async function loadPageIntoStudio(node: string, langcode?: string | null, studio: StudioKey = "content"): Promise<void> {
  const over = startReading();
  let draft: { entering: Promise<void> } | null = null;
  try {
    draft = await fetchPageIntoStudio(node, langcode, studio);
  } finally {
    over();
  }
  // The page is there; its draft may take as long as the server needs.
  await draft?.entering;
}

/** The document last asked for: an answer about another one comes too late. */
let wanted = "";

/** Whether this page (not a block with its number) is the one that is open. */
export function isOpenPage(node: string, langcode: string | null): boolean {
  return doc.kind === "page" && doc.node === node && doc.lang === langcode;
}

/** The open document stays: what is still on its way does not replace it,
 *  the same page read again neither: it would undo what is typed by then. If the
 *  page did change, the next save is refused as out of date. */
export function keepOpenDoc(): void {
  dropWanted();
}

async function fetchPageIntoStudio(node: string, langcode: string | null | undefined, studio: StudioKey): Promise<{ entering: Promise<void> } | null> {
  const asked = `page:${node}:${langcode ?? ""}`;
  wanted = asked;
  const left = leftDoc();
  // What was typed on the page being left goes in before its place is taken
  // (it may be the same page, read again).
  // Not for ever: it goes on arriving after the page is left.
  // What does not get in is told on the next page ({@link leaveShared}).
  const sync = draft.sync();
  if (sync) await within(() => sync.flush(), WAITS.leave).catch(() => undefined);
  const data = await readPage(node, langcode ?? null).catch((e) => {
    if (wanted === asked) throw e;
    return null;
  });
  if (data === null || wanted !== asked) return null;
  leaveShared(left);
  // Loaded — any prior deep-link dead-end no longer applies.
  clearDocEnd();
  const url = typeof data.url === "string" && data.url ? data.url : null;
  openDoc({ ...loadedDoc(data, node, langcode), url }, data.schema as PageSchema, readModeration(data));
  ensureStudio(studio);
  const here = watchOpenDoc();
  // Without edit access there is nothing to join, and the saved page is what
  // there is to read.
  if (!currentModeration.canEdit) return null;
  return { entering: draft.join(Promise.resolve().then(() => (here() && !draft.sync() ? draft.enter() : undefined))) };
}

/** The stored page and its editorial envelope, as the studio reads them. */
async function readPage(node: string, langcode: string | null): Promise<Record<string, unknown>> {
  const qs = langcode ? `?langcode=${encodeURIComponent(langcode)}` : "";
  return readable(await request(apiUrl(`/page/${encodeURIComponent(node)}/schema${qs}`)));
}

/** A stored document, or why it cannot be shown. */
function readable(got: Reply<Record<string, unknown>>): Record<string, unknown> {
  if (got.kind !== "ok") throw new DocLoadError(got.kind === "refused" && !got.signedOut ? got.status : 0, got.reason);
  if (!got.data?.schema) throw new DocLoadError(got.status, "The server’s answer was not readable.");
  return got.data;
}

/* ----------------------------------------------------------- shared draft */

/** The open page's shared draft ({@link sharedDraft}): what it asks of the page. */
const draft = sharedDraft<PageSchema>({
  ops: pageOps,
  title: () => baseline?.title ?? "",
  target: () => (doc.node === null || doc.kind !== "page" ? null : { kind: "page", name: doc.node, variant: doc.lang ?? "" }),
  watch: () => watchOpenDoc(),
  current: () => current,
  saved: () => baseline,
  empty: EMPTY_PAGE,
  show: (schema) => {
    current = schema;
    emit();
  },
  agentEdited: (before, after) => {
    recordOrigins(before, after, "agent");
    emit();
  },
  agentWrote: (paths) => {
    for (const path of paths) if (current && fieldValue(current, path) !== fieldValue(baseline, path)) origins.set(path, "agent");
    emit();
  },
  adopt: (sync, here) => adoptSaved(sync, here),
  isShown: (version) => {
    const vid = vidOf(version);
    return vid === null || vid === currentModeration.baseVid;
  },
});
export const {
  getWhoIsHere,
  choosePen,
  assistantRefusal,
  subscribeSharedDraft,
  getSharedDraft,
  getDraftRefusals,
  getOffers,
  chooseText,
  dismissDraftRefusal,
  sharedEditsPending,
  sharedEditsStuck,
  getLockedDraftCount,
  listLockedDrafts,
  readLockedDraft,
  listVersions,
  readVersion,
  takeVersion,
  getDraftGate,
  replaceUnreadableDraft,
  passDraftGate,
  applyAgentOps,
  reopenSharedDraft,
  updateFromPage,
  progress: pageDraftProgress,
  startNewDraft: startNewPageDraft,
  othersIn: othersInPageDraft,
} = draft;

/** Show what the agent wrote into the shared draft, when it is the open one. */
export const agentWrote = draft.agentWrote;

/** The shared draft a chat turn is about, with everything typed in it: the
 *  agent's edits are written there by the server. Null: the page has none, or
 *  this tab is not in it, and the browser applies them. `page`: what
 *  the draft has at `draft_version`, which is not all that is on the screen
 *  while a text is still to be chosen; `draft_undecided`: the person has yet to
 *  say what to do with somebody else's work in it, so nothing is written.
 *  Throws a {@link NotYetError} while the server does not answer: the assistant
 *  would work on another page than the one on the screen. Typed words that are
 *  held back for good, by a tied pen say, are no reason to wait: `ask` throws a
 *  {@link HeldBackError}, so that the person decides. `now` waits for nothing. */
export async function draftForChat(patience: "wait" | "ask" | "now" = "wait"): Promise<{ draft: number; draft_version: number; page?: PageSchema } | { draft_undecided: true } | null> {
  if (doc.kind !== "page" || doc.node === null) return null;
  await draft.readyForChat(patience);
  if (draft.getDraftGate()) return { draft_undecided: true };
  const sync = draft.sync();
  const [now, page] = [sync?.getState(), sync?.stored()];
  return now?.draft ? { draft: now.draft, draft_version: now.version, ...(page ? { page } : {}) } : null;
}

/** The open document as it was when another one was asked for. */
export type LeftDoc = { draft: PageSchema | null; saved: PageSchema | null };
export const leftDoc = (): LeftDoc => ({ draft: current, saved: baseline });

/** What changed on a saved document since `left`, and was not saved meanwhile.
 *  What was unsaved before is not in it: the person was asked about that. */
function changedSince(left: LeftDoc): DraftOp[] {
  if (doc.node === null || !current || !baseline || !left.draft) return [];
  // What is being saved right now is told by the save, should it fail.
  const sent = saving?.at === opened ? saving.schema : null;
  return pageOps.opsBetween(sent ?? (left.saved === baseline ? left.draft : baseline), current);
}

/** Leave the page's draft. `left`: the document stayed open, and could be
 *  changed, while the next one loaded. Without a draft, nothing holds what was
 *  typed: say so. */
function leaveShared(left?: LeftDoc): void {
  const page = baseline?.title ?? "";
  // A new page has its title only now.
  if (draft.leave(page, current?.title ?? page)) return;
  // Left before its draft was open, or at the question about it.
  if (doc.kind === "page") {
    const typed = doc.node !== null && baseline && current ? typedText(pageOps.opsBetween(baseline, current)) : [];
    if (typed.length > 0) draft.refuse({ reason: "You left before the page’s draft was open, so your changes are not in it.", text: typed, page });
    return;
  }
  const late = left ? changedSince(left) : [];
  if (late.length > 0) draft.refuse({ reason: "These changes were not saved before the page was closed.", text: typedText(late), page });
}

/** What a save or publish is sending, and which opened document it is of. */
let saving: { schema: PageSchema; at: number } | null = null;

/** Send it. When that fails after the document was left, nobody sees the
 *  studio's error: its words are told on the page opened meanwhile. */
async function sending(schema: PageSchema | null, here: () => boolean, send: () => Promise<Record<string, unknown>>): Promise<Record<string, unknown>> {
  const before = baseline;
  const page = before?.title ?? "";
  const node = doc.node;
  const mine = schema ? { schema, at: opened } : null;
  if (mine) saving = mine;
  try {
    return await send();
  } catch (e) {
    const lost = schema && before && node !== null && !here() ? pageOps.opsBetween(before, schema) : [];
    if (lost.length > 0) draft.refuse({ reason: "Saving failed after you left the page, so your changes are not on it.", text: typedText(lost), page });
    throw e;
  } finally {
    if (saving === mine) saving = null;
  }
}

/** Give the page a translation in the language it is open in, then join its
 *  draft: a page has no draft in a language it is not written in. */
export async function createSharedTranslation(): Promise<void> {
  if (!draft.sync() || !doc.node) return;
  const here = watchOpenDoc();
  await draft.translate();
  if (here()) await loadPageIntoStudio(doc.node, doc.lang, activeStudioKey());
}

/** Whether the page has a title. An emptied one is never sent: the draft keeps
 *  the last until something is typed. */
export function hasTitle(schema: PageSchema | null): boolean {
  return (schema?.title ?? "").trim() !== "";
}

/** Read the saved page of a draft: what it is compared with from now on, when
 *  it is still the open one. */
async function adoptSaved(sync: DraftSync<PageSchema>, here: () => boolean): Promise<Record<string, unknown>> {
  const data = await readPage(sync.target.name, sync.target.variant || null);
  if (here()) {
    applyWriteResult(data);
    sync.saved(data.schema as PageSchema);
    resetBaseline(data.schema as PageSchema);
  }
  return data;
}

/** Save the shared draft as a version of the page (a draft: nothing goes live).
 *  `vid` is that version; `page` is the page as it is now, which may be newer. */
async function recordShared(shown?: Shown): Promise<{ page: Record<string, unknown>; vid: number | null }> {
  const here = watchOpenDoc();
  if (!hasTitle(current)) throw new Error("A page needs a title.");
  const { answer, sync } = await draft.act("record", shown?.draft === undefined ? undefined : { shown: { version: shown.version, page: shown.page } });
  const vid = vidOf(answer.page);
  return { page: await adoptSaved(sync, here), vid };
}

/** The version id in a page's fingerprint. */
function vidOf(page: string | null | undefined): number | null {
  const vid = /^vid:(\d+)/.exec(page ?? "")?.[1];
  return vid === undefined ? null : Number(vid);
}

/** A write waits until the page's draft is open; none goes past the choice at
 *  the gate. */
async function joinedDraft(kind: StudioKind, node: string | null): Promise<void> {
  if (kind !== "page" || node === null) return;
  await draft.entering();
  if (draft.getDraftGate()) throw new Error("Choose first what to do with the draft in progress.");
}

/**
 * Flip a translation's layout mode (copy-on-write diverge / re-inherit converge),
 * then reload it so the editor reflects the new structure + mode. It is saved
 * as a draft: visitors see it after Publish. The source language has no mode and can't be flipped.
 */
export async function setTranslationMode(
  node: string,
  langcode: string,
  mode: "asymmetric" | "symmetric",
): Promise<void> {
  const here = watchOpenDoc();
  const verb = mode === "asymmetric" ? "diverge" : "converge";
  const seen = doc.node === node ? currentModeration.baseVid : null;
  const done = await requestOnce(apiUrl(`/page/${encodeURIComponent(node)}/${verb}`), { json: { langcode, ...(seen === null ? {} : { base_vid: seen }) } });
  if (done.kind !== "ok") throw new Error(notDone(done));
  // In the studio the person is in by now: Checks works on the same page.
  if (here()) await loadPageIntoStudio(node, langcode, activeStudioKey());
}

/* ---------------------------------------------------- editorial writes */

/** The studio's API base for the current kind (page vs reusable global block). */
function apiBase(kind: StudioKind): string {
  return kind === "block" ? apiUrl("/block") : apiUrl("/page");
}

/**
 * POST a studio write (save / publish / transition) and parse the state envelope.
 * Throws {@link RevisionConflictError} on 409 (stale base revision) so the studio
 * can offer "Reload latest" instead of blind-retrying, and a plain Error on any
 * other failure (the message is the server's where it sent one).
 */
async function writeRequest(path: string, body: Record<string, unknown>, name?: string): Promise<Record<string, unknown>> {
  const done = await requestOnce<Record<string, unknown> | null>(path, { json: body }, name);
  if (done.kind === "ok") return done.data ?? {};
  // A page is written in its shared draft, and this tab is not in it (0656).
  if (done.kind === "refused" && done.status === 409 && done.data?.code !== "reload") {
    throw new RevisionConflictError(typeof done.data?.current_vid === "number" ? done.data.current_vid : null);
  }
  throw new Error(notDone(done));
}

const notDone = safeAgain;

/** Counts the documents opened, so that two new ones are not taken for one. */
let opened = 0;
/** The open document, by its place in the console. */
export const docKey = (): string => (doc.node === null ? `new:${opened}` : `${doc.kind}:${doc.node}:${doc.lang ?? ""}`);

/** The document the person is at, as its {@link docKey}: the one last asked for,
 *  also while it loads and when it did not come. */
export const askedDocKey = (): string => wanted || docKey();

/**
 * Remember which document is open; the returned check says whether it still
 * is. An answer that comes after the person went elsewhere must not be folded
 * into the document they have open by then. A new page stays the same one when
 * its first save gives it a node.
 */
export function watchOpenDoc(): () => boolean {
  const [key, at, isNew] = [docKey(), opened, doc.node === null];
  return () => docKey() === key || (isNew && opened === at);
}

/**
 * The new page being composed, as a number of its own; null while a saved page
 * is open or loading. What builds a page from a conversation asks this.
 */
export function composingDoc(): number | null {
  return doc.node === null && wanted === "" ? opened : null;
}

/** What the conversations compose that nobody saved: their edits do not say
 *  so. This tab knows it for its own, the server for those before a reload. */
const composedKinds = new Map<string, StudioKind>();
export const composedBlock = (thread: string): boolean => composedKinds.get(thread) === "block";
/** The server's word, which may be older than what this tab saw. */
export function rememberComposedKind(thread: string, kind: StudioKind): void {
  if (!composedKinds.has(thread)) composedKinds.set(thread, kind);
}

/** The open conversation's id (console-nav knows it). */
let conversation: () => string | null = () => null;
export function setConversation(read: () => string | null): void {
  conversation = read;
}

/** Fold a write's returned envelope back into the shared store: track the (maybe
 *  newly-minted) node id + live url and replace the editorial state. Reflects the
 *  node into the URL only when it actually changed (first publish mints it). */
function applyWriteResult(data: Record<string, unknown>): void {
  const node = data.node_id != null ? String(data.node_id) : null;
  const nodeChanged = node !== null && node !== doc.node;
  if (node !== null) doc = { ...doc, node };
  if (typeof data.url === "string") doc = { ...doc, url: data.url || null };
  setModeration(readModeration(data));
  if (nodeChanged) emitNode();
}

/** The base revision the next write pins to (optimistic concurrency), as a body
 *  fragment — absent for a never-saved draft (the create path skips the check). */
function baseVidArg(): Record<string, number> {
  return pinTo(currentModeration.baseVid);
}
const pinTo = (vid: number | null): Record<string, number> => (vid != null ? { base_vid: vid } : {});

/** The `studio` a write happens in, stamped as a revision co-author. */
function writeMeta(): Record<string, unknown> {
  return { studio: activeStudioKey() };
}

/**
 * The schema as the one-person save sends it. A section of a component that is
 * not installed (it reads as `pack:name`) replaced by the site's own `name`
 * says what it replaces; without that the server takes it for an old tab and
 * keeps the stored section.
 */
function toWrite(schema: PageSchema): PageSchema {
  const before = new Map((baseline?.sections ?? []).map((s) => [s.id, s.component]));
  return {
    ...schema,
    ...(schema.sections
      ? {
          sections: schema.sections.map((s) => {
            const was = s.id ? before.get(s.id) : undefined;
            return was?.endsWith(`:${s.component}`) ? { ...s, from: was } : s;
          }),
        }
      : {}),
  };
}

/** What a person looked at before they said yes; only that is saved (0653).
 *  `document`: what was here, where that goes along and not a shared draft. */
export type Shown = { draft?: number; version?: number; page?: string; vid?: number; document?: PageSchema };

/** Without a shared draft: what is about to be saved is what was shown. */
function asShown(schema: PageSchema, shown?: Shown): void {
  if (shown?.document && !pageOps.same(shown.document, schema)) throw new SharedRecordError({ code: "not_as_shown", reason: "It was changed since you looked at it." });
}

/** What goes live, compared with the live page, and who changed it. */
export type GoingLive = {
  /** Nothing of it is live yet: `changes` is what is on it. */
  first: boolean;
  changes: { label: string; text: string; gone?: string; by: string[] }[];
  /** Who else took part, with nothing in the list known to be theirs. */
  others: string[];
  shown: Shown;
};

/** Why it cannot be said what would go live. Asking changed nothing. */
export function notListed(e: NotOk, noun = "page"): Error {
  if (e.kind !== "refused") return new Error("the server can’t be reached right now. Try again in a moment.");
  const why: Refused = { code: String(e.data?.code ?? ""), reason: e.reason, facts: e.data?.facts as Refused["facts"] };
  return e.status === 409 ? new SharedRecordError(why, noun) : new Error(draftWords(why, noun));
}

/**
 * What would change for visitors if the open document went live now, with
 * everything typed (`saved`: only its saved version goes on). Of a document
 * never saved: what is on it.
 */
export async function goingLive({ saved = false } = {}): Promise<GoingLive> {
  const { node, lang } = doc;
  const kind = getPageKind();
  await joinedDraft(kind, node);
  const inDraft = kind === "page" && draft.sync() !== null;
  if (inDraft && !saved) await draft.settled();
  const document = !saved && !inDraft ? current : null;
  const { baseVid } = currentModeration;
  const said = await request<GoingLive>(`${apiBase(kind)}/going-live`, {
    limit: "read",
    json: { ...(node === null ? {} : { node_id: node }), ...(lang ? { langcode: lang } : {}), ...(saved ? { saved } : document ? { schema: toWrite(document) } : {}) },
  });
  if (said.kind !== "ok") throw notListed(said);
  const list = said.data;
  // It goes on from the version it was read in: one saved since is not in the
  // list, and the server says so.
  return document ? { ...list, shown: { ...(baseVid === null ? {} : { vid: baseVid }), document } } : list;
}

/**
 * Save the working schema as a forward DRAFT — the decoupled "Update": create a
 * new draft node (no id yet) or write a new revision of the editable head WITHOUT
 * going live. Returns the post-write envelope.
 */
export async function saveDraft(
  schema: PageSchema,
  kind: StudioKind,
  node: string | null,
  langcode: string | null,
  shown?: Shown,
): Promise<Record<string, unknown>> {
  // It got its page meanwhile, by a save whose answer was lost: never a second one.
  node ??= kind === getPageKind() ? doc.node : null;
  const by = node === null ? conversation() : null;
  const here = watchOpenDoc();
  const name = node === null ? `save ${docKey()}` : undefined;
  await joinedDraft(kind, node);
  if (draft.sync() && kind === "page" && node === doc.node) {
    const { page, vid } = await recordShared(shown);
    return { ...page, recorded_vid: vid };
  }
  asShown(schema, shown);
  // It may be made since the last try, whose answer was lost.
  const made = name && (await earlier<Record<string, unknown>, { schema: PageSchema }>(name));
  if (made) {
    const id = String(made.answer.node_id);
    if (by) homeThread(by, { nid: Number(id), langcode, doc: kind, ...(schema.title ? { title: schema.title } : {}) });
    if (!here()) {
      const since = typedText(pageOps.opsBetween(made.sent.schema, schema));
      if (since.length > 0) draft.refuse({ reason: "The page was saved, but without what you typed after that.", text: since, page: schema.title ?? "" });
      return made.answer;
    }
    applyWriteResult(made.answer);
    resetBaseline(made.sent.schema);
    // Others may have found it meanwhile, and work in it.
    if (kind === "page") await draft.enter();
    if (kind === "page" && shown) {
      await joinedDraft(kind, id);
      throw new SharedRecordError({ code: "not_as_shown", reason: "It was saved before. Look at it again." });
    }
    return saveDraft(schema, kind, id, langcode, shown);
  }
  const data = await sending(schema, here, () => writeRequest(`${apiBase(kind)}/save`, {
    schema: toWrite(schema),
    ...(node ? { node_id: node } : {}),
    ...(langcode ? { langcode } : {}),
    ...baseVidArg(),
    ...writeMeta(),
    ...originArg(),
  }, name));
  if (by && data.node_id) homeThread(by, { nid: Number(data.node_id), langcode, doc: kind, ...(schema.title ? { title: schema.title } : {}) });
  if (!here()) return data;
  applyWriteResult(data);
  resetBaseline(schema);
  // From here on everybody works in its shared draft.
  if (!node && kind === "page" && data.node_id != null) await draft.joinOpen();
  return data;
}

/**
 * Mint a brand-new draft page from the `+` birth form (studio-navigation.md §3.2).
 *
 * A DELIBERATE create: the node is born with a title + type (the composition
 * contract — landing-only for v1, but the `type` is the forward-compatible seam
 * a template resolves from later) so there is no such thing as a stub. Kept
 * isolated from the studio's own {@link saveDraft} on purpose — it sends ONLY the
 * birth fields, never the currently-open page's baseVid/meta (which saveDraft
 * folds in), so opening the form over another page can't bleed that page's state
 * into the new node, and it doesn't mutate the shared draft store. The caller
 * navigates to the new Node room; the load path ({@link loadPageIntoStudio})
 * hydrates page-state and joins its shared draft.
 *
 * @returns the new node's id.
 */
export async function createPage(
  title: string,
  type: string,
  langcode: string | null,
): Promise<string> {
  const data = await writeRequest(`${apiBase("page")}/save`, {
    schema: { type, title, sections: [] },
    ...(langcode ? { langcode } : {}),
  });
  if (data.node_id == null) {
    throw new Error((data.error as string) ?? "The page could not be created.");
  }
  return String(data.node_id);
}

/**
 * Write the latest schema (when given) then PUBLISH — the one-click save+go-live.
 * Requires an existing node id (a brand-new page is saved as a draft first). The
 * server validates the publish/approve transition the user actually holds.
 */
export async function publishDoc(
  schema: PageSchema | null,
  kind: StudioKind,
  node: string,
  langcode: string | null,
  shown?: Shown,
): Promise<Record<string, unknown>> {
  const here = watchOpenDoc();
  await joinedDraft(kind, node);
  if (draft.sync() && kind === "page" && node === doc.node) {
    // The draft becomes a version first; that version is what goes live, also
    // when the person has opened another page by then. Never the newest one:
    // somebody else may have saved since, and the server then says so (409).
    const vid = schema ? (await recordShared(shown)).vid : currentModeration.baseVid;
    if (vid === null) throw new Error("the server did not say which version it saved. Nothing went live.");
    const pin = pinTo(vid);
    const data = await writeRequest(`${apiBase(kind)}/publish`, { node_id: node, ...(langcode ? { langcode } : {}), ...pin, studio: activeStudioKey() });
    if (here()) applyWriteResult(data);
    return data;
  }
  if (schema) asShown(schema, shown);
  const data = await sending(schema, here, () => writeRequest(`${apiBase(kind)}/publish`, {
    node_id: node,
    ...(schema ? { schema: toWrite(schema) } : {}),
    ...(langcode ? { langcode } : {}),
    ...baseVidArg(),
    ...writeMeta(),
    ...(schema ? originArg() : {}),
  }));
  if (!here()) return data;
  applyWriteResult(data);
  if (schema) resetBaseline(schema);
  return data;
}

/** The shipped transitions' named endpoints (publish is its own save+go-live
 *  path; create_new_draft is the Save-draft button, so neither is a pure
 *  transition). Any other id — a site-built workflow's — goes to the generic
 *  `/transition` route (DECISIONS 0454). */
const TRANSITION_PATHS: Record<string, string> = {
  submit_for_review: "submit-review",
  approve: "approve",
  reject: "reject",
  archive: "archive",
  restore: "restore",
};

/**
 * Apply a pure editorial transition (submit-for-review / approve / reject /
 * archive / restore) — a state change on a new revision, no schema write. Returns
 * the post-transition envelope. `vid`: the version that moves, where the person
 * was shown one; the server refuses when it is not the newest any more.
 */
export async function runTransition(
  transitionId: string,
  kind: StudioKind,
  node: string,
  vid?: number | null,
): Promise<Record<string, unknown>> {
  if (transitionId === "publish" || transitionId === "create_new_draft") {
    throw new Error(`“${transitionId}” writes the page — use publishDoc / saveDraft.`);
  }
  const suffix = TRANSITION_PATHS[transitionId];
  const here = watchOpenDoc();
  const data = await writeRequest(`${apiBase(kind)}/${suffix ?? "transition"}`, {
    ...(suffix ? {} : { transition: transitionId }),
    node_id: node,
    ...(vid == null ? baseVidArg() : pinTo(vid)),
    // Translations are moderated independently: say which one moves (the
    // server can infer it from base_vid, but only narrowly).
    ...(doc.lang ? { langcode: doc.lang } : {}),
    // Studio provenance (a transition isn't lock-fenced — a reviewer needn't
    // hold the pen — so no token, just the co-author studio).
    studio: activeStudioKey(),
  });
  if (!here()) return data;
  applyWriteResult(data);
  // Taken back to draft: whoever only read it, or was stopped, may write again.
  // The step is done whatever comes of that: the draft's own notice says it.
  if (kind === "page" && currentModeration.canEdit) {
    const joining = !draft.sync() ? draft.join(draft.enter()) : draft.sync()!.getState().status === "stopped" ? reopenSharedDraft() : null;
    await joining?.catch(() => undefined);
  }
  return data;
}

/* -------------------------------------------------- preview click-to-focus */

/** The section slot-id currently selected in the preview (null = none). */
export function getSelectedSection(): string | null {
  return selectedSection;
}

/**
 * Select a section from the preview (click-to-focus) — or clear it (null). The
 * preview outlines the matching band and the studio opens + scrolls that card.
 * Always emits, even for the same id, so clicking an already-open section
 * re-runs the scroll-into-view rather than being swallowed as a no-op.
 */
export function setSelectedSection(id: string | null): void {
  selectedSection = id;
  for (const cb of selectSubscribers) cb(id);
}

/** Subscribe to preview selection changes; returns an unsubscribe fn. */
export function subscribeSelectedSection(cb: (id: string | null) => void): () => void {
  selectSubscribers.add(cb);
  return () => {
    selectSubscribers.delete(cb);
  };
}

/** Subscribe to draft changes; returns an unsubscribe fn. */
export function subscribePageDraft(cb: (schema: PageSchema | null) => void): () => void {
  subscribers.add(cb);
  return () => {
    subscribers.delete(cb);
  };
}

/**
 * Ask the live preview to re-render the current draft. Fired after a successful
 * Publish: the draft has just become the saved page, so there's no visual change,
 * but re-rendering keeps the preview authoritative (and mirrors brand's reload
 * contract so the two studios behave the same).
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
