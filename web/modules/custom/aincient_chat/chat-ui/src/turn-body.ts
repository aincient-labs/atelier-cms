import { brandForChat } from "./brand-shared";
import { getBrandOverrides, getBrandPreset, getPendingFonts } from "./brand-state";
import { isAuditAgent, isBrandAgent, isChromeAgent, isMediaAgent, isPageAgent, rememberThreadWorkflow, selectedWorkflowId, threadWorkflow } from "./flow";
import { getChromeDraft } from "./globals-state";
import { getMediaDetail } from "./media-state";
import { askedDocKey, draftForChat, getPageDraft, getPageKind, getPageLang, getPageMode, getPageNode, type PageSchema } from "./page-state";
import { findAgent } from "./studios";
import { rememberThreadActivity } from "./thread-meta";
import { rememberThreadWorkingNode } from "./thread-working-node";

/**
 * What a message is sent with: the words, and what the assistant needs to know
 * about the console at that moment.
 *
 * Two moments count. On Send it is fixed WHAT the message is about ({@link aboutNow}:
 * the assistant, the open document, the picture). When it leaves, that document
 * is READ ({@link readyTurn}): the words typed last must be in it, or the
 * assistant works on another page than the one on the screen.
 */
export type About = {
  /** The assistant it was written to. */
  workflow?: string;
  /** The document that was open or asked for, by its key; only where the assistant works on one. */
  doc?: string;
  /** The open picture's token. */
  media?: string;
};
export type Turn = { message: string; about: About; refs: readonly string[] };

export type ReadyTurn = {
  body: Record<string, unknown>;
  /** The request has left: what the console remembers of it. */
  left: () => void;
};

/** `wait` for typed words, `ask` the person when they are held back for good
 *  (throws a HeldBackError), or go `now` with what the draft has. */
export type Patience = "wait" | "ask" | "now";

const onPage = (workflow: string | undefined): boolean => isPageAgent(workflow) || isAuditAgent(workflow);

export function aboutNow(threadId: string | undefined): About {
  // The thread's pin once it has one, otherwise the person's pick for a new
  // conversation. The backend only consults it when the first message creates
  // the session; for an existing thread it is a harmless no-op.
  const workflow = (threadId === undefined ? undefined : threadWorkflow(threadId)?.id) ?? selectedWorkflowId();
  const media = isMediaAgent(workflow) ? getMediaDetail()?.token : undefined;
  return { ...(workflow ? { workflow } : {}), ...(onPage(workflow) ? { doc: askedDocKey() } : {}), ...(media ? { media } : {}) };
}

const ready = new Map<string, ReadyTurn>();
/** The queue hands a message over to the run that carries it. */
export const handOver = (number: string, turn: ReadyTurn): void => void ready.set(number, turn);
export function takeReady(number: unknown): ReadyTurn | undefined {
  if (typeof number !== "string") return undefined;
  const turn = ready.get(number);
  ready.delete(number);
  return turn;
}

/**
 * The live brand preview draft to send as per-turn context: the unsaved token
 * overrides (keyed by css-var) + any staged web fonts. Returns undefined when
 * the draft is empty, so a clean preview sends no context. `shared`: the shared
 * draft the turn is about, where the server writes what the agent changes.
 * `preset`: the starting preset they picked, which the values alone do not tell.
 */
function brandDraftContext(shared: Awaited<ReturnType<typeof brandForChat>>): { overrides: Record<string, string>; fonts: string[]; preset?: { label: string; changed: number }; draft?: number } | undefined {
  const overrides = getBrandOverrides();
  const fonts = getPendingFonts() ?? [];
  if (!shared && Object.keys(overrides).length === 0 && fonts.length === 0) return undefined;
  const preset = getBrandPreset();
  return { overrides, fonts, ...(preset ? { preset } : {}), ...shared };
}

/**
 * The live page draft to send as per-turn context for the page agent: the whole
 * working page-schema the user is previewing in the studio. The backend shows it
 * to the agent as the LIVE PAGE STATE (so ops target the right section ids).
 * When the studio is editing a translation (not the source language) we also
 * carry the active `langcode` + layout `mode`, so the agent knows to translate
 * the copy into that language (and that structure is locked in symmetric mode).
 * Returns undefined for an empty UNSAVED draft so a fresh page sends no context.
 * `stored`: the page as its shared draft has it, which the agent's edits are based on.
 */
function pageDraftContext(stored?: PageSchema):
  | { schema: ReturnType<typeof getPageDraft>; langcode?: string; mode?: string }
  | undefined {
  const schema = stored ?? getPageDraft();
  if (!schema) return undefined;
  const sections = Array.isArray(schema.sections) ? schema.sections : [];
  // An empty NEW draft carries nothing to reason about; a SAVED page with no
  // sections still does — its identity and meta are what Checks' repair agent
  // fixes (a sectionless page used to reach it with no page at all, 0453).
  if (schema.type !== "blog" && sections.length === 0 && !getPageNode()) return undefined;
  const langcode = getPageLang();
  const mode = getPageMode();
  return {
    schema,
    ...(langcode ? { langcode } : {}),
    ...(mode ? { mode } : {}),
  };
}

/**
 * The live chrome draft to send as per-turn context for the chrome agent: the
 * whole Globals working draft (identity + header/footer layout + menus) the user
 * is previewing. The backend renders it to the agent as the LIVE CHROME STATE
 * (so it knows the current settings to build on; menus ride along read-only).
 * Returns undefined when there's no draft yet (the studio hasn't seeded one).
 */
