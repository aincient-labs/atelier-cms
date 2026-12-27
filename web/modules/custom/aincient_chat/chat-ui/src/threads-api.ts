/** The conversations as the server keeps them: the list, one conversation's turns, and what can be done to one. */
import { ask, NotDone } from "./ask";
import { isAway, request } from "./request";
import type { ConsoleMessage } from "./aui";
import { base, type JsonObject, type JsonValue } from "./adapter";
import { expectEdits } from "./pending-edits";
import { threadWorkingNode, type WorkingNode } from "./thread-working-node";

export type ThreadSummary = {
  remoteId: string;
  title: string;
  lastActivity: number;
  status?: "regular" | "archived";
  /** Wrapped up — read-only but still listed (distinct from archived/hidden). */
  locked?: boolean;
  /** The published page a wrapped-up thread produced (for the celebration link). */
  published?: { url?: string; node?: string } | null;
  /**
   * The resource this thread is homed to (identity only, plus a display title
   * resolved at list time) — what buckets it under a Node(nid, lang) room in
   * resource-first navigation, and labels that room. NULL for General/singleton
   * threads and threads that never touched a saved node; `title` is absent when
   * the node was deleted (the console falls back to "Page {nid}").
   */
  workingNode?: WorkingNode | null;
  /** What it composes that has no node yet; its edits do not say which. */
  composes?: "page" | "block" | null;
  /**
   * The working node's moderation state in the thread's language, resolved at
   * list time ({state, label, live}) — the row's Draft / In review / Published
   * marker. NULL for unhomed threads, deleted pages and unmoderated bundles.
   */
  editorialState?: { state: string; label: string; live: boolean } | null;
  /** The FlowDrop workflow this thread's session is pinned to. */
  workflow?: { id: string; label: string };
};

/** GET the current user's threads for the sidebar (lightweight metadata only). */
export async function fetchThreads(): Promise<ThreadSummary[]> {
  const data = await ask<{ threads?: ThreadSummary[] }>(`${base()}/threads`);
  return Array.isArray(data?.threads) ? data.threads : [];
}

/** Archive or unarchive a thread (hides/shows it in the main sidebar list). */
export async function archiveThread(threadId: string, archived: boolean): Promise<void> {
  await ask(`${base()}/thread/${encodeURIComponent(threadId)}/archive`, { json: { archived } });
}

/**
 * (Un)seal a thread — wrap it up read-only. Sealing optionally records the
 * published page so the celebration pane can link to it on a cold reload.
 * NB: the server route (`/lock`) and JSON key (`locked`) keep their legacy wire
 * names — only the client concept is renamed to "seal" (console-state-model §1).
 */
export async function sealThread(
  threadId: string,
  sealed: boolean,
  published?: { url?: string; node?: string },
): Promise<void> {
  await ask(`${base()}/thread/${encodeURIComponent(threadId)}/lock`, {
    json: {
      locked: sealed,
      ...(published?.url ? { page_url: published.url } : {}),
      ...(published?.node ? { page_node: published.node } : {}),
    },
  });
}

/**
 * Clear a thread's agent memory in place — the explicit "reset this chat"
 * primitive (DECISIONS 0234). Empties the orchestrator's replayed conversation
 * buffer server-side so the next turn forgets a discarded proposal, WITHOUT
 * sealing the thread or touching its transcript. The thread id is unchanged.
 */
export async function resetThreadMemory(threadId: string): Promise<void> {
  await ask(`${base()}/thread/${encodeURIComponent(threadId)}/reset`, { method: "POST" });
}

/**
 * Tell the server that a thread is deleted, or not after all. It leaves the list
 * there at once; without {@link deleteThread} the server deletes it by itself,
 * an hour later. `number` is this deletion's own, so saying it twice, or late,
 * is fine, and a bad line is no reason to give up.
 */
export async function noteThreadDeleted(threadId: string, number: string, deleted: boolean, tries = 5): Promise<void> {
  for (let n = 1; ; n++) {
    const said = await request(`${base()}/thread/${encodeURIComponent(threadId)}/deleted`, { json: { deleted, number }, limit: "quick", keepalive: true });
    if (said.kind === "ok") return;
    if (!isAway(said) || n >= tries) throw new NotDone(said);
    await new Promise((next) => setTimeout(next, 2_000));
  }
}

