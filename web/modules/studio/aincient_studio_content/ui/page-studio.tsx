import { Fragment, createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from "react";
import type { ReactNode } from "react";
import {
  CheckIcon,
  XIcon,
  PlusIcon,
  ChevronDownIcon,
  ShieldCheckIcon,
  ArrowRightIcon,
  GripIcon,
  ArrowUpIcon,
  ArrowDownIcon,
  MoreHorizontalIcon,
  Menu,
  MenuItem,
  AlertCircleIcon,
  StudioActionsPortal,
  useStudioUI,
  ReferenceField,
  LinkField,
  PanelBar,
  FieldRevert,
  Button,
  IconButton,
  StudioGroup,
  Notice,
  StudioStatus,
  FailedState,
  LoadingState,
  useLoad,
  ComponentIcon,
  useRailInert,
  NewTabMark,
  SegmentedControl,
  Field,
  Select,
  words,
} from "@console/kit";
import {
  offerWrapup,
  useActiveThreadSealed,
  getPageDraft,
  setPageDraft,
  subscribePageDraft,
  samePage,
  subscribePageLoad,
  getPageBaseline,
  subscribePageBaseline,
  subscribeSelectedSection,
  setSelectedSection,
  getPageNode,
  setPageNode,
  setPageUrl,
  getPageLang,
  getPageMode,
  getPageTranslations,
  keepOpenDoc,
  loadPageIntoStudio,
  loadBlockIntoStudio,
  isComposingDraft,
  setTranslationMode,
  reloadPreview,
  getPageKind,
  openPageInPlace,
  getModeration,
  subscribeModeration,
  saveDraft,
  publishDoc,
  goingLive,
  runTransition,
  RevisionConflictError,
  SharedRecordError,
  SharedDraftNotices,
  StudioMessages,
  useDiscardDraft,
  useRevertField,
  DraftGate,
  useDraftGate,
  useLockedDraftCount,
  viewEarlierVersions,
  viewLockedDrafts,
  useSharedDraft,
  canWriteShared,
  sharedDraftLine,
  sharedEditsStuck,
  watchOpenDoc,
  EMPTY_PAGE,
  type PageSchema,
  type PageSection,
  type StudioKind,
  type Moderation,
  type Transition,
  consoleNav,
  setPageDirty,
  useFacet,
  setFacet,
  resetFacet,
  apiUrl,
  isStudioAccessible,
  FrozenNote,
  sameValue,
  componentName,
  learnCatalogue,
  PageLifecycleBar,
  type Outcome,
  type Shown,
  transitionNotice,
  updatedNotice,
  fetchAuditSummary,
  type AuditSummary,
  openBlock,
  groupByProvider,
  ask,
} from "@console/sdk";
import { useConsoleChat } from "@console/aui";
import { unsavedWords } from "./unsaved-words";
import { SeoMetaGroup } from "./seo-meta-group";
import { TeaserGroup } from "./teaser-group";
import { BlogGroup } from "./blog-group";
import { moveItem } from "./move-item";
import { ChoiceButtons, SwatchButtons, fitsButtons, type Choice } from "./choice-control";
import { TextControl, type FieldText } from "./text-control";
import { duplicateSection as duplicateInList } from "./duplicate-section";
import { canAddRow, changeList, isOnWithDefault, listText, newRow, propShown, newProps, copyProps, shownValue, rowKey, rowTitle, rowUid, withProp } from "./row-fields";
import { RowThumb } from "./row-thumb";
import { notInstalled, retiredReason } from "./retired-slot";
import { AddToMenuRow } from "./add-to-menu";

/** One site language (GET /atelier/page/manifest → translation.languages). */
type Lang = { id: string; label: string; default: boolean };

/** The structural prop names that travel with the slot (shared across languages).
 *  — the studio locks them on a symmetric translation. */
const STRUCTURAL_PROPS = new Set(["anchor", "tone", "card_tone", "variant", "columns"]);

/** The section's looks: shown after its content, under Appearance. */
const APPEARANCE_PROPS = new Set([...STRUCTURAL_PROPS, "fit", "size", "height"]);

/** All of PageSchemaCodec::STRUCTURAL_PROPS: a symmetric translation inherits
 *  these from the source, so the studio locks them when editing one. */
const SOURCE_PROPS = new Set([...STRUCTURAL_PROPS, "ref", "mode", "source", "sort", "limit", "per_page"]);

/** The universal `anchor` prop (PageContent::clampProps accepts it on every
 *  top-level section, so no component declares it) — appended to each section
 *  card's Appearance group as a plain text field. */
const ANCHOR_PROP = "anchor";

/** One prop of a section, as returned by /atelier/page/manifest. */
type PropDef = Partial<FieldText> & {
  name: string;
  /** The assistant's wording for this prop — never shown (DECISIONS 0667). */
  meaning: string;
  /** A rows prop's add button ("Add feature"). */
  add?: string;
  /** Label, help and control of each field in a row. */
  fields?: Record<string, FieldText>;
  /** Enumerated values (tone/variant/columns) — render a select. */
  enum?: string[];
  /** The select's empty choice, only where it gives what no other choice does. */
  empty_label?: string;
  /** What the prop comes out as while it is not set. */
  default?: string;
  /** What a new section is saved with, where that is not the default (fit). */
  initial?: string;
  /** A repeatable row shape, e.g. "[{value,label}]" — render a rows editor. */
  shape?: string;
  /** Row fields of `shape` that hold a list of strings (pricing `features`) —
   *  render a one-per-line textarea, store an array (atelier-cms#47). */
  list_fields?: string[];
  /** Row fields of `shape` that hold a boolean (pricing `featured`) — render a
   *  checkbox, store a bool. */
  boolean_fields?: string[];
  /** Row fields of `shape` with fixed choices (slides `fit`) — render a select;
   *  "" is the "work it out" choice and stores nothing. */
  enum_fields?: Record<string, string[]>;
  /** The most rows the section takes (slides: 6) — Add hides at the cap. */
  max_rows?: number;
  /** Values a new row starts with (slides: overlay on). */
  row_defaults?: Record<string, unknown>;
  /** Shown only while each of these props has one of these values. */
  show_when?: Record<string, string[]>;
  /** This prop holds an image (a media:<id> token) — render a media picker. */
  image?: boolean;
  /** This prop holds a link target (a URL, a path, or a page reference token) —
   *  render the URL｜Page control the menu editor uses. */
  link?: boolean;
  /** This prop holds an embed token (entity:<…>) — render an embed picker. */
  embed?: boolean;
  /** This prop holds a global-block id — render a block picker. */
  block?: boolean;
  /** This prop is a typed boolean — render a checkbox, not a text input. */
  boolean?: boolean;
  /** This prop is a list of strings — render one per line, store an array. */
  list?: boolean;
  /** This prop is a nested panels list (accordion) — two levels deep, so it
   *  gets a dedicated panels editor (label + open + per-block component picker
   *  and props sub-form) instead of the flat rows editor. */
  panels?: boolean;
};

/** One placeable section component + its prop schema. The W6 metadata (icon /
 *  tier / provider) rides along for the picker: `icon` is the legacy server
 *  glyph (unused — the picker draws ComponentIcon), `provider` the contributing module
 *  (provenance grouping; ''/aincient_pages = built-in). */
type SectionDef = {
  component: string;
  /** Its name for people ("CTA Band"). */
  title?: string;
  use: string;
  props: PropDef[];
  icon?: string;
  tier?: string;
  provider?: string;
};

type Manifest = {
  sections: SectionDef[];
  layout?: SectionDef[];
  /** Reference placeables (embed / block) — merged into the editable palette. */
  reference?: SectionDef[];
  /** Components this kind no longer offers but existing slots may still use
   *  (DECISIONS 0455): their schema keeps a kept slot editable; never offered
   *  in the add / replace picker. */
  retired?: (SectionDef & { retired?: boolean })[];
  tones: string[];
  hero_variants: string[];
  /** The narrowed per-component variant enums. */
  variants?: Record<string, string[]>;
  /** The un-narrowed (discovered) per-component variant enums. */
  discovered_variants?: Record<string, string[]>;
  prop_vocab: Record<string, string>;
  /** Form entries of the props every section takes undeclared (`anchor`). */
  universal_fields?: Record<string, FieldText>;
  /** What each background looks like on this site: `tone` / `card_tone` → tone → hex. */
  tone_colors?: Record<string, Record<string, string>>;
  /** Prop / row-field names that hold an image (render a media picker). */
  image_props: string[];
  /** Prop / row-field names that hold a link target (render the URL｜Page control). */
  link_props?: string[];
  /** The bounded child allow-list for accordion panels — the components the
   *  panels editor offers per block (their prop schemas come from `sections`). */
  accordion_blocks?: string[];
  /** Translation bootstrap: site languages + governance flags. */
  translation: { languages: Lang[]; multilingual: boolean; allow_divergence: boolean };
};

const MANIFEST_URL = apiUrl("/page/manifest");


/** A compact, stable identity for dirty-detection (key order is fixed by us). */
const snapshot = (s: PageSchema | null): string => JSON.stringify(s ?? EMPTY_PAGE);

/** A stable slot id for a studio-added section. Matches PageStore::slotId's
 *  `[a-z0-9]{4,32}` shape, so the server PRESERVES it on save rather than
 *  minting a fresh one — which keeps a section's identity stable across a
 *  Publish/reload. That stable id is what the per-field diff matches draft
 *  sections to their saved baseline by (id, not array position), so the markers
 *  survive add/remove/reorder. */
function slotUid(): string {
  const buf = new Uint8Array(4);
  (globalThis.crypto ?? window.crypto).getRandomValues(buf);
  return Array.from(buf, (b) => b.toString(16).padStart(2, "0")).join("");
}

/** The room of a page that its first save just made, unless the person opened
 *  another one by the time the save was done. */
const adoptSavedPage = (node: string, doc: "page" | "block", langcode: string | null): void =>
  consoleNav.adoptAtRest(() => (getPageNode() === node ? { kind: "node", doc, nid: Number(node), langcode } : null));

/** What a section is known by while the page is edited: its place says nothing,
 *  somebody else may add or move sections meanwhile. */
const sectionKey = (section: PageSection, index: number): string => section.id || `#${index}`;
/** The insertion point after the last section. */
const AT_END = "";

/** Per-section dirty verdict relative to the saved baseline, aligned to the
 *  draft's section order: `changed` names the props whose value differs. A
 *  section with no saved counterpart (added this session) diffs against empty,
 *  so each populated prop simply lands in `changed` — the same count-badge +
 *  per-field-marker path a modified section takes (no separate "new" state). */
type SectionDiff = { changed: Set<string>; saved: Record<string, unknown> };

/** The field names inside a repeatable shape: "[{icon,title,body}]" → [icon,title,body]. */
function shapeFields(shape: string): string[] {
  const m = /\{([^}]*)\}/.exec(shape);
  return m ? m[1].split(",").map((s) => s.trim()).filter(Boolean) : [];
}

/* Placeable icons: the kit's ComponentIcon (inline SVG per built-in, a generic
 * mark for packs — DECISIONS 0455 D10); the manifest's legacy `icon` glyph is
 * no longer displayed. */

/** The props worth showing as a one-line summary of a collapsed section, in
 *  priority order — the first non-empty string wins. */
const SUMMARY_PROPS = ["heading", "title", "label", "quote", "name", "eyebrow", "body"];

/** A short, human summary of a section's content for its collapsed header. Uses
 *  the most title-like text prop; failing that, the count of repeatable rows. */
function summarize(section: PageSection, props: PropDef[]): string {
  for (const key of SUMMARY_PROPS) {
    const v = section.props[key];
    if (typeof v === "string" && v.trim()) {
      const t = v.trim();
      return t.length > 52 ? `${t.slice(0, 51)}…` : t;
    }
  }
  // No headline copy yet — fall back to the first repeatable prop's row count
  // (a flat rows shape or a nested panels list).
  const rows = props.find((p) => (p.shape || p.panels) && Array.isArray(section.props[p.name]));
  if (rows) {
    const n = (section.props[rows.name] as unknown[]).length;
    if (n) return `${n} ${(rows.label ?? words(rows.name)).toLowerCase()}`;
  }
  return "";
}

/** Whether the editor around it is read-only: a disabled fieldset turns off form
 *  controls, not a drag. */
const isOff = (el: Element): boolean => el.closest("fieldset:disabled") !== null;

/**
 * The page studio rail: a structured section editor over the working draft.
 *
 * The page parallel of BrandStudio. The shared page-state store is the single
 * source of truth — the agent's `preview_page` ops and the controls here both
 * write to it, and the live preview iframe re-renders from it. Everything is a
 * DRAFT: edits only repaint the preview. The one deliberate write is Publish,
 * which POSTs the whole schema to /atelier/page/save (create a new page node,
 * or a new revision of the one already published this session). Discard reverts
 * to the last saved baseline.
 */
