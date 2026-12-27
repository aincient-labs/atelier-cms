import { useEffect } from "react";
import type { ConsoleChat } from "./aui";
import { activeRoom, consoleNav, deriveRoomFromStores } from "./console-nav";
import { landingThread, parseUrl, roomToUrl } from "./console-url";
import { getDocEnd, setDocEnd } from "./doc-end-state";
import { askBeforeUnload, guardedLeave, isPageDirty } from "./page-dirty";
import { composingDoc, isOpenPage, isComposingDraft, startNewBlock, startNewPage } from "./page-state";
import { roomOfThread } from "./rooms";
import { roomId, sameRoom, type Room } from "./rooms-core";
import type { StudioKey } from "./studios";

/**
 * URL ⇄ console-machine binding (plans/console-state-machine.md Phase 2, D3).
 *
 * The console statechart (`console-machine.ts` via `console-nav.ts`) is the single
 * source of truth; the URL is a pure PROJECTION of its `room` + active thread, and
 * an INPUT only on load / back-forward. This module is the seam:
 *
 *  - **State → URL:** subscribe to the machine (room changes) and the runtime
 *    (thread / first-send remote-id) and mirror `roomToUrl(room, thread)` into the
 *    address bar. A room change is a navigation (pushState); a same-room, same-
 *    thread change (first-send URL claim, doc settle, title) is a replaceState.
 *  - **URL → state on load:** `parseUrl()` the deep link and drive the machine to
 *    that room at once via `enterRoom` (which derives the studio + loads the doc),
 *    then start observing. Only its conversation waits for the thread list, and
 *    is dropped when the person has moved on by then.
 *  - **URL → state on popstate:** `parseUrl()` → `consoleNav.popstate(room, thread)`
 *    (the machine's POPSTATE skips the dirty guard — the browser already navigated).
 *    With unsaved edits the address is put back first and the shell's guard asks;
 *    closing or reloading the tab asks too (page-dirty `askBeforeUnload`).
 *
 * The room owns the path and the open document IS the room (a Content page/block
 * or a Checks audit), so there is no `?page=/?block=/?audit=` query — only `?thr=`.
 * The old three hooks + `clearOpenDoc` reconciler and the store-derived URL are
 * gone: the machine owns the doc across a switch (its `beginDocLoad` /
 * `closeDocToListing` / `setAuditNode` side effects), and `console-url` owns the
 * codec. The pure helpers (`consoleBase`/`consoleHref`/`opensNewTab`) live in
 * `console-url`; import them from there.
 */

/**
 * Open a console document IN PLACE — the programmatic entry for a link clicked
 * AFTER mount (an `open_page` row in a chat table). The open document is the room,
 * so this ENTERS that room through the machine (Content page node, or a Checks
 * audit room), which derives the studio + loads the doc and reflects the URL. A
 * fresh thread lands in the room; modifier / middle clicks never reach here (the
 * anchor opens the durable URL in a new tab natively).
 *
 * `langcode` carries the translation the link was built from, so opening a page
 * (or its audit) from a German workspace stays German — it must match the href
 * {@link pageDeepLink} put on the anchor, or the in-place click and the new-tab
 * click would land in different rooms.
 */
export function openPageInPlace(
  studio: StudioKey | undefined,
  node: string,
  langcode: string | null = null,
): void {
  const nid = Number(node);
  if (!Number.isInteger(nid) || nid <= 0) return;
  const room: Room =
    studio === "checks"
      ? { kind: "audit", nid, langcode }
      : { kind: "node", doc: "page", nid, langcode };
  if (sameRoom(activeRoom(), room)) return;
  if (keepsOpenPage(room)) consoleNav.enterRoom(room);
  else guardedLeave(() => consoleNav.enterRoom(room));
}

/** Checks of the page that is open works on the same draft: nothing is lost. */
const keepsOpenPage = (room: Room): boolean =>
  room.kind === "audit" && isOpenPage(String(room.nid), room.langcode ?? null);

/** The new page being composed, as its number; null when there is none. */
const newPage = (): number | null => (isComposingDraft() ? composingDoc() : null);

/**
 * The one hook the shell mounts: bind the URL to the console machine. Replaces the
 * former useUrlStudioSync / useUrlPageSync / useUrlThreadSync trio.
 * `guard` runs a way off the open page, after asking when that loses something.
 */
