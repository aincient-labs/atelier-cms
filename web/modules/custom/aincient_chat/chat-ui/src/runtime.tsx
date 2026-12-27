import { useMemo } from "react";
import {
  useTurnRuntime,
  useServerThreadListRuntime,
  useThreadListEntryHandle,
  MessageRepository,
  LocalThreadListAdapter,
  DictationAdapter,
  type ThreadListSource,
  type ThreadHistorySource,
} from "./aui";
import {
  mockAdapter,
  makeHttpAdapter,
  isMock,
} from "./adapter";
import { followed } from "./turns";
import { archiveThread, deleteThread, noteThreadDeleted } from "./threads-api";
import { NotDone } from "./ask";
import { tell } from "./console-notice";
import { TakenBack, undoable } from "./undo";
import { loadThreads } from "./thread-list-load";
import { rememberThreadWorkflow } from "./flow";
import { rememberThreadActivity } from "./thread-meta";
import { rememberThreadWorkingNode } from "./thread-working-node";
import { rememberComposedKind } from "./page-state";
import { rememberThreadSeal } from "./thread-seal";
import { rememberThreadEditorialState } from "./thread-editorial-state";
import { loadLatestPage } from "./thread-pages";

/**
 * Voice-to-text for the composer, via the browser's native Web Speech API —
 * no model, no API key, nothing routed through our chat backend. The mic
 * button in conversation.tsx drives this through `composer.startDictation()`; results
 * stream into the composer text and the user reviews + sends manually.
 *
 * Built once (browser support is fixed for the session) and left undefined
 * where the API is missing (e.g. Firefox), which hides the mic button.
 */
const dictation = DictationAdapter.isSupported()
  ? new DictationAdapter({ continuous: true, interimResults: true })
  : undefined;

/**
 * Server-owned thread history for the console.
 *
 * The sidebar lists ALL of the user's threads (metadata only, one cheap query
 * via `loadThreads`). A thread's messages load on demand — only when it's
 * opened — through the per-thread history adapter's `load()`. Sending a turn
 * goes through our SSE adapter, bound to whichever thread is active.
 *
 * Built on assistant-ui's remote-thread-list runtime. `runtimeHook` is the
 * per-thread runtime factory and renders inside the thread-list-item context,
 * so we read the active thread's id there (via `useThreadListEntryHandle`) and
 * bind BOTH the send adapter and the history adapter to that specific thread —
 * no shared/ambient state, so switching or starting a new chat is always exact.
 */

/** Mint a backend-compatible thread id (the backend accepts a provided id). */
function mintThreadId(): string {
  const raw = crypto?.randomUUID?.() ?? Math.random().toString(36).slice(2) + Math.random().toString(36).slice(2);
  return "thr_" + raw.replace(/-/g, "").slice(0, 16);
}

const mock = isMock();

/** The thread-list adapter: lists threads and mints ids for new ones. */
const threadListAdapter: ThreadListSource = Object.assign(new LocalThreadListAdapter(), {
  // The sidebar list — lightweight metadata for every thread.
  list: async () => {
    if (mock) return { threads: [] };
    const threads = await loadThreads();
    // Server truth for each thread's pinned flow (caption + picker state)
    // and last activity (sidebar grouping + relative times).
    for (const t of threads) {
      if (t.workflow) rememberThreadWorkflow(t.remoteId, t.workflow);
      if (t.lastActivity) rememberThreadActivity(t.remoteId, t.lastActivity);
      if (t.workingNode) rememberThreadWorkingNode(t.remoteId, t.workingNode);
      if (t.composes) rememberComposedKind(t.remoteId, t.composes);
      rememberThreadEditorialState(t.remoteId, t.editorialState);
      if (typeof t.locked === "boolean") {
        rememberThreadSeal(t.remoteId, t.locked, t.published ?? undefined);
      }
    }
    return {
      threads: threads.map((t) => ({
        status: t.status === "archived" ? ("archived" as const) : ("regular" as const),
        remoteId: t.remoteId,
        externalId: t.remoteId,
        title: t.title,
      })),
    };
  },
  // A new thread mints its backend id up front; the backend honours it.
  initialize: async () => {
    const remoteId = mintThreadId();
    return { remoteId, externalId: remoteId };
  },
  fetch: async (threadId: string) => ({
    status: "regular" as const,
    remoteId: threadId,
    externalId: threadId,
    title: undefined,
  }),
  archive: async (threadId: string) => {
    if (!mock) await archiveThread(threadId, true);
  },
  unarchive: async (threadId: string) => {
    if (!mock) await archiveThread(threadId, false);
  },
  // The list has dropped the row by now, and takes it back when this throws.
  delete: async (threadId: string) => {
    if (mock) return undoable("Conversation deleted.");
    const number = crypto.randomUUID();
    // The row is back, and the server may think otherwise: for ten minutes more.
    const goOnKeeping = () => void noteThreadDeleted(threadId, number, false, 300).catch(() => undefined);
    await noteThreadDeleted(threadId, number, true).catch((e: unknown) => {
      goOnKeeping();
      throw e;
    });
    try {
      await undoable("Conversation deleted.");
    } catch (takenBack) {
      try {
        await noteThreadDeleted(threadId, number, false);
      } catch (e) {
        // Held for so long that the server was done with it: it stays gone.
        if (e instanceof NotDone && e.said.kind === "refused" && e.said.status === 410) return tell("Undo came too late: the conversation is deleted.");
        goOnKeeping();
        throw new TakenBack(`Undo did not reach the server yet. Leave this page open: it goes on trying. ${e instanceof Error ? e.message : ""}`.trim());
      }
      throw takenBack;
    }
    // From here on it is the server's: it finishes what does not arrive.
    await deleteThread(threadId, number).catch(() => undefined);
  },
});

/**
 * Per-thread runtime: resolve THIS thread's backend id from its list-item, then
 * bind the SSE send adapter and the lazy history adapter to it.
 */
function usePerThreadRuntime() {
  const item = useThreadListEntryHandle();

  const resolveThreadId = async (): Promise<string> => {
    const state = item.getState();
    if (state.remoteId) return state.remoteId;
    const { remoteId } = await item.initialize();
    return remoteId;
  };

  const sendAdapter = useMemo(
    // Without a word of its own, the canned one is done and a real one was cut off.
    () => followed(mock ? mockAdapter : makeHttpAdapter(resolveThreadId), resolveThreadId, mock ? "done" : "cut"),
    [item],
  );

  const history = useMemo<ThreadHistorySource>(
    () => ({
      // Lazy AND windowed: only the opened thread's newest page is fetched;
      // older turns load on demand as the user scrolls up (thread-pages.ts).
      load: async () => {
        const state = item.getState();
        if (mock || !state.remoteId) return { messages: [] };
        const messages = await loadLatestPage(state.remoteId);
        return MessageRepository.fromArray(messages);
      },
      // The server persists turns during the POST; nothing to do here.
      append: async () => {},
    }),
    [item],
  );

  return useTurnRuntime(sendAdapter, { adapters: { history, dictation } });
}

export function useAincientRuntime() {
  return useServerThreadListRuntime({
    runtimeHook: usePerThreadRuntime,
    adapter: threadListAdapter,
    allowNesting: true,
  });
}