export function PageStudio({ onClose }: { onClose: () => void }) {
  // Off-screen sheet (≤1099px, closed) → out of the tab order (audit N1).
  const railInert = useRailInert();
  const { closeSheets } = useStudioUI();
  // The runtime is read only to resolve the active thread's backend id when a
  // a Publish/Approve offers to wrap the conversation up (see commitPublish()).
  const runtime = useConsoleChat();
  const [manifest, setManifest] = useState<Manifest | null>(null);
  const [draft, setDraftState] = useState<PageSchema>(() => getPageDraft() ?? EMPTY_PAGE);
  // The last-saved schema snapshot the draft is diffed against for "dirty" —
  // mirrored from the page-state store, which owns it for both page studios
  // (DECISIONS 0453) and resets it on load / New / close / save / publish. Before
  // anything was loaded, the draft at mount is the baseline (opens clean).
  const [baseline, setBaseline] = useState<string>(() => snapshot(getPageBaseline() ?? getPageDraft() ?? EMPTY_PAGE));
  useEffect(() => subscribePageBaseline(() => setBaseline(snapshot(getPageBaseline() ?? EMPTY_PAGE))), []);
  // The node this session is editing — set by loading an existing page or by the
  // first Publish, so a second Publish revisions it instead of creating a
  // duplicate. Owned by the page-state store (loadPageIntoStudio can set it
  // before this component mounts); mirrored here for rendering.
  const [nodeId, setNodeIdState] = useState<string | null>(() => getPageNode());
  // Whether this session edits a full page or a reusable global block (the block
  // picker can switch the studio into block-authoring). Mirrored from the store.
  const [kind, setKind] = useState<StudioKind>(() => getPageKind());
  const [error, setError] = useState<string | null>(null);
  // `state`: the page's when it was said. Once somebody moved the page on, it is over.
  const [notice, setNotice] = useState<{ text: string; url?: string; live?: boolean; state: string } | null>(null);
  const say = useCallback((what: { text: string; url?: string; live?: boolean }) => setNotice({ ...what, state: getModeration().state }), []);
  // `publishing` doubles as the generic "a write is in flight" flag — it disables
  // every action (save / publish / transition) while one runs.
  const [publishing, setPublishing] = useState(false);
  // The editorial-state envelope for the open doc (state + label + legal
  // transitions + pending-draft flag + base_vid), mirrored from the page-state
  // store. Drives the action set, status badge, read-only mode and legibility.
  const [moderation, setModerationState] = useState<Moderation>(() => getModeration());
  // Whether the active thread is wrapped up (DECISIONS 0091) — a SECOND read-only
  // axis orthogonal to node access: a sealed thread freezes the studio even when
  // the user still holds update access on the node. DERIVED from (active thread
  // id, seal store) on every render — never cached: a cached copy stayed `true`
  // after a wrap-up switched us onto a fresh, unsealed thread, leaving the page
  // permanently unsaveable. See thread-seal-hooks.ts.
  const sealed = useActiveThreadSealed();
  // A stale-write conflict (HTTP 409): the page advanced since we loaded it, so a
  // save/publish would clobber newer work. Holds the server's current head vid;
  // the only way forward is Reload latest (rebase) — never a blind retry.
  const [conflict, setConflict] = useState<{ currentVid: number | null } | null>(null);
  // The page's shared draft (docs/shared-drafts.md); null where there is none:
  // the feature is off, a block, a page not created yet.
  const shared = useSharedDraft();
  // Other people's work is in the draft, and the person has yet to say what to do.
  const gated = useDraftGate() !== null;
  const lockedCount = useLockedDraftCount();
  const [recordError, setRecordError] = useState<SharedRecordError | null>(null);
  // Open when a discard would clear the whole page (no published baseline yet),
  // so the user confirms before the agent's/their work disappears.
  const [confirmingDiscard, setConfirmingDiscard] = useState(false);
  // The X steps back to the listing while a doc is open; this guards that step
  // behind a confirm when there are unsaved edits to lose.
  const [confirmingBack, setConfirmingBack] = useState(false);
  // Translation state: the language this draft edits (null = source), its layout
  // mode, the page's existing translations, the language-switcher open flag, and
  // a language awaiting a switch-while-dirty confirmation. Mirrored from the
  // page-state store (which loadPageIntoStudio populates) for rendering.
  const [lang, setLang] = useState<string | null>(() => getPageLang());
  const [mode, setMode] = useState<string | null>(() => getPageMode());
  const [translations, setTranslations] = useState<string[]>(() => getPageTranslations());
  const [switchingLang, setSwitchingLang] = useState(false);
  // A staged layout change (translations) awaiting the same confirm.
  const [pendingMode, setPendingMode] = useState<"asymmetric" | "symmetric" | null>(null);
  // While it runs nothing can be typed: the page is read again after it.
  const [changingMode, setChangingMode] = useState(false);
  // A staged language switch awaiting a dirty confirm. `{ to }` wraps the target
  // so the source (to: null) is distinguishable from "nothing pending" (null).
  const [pendingLang, setPendingLang] = useState<{ to: string | null } | null>(null);
  // Which section cards are expanded, by section ({@link sectionKey}): somebody
  // else may add or move sections meanwhile. The rail opens as a scannable
  // outline; a card opens for editing on click. Add auto-expands the new card.
  const [expanded, setExpanded] = useState<Set<string>>(() => new Set());
  // Where the component picker is open: before this section, or at AT_END.
  // null = no picker open. Only one is open at a time.
  const [insertAt, setInsertAt] = useState<string | null>(null);
  // Which section's Replace picker is open (a kept, no-longer-offered slot is
  // converted in place). Mutually exclusive with `insertAt` — one picker at a time.
  const [replaceAt, setReplaceAt] = useState<string | null>(null);
  // The rail root — scopes the click-to-focus scroll query to THIS studio's cards.
  const railRef = useRef<HTMLDivElement>(null);

  // Body vs Presence facet (pages only). Swaps this rail's editor AND the centre
  // preview (both read the shared page-facet store).
  const facet = useFacet();

  // Seed the store if it's empty so the preview + adapter context have a draft,
  // then mirror the store into local state (the store is the single source).
  useEffect(() => {
    if (getPageDraft() === null) setPageDraft(EMPTY_PAGE);
    else setDraftState(getPageDraft()!);
    return subscribePageDraft((s) => setDraftState(s ?? EMPTY_PAGE));
  }, []);

  // An existing page was loaded into the studio (deep-link or datatable action)
  // while we're already mounted: adopt it as the clean saved baseline so it opens
  // un-dirty, mirror the node, and clear any stale notice/confirm. (On a cold
  // open the initializers above already pick this up from the store.)
  useEffect(
    () =>
      subscribePageLoad((node) => {
        setNodeIdState(node);
        setKind(getPageKind());
        // Mirror the loaded translation's language/mode/existing-translations.
        setLang(getPageLang());
        setMode(getPageMode());
        setTranslations(getPageTranslations());
        setNotice(null);
        setError(null);
        setConfirmingDiscard(false);
        setPendingLang(null);
        setPendingMode(null);
        // A fresh load lands on a fresh revision → any stale-write conflict clears.
        setConflict(null);
        setRecordError(null);
        // A different document's slot ids don't apply — drop any preview selection.
        setSelectedSection(null);
        // A freshly loaded page always opens on its body facet.
        resetFacet();
      }),
    [],
  );

  // Click-to-focus: a click in the live preview selects its section — open that
  // card (add, never toggle, so a repeat click keeps it open) and scroll it into
  // view once the expand has laid out. Matches by stable slot id, so it's robust
  // to reorder. An id we don't hold (a spliced block, a stale frame) is ignored.
  useEffect(
    () =>
      subscribeSelectedSection((id) => {
        if (!id) return;
        if (!(getPageDraft()?.sections ?? []).some((s) => s.id === id)) return;
        setExpanded((prev) => (prev.has(id) ? prev : new Set(prev).add(id)));
        requestAnimationFrame(() => {
          railRef.current
            ?.querySelector(`[data-ain-sec-id="${CSS.escape(id)}"]`)
            ?.scrollIntoView({ block: "nearest", behavior: "smooth" });
        });
      }),
    [],
  );

  // Mirror the shared editorial-state envelope (load / New / every write updates
  // it in the store; we re-render the action set + badge from it).
  useEffect(() => subscribeModeration(() => setModerationState(getModeration())), []);
  // Load the section/prop catalog the editor renders from. Per-kind (W6): a
  // page's type is fixed at birth, so ONE fetch per studio load with the
  // current draft's type is right — the server compiles that kind's effective
  // palette (an unknown kind degrades to landing, same as sending none).
  const { missing } = useLoad(
    () => {
      const draftKind = (getPageDraft()?.type ?? "").trim();
      return ask<Manifest>(draftKind ? `${MANIFEST_URL}?kind=${encodeURIComponent(draftKind)}` : MANIFEST_URL);
    },
    (data) => {
      learnCatalogue(data);
      setManifest(data);
    },
    [],
  );

  const sections = draft.sections ?? [];
  const baselineSchema = useMemo(() => JSON.parse(baseline) as PageSchema, [baseline]);
  // Read back from the server a page has its keys in another order.
  const dirty = snapshot(draft) !== baseline && !samePage(draft, baselineSchema);
  // Publish the dirty verdict to the shell so a thread switch can guard against
  // dropping these unsaved edits (the switch fires outside the studio — see
  // page-dirty.ts). Reset to false on unmount so a stale `true` can't block a
  // later, unrelated switch.
  // On a shared draft edits are on the server already: only those that did not
  // get there are lost by leaving.
  const wouldLose = shared ? sharedEditsStuck() : dirty;
  useEffect(() => {
    setPageDirty(wouldLose);
    // Saved meanwhile: the question about the layout has no reason any more.
    if (!wouldLose) setPendingMode(null);
  }, [wouldLose]);
  useEffect(() => () => setPageDirty(false), []);
  // Publishable once there's something to render (a bare empty draft isn't).
  const hasContent = draft.type === "blog" || sections.length > 0;
  const isBlock = kind === "block";
  // A never-saved draft (no node yet) — the first Publish/Save creates the node.
  const isNew = nodeId === null;
  // Showing the content browser (nothing open, nothing being composed) — the
  // state the X leaves the studio from; otherwise X steps back to this listing.
  // An agent-built draft (sections, no node, authoringNew=false) is NOT at the
  // listing: it's composing, so the editor rail + the "Back to list" X apply.
  const atListing = isNew && !isComposingDraft();

  // ── Editorial state (DECISIONS 0094) ──────────────────────────────────────
  // The studio is read-only when the server says we can't update this revision
  // (review / archived / another author's draft / no perm) OR the conversation is
  // wrapped up — two orthogonal axes that both freeze editing. A new draft is
  // always editable (canEdit:true) until it exists.
  const closed = !moderation.canEdit || sealed || shared?.status === "stopped" || gated || changingMode;
  // Somebody else's pen is tied, or this person only watches (0658).
  const readOnly = closed || !canWriteShared(shared);
  // A live (published default) page carries a newer, not-yet-live revision — what
  // you're editing isn't what's live. After Save draft the latest revision's own
  // state is `draft`, so this keys off hasPendingDraft (the live default is still
  // published), not the latest state. The load-bearing "not live yet" signal.
  const draftPending = moderation.hasPendingDraft;
  // The state-legibility line: name WHY editing is blocked + the live↔draft delta,
  // never a bare disabled button. Read-only reasons first (most load-bearing), then
  // the pending-draft delta, then a plain draft note.
  // State-first: archived / in-review / sealed always carry their note (the
  // superuser operator can still edit them — canEdit follows Drupal entity access
  // — so the note, not the disabled state, is what explains the situation). A
  // read-only state names its unlock; a live page with a pending draft names the
  // live↔draft delta. Disabled buttons never appear without an explanation.
  const docNoun = isBlock ? "block" : "page";
  const legibility: string | null =
    sealed
      ? "This conversation is wrapped up — start a new thread to make more changes."
      : moderation.state === "archived"
        ? `Archived — not on the live site. Restore it to bring it back.`
        : moderation.state === "needs_review"
          ? moderation.canEdit
            ? "In review — approve to publish, or take it back to draft to change it."
            : "In review — waiting for approval before it goes live."
          : !moderation.canEdit
            ? `You don’t have access to edit this ${docNoun} right now.`
            : draftPending
              ? "Your changes aren’t live yet — Publish to update the live page."
              : moderation.state === "draft" && !isNew
                ? `This is a draft — not live yet. Publish to make it the live ${docNoun}.`
                : null;

  // Translation derived state. `lang === null` means the source/default language
  // (never locked). A non-source SYMMETRIC translation inherits the source layout,
  // so its structural controls are locked — only the copy is editable here.
  const languages: Lang[] = manifest?.translation?.languages ?? [];
  const multilingual = manifest?.translation?.multilingual ?? false;
  const allowDivergence = manifest?.translation?.allow_divergence ?? false;
  const sourceLabel = languages.find((l) => l.default)?.label ?? "source";
  const langLabel = lang ? languages.find((l) => l.id === lang)?.label ?? lang : sourceLabel;
  // The name shown on the document switcher (the panel-bar title). It doubles as
  // wayfinding ("which page am I editing?") and as the trigger for the open/new
  // picker, so a brand-new draft falls back to a neutral placeholder.
  const docName = (draft.title ?? "").trim() || (kind === "block" ? "Untitled block" : "Untitled page");
  const layoutLocked = lang !== null && mode === "symmetric";

  // Every edit writes the whole schema back to the store; the subscription above
  // then flows it into local state and the preview re-renders. One write path.
  // An edit is a change to the page as it is NOW, never to the one rendered: a
  // handler may run late (an upload), after somebody else's edits came in.
  const commit = useCallback((edit: (now: PageSchema) => PageSchema) => {
    const now = getPageDraft() ?? EMPTY_PAGE;
    const next = edit(now);
    if (next !== now) setPageDraft(next);
    setNotice(null);
    setError(null);
    // Any edit while a clear-confirm is pending makes it stale — dismiss it.
    setConfirmingDiscard(false);
  }, []);

  // The editable palette = inline sections + the reference placeables (embed /
  // block). A block being authored can't contain another block (one-level
  // expansion), so drop `block` from a block's own palette.
  const palette = useMemo(() => {
    const refs = (manifest?.reference ?? []).filter((s) => !(kind === "block" && s.component === "block"));
    return [...(manifest?.sections ?? []), ...refs];
  }, [manifest, kind]);

  const propDefs = useMemo(() => {
    const by = new Map<string, PropDef[]>();
    // Retired defs first so an offered def of the same name wins: a kept slot
    // whose component is no longer offered still finds its schema to edit.
    for (const s of manifest?.retired ?? []) by.set(s.component, s.props);
    for (const s of palette) by.set(s.component, s.props);
    return by;
  }, [palette, manifest]);

  // Image-bearing prop / row-field names (manifest-driven) → render a media
  // picker for them, in both top-level props and repeatable rows.
  const imageProps = useMemo(() => new Set(manifest?.image_props ?? []), [manifest]);

  // Link-bearing prop / row-field names (manifest-driven) → render the URL｜Page
  // target control for them, in both top-level props and repeatable rows.
  const linkProps = useMemo(() => new Set(manifest?.link_props ?? []), [manifest]);

  // Accordion panels editor: the bounded child allow-list + a lookup of each
  // child component's prop schema (children are leaf sections, so their defs
  // live in `propDefs`). Threaded into the panels editor's per-block picker.
  const blockComponents = useMemo(() => manifest?.accordion_blocks ?? [], [manifest]);
  const blockDefs = useCallback((component: string) => propDefs.get(component) ?? [], [propDefs]);
  // A page has its shared draft for this; a block has only what is on the screen.
  const lostWords = conflict && wouldLose && !shared ? unsavedWords(baselineSchema, draft, blockDefs) : [];

  const setMeta = (patch: Partial<PageSchema>) => commit((now) => ({ ...now, ...patch }));

  // The section at a rendered position, wherever it is by the time of the edit.
  const keyAt = (index: number): string => (sections[index] ? sectionKey(sections[index], index) : AT_END);
  const editSections = (edit: (now: PageSection[]) => PageSection[]) =>
    commit((now) => {
      const before = now.sections ?? [];
      const after = edit(before);
      return after === before ? now : { ...now, sections: after };
    });
  const indexOf = (list: PageSection[], key: string): number => list.findIndex((s, i) => sectionKey(s, i) === key);
  const closePickers = () => {
    setInsertAt(null);
    setReplaceAt(null);
  };
  const openInsert = (at: number) => {
    setReplaceAt(null);
    setInsertAt(keyAt(at));
  };
  const openReplace = (at: number) => {
    setInsertAt(null);
    setReplaceAt(keyAt(at));
  };
  const toggleSection = (index: number) =>
    setExpanded((prev) => {
      const next = new Set(prev);
      const key = keyAt(index);
      if (!next.delete(key)) next.add(key);
      return next;
    });
  const expand = (key: string) => setExpanded((prev) => new Set(prev).add(key));

  const setSectionProp = (index: number, prop: string, value: unknown) => {
    const key = keyAt(index);
    editSections((now) => {
      const at = indexOf(now, key);
      return at < 0 ? now : now.map((s, i) => (i === at ? { ...s, props: withProp(s.props, prop, value) } : s));
    });
  };

  // Insert a section at `at` (default end), from a searchable insertion-point
  // picker. The new card opens for editing, and the picker closes.
  const addSection = (component: string, at: number = sections.length) => {
    if (layoutLocked) return;
    // Stamp a stable id now (the server preserves it) so the per-field diff can
    // match this section to its saved baseline after a Publish/reload.
    const id = slotUid();
    const before = keyAt(at);
    expand(id);
    closePickers();
    editSections((now) => {
      const i = indexOf(now, before);
      const index = i < 0 ? now.length : i;
      return [...now.slice(0, index), { id, component, props: newProps(blockDefs(component)) }, ...now.slice(index)];
    });
  };

  // Replace a section in place (the kept, no-longer-offered slot's Replace
  // action): same slot id + position, the new component's props reset to its
  // defaults exactly as a fresh add does. The card stays open for editing.
  const replaceSection = (index: number, component: string) => {
    if (layoutLocked || index < 0 || index >= sections.length) return;
    const key = keyAt(index);
    const id = sections[index].id || slotUid();
    setReplaceAt(null);
    expand(id);
    editSections((now) => {
      const at = indexOf(now, key);
      return at < 0 ? now : now.map((s, i) => (i === at ? { id, component, props: newProps(blockDefs(component)) } : s));
    });
  };

  const removeSection = (index: number) => {
    if (layoutLocked) return;
    const key = keyAt(index);
    closePickers();
    editSections((now) => now.filter((s, i) => sectionKey(s, i) !== key));
  };

  // Duplicate (atelier-cms#54): the copy lands under the original and opens
  // for editing.
  const duplicateSection = (index: number) => {
    if (layoutLocked) return;
    const key = keyAt(index);
    const id = slotUid();
    closePickers();
    expand(id);
    editSections((now) =>
      duplicateInList(now, indexOf(now, key), id).map((s) =>
        s.id === id ? { ...s, props: copyProps(s.props, blockDefs(s.component)) } : s,
      ),
    );
  };

  const moveSection = (index: number, delta: number) => {
    if (layoutLocked) return;
    const key = keyAt(index);
    closePickers();
    editSections((now) => {
      const from = indexOf(now, key);
      return moveItem(now, from, from + delta);
    });
  };

  // Drag-reorder (study 02, Plate 11): the grip drags, any row is a drop
  // target. The section in flight lives in a ref — no re-render needed until
  // the drop commits the splice.
  const dragFrom = useRef<string | null>(null);
  const moveSectionTo = (from: string, to: string) => {
    if (layoutLocked) return;
    closePickers();
    editSections((now) => moveItem(now, indexOf(now, from), indexOf(now, to)));
  };

  // The langcode a write targets (null = the source). Pages and blocks both
  // translate per language. Centralised so every handler agrees.
  const writeLang = lang;

  // Fold a write's returned envelope into the studio: remember the (maybe
  // newly-minted) node + url, track a freshly-created translation, and repaint
  // the preview so it stays authoritative. (The store already adopted the saved
  // schema as the baseline.)
  const absorbWrite = useCallback(
    (result: Record<string, unknown>) => {
      if (result?.node_id) {
        const id = String(result.node_id);
        setNodeIdState(id);
        setPageNode(id);
      }
      if (!isBlock) setPageUrl(typeof result?.url === "string" ? (result.url as string) : null);
      if (lang && !translations.includes(lang)) setTranslations((t) => [...t, lang]);
      reloadPreview();
    },
    [isBlock, lang, translations],
  );

  // One catch for every write: a 409 raises the stale-write conflict banner (the
  // only safe path is Reload latest — never a blind retry); anything else is a
  // plain error line with the verb that failed.
  const failWrite = useCallback((verb: string, e: unknown, here: () => boolean) => {
    if (!here()) {
      // The banners are about the open document; this was another one.
      setError(`Couldn’t ${verb} (the page you left): ${e instanceof Error ? e.message : e}`);
      return;
    }
    if (e instanceof SharedRecordError) {
      setRecordError(e);
    } else if (e instanceof RevisionConflictError) {
      setConflict({ currentVid: e.currentVid });
    } else {
      setError(`Couldn’t ${verb}: ${e instanceof Error ? e.message : e}`);
    }
  }, []);

  // The "View page ↗" ref a wrap-up celebration links to: a page carries its live
  // url + node, a block has no standalone page so it links nowhere.
  const wrapupRef = useCallback(
    (result: Record<string, unknown>): { url?: string; node?: string } =>
      isBlock
        ? {}
        : {
            ...(typeof result?.url === "string" ? { url: result.url as string } : {}),
            ...(result?.node_id ? { node: String(result.node_id) } : nodeId ? { node: nodeId } : {}),
          },
    [isBlock, nodeId],
  );

  // A save that threw may have found the page made by an earlier one, whose
  // answer was lost: from then on this is that page.
  const adoptMade = useCallback(
    (here: () => boolean) => {
      const node = getPageNode();
      if (nodeId !== null || node === null || !here()) return;
      setNodeIdState(node);
      adoptSavedPage(node, kind, writeLang);
    },
    [nodeId, kind, writeLang],
  );

  // Save draft — the decoupled "Update": persist a forward revision WITHOUT going
  // live. Leaves the conversation running (no wrap-up); a published page keeps its
  // live copy and gains a pending draft.
  const saveDraftAction = useCallback(async () => {
    const here = watchOpenDoc();
    setPublishing(true);
    setError(null);
    setRecordError(null);
    setNotice(null);
    try {
      const wasNew = nodeId === null;
      const result = await saveDraft(draft, kind, nodeId, writeLang);
      if (!here()) return;
      absorbWrite(result);
      // A brand-new page just gained a node identity in place — adopt the node
      // room so the machine + URL leave /content/new for /content/node/<nid>
      // WITHOUT switching the conversation or reloading the doc we already hold
      // (mirrors commitPublish's first-mint adopt).
      if (wasNew && result?.node_id) {
        adoptSavedPage(String(result.node_id), kind, writeLang);
      }
      say({ text: "Draft saved", url: typeof result?.url === "string" ? (result.url as string) : undefined });
    } catch (e) {
      adoptMade(here);
      failWrite("save the draft", e, here);
    } finally {
      setPublishing(false);
    }
  }, [draft, kind, nodeId, writeLang, absorbWrite, failWrite, adoptMade]);

  // Publish — the one-click save+go-live. A brand-new page is created as a draft
  // first (so /publish has a node id), then published. Publishing is the genuine
  // terminal "done" beat → it offers the wrap-up (DECISIONS 0093, refined by 0094:
  // only publish/approve, not save-draft or submit-for-review).
  const compare = useCallback(
    async (opts: { saved: boolean }) => {
      const here = watchOpenDoc();
      setError(null);
      setRecordError(null);
      try {
        const list = await goingLive(opts);
        return here() ? list : null;
      } catch (e) {
        failWrite("compare with the live version", e, here);
        return null;
      }
    },
    [failWrite],
  );

  const commitPublish = useCallback(async (shown: Shown): Promise<Outcome> => {
    const here = watchOpenDoc();
    setPublishing(true);
    setError(null);
    setRecordError(null);
    setNotice(null);
    try {
      let node = nodeId;
      if (node === null) {
        const created = await saveDraft(draft, kind, null, writeLang, shown);
        node = created?.node_id ? String(created.node_id) : null;
        if (node === null) throw new Error("the page could not be created");
        if (!here()) throw new Error("it was saved as a draft, not published.");
        setNodeIdState(node);
        setPageNode(node);
        // The draft just gained a node identity in place — adopt the node room so
        // the machine + URL catch up WITHOUT switching the conversation we're
        // publishing from or reloading the doc we already hold.
        adoptSavedPage(node, kind, writeLang);
      }
      // A new one goes live as it was just saved, nothing added since.
      const result = await publishDoc(nodeId === null ? null : draft, kind, node, writeLang, shown);
      if (!here()) return;
      absorbWrite(result);
      const what = lang ? `${langLabel} translation` : isBlock ? "Block" : "Page";
      say({ text: `${what} published`, live: true, url: typeof result?.url === "string" ? (result.url as string) : undefined });
      offerWrapup(runtime.activeThread().remoteId, wrapupRef(result));
    } catch (e) {
      adoptMade(here);
      if (here() && e instanceof SharedRecordError && e.notAsShown) return "changed";
      failWrite("publish", e, here);
    } finally {
      setPublishing(false);
    }
  }, [draft, kind, nodeId, writeLang, isBlock, lang, langLabel, absorbWrite, failWrite, adoptMade, wrapupRef, runtime]);

  // A pure editorial transition (the shipped ones or a site's own). One that
  // moves the page forward carries the unsaved edits — the lifecycle bar says so
  // with `saveFirst` (page-lifecycle.ts) — so the next person sees them. Landing
  // live (Approve, a fast-track) wraps up too.
  const commitTransition = useCallback(
    async (t: Transition, { saveFirst, shown }: { saveFirst: boolean; shown?: Shown }): Promise<Outcome> => {
      if (nodeId === null) return;
      const here = watchOpenDoc();
      setPublishing(true);
      setError(null);
      setRecordError(null);
      setNotice(null);
      try {
        let vid = shown?.vid;
        if (saveFirst) {
          const saved = await saveDraft(draft, kind, nodeId, writeLang, shown);
          if (!here()) throw new Error("it was saved, but not moved on.");
          absorbWrite(saved);
          vid = (saved.recorded_vid as number | null | undefined) ?? undefined;
        }
        const result = await runTransition(t.id, kind, nodeId, vid);
        if (!here()) return;
        reloadPreview();
        if (t.to_published) {
          const what = isBlock ? "Block" : "Page";
          say({ text: `${what} published`, live: true, url: typeof result?.url === "string" ? (result.url as string) : undefined });
        } else {
          say({ text: transitionNotice(t) });
        }
        if (t.to_published) {
          offerWrapup(runtime.activeThread().remoteId, wrapupRef(result));
        }
      } catch (e) {
        if (here() && e instanceof SharedRecordError && e.notAsShown) return "changed";
        failWrite(t.label.toLowerCase(), e, here);
      } finally {
        setPublishing(false);
      }
    },
    [nodeId, draft, kind, writeLang, isBlock, absorbWrite, failWrite, wrapupRef, runtime],
  );

  // Resolve a 409 by reloading the latest revision (rebase): the studio adopts the
  // newer head as its baseline + base_vid. The local edits are dropped — taking
  // the latest is the safe default; "View what changed" is a later refinement.
  const reloadLatest = useCallback(() => {
    if (nodeId === null) {
      setConflict(null);
      return;
    }
    const reload = isBlock ? loadBlockIntoStudio(nodeId, writeLang) : loadPageIntoStudio(nodeId, writeLang);
    void reload
      .then(() => setConflict(null))
      .catch((e) => setError(`Couldn’t reload: ${e instanceof Error ? e.message : e}`));
  }, [nodeId, isBlock, writeLang]);

  // The X is a two-stage back: with a doc open it steps back to the listing (the
  // content browser); already on the listing, it leaves the studio. A dirty doc
  // confirms first so unsaved edits aren't dropped silently.
  const backOrClose = useCallback(() => {
    if (getPageNode() === null && !isComposingDraft()) {
      onClose();
      return;
    }
    if (wouldLose) {
      setConfirmingBack(true);
      return;
    }
    // Node → list is a real room move: the machine switches to the list room's
    // thread and closes the doc (releasing its lock) via commitSwitch.
    consoleNav.enterRoom({ kind: "list" });
  }, [onClose, wouldLose]);

  // Load a language into the studio (null = the source/default). The default
  // option maps to null so the source is never treated as a locked translation.
  // A langcode change is a DIFFERENT node room (same nid → same homed threads), so
  // we reload the translation ourselves and `adoptRoom` the machine to the new
  // langcode WITHOUT a thread switch (enterRoom would abandon the conversation).
  const loadLang = useCallback(
    (target: string | null) => {
      if (!nodeId) return;
      void (isBlock ? loadBlockIntoStudio(nodeId, target) : loadPageIntoStudio(nodeId, target))
        .then(() => {
          // The page's draft may open late: the person may be elsewhere by now,
          // or on the way there.
          consoleNav.adoptAtRest(() =>
            getPageNode() !== nodeId || getPageLang() !== target
              ? null
              : { kind: "node", doc: isBlock ? "block" : "page", nid: Number(nodeId), langcode: target },
          );
        })
        .catch((e) => {
          // The page stays open in the language it is in.
          keepOpenDoc();
          setError(`Couldn’t switch language: ${e instanceof Error ? e.message : e}`);
        });
    },
    [nodeId, isBlock],
  );

  // Switch the editing language. Loading replaces the draft, so while it's dirty
  // we stage the switch behind a confirm; clean, switch straight away.
  const switchLang = useCallback(
    (target: string | null) => {
      setSwitchingLang(false);
      if (target === lang || !nodeId) return;
      if (wouldLose) {
        setPendingLang({ to: target });
        return;
      }
      loadLang(target);
    },
    [lang, nodeId, wouldLose, loadLang],
  );

  // Flip the current translation's layout mode (copy-on-write diverge / converge),
  // then it reloads with the new structure + mode.
  // Unsaved edits would go with that, so it asks first.
  const flipMode = useCallback(
    (next: "asymmetric" | "symmetric", discard = false) => {
      setPendingMode(null);
      if (!nodeId || !lang) return;
      if (wouldLose && !discard) {
        setPendingMode(next);
        return;
      }
      setChangingMode(true);
      void setTranslationMode(nodeId, lang, next)
        .then(() => setMode(getPageMode()))
        .catch((e) => setError(`Couldn’t change layout mode: ${e instanceof Error ? e.message : e}`))
        .finally(() => setChangingMode(false));
    },
    [nodeId, lang, wouldLose],
  );

  const confirmLangSwitch = useCallback(() => {
    const target = pendingLang;
    setPendingLang(null);
    if (target) loadLang(target.to);
  }, [pendingLang, loadLang]);

  // What Discard restores: the last published page, or the empty page if this
  // session never published.
  const baselineHasContent =
    baselineSchema.type === "blog" || (baselineSchema.sections?.length ?? 0) > 0;

  // Per-field dirty diff against the saved baseline (the Brand-studio parallel,
  // but over a nested page-schema rather than a flat token map). The page title
  // is one field; every section is matched to its saved counterpart BY ID
  // (stable across reorder/insert), then its props are compared field-by-field.
  // A section with no saved counterpart diffs against empty props, so each
  // populated prop lands in `changed` — the same uniform path. Drives the accent
  // dot + one-field revert on each control and the count badge on each card.
  const titleDirty = (draft.title ?? "") !== (baselineSchema.title ?? "");
  const sectionDiffs = useMemo<SectionDiff[]>(() => {
    const baseById = new Map<string, PageSection>();
    for (const s of baselineSchema.sections ?? []) if (s.id) baseById.set(s.id, s);
    return (draft.sections ?? []).map((s) => {
      const base = s.id ? baseById.get(s.id) : undefined;
      // What a new section starts with is not an edit.
      const baseProps = base?.props ?? newProps(blockDefs(s.component));
      const changed = new Set<string>();
      for (const key of new Set([...Object.keys(base?.props ?? {}), ...Object.keys(s.props ?? {})])) {
        if (!sameValue(baseProps[key], s.props?.[key])) changed.add(key);
      }
      return { changed, saved: baseProps };
    });
  }, [draft, baselineSchema, blockDefs]);

  // Revert one field to its saved value (the page parallel of Brand's per-token
  // revert): snap just that prop — or the title — back to the baseline, leaving
  // every other edit intact. setSectionProp deletes on an empty/undefined value,
  // so reverting a prop the baseline never had simply drops it. Plain closures
  // (like setMeta/setSectionProp) so they always see the current draft.
  // Where somebody else worked in the field too, it asks first.
  // Said about a state that is over: a choice that was made, a page that was
  // changed since it was saved.
  const choosing = shared?.code === "choose";
  useEffect(() => {
    if (!choosing) setError(null);
  }, [choosing]);
  useEffect(() => {
    if (dirty) setNotice(null);
  }, [dirty]);
  const { revert: revertField, dialog: revertDialog } = useRevertField(setError);
  const revertTitle = () => {
    const title = baselineSchema.title ?? "";
    revertField(kind === "block" ? "Block name" : "Title", { ...draft, title }, () => setMeta({ title }));
  };
  const revertSectionProp = (index: number, prop: string) => {
    const sec = sections[index];
    const base = sec?.id ? (baselineSchema.sections ?? []).find((b) => b.id === sec.id) : undefined;
    const defs = blockDefs(sec?.component ?? "");
    const value = (base?.props ?? newProps(defs))[prop];
    const key = keyAt(index);
    const back = (now: PageSection[]): PageSection[] => {
      const at = indexOf(now, key);
      return at < 0 ? now : now.map((s, i) => (i === at ? { ...s, props: withProp(s.props, prop, value) } : s));
    };
    revertField(defs.find((d) => d.name === prop)?.label ?? words(prop), { ...draft, sections: back(sections) }, () => editSections(back));
  };

  // The single revert path: restore the baseline and clear the confirm.
  const doDiscard = () => {
    setPageDraft(baselineSchema, { discard: true });
    setConfirmingDiscard(false);
    setNotice(null);
    setError(null);
  };

  // Discard reverts to the last published page. When nothing's published the
  // baseline is empty, so a discard would wipe the whole (likely agent-built)
  // preview — confirm first in that case; a plain revert needs no confirmation.
  // In a shared draft it asks whose work would go (0672).
  const { ask: askDiscard, dialog: discardDialog } = useDiscardDraft({ onDiscard: doDiscard, onError: setError, onStarted: () => setNotice(null) });
  const discard = () => {
    if (shared) askDiscard();
    else if (baselineHasContent) doDiscard();
    else setConfirmingDiscard(true);
  };

  const allOpen = sections.every((s, i) => expanded.has(sectionKey(s, i)));

  // Components offered in the "add section" picker — the merged palette.
  const available = palette;

  return (
    <div className="ain-studio__rail" ref={railRef} data-testid="studio-rail" inert={railInert} data-studio="content">
      {discardDialog}
      {revertDialog}
      {/* Discard / Publish / leave pin to the top bar (reachable when the rail
          collapses to a sheet). The language switcher and "Open…" stay in the
          rail head — their popovers anchor to the rail. */}
      <StudioActionsPortal>
        {/* The page's lifecycle — the same bar Checks renders (DECISIONS 0454):
            state chip, Save draft, one primary with a menu for the rest. The
            Checks hand-off is no longer here: it is the rail's Checks row. */}
        {!atListing && (
          <PageLifecycleBar
            moderation={moderation}
            docNoun={docNoun}
            doc={`${kind}:${nodeId ?? "new"}:${lang ?? ""}`}
            isNew={isNew}
            dirty={dirty}
            dirtyLabel={shared ? "new changes" : undefined}
            busy={publishing}
            canWrite={!closed}
            paused={!closed && readOnly}
            hasContent={hasContent}
            note={legibility}
            onDiscard={discard}
            lockedDrafts={{ count: lockedCount, view: () => viewLockedDrafts() }}
            onEarlier={shared ? viewEarlierVersions : undefined}
            saveTitle={shared ? "Add these changes to the page’s versions — not live yet" : undefined}
            onSaveDraft={() => void saveDraftAction()}
            compare={compare}
            onPublish={commitPublish}
            onTransition={commitTransition}
          />
        )}
        <IconButton
          label={atListing ? "Close Pages" : "Back to page list"} className="ain-topbar__leave"
          onClick={backOrClose}
          title={atListing ? "Leave Pages" : "Back to the page list"}
        >
          <XIcon />
        </IconButton>
      </StudioActionsPortal>
      <PanelBar
        title={docName}
        actions={
          <>
            {/* Body ｜ Presence facet — pages only, hidden on the listing. Swaps
                this rail + the centre preview via the shared page-facet store. */}
            {kind === "page" && !atListing && (
              <SegmentedControl
                label="Editor facet"
                value={facet}
                onChange={setFacet}
                options={[
                  { value: "body", label: "Body", title: "Edit the page itself" },
                  { value: "presence", label: "Presence", title: "Edit how the page appears when referenced — SEO, social, search" },
                ]}
              />
            )}
            {multilingual && nodeId && (
              <Button
                onClick={() => setSwitchingLang((s) => !s)}
                disabled={publishing}
                aria-expanded={switchingLang}
                title="Choose which language you’re editing"
              >
                {langLabel} <ChevronDownIcon />
              </Button>
            )}
            <IconButton label="Hide editor" className="ain-studio__sheetclose" onClick={closeSheets}>
              <XIcon />
            </IconButton>
          </>
        }
      />

      {/* On the listing (no doc open) the preview shows the content browser, so the
          editor form has no document to bind to — rendering its empty fields would
          fight the listing and read as out-of-sync. Hide the whole editor body and
          point the user at the list instead; picking/New re-renders this with a doc. */}
      {atListing ? (
        <>
          {/* What did not get in from a page just left. */}
          <SharedDraftNotices recordError={null} onUpdated={() => undefined} />
          <p className="ain-studio__hint">
            Pick a {isBlock ? "block" : "page"} from the list to edit it here — or start a new one.
          </p>
        </>
      ) : (
      <>
      {/* The legibility line (DECISIONS 0094): why editing is blocked, or how
          the draft differs from live. The state itself is the top bar's chip
          (0454) — one home, beside the buttons that change it. */}
      {legibility && (
        <div className="ain-studio__modbar" data-state={moderation.state}>
          <span className="ain-studio__modnote">{legibility}</span>
        </div>
      )}

      {/* Checks' verdict on the saved page, and the way into Checks (0454) —
          a rail row, not a top-bar button: it changes nothing, it opens another
          studio. Page-only; hidden when Checks is switched off (0440). */}
      {kind === "page" && nodeId && isStudioAccessible("checks") && (
        <ChecksRow nodeId={nodeId} lang={writeLang} dirty={dirty} savedVid={moderation.baseVid} busy={changingMode} />
      )}

      {/* "Add to menu" (atelier-cms#35): stages a link to this page in the
          Navigation & Pages chrome DRAFT — never publishes. Page-only; hidden
          when that studio is switched off / not accessible. Keyed on the node
          so a staged-confirmation never carries over to another page. */}
      {kind === "page" && isStudioAccessible("globals") && (
        <AddToMenuRow
          key={nodeId ?? "new"}
          nodeId={nodeId}
          title={(baselineSchema.title ?? "").trim() || (draft.title ?? "").trim() || "Untitled page"}
        />
      )}

      <DraftGate onLeave={() => consoleNav.enterRoom({ kind: "list" })} />
      <SharedDraftNotices
        recordError={recordError}
        onUpdated={(dropped) => {
          setRecordError(null);
          say({ text: updatedNotice(dropped) });
        }}
      />

      {/* Stale-write conflict (HTTP 409): the page advanced under us. The only safe
          move is to take the latest revision (rebase) — never a blind retry. */}
      <StudioMessages>
      {conflict && (
        <div className="ain-studio__conflict" role="alert">
          <span className="ain-studio__conflictmsg">
            {shared
              ? "Somebody else saved this page just now, so nothing went live. Load their version, have a look, then try again."
              : `This ${docNoun} changed since you opened it — saving would overwrite newer work.`}
            {wouldLose && " Your unsaved changes will be lost when you reload."}
            {lostWords.length > 0 && " To keep these words, copy them first:"}
          </span>
          {lostWords.length > 0 && (
            <ul className="ain-studio__lostwords">
              {lostWords.map((text) => <li key={text}>{text}</li>)}
            </ul>
          )}
          <div className="ain-studio__confirmbtns">
            <Button variant="primary" onClick={reloadLatest}>
              Reload latest
            </Button>
            <Button onClick={() => setConflict(null)}>
              Dismiss
            </Button>
          </div>
        </div>
      )}
      {error && <Notice tone="error" panel>{error}</Notice>}
      </StudioMessages>

      {switchingLang && (
        <div className="ain-pagepick" role="listbox" aria-label="Choose editing language">
          {languages.map((l) => {
            const target = l.default ? null : l.id;
            const isCurrent = (lang ?? null) === target;
            const exists = l.default || translations.includes(l.id);
            return (
              <button
                key={l.id}
                type="button"
                role="option"
                aria-selected={isCurrent}
                className="ain-btn ain-pagepick__item"
                data-current={isCurrent || undefined}
                onClick={() => switchLang(target)}
                title={l.default ? "Source language" : exists ? `Edit the ${l.label} translation` : `Start a ${l.label} translation`}
              >
                <span className="ain-pagepick__title">
                  {l.label}
                  {l.default && " · source"}
                  {!l.default && !exists && " · new"}
                </span>
                {isCurrent && <CheckIcon />}
              </button>
            );
          })}
        </div>
      )}

      {pendingLang && (
        <div className="ain-studio__confirm" role="alertdialog" aria-label="Confirm switch language">
          <span className="ain-studio__confirmmsg">
            Switch language? Your unsaved changes will be lost.
          </span>
          <div className="ain-studio__confirmbtns">
            <Button onClick={() => setPendingLang(null)}>
              Cancel
            </Button>
            <Button variant="danger" onClick={confirmLangSwitch}>
              Discard &amp; switch
            </Button>
          </div>
        </div>
      )}

      {pendingMode && nodeId && (
        <div className="ain-studio__confirm" role="alertdialog" aria-label="Confirm layout change">
          <span className="ain-studio__confirmmsg">
            Change the layout? Your last changes are not shared yet, and may not fit the other one.
          </span>
          <div className="ain-studio__confirmbtns">
            <Button onClick={() => setPendingMode(null)}>
              Cancel
            </Button>
            <Button variant="danger" disabled={publishing || readOnly} onClick={() => flipMode(pendingMode, true)}>
              Change layout anyway
            </Button>
          </div>
        </div>
      )}

      {/* Asked by buttons in the top bar. */}
      <StudioMessages>
      {confirmingBack && (
        <div className="ain-studio__confirm" role="alertdialog" aria-label="Confirm back to list">
          <span className="ain-studio__confirmmsg">
            Back to the {isBlock ? "block" : "page"} list? Your unsaved changes will be lost.
          </span>
          <div className="ain-studio__confirmbtns">
            <Button onClick={() => setConfirmingBack(false)}>
              Cancel
            </Button>
            <Button
              variant="danger"
              onClick={() => {
                setConfirmingBack(false);
                consoleNav.enterRoom({ kind: "list" });
              }}
            >
              Discard &amp; leave
            </Button>
          </div>
        </div>
      )}

      {confirmingDiscard && (
        <div className="ain-studio__confirm" role="alertdialog" aria-label="Confirm discard">
          <span className="ain-studio__confirmmsg">
            Clear the whole page? This can’t be undone.
          </span>
          <div className="ain-studio__confirmbtns">
            <Button onClick={() => setConfirmingDiscard(false)}>
              Cancel
            </Button>
            <Button variant="danger" onClick={doDiscard} disabled={readOnly}>
              Clear
            </Button>
          </div>
        </div>
      )}
      </StudioMessages>

      <StudioStatus
        attention={shared?.status === "retrying"}
        dirty={shared ? shared.status === "retrying" && sharedDraftLine(shared, dirty) : dirty && <>{sections.length} section{sections.length === 1 ? "" : "s"} · unsaved · preview only</>}
        saved={
          notice?.state === moderation.state && (
            <>
              {notice.text}
              {notice.url && (
                <>
                  {" · "}
                  <a className="ain-preview__open" href={notice.url} target="_blank" rel="noreferrer">
                    View
                    <NewTabMark />
                  </a>
                </>
              )}
              {notice.live && <FrozenNote />}
            </>
          )
        }
      >
        {(shared && sharedDraftLine(shared, dirty)) || (hasContent ? "Matches the saved page" : "Empty page — add a section or ask the assistant")}
      </StudioStatus>

      {lang && mode && (
        <div className="ain-studio__langnote" data-mode={mode}>
          {mode === "symmetric" ? (
            <>
              <span className="ain-studio__langnotetxt">
                Layout inherited from <strong>{sourceLabel}</strong> — translate the copy here; layout edits follow the source.
              </span>
              {allowDivergence && !isBlock && (
                <Button
                  onClick={() => flipMode("asymmetric")}
                  disabled={publishing || readOnly}
                  title="Give this language its own layout (it will stop following the source). Visitors see it after Publish."
                >
                  Make layout independent
                </Button>
              )}
            </>
          ) : (
            <>
              <span className="ain-studio__langnotetxt">
                <strong>Independent layout</strong> — diverged from {sourceLabel}; source layout edits no longer apply.
              </span>
              <Button
                onClick={() => flipMode("symmetric")}
                disabled={publishing || readOnly}
                title="Re-inherit the source layout (keeps your translated copy). Visitors see it after Publish."
              >
                Re-inherit source layout
              </Button>
            </>
          )}
        </div>
      )}

      {!manifest && missing && <FailedState {...missing}>The sections and fields could not be loaded.</FailedState>}
      {!manifest && !missing && <LoadingState variant="fields" label="Loading the page" />}

      {/* Presence facet (pages only): the teaser-card + SEO/metadata editors over
          draft.teaser / draft.meta, disabled read-only like the body rail. The
          centre preview swaps to the teaser/social/search cards in tandem
          (page-facet store). */}
      {manifest && facet === "presence" && kind === "page" && (
        <fieldset className="ain-studio__groups" disabled={readOnly}>
          <TeaserGroup baseline={baselineSchema.teaser} />
          <SeoMetaGroup baseline={baselineSchema.meta} />
        </fieldset>
      )}

      {manifest && facet === "body" && (
        // A disabled fieldset makes the whole section editor read-only in one
        // place when access (canEdit) or the thread lock says so — native form
        // disabling cascades to every input/select/button inside.
        <fieldset className="ain-studio__groups" disabled={readOnly}>
          {/* Page-level meta. */}
          <StudioGroup
            title={kind === "block" ? "Block" : "Page"}
            note={
              kind === "block"
                ? "A reusable block — place it on any page with a “Block” section. Editing it here updates every page that uses it."
                : undefined
            }
          >
            <label className="ain-field" data-dirty={titleDirty || undefined}>
              <span className="ain-field__label">
                <span className="ain-field__labeltext">{kind === "block" ? "Block name" : "Title"}</span>
                {titleDirty && <FieldRevert label={kind === "block" ? "block name" : "title"} onRevert={revertTitle} />}
              </span>
              <input
                className="ain-field__input"
                value={String(draft.title ?? "")}
                onChange={(e) => setMeta({ title: e.target.value })}
                maxLength={255}
                placeholder={kind === "block" ? "Untitled block" : "Untitled page"}
                spellCheck={false}
              />
            </label>
            {/* The page TYPE, stated as a read-only fact. It is chosen at
                creation and locked (DECISIONS 0378), so there is nothing to
                edit — but it was previously shown NOWHERE, readable only by
                noticing which body editor the rail had swapped to. A page whose
                type you cannot see is a page whose type you cannot trust. */}
            {kind === "page" && (
              <div className="ain-field">
                <span className="ain-field__label">
                  <span className="ain-field__labeltext">Type</span>
                </span>
                <p className="ain-studio__typeline">
                  <span className="ain-studio__typename">
                    {draft.type === "blog" ? "Blog post" : "Landing page"}
                  </span>
                  <span className="ain-studio__typehint">
                    {draft.type === "blog"
                      ? "A written article — fixed reading layout."
                      : "A composed page — built from sections."}
                  </span>
                </p>
              </div>
            )}
          </StudioGroup>

          {/* Body: the blog post editor (a locked article recipe — no sections),
              or the landing section stack. */}
          {draft.type === "blog" ? (
            <BlogGroup baseline={baselineSchema} />
          ) : (
          <StudioGroup
            title={<>Sections{sections.length > 0 && <span className="ain-studio__count">{sections.length}</span>}</>}
            actions={
              sections.length > 1 && (
                <button
                  type="button"
                  className="ain-btn ain-studio__allbtn"
                  onClick={() =>
                    setExpanded((prev) =>
                      sections.every((s, i) => prev.has(sectionKey(s, i)))
                        ? new Set()
                        : new Set(sections.map(sectionKey)),
                    )
                  }
                  title={allOpen ? "Collapse every section" : "Expand every section"}
                >
                  {allOpen ? "Collapse all" : "Expand all"}
                </button>
              )
            }
          >
            {(
              <>
                {sections.length === 0 && (
                  <p className="ain-studio__groupnote">
                    {layoutLocked
                      ? "No sections — this translation inherits its layout from the source."
                      : "No sections yet. Add one below, or ask the assistant to build the page."}
                  </p>
                )}
                {/* Empty state: one prominent "add first section" trigger. */}
                {!layoutLocked && sections.length === 0 && (
                  <InsertPoint
                    index={0}
                    active={insertAt === AT_END}
                    prominent
                    available={available}
                    onOpen={openInsert}
                    onClose={() => setInsertAt(null)}
                    onPick={addSection}
                  />
                )}
                {/* The section STACK (study 02, Plate 11): rows share one panel,
                    content at rest, controls (grip + ⋯) on hover. Insert pickers
                    appear only where a row's ⋯ menu asked for one. */}
                <div className="ain-content-secstack">
                  <ToneColors.Provider value={manifest?.tone_colors ?? {}}>
                  {sections.map((section, index) => (
                    <Fragment key={sectionKey(section, index)}>
                      {!layoutLocked && insertAt === sectionKey(section, index) && (
                        <InsertPoint
                          index={index}
                          active
                          available={available}
                          onOpen={openInsert}
                          onClose={() => setInsertAt(null)}
                          onPick={addSection}
                        />
                      )}
                      <SectionCard
                        section={section}
                        index={index}
                        count={sections.length}
                        props={propDefs.get(section.component) ?? []}
                        anchorField={manifest?.universal_fields?.[ANCHOR_PROP]}
                        imageProps={imageProps}
                        linkProps={linkProps}
                        blockComponents={blockComponents}
                        blockDefs={blockDefs}
                        open={expanded.has(sectionKey(section, index))}
                        onToggle={toggleSection}
                        onProp={setSectionProp}
                        onRemove={removeSection}
                        onDuplicate={duplicateSection}
                        onMove={moveSection}
                        onInsert={openInsert}
                        onReplace={openReplace}
                        replacing={!layoutLocked && replaceAt === sectionKey(section, index)}
                        available={available}
                        onReplacePick={replaceSection}
                        onReplaceClose={() => setReplaceAt(null)}
                        retired={retiredReason(section, manifest)}
                        missing={notInstalled(section, manifest)}
                        onDragStart={(i) => {
                          dragFrom.current = keyAt(i);
                        }}
                        onDropOn={(i) => {
                          if (dragFrom.current !== null) moveSectionTo(dragFrom.current, keyAt(i));
                          dragFrom.current = null;
                        }}
                        locked={layoutLocked}
                        diff={sectionDiffs[index]}
                        onRevertProp={revertSectionProp}
                      />
                    </Fragment>
                  ))}
                  </ToneColors.Provider>
                </div>
                {/* One quiet append affordance closes the stack (the per-gap "+"
                    wedges are retired — insert-between lives in each row's ⋯). */}
                {!layoutLocked && sections.length > 0 && (
                  insertAt === AT_END ? (
                    <InsertPoint
                      index={sections.length}
                      active
                      available={available}
                      onOpen={openInsert}
                      onClose={() => setInsertAt(null)}
                      onPick={addSection}
                    />
                  ) : (
                    <button
                      type="button"
                      className="ain-btn ain-content-addsec"
                      onClick={() => openInsert(sections.length)}
                    >
                      <PlusIcon /> Add section
                    </button>
                  )
                )}
              </>
            )}
          </StudioGroup>
          )}
        </fieldset>
      )}
      </>
      )}
    </div>
  );
}

