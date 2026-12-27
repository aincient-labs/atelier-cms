import { useEffect, useRef, useState, type MouseEvent } from "react";
import { Button, makeSafeAssistantToolUI } from "@console/kit";
import {
  PAGE_LEFT,
  getPageDraft,
  getPageNode,
  EMPTY_PAGE,
  type PageSchema,
  activeStudioKey,
  ensureStudio,
  leaveCustomStudio,
  consoleNav,
  deriveRoomFromStores,
  markSomethingMade,
  apiUrl,
  applyAgentOps,
  agentWrote,
  draftWords,
  useSharedDraft,
  getSharedDraft,
  watchOpenDoc,
  composingDoc,
  threadWorkingNode,
  stageAgentEdit,
  type DraftOp,
  fieldChanges,
  loadNames,
  setSelectedSection,
  opensNewTab,
  REVEAL_FIELD_EVENT,
  FIELD_ANCHOR_PARAM,
  type FieldChange,
  editsLanded,
  expectEdits,
  ask,
} from "@console/sdk";
import { useConsoleChat, useConsoleThread } from "@console/aui";
import { refusalText, type Refusal } from "./refusal-text";

/**
 * Live page preview tool — the page agent's only edit surface.
 *
 * The `aincient_pages:preview_page` capability emits a
 * `{ "__widget__": "page_preview", "payload": { ops, rejected } }` envelope; the
 * dispatcher harvests it and renders this card inline. A capability tool can't
 * read the turn's draft (no `__data__` access), so it ships the OPS, not a final
 * schema — the browser holds the authoritative draft and applies the ops here by
 * POSTing { schema, ops } to /atelier/page/apply (which runs
 * PageStore::applyOps + validate, the same guardrail Publish uses). The returned
 * validated schema becomes the new draft, so the preview recomposes instantly
 * and shows as an unsaved edit in the studio. Nothing persists — the one
 * deliberate write stays the studio's Publish button.
 *
 * On a page with a shared draft none of this happens: the server wrote the edits
 * there and the payload's `written` says what became of them (0655).
 *
 * Page ops (add_section, reorder, …) are NOT idempotent, so replaying them onto a
 * non-empty draft double-applies. Whether a reloaded thread SHOULD replay depends
 * on how its preview is otherwise sourced:
 *   - HOMED thread (ever saved) → its node room loads the saved page from the
 *     server on entry (loadPageIntoStudio), so the historical cards are read-only
 *     (guarded below via `__homed`) — replaying would double-apply + reskin.
 *   - UN-HOMED draft (never saved) → no server copy, so replaying its ops from the
 *     empty draft is the ONLY thing that rebuilds the preview, and must run.
 * A live card (the agent acting now) always applies the first time.
 * When a replay does run it is:
 *   - guarded once per new page (coming back to the conversation starts that
 *     page empty again, and builds it from all of its cards), and
 *   - SERIALISED through a promise chain, so replaying a thread's ops in order
 *     from the empty draft deterministically reconstructs the cumulative draft
 *     regardless of per-request latency (the POSTs can't race out of order).
 */
const APPLY_URL = apiUrl("/page/apply");

export type PageOp = Record<string, unknown>;

export type PagePreviewPayload = {
  ops?: PageOp[];
  rejected?: string[];
  /**
   * The server wrote the edits into the page's shared draft itself (0655), and
   * this is what became of them. `ops` is empty then: applying them here would
   * do it twice.
   */
  written?: { draft: number; changes: FieldChange[]; refused: ServerRefusal[]; stopped: ServerRefusal | null };
  /** A one-line framing sentence (also sent as the tool summary). */
  summary?: string;
  /** Set by the adapter on a card replayed from storage (not the live stream). */
  __historical?: boolean;
  /**
   * Set by the adapter alongside `__historical`: this thread homes to a saved
   * page. A homed thread's saved page is loaded from the server when its node
   * room is entered, so replaying these ops on top would double-apply (page ops
   * aren't idempotent) and reskin — a historical+homed card is therefore
   * read-only. An un-homed (never-saved) draft has no server copy, so its replay
   * is the only thing that rebuilds the preview and must still run.
   */
  __homed?: boolean;
};

/** The new page each tool call's ops went into last ({@link composingDoc});
 *  null when that was a saved page. */