/** Permanently delete a thread and all its turns, while deletion `number` stands. */
export async function deleteThread(threadId: string, number: string): Promise<void> {
  const url = `${base()}/thread/${encodeURIComponent(threadId)}`;
  for (let n = 0; ; n++) {
    const said = await request(`${url}?deletion=${number}`, { method: "DELETE", limit: "quick", keepalive: true });
    if (said.kind === "ok") return;
    // An answer is still being written there: that is stopped first.
    if (said.kind !== "refused" || said.status !== 409 || n >= 30) throw new NotDone(said);
    await request(`${url}/stop`, { json: {}, limit: "quick" });
    await new Promise((next) => setTimeout(next, 2_000));
  }
}

/** One window of a thread's history, newest-anchored. */
export type ThreadPage = {
  messages: ConsoleMessage[];
  /** Whether turns OLDER than this window remain on the server. */
  hasMore: boolean;
  /** The oldest turn id in the window — the `before` cursor for the next page up. */
  oldestId?: string;
  /** A turn the server works on there. */
  turn?: { number: string; card?: string };
  /** No answer, or no: this says nothing about what is in the conversation. */
  failed?: "lost" | "refused";
};

/**
 * GET a window of a thread's persisted turns, mapped to assistant-ui messages.
 *
 * Newest-anchored: no opts → everything; `limit` → the newest N turns;
 * `before` → the N turns preceding that turn id (older-page fetches while
 * the user scrolls up; see thread-pages.ts). `wholeWith` names a widget: a
 * thread that holds one comes whole, whatever the limit.
 */