/* -------------------------------------------------------------- insertion point */

/**
 * An "insert here" affordance between section cards (and at the top / end). It's
 * a thin gap that reveals a "+" on hover; clicking opens the searchable
 * ComponentPicker right there, scoped to insert at this exact index. Replaces
 * the old flat chip-wall (which doesn't scale past a dozen components and could
 * only append to the end). The empty-state / first-section trigger renders in a
 * `prominent` always-visible variant.
 */
function InsertPoint({
  index,
  active,
  prominent = false,
  available,
  onOpen,
  onClose,
  onPick,
}: {
  index: number;
  /** Whether this point's picker is open. */
  active: boolean;
  /** Always-visible labelled variant (empty state / first section). */
  prominent?: boolean;
  available: SectionDef[];
  onOpen: (index: number) => void;
  onClose: () => void;
  onPick: (component: string, at: number) => void;
}) {
  if (active) {
    return (
      <div className="ain-content-insert ain-content-insert--active">
        <ComponentPicker
          available={available}
          onClose={onClose}
          onPick={(component) => onPick(component, index)}
        />
      </div>
    );
  }
  return (
    <div className={prominent ? "ain-content-insert ain-content-insert--prominent" : "ain-content-insert"}>
      <button
        type="button"
        className="ain-btn ain-content-insert__btn"
        onClick={() => onOpen(index)}
        title="Add a section here"
      >
        <PlusIcon />
        {prominent && <span>Add a section</span>}
      </button>
    </div>
  );
}