const applied = new Map<string, number | null>();

/** Cards whose edits did not get there: why, and whether the page they are for is still the one open. Only the
 *  person tries again; a card that is shown anew says what became of it. */
const failures = new Map<string, { why: string; here: () => boolean }>();

/** Serialises applies so ops land in thread order even if a POST is slow. */
let chain: Promise<unknown> = Promise.resolve();

/** One op the server refused, with the reason it names back to the agent. */
type Rejection = Refusal;

type ServerRefusal = { op?: string; code: string; reason: string; facts?: Record<string, unknown> };

/** A refusal of the drafts code, for the card. */
const told = ({ op, code, reason, facts }: ServerRefusal): Rejection => ({ op, code, reason: draftWords({ code, reason, facts }), ...facts });

/** What one apply did: the ops the server refused, and the fields that changed. */
type Applied = { rejections: Rejection[]; changes: FieldChange[]; /** Why the agent has to stop, or "". */ stopped: string };

/**
 * POST the ops against the current draft and write the validated result back.
 *
 * The open node's id rides along: a page that already exists has its type locked
 * at birth (DECISIONS 0378), so the server refuses a landing⇄blog flip by name
 * instead of staging it. Returns the server's rejections so the card can show
 * them — they used to be dropped on the floor here — and the fields the result
 * changed (before → after), which is what the card counts (DECISIONS 0453).
 */
export async function applyOps(ops: PageOp[], here: () => boolean): Promise<Applied> {
  if (!ops || ops.length === 0) return { rejections: [], changes: [], stopped: "" };
  // On a shared draft the server applies them there, as the agent's.
  const shared = await applyAgentOps(ops as DraftOp[], here);
  if (shared) {
    return {
      rejections: shared.refused.map(({ op, code, reason, facts }) => ({ op: op.op, code, reason, ...facts })),
      changes: fieldChanges(shared.before, shared.after),
      stopped: shared.stopped,
    };
  }
  const left = (): Applied => ({ rejections: ops.map((op) => ({ op: String(op.op ?? ""), reason: PAGE_LEFT })), changes: [], stopped: "" });
  if (!here()) return left();
  const [schema, node] = [getPageDraft() ?? EMPTY_PAGE, getPageNode()];
  const data = await ask<{ schema?: PageSchema; base?: PageSchema; rejected?: Rejection[] }>(APPLY_URL, { json: { schema, ops, node_id: getPageNode() }, reads: true });
  // Never into the page that was opened meanwhile.
  if (!here()) return left();
  // A new page was saved meanwhile and is, or will be, shared: they go there.
  if (getSharedDraft() || getPageNode() !== node) return applyOps(ops, here);
  // What the person typed since `schema` was sent stays.
  if (data.schema) stageAgentEdit(schema, data.schema, data.base);
  return {
    rejections: Array.isArray(data.rejected) ? data.rejected : [],
    changes: data.schema ? fieldChanges(data.base ?? schema, data.schema) : [],
    stopped: "",
  };
}

/** The section slot a field path sits in (`sections.<id>[.props.<p>]`), if any. */
const sectionOf = (path: string): string | null => {
  const [head, id] = path.split(".");
  return head === "sections" && id ? id : null;
};

/** The card's link to a field: this room's URL with `?field=` — a modifier
 *  click opens it in a new tab, where the Checks rail lands on that row. */
const fieldHref = (path: string): string => {
  const url = new URL(window.location.href);
  url.searchParams.set(FIELD_ANCHOR_PARAM, path);
  return url.pathname + url.search;
};

/**
 * Open a changed field from the card, in place: in Checks, ask the rail to
 * select that field's row (it listens for {@link REVEAL_FIELD_EVENT}); in
 * Content, select the section the field belongs to.
 */
function openField(e: MouseEvent, path: string) {
  if (opensNewTab(e)) return;
  e.preventDefault();
  if (activeStudioKey() === "checks") {
    window.dispatchEvent(new CustomEvent(REVEAL_FIELD_EVENT, { detail: path }));
    return;
  }
  const section = sectionOf(path);
  if (section) setSelectedSection(section);
}