export async function fetchThreadPage(
  threadId: string,
  opts: { limit?: number; before?: string; wholeWith?: string } = {},
): Promise<ThreadPage> {
  const params = new URLSearchParams();
  if (opts.limit) params.set("limit", String(opts.limit));
  if (opts.before) params.set("before", opts.before);
  if (opts.wholeWith) params.set("whole_with", opts.wholeWith);
  const query = params.size ? `?${params}` : "";
  type Turn = {
    id: number | string;
    role: string;
    text: string;
    created?: number;
    // HITL answers are actions, not typed chat: `kind` marks them, `verb` is
    // approved/declined/chose, `by` is whoever resolved the interrupt (it can
    // be answered outside this thread, e.g. from a pending-interrupts inbox).
    kind?: string;
    verb?: string;
    by?: string;
    interrupt?: { uuid: string; prompt: string; schema: JsonObject; status?: string; resolved: boolean; answer?: unknown };
    // Generative-UI widgets to re-render inline (e.g. a weather card): each is a
    // registered tool name + its payload. The live stream delivers these as
    // tool_call frames; on reload the backend hands them back so the same card
    // reappears above the prose. See SessionThreadStore + weather-widget.tsx.
    widgets?: { widget: string; payload: JsonObject; /** The same as live; none before 0.45.0. */ id?: string }[];
    /** The number of a person's message, and its files. */
    number?: string;
    refs?: string[];
  };
  const said = await request<{ turns?: Turn[]; has_more?: boolean; turn?: { number: string; card?: string | null } | null }>(`${base()}/thread/${encodeURIComponent(threadId)}/events${query}`);
  if (said.kind !== "ok") return { messages: [], hasMore: false, failed: said.kind === "refused" ? "refused" : "lost" };
  const { data } = said;
  const turns = Array.isArray(data.turns) ? data.turns : [];
  // Is this thread HOMED to a saved page (server truth from the /threads listing,
  // loaded before any history fetch)? A homed thread's node room loads the saved
  // page from the server on entry (beginDocLoad → loadPageIntoStudio), so its
  // replayed page_preview ops must NOT re-apply on top (page ops aren't idempotent
  // — that double-applies + reskins). An UN-homed thread (never saved) has no
  // server copy, so replaying its ops from the empty draft is the ONLY thing that
  // rebuilds the preview — that replay must still run. page-preview-tool.tsx reads
  // `__homed` (with `__historical`) to tell the two apart. See homed-vs-unhomed.
  const homed = !!threadWorkingNode(threadId);
  const messages = turns
    .filter((t) => t.role === "user" || t.role === "assistant")
    .map((t): ConsoleMessage => {
      // Backend sends unix seconds; assistant-ui wants a Date.
      const createdAt = t.created ? new Date(t.created * 1000) : undefined;
      // Re-hydrate a HITL request: rebuild the same `flowdrop_choice` part the
      // live stream produces, so the widget reappears on reload — interactive
      // if still pending, static (showing the outcome) once settled. The
      // matching answer arrives as a plain user turn right after.
      if (t.interrupt) {
        return {
          role: "assistant",
          createdAt,
          content: [
            {
              type: "tool-call",
              toolCallId: `flowdrop_choice-${t.interrupt.uuid}`,
              toolName: "flowdrop_choice",
              args: {
                uuid: t.interrupt.uuid,
                prompt: t.interrupt.prompt,
                schema: t.interrupt.schema,
                threadId,
                status: t.interrupt.status ?? (t.interrupt.resolved ? "resolved" : "pending"),
                resolved: t.interrupt.resolved,
                answer: (t.interrupt.answer ?? null) as JsonValue,
              },
              ...(t.interrupt.resolved
                ? { result: { selected: (t.interrupt.answer ?? null) as JsonValue } }
                : {}),
            },
          ],
        };
      }
      // Re-hydrate generative-UI widgets: rebuild the tool-call part(s) the live
      // stream produced so the card re-renders above the prose, in one bubble
      // (mirrors the adapter's `tool_call` case + snapshot ordering).
      if (t.role === "assistant" && Array.isArray(t.widgets) && t.widgets.length > 0) {
        const text = String(t.text ?? "");
        // The page nobody saved is built again from these.
        if (!homed && opts.wholeWith) t.widgets.forEach((w, i) => w.widget === "page_preview" && !w.payload.written && expectEdits(w.id ?? `${w.widget}-${t.id}-${i}`, threadId));
        return {
          role: "assistant",
          createdAt,
          content: [
            ...t.widgets.map((w, i) => ({
              type: "tool-call" as const,
              toolCallId: w.id ?? `${w.widget}-${t.id}-${i}`,
              toolName: w.widget,
              // Tag rehydrated widgets HISTORICAL. Unlike the live stream (which
              // arrives as the agent acts), these are replayed from storage on
              // load / thread-switch. Widgets that mutate the live studio draft
              // (brand preview + picker) read this flag to render read-only
              // instead of re-applying old ops onto the CURRENT design — re-opening
              // a thread must never reskin the preview. See brand-preview-tool.tsx.
              // `__homed` rides along for page_preview: a homed thread's saved page
              // is loaded from the server on entry, so its replay is read-only too;
              // an un-homed draft has no server copy, so its replay must rebuild.
              args: { ...w.payload, __historical: true, __homed: homed },
            })),
            ...(text ? [{ type: "text" as const, text }] : []),
          ],
        };
      }
      // A resolved-interrupt action renders as an event chip, not a bubble —
      // the metadata flag routes it to the ActionEvent component.
      if (t.kind === "hitl_answer") {
        return {
          role: "user",
          createdAt,
          content: [{ type: "text", text: String(t.text ?? "") }],
          metadata: { custom: { hitlAction: { verb: t.verb ?? "chose", by: t.by ?? "" } } },
        };
      }
      return {
        role: t.role as "user" | "assistant",
        createdAt,
        content: [{ type: "text", text: String(t.text ?? "") }],
        ...(t.role === "user" && t.number ? { metadata: { custom: { turn: t.number } } } : {}),
      };
    });
  return {
    messages,
    hasMore: data.has_more === true,
    oldestId: turns.length ? String(turns[0].id) : undefined,
    ...(data.turn ? { turn: { number: data.turn.number, ...(data.turn.card ? { card: data.turn.card } : {}) } } : {}),
  };
}