/** A searchable list of placeable components, opened at an insertion point.
 *  Filters on the component name + its `use` description; Enter picks the first
 *  match, Escape and an outside click close it. */
function ComponentPicker({
  available,
  onPick,
  onClose,
  label = "Add a section",
}: {
  available: SectionDef[];
  onPick: (component: string) => void;
  onClose: () => void;
  /** The dialog's accessible name ("Replace section" in replace mode). */
  label?: string;
}) {
  const [query, setQuery] = useState("");
  const ref = useRef<HTMLDivElement>(null);

  // Close on a click anywhere outside the picker.
  useEffect(() => {
    const onDown = (e: MouseEvent) => {
      if (ref.current && !ref.current.contains(e.target as Node)) onClose();
    };
    document.addEventListener("mousedown", onDown);
    return () => document.removeEventListener("mousedown", onDown);
  }, [onClose]);

  const q = query.trim().toLowerCase();
  const shown = q
    ? available.filter(
        (s) => componentName(s.component).toLowerCase().includes(q) || s.use.toLowerCase().includes(q),
      )
    : available;

  return (
    <div className="ain-content-picker" role="dialog" aria-label={label} ref={ref}>
      <input
        className="ain-field__input ain-content-picker__search"
        value={query}
        onChange={(e) => setQuery(e.target.value)}
        placeholder="Search components…"
        spellCheck={false}
        autoFocus
        onKeyDown={(e) => {
          if (e.key === "Escape") {
            e.preventDefault();
            onClose();
          } else if (e.key === "Enter" && shown.length > 0) {
            e.preventDefault();
            onPick(shown[0].component);
          }
        }}
      />
      <div className="ain-content-picker__list" role="listbox" aria-label="Components">
        {shown.length === 0 ? (
          <p className="ain-content-picker__empty">Nothing matches “{query.trim()}”.</p>
        ) : (
          // Provenance grouping (W6): built-ins (aincient_pages / '') render
          // first and exactly as before — no header, no chip. Components from
          // any OTHER module follow under a small group header, each row with
          // a subtle provenance chip. Presentation-only: Enter still picks the
          // first match of the FLAT filtered list above.
          groupByProvider(shown).map((g) => (
            <Fragment key={g.provider || "__builtin"}>
              {g.label !== null && (
                <div className="ain-content-picker__grouphead" role="presentation">{g.label}</div>
              )}
              {g.entries.map((s) => (
                <button
                  key={s.component}
                  type="button"
                  role="option"
                  aria-selected={false}
                  className="ain-btn ain-content-picker__item"
                  title={s.use}
                  onClick={() => onPick(s.component)}
                >
                  <span className="ain-content-picker__ico" aria-hidden="true"><ComponentIcon name={s.component} /></span>
                  <span className="ain-content-picker__text">
                    <span className="ain-content-picker__name">
                      {componentName(s.component)}
                      {g.label !== null && (
                        <span className="ain-content-picker__prov" aria-hidden="true">{g.label}</span>
                      )}
                    </span>
                    <span className="ain-content-picker__use">{s.use}</span>
                  </span>
                </button>
              ))}
            </Fragment>
          ))
        )}
      </div>
    </div>
  );
}