function chromeDraftContext(): ReturnType<typeof getChromeDraft> | undefined {
  return getChromeDraft() ?? undefined;
}

/**
 * Make a message ready to leave. What comes back reads the console at the moment
 * it is called and not before, so that the caller can look once more whether the
 * message may go: nothing can come in between.
 * Throws a NotYetError while the server does not have the words typed last.
 */
export async function readyTurn({ message, about, refs }: Turn, threadId: string, patience: Patience): Promise<() => ReadyTurn> {
  const { workflow } = about;
  // Slash prefixes pin a FlowDrop lane: `/op` (or `/operator`) → the operator
  // workflow (intent-router → allow-listed capability); `/choose` → the HITL
  // ChoiceNode demo. Everything else hits the agent tier.
  const flow = /^\s*\/(op|operator)\b/i.test(message) ? "operator" : /^\s*\/(choose|flowdrop)\b/i.test(message) ? "flowdrop" : undefined;
  // The words typed last belong in the draft before the agent writes there.
  const brand = isBrandAgent(workflow) ? await brandForChat(patience) : null;
  const { page: stored, ...sharedDraft } = { page: undefined, ...(onPage(workflow) ? await draftForChat(patience) : null) };

  return () => {
    // For the branding agent, ship the LIVE preview draft (the unsaved token
    // overrides + staged fonts the user is previewing in the studio) as
    // transient per-turn context, so the agent reasons about what's on screen
    // and builds on it. Omitted for every other flow, and when there's no draft.
    const brandContext = isBrandAgent(workflow) ? brandDraftContext(brand) : undefined;
    // The page agent gets the live page draft on the same per-turn channel — and
    // so does the Checks repair agent, which edits the same shared draft to stage
    // minimal fixes grounded in the actual page.
    const pageContext = onPage(workflow) ? pageDraftContext(stored) : undefined;
    // The chrome agent gets the live Globals draft (identity + layout + menus).
    const chromeContext = isChromeAgent(workflow) ? chromeDraftContext() : undefined;
    // The page agent additionally wants the site's already-known context (brand
    // identity + header/footer nav) so creators don't restate it. We only flag
    // the turn — the backend reads that from persisted config server-side. Sent
    // for every content-studio turn (unlike page_context, which a fresh page
    // omits), since a blank page is exactly when the brief helps most. The image
    // agent gets it too: its system prompt has a SITE BRAND block so generated /
    // edited images match the site's palette, style, and mood.
    const siteContext = isPageAgent(workflow) || isMediaAgent(workflow);
    // Resource homing (studio-navigation.md §3.4): a page/audit turn on a SAVED
    // node carries its identity so the thread homes to that Node(nid, lang) room.
    // Identity only — the draft rides page_context. A fresh (unsaved) page has
    // no node id yet, so it homes later, on the first turn after it's saved.
    const node = onPage(workflow) ? getPageNode() : null;
    const langcode = getPageLang();
    const home = { doc: getPageKind(), title: getPageDraft()?.title };
    // An unsaved one lives in this conversation only: say what it is, so it is
    // built again as that after a reload.
    const composes = isPageAgent(workflow) && getPageNode() === null ? getPageKind() : undefined;

    return {
      body: {
        message,
        thread_id: threadId,
        ...(flow ? { flow } : {}),
        ...(workflow ? { workflow } : {}),
        ...(brandContext ? { brand_context: brandContext } : {}),
        ...(pageContext ? { page_context: pageContext } : {}),
        ...(chromeContext ? { chrome_context: chromeContext } : {}),
        // So "edit this image" turns resolve to an image→image call on that
        // picture. None: a pure text→image generation needs no source.
        ...(about.media ? { media_context: about.media } : {}),
        ...(siteContext ? { site_context: true } : {}),
        ...(node ? { working_node: { nid: node, ...(langcode ? { langcode } : {}), ...(home.doc === "block" ? { doc: "block" } : {}), ...sharedDraft } } : {}),
        ...(composes ? { composes } : {}),
        // Described by the server before the turn begins.
        ...(refs.length > 0 ? { context_refs: refs } : {}),
      },
      left: () => {
        // Sending IS activity — record it now so a fresh thread sorts to the top
        // of the sidebar (and under "Today") without waiting for the next
        // /threads refresh; the listing's server truth overwrites it later.
        rememberThreadActivity(threadId, Math.floor(Date.now() / 1000));
        // First message of a new thread pins its flow — record it right away so
        // the speaker caption and the top-bar picker reflect it without waiting
        // for the next /threads refresh. (Not for the /choose demo lane: the
        // server pins its own demo workflow there.)
        const agent = flow !== "flowdrop" && workflow && !threadWorkflow(threadId) ? findAgent(workflow) : undefined;
        if (agent) rememberThreadWorkflow(threadId, agent);
        // Optimistically home the thread to the node this turn worked on, so it jumps
        // into its Node room in the tree immediately (home-once mirrors the backend;
        // a resolved title arrives on the next /threads refresh if the draft has none).
        if (node) rememberThreadWorkingNode(threadId, { nid: Number(node), langcode: langcode ?? null, doc: home.doc, ...(home.title ? { title: home.title } : {}) });
      },
    };
  };
}