export function PagePreviewCard({ payload, toolCallId }: { payload: PagePreviewPayload; toolCallId: string }) {
  // Ops the SERVER refused (a locked type flip, a blog op on a landing page).
  // Shown next to the capability's own structural rejections: a refused op
  // changes nothing, and the user has to be able to see that — the failure this
  // whole lock exists to stop was an edit that reported success and vanished.
  const [refused, setRefused] = useState<Rejection[]>([]);
  // The fields this card's ops changed — null until it applies (a read-only
  // historical card never does, and falls back to counting its ops).
  const [changes, setChanges] = useState<FieldChange[] | null>(null);
  // The draft was locked or paused: nothing more can go in, so the run stops.
  const [stopped, setStopped] = useState("");
  // Nothing was applied, and why; `attempt` counts what the person pressed.
  const [failed, setFailed] = useState("");
  const [attempt, setAttempt] = useState(0);
  const pressed = useRef(false);
  const [working, setWorking] = useState(false);
  // Another studio has unsaved changes, so the page was not opened.
  const [held, setHeld] = useState(false);
  const thread = useConsoleThread();
  const chat = useConsoleChat();
  const inDraft = useSharedDraft() !== null;
  useEffect(() => void loadNames(), []);
  // Apply once per tool call; opening a page studio ensures the preview is
  // visible. Keep the current page-editing studio — the Checks repair agent
  // stages into the SAME shared draft, so switching it to Content would yank the
  // user out of the fix loop. Only open Content when the agent ran from a
  // non-page studio (e.g. General chat), where there's no preview showing yet.
  useEffect(() => {
    // A page nobody saved exists only as its conversation: opening that builds
    // it again from these edits, once per time the empty page is started. Not
    // when the conversation has a saved page (the server has it, and page ops
    // applied twice double), and never into a saved page or one being loaded.
    if (payload.written) {
      const { draft, changes, refused, stopped } = payload.written;
      setChanges(changes);
      setRefused(refused.map(told));
      if (stopped) setStopped(told(stopped).reason ?? "");
      if (payload.__historical || applied.has(toolCallId)) return;
      applied.set(toolCallId, null);
      if (activeStudioKey() !== "checks") leaveCustomStudio(() => ensureStudio("content"), true);
      if (changes.length > 0) {
        void agentWrote(draft, changes.map((c) => c.path)).catch(() => undefined);
        markSomethingMade();
      }
      return;
    }
    const doc = composingDoc();
    const before = failures.get(toolCallId);
    const again = pressed.current && before !== undefined;
    pressed.current = false;
    const replay = !!payload.__historical || (applied.has(toolCallId) && !again);
    if (replay && !again) {
      const still = doc === null || applied.get(toolCallId) === null || applied.get(toolCallId) === doc;
      if (payload.__homed || threadWorkingNode(chat.activeThread().remoteId) || still) {
        if (before) setFailed(before.why);
        return editsLanded(toolCallId);
      }
    }
    if (!again) applied.set(toolCallId, doc);
    failures.delete(toolCallId);
    setFailed("");
    // Coming back to the conversation: the page is not itself yet. The next message waits for a second try too.
    if (replay || again) expectEdits(toolCallId, chat.activeThread().remoteId ?? "");
    if (activeStudioKey() !== "checks") setHeld(!leaveCustomStudio(() => ensureStudio("content"), true));
    // Catch the machine up to wherever the studio+draft now sit WITHOUT switching
    // the conversation or reloading — but only AFTER the ops apply. deriveRoomFromStores
    // reads the draft's sections to tell a node-less draft (draft room) from an
    // empty listing; adopting before applyOps resolves would see sections:0 and
    // wrongly land on the List, clobbering the draft room (incl. on thread reload,
    // where replaying these ops is what rebuilds the draft).
    const here = again ? before.here : replay ? () => composingDoc() === doc : watchOpenDoc();
    setWorking(true);
    chain = chain
      .then(() => applyOps(payload.ops ?? [], here))
      .then(({ rejections, changes, stopped }) => {
        if (stopped) {
          setStopped(stopped);
          if (!replay && thread.getState().isRunning) thread.cancelRun();
        }
        // A replay that is no longer wanted is nothing to report.
        setRefused(replay && !here() ? [] : rejections);
        setChanges(changes);
        // The studio just built something, live, in front of the owner — the
        // moment the name invite waits for (see name-invite.ts). Gated on LIVE
        // only: a historical card replaying from a reloaded thread would fire
        // this every time an old conversation is reopened.
        if (!replay && !stopped) markSomethingMade();
      })
      .then(() => {
        // The person went elsewhere, or is on the way: their room stays. Only when
        // this card moved the studio and nothing moved the room since, the two are
        // out of step.
        consoleNav.adoptAtRest(() => {
          const apart = !replay && consoleNav.inNav("idle") && consoleNav.studio() !== activeStudioKey();
          return here() || apart ? deriveRoomFromStores() : null;
        });
      })
      .catch((e: unknown) => {
        if (replay && !here()) return;
        const why = e instanceof Error ? e.message : String(e);
        failures.set(toolCallId, { why, here });
        setFailed(why);
      })
      // The next message may go: it takes the page as it is now.
      .finally(() => {
        setWorking(false);
        editsLanded(toolCallId);
      });
  }, [payload, toolCallId, thread, chat, attempt]);

  // Count what LANDED, not what was sent: a refused op changed nothing, so
  // counting it here would reprint the agent's own false "done" on the card.
  // Once applied, the count is FIELDS changed (one op can set five meta tags —
  // "1 edit" undersold it, DECISIONS 0453); before that, the ops that landed.
  const sent = payload.ops?.length ?? 0;
  const count = Math.max(0, sent - refused.length);
  const label = failed
    ? "Not applied"
    : working
      ? "Applying…"
      : changes !== null
      ? changes.length === 0
        ? "Nothing changed"
        : `Applied to preview · ${changes.length} field${changes.length === 1 ? "" : "s"} changed`
      : count === 0 && refused.length > 0
        ? "Nothing applied"
        : applied.has(toolCallId)
          ? `Applied to preview · ${count} edit${count === 1 ? "" : "s"}`
          : // Loaded again since: what became of them is not known here.
            `${count} edit${count === 1 ? "" : "s"} suggested`;

  return (
    <div className="ain-brandprev">
      <span className="ain-brandprev__dot" aria-hidden="true" />
      <div className="ain-brandprev__body">
        <span className="ain-brandprev__label">{label}</span>
        {changes !== null && changes.length > 0 && (
          <ul className="ain-brandprev__fields" aria-label="Fields changed">
            {changes.map((c) => (
              <li key={c.path}>
                <a href={fieldHref(c.path)} onClick={(e) => openField(e, c.path)}>
                  {c.label}
                </a>
              </li>
            ))}
          </ul>
        )}
        <span className="ain-brandprev__hint">
          {inDraft ? "In the shared draft — not live until you publish" : "Preview only — Publish in the room to save the page"}
        </span>
        {failed && (
          <>
            <span className="ain-brandprev__rejected">{failed}</span>
            {failures.get(toolCallId)?.here() && (
              <Button
                size="sm"
                onClick={() => {
                  pressed.current = true;
                  setAttempt((n) => n + 1);
                }}
              >
                Apply again
              </Button>
            )}
          </>
        )}
        {held && (
          <Button
            size="sm"
            onClick={() => leaveCustomStudio(() => {
              ensureStudio("content");
              consoleNav.adoptAtRest(() => deriveRoomFromStores());
              setHeld(false);
            })}
          >
            Open the page
          </Button>
        )}
        {stopped && <span className="ain-brandprev__rejected">Stopped: {stopped}</span>}
        {refused.length > 0 && (
          <span className="ain-brandprev__rejected">
            Refused: {refused.map(refusalText).join(" ")}
          </span>
        )}
        {payload.rejected && payload.rejected.length > 0 && (
          <span className="ain-brandprev__rejected">Skipped: {payload.rejected.join(" ")}</span>
        )}
      </div>
    </div>
  );
}

/**
 * Registers the live preview tool for the `page_preview` tool name. Mount once
 * inside the AssistantRuntimeProvider; `args` is the payload the dispatcher
 * passed through, `toolCallId` keys the apply-once guard.
 */
export const PagePreviewToolUI = makeSafeAssistantToolUI<PagePreviewPayload, unknown>({
  toolName: "page_preview",
  render: ({ args, toolCallId }) => <PagePreviewCard payload={args ?? {}} toolCallId={toolCallId} />,
});