/* ------------------------------------------------------------------- row menu */

/**
 * The ⋯ menu on a repeated rail row (study 02, Plate 11): reorder, insert, and
 * the destructive action live HERE — never as always-visible per-row buttons
 * (thirty visible controls is machinery, not an outline). The trigger shows on
 * hover and on keyboard focus; for some of these actions it is the only way.
 */
export function RowMenu({
  label,
  items,
}: {
  label: string;
  items: { label: string; danger?: boolean; disabled?: boolean; /** It opens a search field, which gets the focus. */ opens?: boolean; onPick: () => void }[];
}) {
  // The menu holds the focus until it is gone, so what takes it opens after that.
  const after = useRef<(() => void) | null>(null);
  return (
    <Menu
      label={label}
      onCloseAutoFocus={(e) => {
        if (!after.current) return;
        e.preventDefault();
        after.current();
        after.current = null;
      }}
      trigger={
        <IconButton type="button" label={label} className="ain-content-section__more">
          <MoreHorizontalIcon />
        </IconButton>
      }
    >
      {items.map((it) => (
        <MenuItem key={it.label} danger={it.danger} disabled={it.disabled} onSelect={() => {
          // Opened again while it was still closing: only the last choice counts.
          after.current = it.opens ? it.onPick : null;
          if (!it.opens) it.onPick();
        }}>
          {it.label}
        </MenuItem>
      ))}
    </Menu>
  );
}