export function useConsoleUrl(runtime: ConsoleChat, guard: (leave: () => void) => void) {
  useEffect(askBeforeUnload, []);
  useEffect(() => {
    let disposed = false;
    // Set while WE drive a transition from history (deep link on load / popstate)
    // so the projection doesn't echo the URL the browser already shows back into
    // history as a duplicate entry.
    let applyingHistory = false;
    // The last room the projection saw — a ROOM change is a navigation
    // (pushState); everything else (the thread arriving after the async runtime
    // switch, the first-send remote-id claim, a doc settle, a title) rewrites the
    // current entry in place (replaceState). Keying push on the room (not the
    // runtime thread) is deliberate: the runtime switch is async and lags the
    // machine's room transition, so a thread-keyed push would (a) briefly stamp
    // the OLD thread's ?thr= onto the new room's path and (b) add a second history
    // entry when the switch finally lands. Same-room thread switches replace, so
    // Back moves between rooms, not between threads within a room.
    let lastRoomId = roomId(consoleNav.room());
    // The new page (its number) at that moment: when the draft room gets its
    // conversation it is still the same page, so no navigation.
    let lastNewPage = newPage();
    // "Discard" was answered: the next popstate goes through unasked.
    let leaving = false;
    let unsubRoom: (() => void) | undefined;
    let unsubThreads: (() => void) | undefined;

    // The conversation of the address, until the list says whether it exists,
    // and the room it was asked for in.
    let awaited: { thread: string; room: string } | null = null;

    /** The list knows this id (regular or archived)? Deleted/foreign ids don't.
     *  One begun in this visit is listed under a local id. */
    const isKnown = (id: string) => {
      const s = runtime.threadList();
      return [...s.ids, ...s.archivedIds].some((known) => known === id || runtime.threadById(known)?.remoteId === id);
    };

    /** The active thread's backend id, or null while it's still fresh/unsaved. */
    const activeThreadId = (): string | null => runtime.activeThread().remoteId ?? null;

    /** The address of where the person is now. */
    const here = (): string => {
      const room = consoleNav.room();
      if (awaited && (awaited.room !== roomId(room) || activeThreadId())) awaited = null;
      return roomToUrl(room, activeThreadId() ?? awaited?.thread ?? null);
    };

    /**
     * Parse the URL into { room, threadId }, resolving the one ambiguous case:
     * a `list` path that names a known thread. The List never homes a thread, so
     * `/content?thr=X` means X belongs elsewhere — its real room comes from thread
     * METADATA (roomOfThread), not from loading its draft. Keeps resolution
     * explicit and canonicalises legacy `?thr=` links to their room's own path.
     */
    const resolveUrl = (): { room: Room; threadId: string | null } => {
      const parsed = parseUrl();
      const room =
        parsed.room.kind === "list" && parsed.threadId && isKnown(parsed.threadId)
          ? roomOfThread(parsed.threadId)
          : parsed.room;
      return { room, threadId: parsed.threadId };
    };

    const syncTitle = () => {
      const title = runtime.activeThread().title;
      document.title = title ? `${title} — Atelier` : "Atelier";
    };

    // State → URL. A room change → pushState (navigation, backable); a thread
    // switch (mainThreadId change) → pushState too; everything else in place →
    // replaceState (the first-send claim on a fresh thread keeps its mainThreadId,
    // so it replaces — no /atelier/content → …?thr=x history pair).
    const project = () => {
      syncTitle();
      const room = consoleNav.room();
      if (applyingHistory) {
        lastRoomId = roomId(room);
        lastNewPage = newPage();
        return;
      }
      const desired = here();
      if (desired !== window.location.pathname + window.location.search) {
        const named = lastRoomId === roomId({ kind: "draft" }) && room.kind === "draft" && lastNewPage !== null && newPage() === lastNewPage;
        const navigated = roomId(room) !== lastRoomId && !named;
        history[navigated ? "pushState" : "replaceState"](null, "", desired);
      }
      lastRoomId = roomId(room);
      lastNewPage = newPage();
    };

    // URL → state on back/forward. The browser moved the address bar; re-derive
    // the room + thread from it and drive the machine (POPSTATE skips the dirty
    // guard). Suppress the projection for the transition's synchronous switch so
    // it doesn't push the same URL back; the async doc settle a tick later
    // projects to a no-op (the URL already matches).
    const onPopState = () => {
      const { room, threadId } = resolveUrl();
      const landing = threadId && isKnown(threadId) ? threadId : null;
      const elsewhere = !sameRoom(room, consoleNav.room());
      awaited = threadId && !landing && runtime.threadList().isLoading ? { thread: threadId, room: roomId(room) } : null;
      if (!leaving && isPageDirty() && !keepsOpenPage(room) && (elsewhere || (landing !== null && landing !== activeThreadId()))) {
        // The browser has moved already: put the page's address back, on top of
        // the one asked for. That one is a step back from here, whichever
        // direction it was, and that is where "Discard" goes.
        history.pushState(null, "", roomToUrl(consoleNav.room(), activeThreadId()));
        guard(() => {
          leaving = true;
          history.back();
        });
        return;
      }
      leaving = false;
      applyingHistory = true;
      // The address of a new page, of no conversation: an empty one.
      if (elsewhere && room.kind === "draft" && !room.thread) startNewPage();
      consoleNav.popstate(room, landing);
      setTimeout(() => {
        if (!disposed) applyingHistory = false;
      }, 0);
    };

    /** The list is in: the conversation of the address, if it exists and the
     *  person is still where it was asked for. A switch within the room loads
     *  nothing again. */
    const landThread = () => {
      if (disposed || !awaited) return;
      const { thread, room: asked } = awaited;
      const still = asked === roomId(consoleNav.room()) && !activeThreadId();
      if (!still || !isKnown(thread)) {
        awaited = null;
        return project();
      }
      const room = consoleNav.room();
      // `/content?thr=X` means X's own room. Rewritten in place: no step back.
      const home = room.kind === "list" ? roomOfThread(thread) : room;
      applyingHistory = true;
      // Its page may be gone, which only a move of the person's own clears.
      const end = home === room ? getDocEnd() : null;
      consoleNav.enterRoom(home, thread);
      if (end && end.kind !== "failed") setDocEnd(end);
      setTimeout(() => {
        applyingHistory = false;
        if (disposed) return;
        awaited = null;
        const desired = here();
        if (desired !== window.location.pathname + window.location.search) history.replaceState(null, "", desired);
        syncTitle();
      }, 0);
    };

    // Off the effect: the shell binds the runtime in one of its own.
    void Promise.resolve().then(() => {
      if (disposed) return;
      const { room, threadId } = resolveUrl();
      const landing = landingThread(threadId, activeThreadId(), isKnown);
      if (threadId && !landing) awaited = { thread: threadId, room: roomId(room) };
      // enterRoom sets context.room synchronously (studio/doc derive over the next
      // tick); if the URL names the boot room it's swallowed. Either way the room
      // is correct immediately, so we can canonicalise on the next tick.
      consoleNav.enterRoom(room, landing);
      // A one-shot creation intent (the reference field's "New block" new-tab, or
      // a "New page" link) seeds a fresh, node-less draft in the just-entered
      // Content room. Consumed AFTER the room settles (commitSwitch has already
      // closed any prior doc) so it isn't wiped; the ?new= query is then dropped.
      const create = new URLSearchParams(window.location.search).get("new");
      setTimeout(() => {
        if (disposed) return;
        if (create === "block") startNewBlock();
        else if (create === "page") startNewPage();
        // A node-less draft lives in the draft room — adopt the room the stores
        // now imply (thread-addressed) so the machine + canonical URL land on
        // /content/draft[/<thread>] instead of the listing's /content.
        if (create === "block" || create === "page") consoleNav.adoptRoom(deriveRoomFromStores());
        lastRoomId = roomId(consoleNav.room());
        lastNewPage = newPage();
        const desired = here();
        if (desired !== window.location.pathname + window.location.search) {
          history.replaceState(null, "", desired);
        }
        syncTitle();
        unsubRoom = consoleNav.subscribe(project);
        unsubThreads = runtime.subscribe(project);
        window.addEventListener("popstate", onPopState);
        void runtime.listLoaded().then(landThread);
      }, 0);
    });

    return () => {
      disposed = true;
      unsubRoom?.();
      unsubThreads?.();
      window.removeEventListener("popstate", onPopState);
    };
  }, [runtime, guard]);
}