/* ----------------------------------------------------------------- section card */

function SectionCard({
  section,
  index,
  count,
  props,
  imageProps,
  linkProps,
  blockComponents,
  blockDefs,
  open,
  onToggle,
  onProp,
  onRemove,
  onDuplicate,
  onMove,
  onInsert,
  onReplace,
  replacing,
  available,
  onReplacePick,
  onReplaceClose,
  retired,
  missing,
  onDragStart,
  onDropOn,
  locked,
  diff,
  onRevertProp,
  anchorField,
}: {
  section: PageSection;
  index: number;
  count: number;
  props: PropDef[];
  /** The `anchor` prop's label and help (manifest universal_fields). */
  anchorField?: FieldText;
  /** Row-field names that hold an image (render a media picker inside rows). */
  imageProps: Set<string>;
  /** Row-field names that hold a link target (render the URL｜Page control). */
  linkProps: Set<string>;
  /** Accordion panels editor: allowed child components + their prop-schema lookup. */
  blockComponents: string[];
  blockDefs: (component: string) => PropDef[];
  /** Whether this card is expanded for editing (else a one-line outline row). */
  open: boolean;
  onToggle: (index: number) => void;
  onProp: (index: number, prop: string, value: unknown) => void;
  onRemove: (index: number) => void;
  onDuplicate: (index: number) => void;
  onMove: (index: number, delta: number) => void;
  /** Open the component picker at an index (the ⋯ menu's insert above/below). */
  onInsert: (at: number) => void;
  /** Open the component picker in REPLACE mode on this slot. */
  onReplace: (index: number) => void;
  /** Whether this slot's Replace picker is open. */
  replacing: boolean;
  /** The offered components (the add picker's list — never retired ones). */
  available: SectionDef[];
  /** Convert this slot in place to the picked component. */
  onReplacePick: (index: number, component: string) => void;
  onReplaceClose: () => void;
  /** Why this kept slot is no longer offered (plain language), or null. */
  retired: string | null;
  /** Its component is not installed: it can be moved, replaced or removed. */
  missing: boolean;
  /** Grip drag lifecycle — the parent owns the reorder splice. */
  onDragStart: (index: number) => void;
  onDropOn: (index: number) => void;
  /** Inherited-layout (symmetric translation): hide reorder/remove and lock the
   *  structural props (tone/variant/columns); only the copy stays editable. */
  locked: boolean;
  /** This section's dirty verdict vs the saved baseline (per-field markers +
   *  the head badge). Absent for the blog regime, which has no section diff. */
  diff?: SectionDiff;
  /** Revert one prop on this section back to its saved value. */
  onRevertProp: (index: number, prop: string) => void;
}) {
  const bodyId = `ain-content-section-${index}`;
  const summary = summarize(section, props);
  // A select built from a narrowed enum must still show a kept slot's stored
  // value (else it silently shows — and on the next change sends — another one).
  const offeredEnum = (prop: PropDef): string[] | undefined => {
    if (!prop.enum) return undefined;
    const v = section.props[prop.name];
    if (typeof v !== "string" || v === "" || prop.enum.includes(v)) return prop.enum;
    return [...prop.enum, v];
  };
  // The head badge: the count of changed props, so a collapsed card still
  // advertises unsaved edits inside it (the Brand-studio .ain-card__dirty idiom).
  const changed = diff?.changed ?? new Set<string>();
  // Content props lead; the looks (tone/variant/columns/fit) tuck into a
  // hairline-led subgroup so the copy fields read first. A prop with no effect
  // right now is hidden (a Text only hero offers no image), as is a menu with
  // nothing to choose. The stored value is kept.
  const shown = props.filter((p) => propShown(p, section.props, props) && hasChoice(p, offeredEnum(p)));
  const content = shown.filter((p) => !APPEARANCE_PROPS.has(p.name));
  const appearance = shown.filter((p) => APPEARANCE_PROPS.has(p.name));
  if (!appearance.some((p) => p.name === ANCHOR_PROP)) {
    appearance.push({ name: ANCHOR_PROP, meaning: "", ...anchorField });
  }
  const renderProp = (prop: PropDef) => (
    <PropControl
      key={prop.name}
      prop={prop}
      offered={offeredEnum(prop)}
      value={section.props[prop.name]}
      imageProps={imageProps}
      linkProps={linkProps}
      blockComponents={blockComponents}
      blockDefs={blockDefs}
      onChange={(v) => onProp(index, prop.name, v)}
      // A symmetric translation inherits structural props from the source —
      // lock them here so an edit can't be silently dropped on save.
      disabled={locked && SOURCE_PROPS.has(prop.name)}
      rowsLocked={locked}
      // Per-field dirty marker + revert. On a section with no saved counterpart
      // each populated prop reads as changed; reverting clears it (no baseline).
      dirty={changed.has(prop.name)}
      onRevert={() => onRevertProp(index, prop.name)}
      saved={diff?.saved[prop.name]}
    />
  );

  return (
    <div
      className="ain-content-section"
      data-open={open || undefined}
      data-ain-sec-id={section.id || undefined}
      // Any row is a drop target while a grip drag is in flight.
      onDragOver={locked ? undefined : (e) => e.preventDefault()}
      onDrop={locked ? undefined : (e) => {
        e.preventDefault();
        onDropOn(index);
      }}
    >
      <div className="ain-content-section__head">
        {/* Content at rest, controls on hover (Plate 11): the grip surfaces on
            hover and drags; everything else lives behind the ⋯ menu. */}
        {!locked && (
          <span
            className="ain-content-section__grip"
            draggable
            aria-hidden
            title="Drag to reorder"
            onDragStart={(e) => {
              if (isOff(e.currentTarget)) return e.preventDefault();
              e.dataTransfer.effectAllowed = "move";
              e.dataTransfer.setData("text/plain", String(index));
              onDragStart(index);
            }}
          >
            <GripIcon />
          </span>
        )}
        <button
          type="button"
          className="ain-btn ain-content-section__toggle"
          onClick={() => onToggle(index)}
          aria-expanded={open}
          aria-controls={bodyId}
          title={open ? "Collapse section" : "Expand to edit"}
        >
          <span className="ain-content-section__cell">
            <span className="ain-content-section__name">{componentName(section.component)}</span>
            {/* The mono fact line: the section's content hint (the numbered
                circles and per-type color icons are retired — an outline needs
                names, not a rainbow legend). */}
            {summary && <span className="ain-content-section__sum">{summary}</span>}
          </span>
          <ChevronDownIcon className="ain-content-section__chev" />
        </button>
        {retired && (
          <span className="ain-content-section__retired" title={`${retired}. Kept on this page. It can’t be added again.`}>
            <AlertCircleIcon aria-hidden="true" />
            No longer offered
          </span>
        )}
        {missing && (
          <span className="ain-content-section__retired" title="Kept on this page, but visitors don’t see it.">
            <AlertCircleIcon aria-hidden="true" />
            Component not installed
          </span>
        )}
        {changed.size > 0 && (
          <span
            className="ain-content-section__dirty"
            title={`${changed.size} unsaved change${changed.size === 1 ? "" : "s"} in this section`}
          >
            {changed.size}
          </span>
        )}
        {!locked && (
          <RowMenu
            label="Section actions"
            items={[
              { label: "Move up", disabled: index === 0, onPick: () => onMove(index, -1) },
              { label: "Move down", disabled: index === count - 1, onPick: () => onMove(index, 1) },
              { label: "Insert section above", opens: true, onPick: () => onInsert(index) },
              { label: "Insert section below", opens: true, onPick: () => onInsert(index + 1) },
              ...(retired || missing ? [] : [{ label: "Duplicate section", onPick: () => onDuplicate(index) }]),
              ...(retired || missing ? [{ label: "Replace section…", opens: true, onPick: () => onReplace(index) }] : []),
              { label: "Remove section", danger: true, onPick: () => onRemove(index) },
            ]}
          />
        )}
      </div>
      {replacing && (
        <div className="ain-content-insert ain-content-insert--active">
          <ComponentPicker
            available={available}
            label="Replace section"
            onClose={onReplaceClose}
            onPick={(component) => onReplacePick(index, component)}
          />
        </div>
      )}
      {open && (
        <div className="ain-content-section__body" id={bodyId}>
          {retired && (
            <div className="ain-content-section__retirednote">
              <p>
                <strong>{retired}.</strong> Kept on this page. It can’t be added again.
              </p>
              {!locked && (
                <Button variant="secondary" size="sm" onClick={() => onReplace(index)}>
                  Replace…
                </Button>
              )}
            </div>
          )}
          {missing ? (
            <div className="ain-content-section__retirednote">
              <p>
                <strong>Component not installed.</strong> Visitors don’t see this section, and it can’t be edited. Its
                content is kept and shows again when the component is back.
              </p>
              {!locked && (
                <Button variant="secondary" size="sm" onClick={() => onReplace(index)}>
                  Replace…
                </Button>
              )}
            </div>
          ) : content.length === 0 && appearance.length === 0 ? (
            <p className="ain-content-section__noprops">This section has no editable fields.</p>
          ) : (
            <>
              {content.map(renderProp)}
              {appearance.length > 0 && (
                <div className="ain-studio__subgroup">
                  <h4 className="ain-studio__subtitle">Appearance</h4>
                  {appearance.map(renderProp)}
                </div>
              )}
            </>
          )}
        </div>
      )}
    </div>
  );
}

/* --------------------------------------------------------------- prop controls */

/** Whether a menu has more than one outcome (the blog is the only source until
 *  a site has another). Anything that is not a menu has. */
function hasChoice(prop: PropDef, offered = prop.enum): boolean {
  return !offered || offered.length > 1 || prop.empty_label !== undefined;
}

/** The manifest's `tone_colors`, for the background fields at any depth. */
const ToneColors = createContext<Record<string, Record<string, string>>>({});

function PropControl({
  prop,
  offered,
  value,
  imageProps,
  linkProps,
  blockComponents,
  blockDefs,
  onChange,
  disabled = false,
  rowsLocked = false,
  dirty = false,
  onRevert,
  saved,
}: {
  prop: PropDef;
  /** The select's options when they differ from `prop.enum` (a kept slot's
   *  stored value appended — rendered with a "(no longer offered)" suffix). */
  offered?: string[];
  value: unknown;
  /** Row-field names that hold an image (forwarded into the rows editor). */
  imageProps: Set<string>;
  /** Row-field names that hold a link target (forwarded into the rows editor). */
  linkProps: Set<string>;
  /** Accordion panels editor: allowed child components + their prop-schema lookup. */
  blockComponents: string[];
  blockDefs: (component: string) => PropDef[];
  onChange: (value: unknown) => void;
  /** Locked (inherited from the source layout) — shown read-only for context. */
  disabled?: boolean;
  /** A symmetric translation (0568): rows follow the source, so they can be
   *  edited but not added, removed or reordered. */
  rowsLocked?: boolean;
  /** This prop differs from the saved baseline — show the marker + revert. */
  dirty?: boolean;
  /** Revert just this prop to its saved value. */
  onRevert?: () => void;
  /** Its saved value: tells which rows of a list changed. */
  saved?: unknown;
}) {
  const toneColors = useContext(ToneColors);
  const fieldLabel = prop.label ?? words(prop.name);
  const help = disabled ? INHERITED_HINT : prop.help;
  // The per-field marker, rendered into whichever control this prop maps to.
  const revert = dirty && onRevert ? <FieldRevert label={fieldLabel.toLowerCase()} onRevert={onRevert} /> : null;
  // A nested panels list (accordion) → the dedicated panels editor (two levels
  // deep, so the flat rows editor can't model it). Content, never locked.
  if (prop.panels) {
    return (
      <PanelsControl
        prop={prop}
        value={Array.isArray(value) ? (value as Panel[]) : []}
        imageProps={imageProps}
        linkProps={linkProps}
        blockComponents={blockComponents}
        blockDefs={blockDefs}
        onChange={onChange}
        rowsLocked={rowsLocked}
        dirty={dirty}
        revert={revert}
      />
    );
  }
  // Repeatable rows (items / features) get their own editor. (These are content,
  // never structural, so they're never locked.)
  if (prop.shape) {
    return (
      <RowsControl
        prop={prop}
        value={Array.isArray(value) ? (value as Record<string, unknown>[]) : []}
        imageProps={imageProps}
        linkProps={linkProps}
        onChange={onChange}
        rowsLocked={rowsLocked}
        dirty={dirty}
        revert={revert}
        saved={saved}
      />
    );
  }
  // An image prop (image / avatar / cover) → a media reference (with upload).
  if (prop.image) {
    return (
      <ReferenceField
        label={fieldLabel}
        meaning={help}
        value={value}
        onChange={onChange}
        disabled={disabled}
        types={["media"]}
        allowUpload
        dirty={dirty}
        revert={revert}
      />
    );
  }
  // A link target (cta_url / secondary_url) → the URL｜Page control: type a path
  // or an external address, or PICK a page (stored as a reference token, so the
  // author never has to go and copy a URL, and the link survives an alias change).
  if (prop.link) {
    return (
      <LinkField
        label={fieldLabel}
        meaning={help}
        value={value}
        onChange={onChange}
        disabled={disabled}
        dirty={dirty}
        revert={revert}
      />
    );
  }
  // An embed reference (entity:node:<id> token) → a node reference + view mode.
  if (prop.embed) {
    return (
      <ReferenceField
        label={fieldLabel}
        meaning={help}
        value={value}
        onChange={onChange}
        disabled={disabled}
        types={["node"]}
        viewModes={[
          { id: "", label: "Default" },
          { id: "teaser", label: "Teaser" },
          { id: "full", label: "Full" },
        ]}
        dirty={dirty}
        revert={revert}
      />
    );
  }
  // A global-block reference (block:<id> token) → a block reference, edited in-studio.
  if (prop.block) {
    return (
      <ReferenceField
        label={fieldLabel}
        meaning={help}
        value={value}
        onChange={onChange}
        disabled={disabled}
        types={["block"]}
        // Editing (or creating) a block enters the block editor in place (same
        // tab) — a within-workspace move (surface-nav.ts). The dirty guard
        // protects the page you're composing before it switches rooms.
        onEdit={(token) => {
          const id = token.split(":")[1];
          if (id) openBlock({ id });
        }}
        onCreate={() => openBlock("new")}
        createLabel="New block"
        dirty={dirty}
        revert={revert}
      />
    );
  }
  // A typed boolean (e.g. accordion `exclusive`) → a checkbox, never a text
  // input (a typed string 500s the SDC's `type: boolean` prop). Stores a real
  // boolean; coerces any legacy string/number value when reflecting `checked`.
  if (prop.boolean) {
    const on = isOnWithDefault(value, prop.default);
    return (
      <label
        className="ain-field ain-field--check"
        data-dirty={dirty || undefined}
        title={disabled ? INHERITED_HINT : undefined}
      >
        <input
          type="checkbox"
          className="ain-field__checkbox"
          checked={on}
          onChange={(e) => onChange(e.target.checked)}
          disabled={disabled}
        />
        <span className="ain-field__label">
          <span className="ain-field__labeltext">{fieldLabel}</span>
          {revert}
        </span>
      </label>
    );
  }
  if (prop.enum) {
    const now = prop.empty_label === undefined ? shownValue(value, prop) : String(value ?? "");
    const colors = toneColors[prop.name];
    const values = offered ?? prop.enum;
    const choices: Choice[] = [
      ...(prop.empty_label !== undefined ? [{ value: "", label: prop.empty_label }] : []),
      ...values.map((opt) => ({ value: opt, label: prop.options?.[opt] ?? words(opt), color: colors?.[opt] })),
    ];
    // A stored choice that is no longer offered needs its note: keep the menu.
    const Buttons = values.length > prop.enum.length ? null : colors ? SwatchButtons : fitsButtons(choices) ? ChoiceButtons : null;
    if (Buttons) {
      return (
        <div className="ain-field" data-dirty={dirty || undefined}>
          <span className="ain-field__label">
            <span className="ain-field__labeltext">{fieldLabel}</span>
            {revert}
          </span>
          <Buttons label={fieldLabel} choices={choices} value={now} onChange={onChange} disabled={disabled} />
          {help && <span className="ain-field__hint">{help}</span>}
        </div>
      );
    }
  }
  return (
    <Field label={fieldLabel} hint={help} dirty={dirty} revert={revert}>
      {prop.enum ? (
        // An unset prop shows the choice it comes out as; opening stores nothing.
        <Select value={prop.empty_label === undefined ? shownValue(value, prop) : String(value ?? "")} onChange={(e) => onChange(e.target.value)} disabled={disabled}>
          {prop.empty_label !== undefined && <option value="">{prop.empty_label}</option>}
          {(offered ?? prop.enum).map((opt) => (
            <option key={opt} value={opt}>
              {prop.options?.[opt] ?? words(opt)}
              {prop.enum?.includes(opt) ? "" : " (no longer offered)"}
            </option>
          ))}
        </Select>
      ) : (
        <TextControl
          control={prop.control}
          plain={prop.list}
          value={prop.list ? listText(value) : value}
          // Lines stay raw while typing; the server drops the empty ones.
          onChange={(v) => onChange(prop.list && v !== "" ? String(v).split("\n") : v)}
          disabled={disabled}
          min={prop.min}
          max={prop.max}
          decimal={prop.decimal}
        />
      )}
    </Field>
  );
}

/** Under a field a symmetric translation takes from its source. */
const INHERITED_HINT = "Set on the source page.";

/** Why a symmetric translation can't add, remove or reorder rows (0568). */
const ROWS_LOCKED_HINT =
  "Rows follow the source page in this language. To add, remove or reorder them here, give this language its own layout.";

/** Editor for a repeatable prop (a list of homogeneous rows). */
function RowsControl({
  prop,
  value,
  imageProps,
  linkProps,
  onChange,
  rowsLocked = false,
  dirty = false,
  revert,
  saved,
}: {
  prop: PropDef;
  value: Record<string, unknown>[];
  /** The list as saved. */
  saved?: unknown;
  /** Row-field names that hold an image (render a media picker for them). */
  imageProps: Set<string>;
  /** Row-field names that hold a link target (render the URL｜Page control). */
  linkProps: Set<string>;
  onChange: (value: unknown) => void;
  /** Rows follow the source (symmetric translation): no add/remove/reorder. */
  rowsLocked?: boolean;
  /** The whole repeatable differs from the saved baseline. */
  dirty?: boolean;
  /** The pre-built per-field revert marker (reverts the whole list). */
  revert?: ReactNode;
}) {
  const fields = useMemo(() => shapeFields(prop.shape ?? ""), [prop.shape]);
  const listFields = useMemo(() => new Set(prop.list_fields ?? []), [prop.list_fields]);
  const boolFields = useMemo(() => new Set(prop.boolean_fields ?? []), [prop.boolean_fields]);
  const enumFields = prop.enum_fields ?? {};
  const labelOf = (field: string) => prop.fields?.[field]?.label ?? words(field);
  // Long rows fold to their first words. One row, or a new one, starts open.
  const folds = fields.length > 2 || fields.some((f) => prop.fields?.[f]?.control === "multiline");
  const [openRows, setOpenRows] = useState<Set<string>>(() => new Set(value.length === 1 ? [rowKey(value[0], 0)] : []));
  const toggleRow = (key: string) =>
    setOpenRows((now) => {
      const next = new Set(now);
      if (!next.delete(key)) next.add(key);
      return next;
    });
  const notWords = new Set([...imageProps, ...linkProps, ...boolFields, ...Object.keys(enumFields), ...fields.filter((f) => prop.fields?.[f]?.control === "icon")]);
  const noun = prop.add ? words(prop.add.replace(/^Add /, "")) : "Row";
  const picture = fields.find((f) => imageProps.has(f));
  const savedRows = new Map((Array.isArray(saved) ? (saved as Record<string, unknown>[]) : []).map((row, i) => [rowKey(row, i), row]));
  const defaults = prop.row_defaults ?? {};
  // Every edit is a change to the list as it is by then, to the row by its id.
  const edit = (change: (now: Record<string, unknown>[]) => Record<string, unknown>[]) => onChange(changeList(change));
  const setRow = (rowIdx: number, change: (row: Record<string, unknown>) => Record<string, unknown>) => {
    const key = rowKey(value[rowIdx], rowIdx);
    edit((now) => now.map((row, i) => (rowKey(row, i) === key ? change(row) : row)));
  };
  const setField = (rowIdx: number, field: string, fieldValue: unknown) =>
    setRow(rowIdx, (row) => ({ ...row, [field]: fieldValue }));
  const addRow = () => {
    const row = newRow(fields, listFields, boolFields, defaults);
    toggleRow(rowKey(row, 0));
    edit((now) => [...now, row]);
  };
  const removeRow = (rowIdx: number) => {
    const key = rowKey(value[rowIdx], rowIdx);
    edit((now) => now.filter((row, i) => rowKey(row, i) !== key));
  };

  // Reorder — the section stack's two paths, at row scale: a hover grip that
  // drags (any row is a drop target) and keyboard move up / move down buttons.
  // Same onChange → page-state draft path as an edit; nothing server-side.
  const rowsRef = useRef<HTMLDivElement>(null);
  const dragRow = useRef<string | null>(null);
  // After a button move, focus follows the moved row (same control, or its
  // sibling when that one is now disabled at an end of the list).
  const pendingFocus = useRef<{ index: number; dir: "up" | "down" } | null>(null);
  const moveRow = (from: string, to: number, dir?: "up" | "down") => {
    const target = rowKey(value[to], to);
    if (from === target) return;
    if (dir) pendingFocus.current = { index: to, dir };
    edit((now) => {
      const at = (key: string) => now.findIndex((row, i) => rowKey(row, i) === key);
      return moveItem(now, at(from), at(target));
    });
  };
  useEffect(() => {
    const p = pendingFocus.current;
    if (!p || !rowsRef.current) return;
    pendingFocus.current = null;
    const row = rowsRef.current.querySelector(`[data-row-index="${p.index}"]`);
    const pick = (dir: string) =>
      row?.querySelector<HTMLButtonElement>(`[data-row-move="${dir}"]:not(:disabled)`);
    (pick(p.dir) ?? pick(p.dir === "up" ? "down" : "up"))?.focus();
  }, [value]);

  return (
    <div className="ain-field" data-dirty={dirty || undefined}>
      <span className="ain-field__label">
        <span className="ain-field__labeltext">{prop.label ?? words(prop.name)}</span>
        {revert}
      </span>
      <div className="ain-rows" ref={rowsRef}>
        {value.map((row, rowIdx) => {
          const key = rowKey(row, rowIdx);
          const open = !folds || openRows.has(key);
          const title = folds ? rowTitle(row, fields, notWords, noun, rowIdx) : "";
          const remove = (
              <IconButton
                label="Remove row" className="ain-row__del"
                onClick={() => removeRow(rowIdx)}
              >
                <XIcon />
              </IconButton>
          );
          const actions = !rowsLocked && (
            <div className="ain-content-row__actions">
              {!folds && remove}
              {value.length > 1 && (
                <>
                  <IconButton
                    label="Move row up" className="ain-content-row__move"
                    data-row-move="up"
                    disabled={rowIdx === 0}
                    onClick={() => moveRow(rowKey(row, rowIdx), rowIdx - 1, "up")}
                  >
                    <ArrowUpIcon />
                  </IconButton>
                  <IconButton
                    label="Move row down" className="ain-content-row__move"
                    data-row-move="down"
                    disabled={rowIdx === value.length - 1}
                    onClick={() => moveRow(rowKey(row, rowIdx), rowIdx + 1, "down")}
                  >
                    <ArrowDownIcon />
                  </IconButton>
                </>
              )}
              {folds && remove}
            </div>
          );
          return (
          <div
            className="ain-row ain-content-row"
            data-folds={folds || undefined}
            key={rowKey(row, rowIdx)}
            data-row-index={rowIdx}
            // Any row of THIS list is a drop target while one of its grips
            // drags; a drag from elsewhere (a section grip) bubbles on.
            onDragOver={(e) => {
              if (dragRow.current !== null) e.preventDefault();
            }}
            onDrop={(e) => {
              if (dragRow.current === null) return;
              e.preventDefault();
              e.stopPropagation();
              moveRow(dragRow.current, rowIdx);
              dragRow.current = null;
            }}
          >
            {value.length > 1 && !rowsLocked && (
              <span
                className="ain-content-row__grip"
                draggable
                aria-hidden
                title="Drag to reorder"
                onDragStart={(e) => {
                  e.stopPropagation();
                  if (isOff(e.currentTarget)) return e.preventDefault();
                  e.dataTransfer.effectAllowed = "move";
                  e.dataTransfer.setData("text/plain", String(rowIdx));
                  dragRow.current = rowKey(row, rowIdx);
                }}
                onDragEnd={() => {
                  dragRow.current = null;
                }}
              >
                <GripIcon />
              </span>
            )}
            {folds && (
              <>
                <button type="button" className="ain-btn ain-content-row__toggle" aria-expanded={open} onClick={() => toggleRow(key)}>
                  <ChevronDownIcon className="ain-content-row__chev" />
                  {picture !== undefined && <RowThumb token={String(row[picture] ?? "")} />}
                  <span className="ain-content-row__title">{title}</span>
                  {dirty && !sameValue(row, savedRows.get(key)) && <span className="ain-content-row__changed" role="img" aria-label="Changed" title="Changed" />}
                </button>
                {actions}
              </>
            )}
            {open && (
            <div className="ain-row__fields">
              {fields.map((field) =>
                imageProps.has(field) ? (
                  <ReferenceField
                    key={field}
                    label={labelOf(field)}
                    value={row[field]}
                    onChange={(v) => setField(rowIdx, field, v)}
                    types={["media"]}
                    allowUpload
                  />
                ) : linkProps.has(field) ? (
                  // A per-row link target (a card's / tier's cta_url, a logo's
                  // url) — the same URL｜Page control the top-level props get.
                  <LinkField
                    key={field}
                    label={labelOf(field)}
                    value={row[field]}
                    onChange={(v) => setField(rowIdx, field, v)}
                  />
                ) : boolFields.has(field) ? (
                  <label key={field} className="ain-field ain-field--check">
                    <input
                      type="checkbox"
                      className="ain-field__checkbox"
                      checked={isOnWithDefault(row[field], defaults[field])}
                      onChange={(e) => setField(rowIdx, field, e.target.checked)}
                    />
                    <span className="ain-field__label">
                      <span className="ain-field__labeltext">{labelOf(field)}</span>
                    </span>
                  </label>
                ) : (
                  <Field key={field} label={labelOf(field)} hint={prop.fields?.[field]?.help}>
                    {listFields.has(field) ? (
                      // A list of strings (pricing `features`): one item per line.
                      // Lines are kept raw while typing (a trailing empty line is
                      // how a new item starts); the server drops empties on save.
                      <TextControl
                        control="multiline"
                        plain
                        value={listText(row[field])}
                        onChange={(v) => setField(rowIdx, field, String(v).split("\n"))}
                      />
                    ) : enumFields[field] ? (
                      // Fixed choices (slides `fit`): "" = worked out by the section.
                      <Select
                        value={shownValue(row[field], { name: field, default: prop.fields?.[field]?.default })}
                        onChange={(e) => {
                          const v = e.target.value;
                          if (v === "") {
                            setRow(rowIdx, ({ [field]: _drop, ...rest }) => rest);
                          } else {
                            setField(rowIdx, field, v);
                          }
                        }}
                      >
                        {enumFields[field].map((opt) => (
                          <option key={opt} value={opt}>
                            {opt === "" ? "Automatic" : (prop.fields?.[field]?.options?.[opt] ?? words(opt))}
                          </option>
                        ))}
                      </Select>
                    ) : (
                      <TextControl
                        control={prop.fields?.[field]?.control}
                        value={row[field]}
                        onChange={(v) => setField(rowIdx, field, v)}
                        min={prop.fields?.[field]?.min}
                        max={prop.fields?.[field]?.max}
                        decimal={prop.fields?.[field]?.decimal}
                      />
                    )}
                  </Field>
                ),
              )}
            </div>
            )}
            {!folds && actions}
          </div>
          );
        })}
        {rowsLocked ? (
          <p className="ain-field__hint">{ROWS_LOCKED_HINT}</p>
        ) : canAddRow(value.length, prop.max_rows) ? (
          <button type="button" className="ain-chip" onClick={addRow}>
            <PlusIcon />
            <span className="ain-chip__label">{prop.add ?? `Add ${words(prop.name).toLowerCase()} row`}</span>
          </button>
        ) : (
          <p className="ain-field__hint">At most {prop.max_rows} rows.</p>
        )}
      </div>
    </div>
  );
}

/** One content block inside an accordion panel — a leaf component + its props. */
type Block = { component: string; props?: Record<string, unknown> };
/** One accordion disclosure panel — a label, initial open state, content blocks. */
type Panel = { id?: string; label?: string; open?: boolean; blocks?: Block[] };

/**
 * Editor for an accordion's `panels` prop — a NESTED, two-level structure the
 * flat RowsControl can't model. Each panel carries a label, an initial-open
 * flag, and a bounded list of CHILD content blocks; each block is one allow-
 * listed leaf component ({@see Manifest.accordion_blocks}) edited with the SAME
 * PropControl sub-form as a top-level section. One level deep only — a child is
 * never a container, so the sub-form never offers another panels prop.
 */
function PanelsControl({
  prop,
  value,
  imageProps,
  linkProps,
  blockComponents,
  blockDefs,
  onChange,
  rowsLocked = false,
  dirty = false,
  revert,
}: {
  prop: PropDef;
  value: Panel[];
  imageProps: Set<string>;
  linkProps: Set<string>;
  /** Allow-listed child components offered in each block's component picker. */
  blockComponents: string[];
  /** Prop-schema lookup for a child component (children are leaf sections). */
  blockDefs: (component: string) => PropDef[];
  onChange: (value: unknown) => void;
  /** Panels follow the source (symmetric translation): no add/remove. */
  rowsLocked?: boolean;
  dirty?: boolean;
  revert?: ReactNode;
}) {
  const edit = (change: (now: Panel[]) => Panel[]) => onChange(changeList(change));
  const setPanel = (panelIdx: number, change: (panel: Panel) => Partial<Panel>) => {
    const key = rowKey(value[panelIdx], panelIdx);
    edit((now) => now.map((p, i) => (rowKey(p, i) === key ? { ...p, ...change(p) } : p)));
  };
  const addPanel = () => {
    const id = rowUid();
    edit((now) => [...now, { id, label: "", open: false, blocks: [] }]);
  };
  const removePanel = (panelIdx: number) => {
    const key = rowKey(value[panelIdx], panelIdx);
    edit((now) => now.filter((p, i) => rowKey(p, i) !== key));
  };

  // Block mutators operate on one panel's `blocks` list as it is by then.
  const blocksOf = (panel: Panel): Block[] => (Array.isArray(panel.blocks) ? panel.blocks : []);
  const addBlock = (panelIdx: number) =>
    setPanel(panelIdx, (panel) => ({ blocks: [...blocksOf(panel), { component: blockComponents[0] ?? "", props: newProps(blockDefs(blockComponents[0] ?? "")) }] }));
  const removeBlock = (panelIdx: number, blockIdx: number) =>
    setPanel(panelIdx, (panel) => ({ blocks: blocksOf(panel).filter((_, i) => i !== blockIdx) }));
  // Switching a block's component resets its props — prop schemas differ per
  // component, so a stale value would just be dropped server-side anyway.
  const setBlockComponent = (panelIdx: number, blockIdx: number, component: string) =>
    setPanel(panelIdx, (panel) => ({
      blocks: blocksOf(panel).map((b, i) => (i === blockIdx ? { component, props: newProps(blockDefs(component)) } : b)),
    }));
  const setBlockProp = (panelIdx: number, blockIdx: number, component: string, name: string, val: unknown) =>
    setPanel(panelIdx, (panel) => ({
      // Blocks have no id: never into another component that is there now.
      blocks: blocksOf(panel).map((b, i) => (i === blockIdx && b.component === component ? { ...b, props: withProp(b.props ?? {}, name, val) } : b)),
    }));

  // Only a single allowed child type → the picker is redundant; hide it.
  const showPicker = blockComponents.length > 1;

  return (
    <div className="ain-field" data-dirty={dirty || undefined}>
      <span className="ain-field__label">
        <span className="ain-field__labeltext">{prop.label ?? words(prop.name)}</span>
        {revert}
      </span>
      <div className="ain-panels">
        {value.map((panel, panelIdx) => {
          const blocks = blocksOf(panel);
          return (
            <div className="ain-panel" key={rowKey(panel, panelIdx)}>
              <div className="ain-panel__head">
                <input
                  className="ain-field__input ain-panel__label"
                  value={String(panel.label ?? "")}
                  onChange={(e) => setPanel(panelIdx, () => ({ label: e.target.value }))}
                  placeholder={`Panel ${panelIdx + 1} label`}
                  // A repeater row has no caption of its own, so the name has to
                  // come from the control (cf. menu-editor's "Link label").
                  aria-label={`Panel ${panelIdx + 1} label`}
                  spellCheck
                />
                <label className="ain-panel__open" title="Expanded when the page first loads">
                  <input
                    type="checkbox"
                    className="ain-field__checkbox"
                    checked={panel.open === true}
                    onChange={(e) => setPanel(panelIdx, () => ({ open: e.target.checked }))}
                  />
                  <span>Open</span>
                </label>
                {!rowsLocked && (
                  <IconButton
                    label="Remove panel"
                    onClick={() => removePanel(panelIdx)}
                  >
                    <XIcon />
                  </IconButton>
                )}
              </div>
              <div className="ain-panel__blocks">
                {blocks.map((block, blockIdx) => (
                  <div className="ain-content-block" key={blockIdx}>
                    <div className="ain-content-block__head">
                      {showPicker ? (
                        <select
                          className="ain-field__input ain-content-block__pick"
                          value={block.component}
                          onChange={(e) => setBlockComponent(panelIdx, blockIdx, e.target.value)}
                        >
                          {blockComponents.map((c) => (
                            <option key={c} value={c}>
                              {componentName(c)}
                            </option>
                          ))}
                        </select>
                      ) : (
                        <span className="ain-content-block__type">{componentName(block.component)}</span>
                      )}
                      <IconButton
                        label="Remove block"
                        onClick={() => removeBlock(panelIdx, blockIdx)}
                      >
                        <XIcon />
                      </IconButton>
                    </div>
                    <div className="ain-content-block__props">
                      {blockDefs(block.component)
                        // `tone` is section-band chrome — children render `bare`,
                        // so a per-block tone is meaningless; drop it from the form.
                        .filter((p) => p.name !== "tone" && propShown(p, block.props ?? {}, blockDefs(block.component)))
                        .map((p) => (
                          <PropControl
                            key={p.name}
                            prop={p}
                            value={block.props?.[p.name]}
                            imageProps={imageProps}
                            linkProps={linkProps}
                            blockComponents={blockComponents}
                            blockDefs={blockDefs}
                            onChange={(v) => setBlockProp(panelIdx, blockIdx, block.component, p.name, v)}
                          />
                        ))}
                    </div>
                  </div>
                ))}
                <button
                  type="button"
                  className="ain-chip ain-panel__addblock"
                  onClick={() => addBlock(panelIdx)}
                  disabled={blockComponents.length === 0}
                >
                  <PlusIcon />
                  <span className="ain-chip__label">Add block</span>
                </button>
              </div>
            </div>
          );
        })}
        {rowsLocked ? (
          <p className="ain-field__hint">{ROWS_LOCKED_HINT}</p>
        ) : (
          <button type="button" className="ain-chip" onClick={addPanel}>
            <PlusIcon />
            <span className="ain-chip__label">Add panel</span>
          </button>
        )}
      </div>
    </div>
  );
}

/**
 * The Content rail's Checks row (DECISIONS 0454): the saved page's fail / warn
 * counts and "Open Checks". It grades the latest SAVED draft — the audit reads
 * stored state — so it re-reads after every save (`savedVid`) and, while there
 * are unsaved edits, says they aren't checked yet instead of vanishing.
 */
function ChecksRow({ nodeId, lang, dirty, savedVid, busy }: { nodeId: string; lang: string | null; dirty: boolean; savedVid: number | null; busy: boolean }) {
  const [summary, setSummary] = useState<AuditSummary | null | undefined>(undefined);
  useEffect(() => {
    let live = true;
    setSummary(undefined);
    void fetchAuditSummary(nodeId, lang).then((s) => live && setSummary(s));
    return () => {
      live = false;
    };
  }, [nodeId, lang, savedVid]);

  const counts =
    summary === undefined ? (
      <span className="ain-content-checks__muted">Checking…</span>
    ) : summary === null ? null : summary.fail + summary.warn === 0 ? (
      <span className="ain-content-checks__count" data-severity="pass">All {summary.pass} pass</span>
    ) : (
      <>
        {summary.fail > 0 && <span className="ain-content-checks__count" data-severity="fail">{summary.fail} fail</span>}
        {summary.warn > 0 && <span className="ain-content-checks__count" data-severity="warn">{summary.warn} warn</span>}
      </>
    );

  return (
    <div className="ain-content-checks" data-testid="checks-row">
      <span className="ain-content-checks__head">
        <ShieldCheckIcon /> Checks
      </span>
      <span className="ain-content-checks__counts">{counts}</span>
      {dirty && <span className="ain-content-checks__muted">Unsaved edits aren’t checked yet</span>}
      <Button
        size="sm"
        className="ain-content-checks__open"
        disabled={busy}
        onClick={() => openPageInPlace("checks", nodeId, lang)}
        title="Open this page in Checks"
      >
        Open Checks <ArrowRightIcon />
      </Button>
    </div>
  );
}
