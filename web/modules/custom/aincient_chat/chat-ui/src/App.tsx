import { Fragment, useCallback, useEffect, useMemo, useRef, useState, useSyncExternalStore } from "react";
// The layout primitives, and only those, come straight from the vendor here and in
// `conversation.tsx`: they are compound-component namespaces used as MARKUP, both
// files are ours and never plugin-facing. `./aui` documents the exemption and
// `aui/seam.test.ts` enforces it; hooks come from the facade, like everywhere else.
import { AssistantRuntimeProvider, ThreadListPrimitive, ThreadListItemPrimitive } from "@assistant-ui/react";
import { useConsoleChat, useConsoleThread, useThreadListEntry, useThreadListEntryHandle, useThreadListState } from "./aui";
import { useNextStudio, useStudioPhase } from "./console-phase";
import { isMock, settings } from "./adapter";
import { wrapUp } from "./wrap-up";
import { useThreadsMissing } from "./thread-list-load";
import { flowVersion, setActiveStudio, subscribe as subscribeFlows, useActiveStudio } from "./flow";
import { FailedState } from "./kit/failed-state";
import { LoadingState } from "./kit/loading-state";
import { Button, IconButton } from "./kit/button";
import { Dialog, DialogClose, DialogTitle } from "./kit/dialog";
import { Menu, MenuItem } from "./kit/menu";
import { AccountPane } from "./account-pane";
import { agentsForStudio, serverDefaultStudio, type StudioKey } from "./studios";
import { studioDef, studioHasEditor } from "./studio-registry";
import { useLoadedStudioToolUIs, useStudioModule } from "./studio-loader";
import { visibleTiers, visibleDestinationCount, type ResolvedGroup } from "./nav-model";
import {
  activeRoom,
  roomActiveThread,
  roomBadge,
  roomIcon,
  roomOfThread,
  roomStudio,
  sameRoom,
  sectionRoom,
  COLLECTION_STUDIO,
  MEDIA_STUDIO,
  type Room,
  type ThreadRow,
} from "./rooms";
import { subscribeWorkingNodes, workingNodeVersion } from "./thread-working-node";
import { ThreadRowStateMarker } from "./thread-state-marker";
import { bindRuntime, consoleNav } from "./console-nav";
import { subscribeThreadTitles, threadActivity, threadTitle, threadTitleVersion } from "./thread-meta";
import { useAincientRuntime } from "./runtime";
import { bindQueue, countIn, removeQueue } from "./turn-queue";
import { subscribeBlockedLink } from "./preview-nav";
import { openSurface } from "./surface-nav";
import { parseUrl } from "./console-url";
import { useConsoleUrl } from "./url-sync";
import { FlowDropChoiceToolUI } from "./interrupt-widget";
import { NodeProgressToolUI } from "./progress-widget";
import { UsageFooterToolUI } from "./usage-footer";
import { WeatherCardToolUI } from "./weather-widget";
import { OnboardingToolUI } from "./onboarding";
import { StudioTourToolUI } from "./studio-tour";
import { DataTableToolUI } from "./kit/data-table";
import {
  Wordmark,
  SparkleIcon,
  SunIcon,
  MoonIcon,
  GlobeIcon,
  PlusIcon,
  MoreHorizontalIcon,
  ArchiveIcon,
  TrashIcon,
  PersonIcon,
  ChevronDownIcon,
  SlidersIcon,
  ExternalIcon,
} from "./kit/icons";
import { StudioUIContext, useRailInert, useStudioUI } from "./kit/studio-ui";
import { NewPageForm } from "./new-page-form";
import { subscribeNewPageRequest } from "./new-page-request";
import { dirtyWords, isPageDirty, setLeaveGuard } from "./page-dirty";
import { ThreadEndState } from "./thread-end-state";
import { getDocEnd, subscribeDocEnd } from "./doc-end-state";
import { isThreadSealed, sealVersion, subscribeSeals } from "./thread-seal";
import { useThreadRemoteId, useThreadSealed } from "./thread-seal-hooks";
import { consoleBase } from "./console-config";
import { SwitchGuardContext, useGuardedSwitch, useGuardedNewChat } from "./switch-guard";
import { useRoomTick } from "./room-tick";
import { CrumbMenu } from "./crumb-menu";
import { ChatThread } from "./conversation";

/**
 * Brand wordmark — one inline SVG (spectrum chip + "Atelier" lettering) drawn
 * with `currentColor`, so the SPA renders the brand with no display font and a
 * single asset themes itself from the element's CSS `color` (see .ain-wordmark
 * → --ain-mark-ring). Inline (not <img>) so currentColor resolves.
 */
/**
 * The brand wordmark. With `onGoHome` it becomes the HOME affordance — clicking
 * it enters the General studio (the ambient operator-chat home), the way the nav
 * re-tier (increment #3b) replaces General's old bar tab. Without it, a plain mark.
 */
function BrandLogo({ className, onGoHome }: { className?: string; onGoHome?: () => void }) {
  const mark = <Wordmark className={className ? `ain-wordmark ${className}` : "ain-wordmark"} />;
  if (!onGoHome) return mark;
  return (
    <button type="button" className="ain-btn ain-brand__home" onClick={onGoHome} aria-label="Home — operator chat" title="Home">
      {mark}
    </button>
  );
}

/** The active (main) thread's backend id, reactively — "" for a fresh/unsent
 *  thread. WIP rows compare against it to mark the one you're in. Alias of the
 *  shared binding in thread-seal-hooks.ts (one subscription shape, so the seal
 *  verdict and "which thread am I in?" can never disagree). */
const useActiveRemoteId = useThreadRemoteId;

/** True on phone-width viewports (the sidebar overlays; the section menu
 *  collapses to a dropdown). Reactive to viewport changes. */
function useIsNarrow(): boolean {
  return useSyncExternalStore(
    (cb) => {
      const m = window.matchMedia("(max-width: 768px)");
      m.addEventListener("change", cb);
      return () => m.removeEventListener("change", cb);
    },
    () => window.matchMedia("(max-width: 768px)").matches,
  );
}

/* ------------------------------------------------------------------- sidebar */
/**
 * Per-thread "⋯" dropdown: the row stays all title; Finish, Archive and
 * Delete collapse into the kit Menu (it portals out of the list, so the list's
 * overflow scroll never clips it).
 */
function ThreadItemMenu({ remoteId }: { remoteId: string }) {
  const runtime = useConsoleChat();
  const item = useThreadListEntryHandle();
  const guardedSwitch = useGuardedSwitch();
  const guardedNewChat = useGuardedNewChat();

  // The open conversation goes: ask when that loses unsaved work, and move on
  // to a fresh one first, so an unsaved page does not end up in it.
  const leaveThen = (guard: typeof guardedSwitch, go: () => void, move: () => void) => {
    if (runtime.activeThread().remoteId !== remoteId) return go();
    guard(() => {
      move();
      go();
    });
  };

  // What is still waiting to be sent would never be: that is asked about first.
  const [asking, setAsking] = useState<{ verb: string; go: () => void } | null>(null);
  const waiting = countIn(remoteId);
  const orAsk = (verb: string, go: () => void) => () => (countIn(remoteId) > 0 ? setAsking({ verb, go }) : go());

  // Finish wraps the thread up read-only (the manual parallel of publish's offer);
  // the seal auto-archives it out of the room in the same save (D8) — the local
  // flip drops the row at once. If it's the thread we're in, SEAL the machine to
  // land on a fresh thread in the same room. "Reopen" is retired: to continue,
  // start fresh.
  const finish = () => {
    if (!remoteId) return;
    // Finishing reads a saved page again, so its edits go too.
    leaveThen(
      guardedSwitch,
      () => {
        wrapUp(remoteId);
      },
      () => consoleNav.seal(),
    );
  };

  return (
    <>
      <Menu
        trigger={
          <IconButton className="ain-tli__more" label="Thread options">
            <MoreHorizontalIcon />
          </IconButton>
        }
      >
        <MenuItem icon={<SparkleIcon />} onSelect={orAsk("Finish", finish)}>Finish &amp; wrap up</MenuItem>
        <MenuItem icon={<ArchiveIcon />} onSelect={orAsk("Archive", () => leaveThen(guardedNewChat, () => item.archive(), () => consoleNav.newThread()))}>Archive</MenuItem>
        <MenuItem danger icon={<TrashIcon />} onSelect={orAsk("Delete", () => leaveThen(guardedNewChat, () => item.delete(), () => consoleNav.newThread()))}>Delete</MenuItem>
      </Menu>
      <Dialog
        open={asking !== null}
        onOpenChange={(open) => !open && setAsking(null)}
        title={waiting === 1 ? "A message was not sent yet" : "Some messages were not sent yet"}
        description={`${waiting === 1 ? "It is" : "They are"} removed when you ${asking?.verb.toLowerCase()} this conversation.${asking?.verb === "Delete" ? " Undo does not bring them back." : ""}`}
        actions={
          <>
            <DialogClose><Button>Cancel</Button></DialogClose>
            <Button
              variant="danger"
              onClick={() => {
                const go = asking?.go;
                setAsking(null);
                removeQueue(remoteId);
                go?.();
              }}
            >
              {asking?.verb}
            </Button>
          </>
        }
      />
    </>
  );
}

/** Compact sidebar time: "now", "5m", "3h", "2d", then "Jun 2". */
function relTime(epochSec: number | undefined): string {
  if (!epochSec) return "";
  const diff = Date.now() / 1000 - epochSec;
  if (diff < 60) return "now";
  if (diff < 3600) return `${Math.floor(diff / 60)}m`;
  if (diff < 86400) return `${Math.floor(diff / 3600)}h`;
  if (diff < 7 * 86400) return `${Math.floor(diff / 86400)}d`;
  return new Date(epochSec * 1000).toLocaleDateString([], { month: "short", day: "numeric" });
}

/**
 * The user's threads as room rows (regular + archived), rebuilt when the list,
 * pins, homing, or seals change. Feeds both the room tree (which Node rooms
 * exist) and room navigation (which live thread to land on).
 */
function useThreadRows(): ThreadRow[] {
  const runtime = useConsoleChat();
  const flowV = useSyncExternalStore(subscribeFlows, flowVersion);
  const wnV = useSyncExternalStore(subscribeWorkingNodes, workingNodeVersion);
  const sealV = useSyncExternalStore(subscribeSeals, sealVersion);
  // A stable key that changes when threads are added / removed / (un)archived.
  const idsKey = useThreadListState((s) => `${s.ids.join(",")}|${s.archivedIds.join(",")}`);
  return useMemo(() => {
    const s = runtime.threadList();
    const mk = (tid: string, archived: boolean): ThreadRow | null => {
      const remoteId = runtime.threadById(tid)?.remoteId;
      return remoteId ? { remoteId, archived, sealed: isThreadSealed(remoteId) } : null;
    };
    return [
      ...s.ids.map((tid) => mk(tid, false)),
      ...s.archivedIds.map((tid) => mk(tid, true)),
    ].filter((r): r is ThreadRow => r !== null);
    // idsKey/flowV/wnV/sealV are the reactive triggers; runtime is stable.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [runtime, idsKey, flowV, wnV, sealV]);
}

/**
 * The workspace's chat column. Hidden for an editor-only studio (no agent in the
 * catalog) — UNLESS the section already holds live conversations: history must
 * stay reachable even when a studio's agent is dropped (its workflow removed or
 * renamed, say — yesterday's threads keep their transcript). In that state the
 * COMPOSER goes read-only (`noAgent` mode)
 * — the pane itself never disappears over someone's messages. Lives as its own
 * component (inside the AssistantRuntimeProvider) because the thread rows are
 * runtime-bound.
 */
function ChatColumn({
  section,
  hasAgents,
  onToggleSidebar,
  docked = false,
}: {
  section: StudioKey;
  hasAgents: boolean;
  onToggleSidebar: () => void;
  /** An editor studio is open: on phones the chat docks and the conversation is a sheet. */
  docked?: boolean;
}) {
  useRoomTick();
  const rows = useThreadRows();
  // A persisted conversation is OPEN right now (e.g. a ?thr= deep link). With
  // the studio's agent dropped its threads re-bucket to the default section
  // (studioOfThread's fallback), so the section scan below can't see them —
  // but hiding the column over an open transcript is exactly the regression.
  const activeRemote = useActiveRemoteId();
  const hasThreads =
    !hasAgents &&
    rows.some((r) => !r.sealed && !r.archived && roomStudio(roomOfThread(r.remoteId)) === section);
  if (!hasAgents && !hasThreads && !activeRemote) return null;
  return (
    <div className="ain-workspace__chat" data-testid="chat-column">
      <ChatThread onToggleSidebar={onToggleSidebar} docked={docked} />
    </div>
  );
}

/**
 * One WIP row in the section sidebar (Phase B). Rendered for EVERY regular thread
 * (via the crash-safe {@link ThreadListPrimitive.Items}) and self-filters to the
 * current SECTION — a row shows only when its home room's studio is the one we're
 * in. Its badge names the Content work-in-progress kind ("New" draft / "#<nid>"
 * page); other sections carry none. A thread homed to a page also shows that
 * page's editorial marker (Draft / In review / Published, in the thread's
 * language — {@link ThreadRowStateMarker}). Only LIVE threads render — sealed/archived
 * history isn't listed (D8). Time order is applied via CSS `order` (most-recent
 * first) since the primitive iterates in store order.
 */
function WipRow() {
  const remoteId = useThreadListEntry((t) => t.remoteId);
  const archived = useThreadListEntry((t) => t.status === "archived");
  const guardedSwitch = useGuardedSwitch();
  const activeRemote = useActiveRemoteId();
  useRoomTick();
  const sealed = useThreadSealed(remoteId);
  // Not switchable / not history / not this section → no row. A thread without a
  // backend id is the active fresh composition (shown in the chat panel), not a
  // WIP row.
  if (!remoteId || sealed || archived) return null;
  const room = roomOfThread(remoteId);
  if (roomStudio(room) !== roomStudio(activeRoom())) return null;
  const active = remoteId === activeRemote;
  const badge = roomBadge(room);
  const activity = threadActivity(remoteId);
  const time = relTime(activity);
  // Not ThreadListItemPrimitive.Trigger: the primitive switches on click, which
  // would drop an unsaved page draft. A row can belong to a DIFFERENT room than
  // the one we're in (the WIP list spans the whole section), so entering it is a
  // full ENTER_ROOM (re-derives studio + doc) unless it's already the active room
  // — then a same-room thread switch suffices. The guard stages a discard-confirm
  // first if the open draft is unsaved.
  const enter = () =>
    guardedSwitch(() => {
      if (sameRoom(activeRoom(), room)) consoleNav.switchThread(remoteId);
      else consoleNav.enterRoom(room, remoteId);
    });
  return (
    <ThreadListItemPrimitive.Root
      className="ain-tli"
      data-active={active || undefined}
      // Time-order via flex order (most-recent first); the primitive renders rows
      // in store order. Epoch seconds fit a CSS integer; no activity → 0 (bottom).
      style={{ order: -(activity ?? 0) }}
    >
      <button type="button" className="ain-tli__trigger" onClick={enter}>
        {/* Title renders bare text (no element), so the ellipsis class needs our own span. */}
        <span className="ain-tli__title">
          <StudioTitle remoteId={remoteId} />
        </span>
        <span className="ain-tli__meta">
          {room.kind === "draft" && <span className="ain-tli__dot" aria-hidden />}
          {badge && (
            <span className="ain-tli__badge" data-kind={room.kind}>{badge}</span>
          )}
          {/* The page's editorial state in this thread's language (Phase 4). */}
          <ThreadRowStateMarker remoteId={remoteId} />
          {time && <span className="ain-tli__time">{badge ? `· ${time}` : time}</span>}
        </span>
      </button>
      <ThreadItemMenu remoteId={remoteId ?? ""} />
    </ThreadListItemPrimitive.Root>
  );
}

/**
 * The sidebar's date-group eyebrows — Today · This week · Earlier (study 02,
 * Plate 8). WipRows position themselves with `order: -activity`, so each
 * eyebrow is a sibling flex item whose order lands exactly at its bucket's
 * boundary: "Today" pins to the top, "This week" sorts after every today-row
 * (order > -startOfToday), "Earlier" after every this-week row. An eyebrow
 * renders only when its bucket actually holds a live row of this section,
 * so a fresh list never opens with headers over nothing.
 */
function ThreadGroups({ rows, section }: { rows: ThreadRow[]; section: StudioKey }) {
  const startToday = new Date().setHours(0, 0, 0, 0) / 1000;
  const startWeek = startToday - 6 * 86400;
  let today = false;
  let week = false;
  let earlier = false;
  for (const r of rows) {
    if (r.sealed || r.archived || roomStudio(roomOfThread(r.remoteId)) !== section) continue;
    const at = threadActivity(r.remoteId) ?? 0;
    if (at >= startToday) today = true;
    else if (at >= startWeek) week = true;
    else earlier = true;
  }
  // Solo "Today" says nothing (everything is today) — eyebrows earn their ink
  // only once the list spans more than one bucket.
  if (!week && !earlier) return null;
  return (
    <>
      {today && <div className="ain-tlgroup" style={{ order: -2147483647 }}>Today</div>}
      {week && <div className="ain-tlgroup" style={{ order: -Math.round(startToday) + 1 }}>This week</div>}
      {earlier && <div className="ain-tlgroup" style={{ order: -Math.round(startWeek) + 1 }}>Earlier</div>}
    </>
  );
}

/**
 * A WIP row's display title: the studio-given name when one has streamed in
 * this session (`thread_title` frame → thread-meta override), else the
 * runtime's list title (which is the studio name once persisted, or the
 * raw-first-message fallback for threads named before this feature).
 */
function StudioTitle({ remoteId }: { remoteId: string | undefined }) {
  useSyncExternalStore(subscribeThreadTitles, threadTitleVersion);
  const override = threadTitle(remoteId);
  return override ? <>{override}</> : <ThreadListItemPrimitive.Title fallback="New chat" />;
}

/**
 * The section sidebar (Phase B): the current section's live-thread ("WIP") list,
 * time-ordered. Sections themselves live in the header ({@link SectionMenu}) now;
 * the sidebar is scoped to whichever one you're in ({@link roomStudio}(activeRoom)).
 *
 * Each row is a live conversation in the section, badged by the Content work-in-
 * progress kind it composes ("New" draft / "#<nid>" page). Content also pins two
 * affordances on top: "+ New page" (the birth form) and "Browse pages" (the List
 * directory). Rows render through the crash-safe {@link ThreadListPrimitive.Items}
 * (each {@link WipRow} self-filters to the section); ordering is by last activity
 * via CSS `order`.
 */
function Sidebar({
  open,
  onNavigate,
  onEnterRoom,
}: {
  open: boolean;
  onNavigate: () => void;
  onEnterRoom: (room: Room, rows: ThreadRow[]) => void;
}) {
  useRoomTick();
  // The thread rows are runtime-bound, so they're computed HERE (inside the
  // AssistantRuntimeProvider) — not in App's body, which sits outside it. They
  // feed onEnterRoom's landing-thread pick AND the section's empty check.
  const rows = useThreadRows();
  const isLoading = useThreadListState((s) => s.isLoading);
  const missing = useThreadsMissing();
  const current = activeRoom();
  const section = roomStudio(current);
  const isContent = section === COLLECTION_STUDIO;
  // Empty = no LIVE thread homes to this section. Sealed/archived history isn't
  // listed (D8), so a section whose only threads are wrapped up reads as empty.
  const empty =
    !isLoading &&
    !rows.some(
      (r) => !r.sealed && !r.archived && roomStudio(roomOfThread(r.remoteId)) === section,
    );

  // The `+` birth form (studio-navigation.md §3.2). A new page is minted with a
  // title + type BEFORE the conversation, then we enter its Node room — reusing
  // navigateToRoom, which starts a fresh thread and loads the page. The thread
  // homes to the node on its first turn (adapter stamps working_node), so the
  // List stays clean: content threads are born on a node, never in limbo.
  const [creating, setCreating] = useState(false);
  // The content browser's own "New page" opens this same form (it can't render it
  // — it's a distant sibling), so the TYPE question is asked on every path that
  // starts a page, not just the `+` here. See new-page-request.ts.
  useEffect(() => subscribeNewPageRequest(() => setCreating(true)), []);
  const onCreated = (nid: string, langcode: string | null, title: string) => {
    setCreating(false);
    onEnterRoom({ kind: "node", doc: "page", nid: Number(nid), langcode, title }, rows);
    onNavigate();
  };
  const listRoom: Room = { kind: "list" };
  const listActive = sameRoom(current, listRoom);
  const BrowseIcon = roomIcon(listRoom);
  // The media family pins its browse room too — the Library shelf (0168).
  const isMedia = section === MEDIA_STUDIO;
  const shelfRoom: Room = { kind: "shelf" };
  const shelfActive = sameRoom(current, shelfRoom);
  const ShelfIcon = roomIcon(shelfRoom);
  return (
    <aside
      className={`ain-sidebar${open ? "" : " ain-sidebar--closed"}`}
      data-testid="section-sidebar"
      // Closed = collapsed to zero width or parked off-screen in every layout:
      // keep its links out of the tab order (audit N1).
      inert={!open}
      // Picking a thread should dismiss the overlay on mobile; rows render via a
      // provider (no per-row callback), so the close signal is read off the
      // bubbling click instead of threaded through.
      onClick={(e) => {
        if ((e.target as Element).closest(".ain-tli__trigger")) onNavigate();
      }}
    >
      {/* Content pins its two entry points on top of the WIP list: create, browse. */}
      {isContent && (
        <div className="ain-wipactions">
          <button
            type="button"
            className="ain-wipaction ain-wipaction--new"
            onClick={() => setCreating(true)}
          >
            <PlusIcon aria-hidden /> <span>New page</span>
          </button>
          <button
            type="button"
            className="ain-wipaction"
            data-active={listActive || undefined}
            aria-current={listActive ? "page" : undefined}
            onClick={() => {
              onEnterRoom(listRoom, rows);
              onNavigate();
            }}
          >
            {BrowseIcon && <BrowseIcon aria-hidden />} <span>Browse pages</span>
          </button>
        </div>
      )}
      {/* The media family pins its browse room: the Library shelf. No "+ New
          image" twin — generating is the shelf chat's verb (0168). */}
      {isMedia && (
        <div className="ain-wipactions">
          <button
            type="button"
            className="ain-wipaction"
            data-active={shelfActive || undefined}
            aria-current={shelfActive ? "page" : undefined}
            onClick={() => {
              onEnterRoom(shelfRoom, rows);
              onNavigate();
            }}
          >
            {ShelfIcon && <ShelfIcon aria-hidden />} <span>Browse the Library</span>
          </button>
        </div>
      )}
      <div className="ain-roomthreads">
        <div className="ain-roomthreads__head">{studioDef(section)?.name ?? "Chats"}</div>
        <ThreadListPrimitive.Root className="ain-threadlist">
          <div className="ain-threadlist__scroll">
            {/* Date-group eyebrows (study 02, Plate 8). Rows sort by CSS order
                (-activity), so each eyebrow is placed with an order just past
                its bucket's boundary — no interleaving logic needed — and only
                renders when its bucket has rows. */}
            <ThreadGroups rows={rows} section={section} />
            {/* Every regular thread renders a WipRow, which self-filters to the
                current section + drops sealed/archived history (D8). */}
            <ThreadListPrimitive.Items components={{ ThreadListItem: WipRow }} />
            {missing && <FailedState {...missing}>Your conversations could not be loaded.</FailedState>}
            {empty && (
              <p className="ain-threadlist__empty">
                {isContent
                  ? "No pages in progress — start one with “New page”."
                  : "No conversations here yet — start one with “New”."}
              </p>
            )}
          </div>
        </ThreadListPrimitive.Root>
      </div>
      {creating && <NewPageForm onClose={() => setCreating(false)} onCreated={onCreated} />}
    </aside>
  );
}

/**
 * The section menu (Phase B) — the studios, relocated from the sidebar into the
 * header. Each enabled+accessible studio is a section tab; the active one is the
 * studio of the room we're in ({@link roomStudio}(activeRoom)). Picking a section
 * enters its canonical room ({@link sectionRoom} — Content's is the List directory,
 * every other its singleton studio room). Picking a section always lands on that
 * canonical room, so clicking Pages while editing a node returns to the listing;
 * only re-picking the section you're already ON (its canonical room) is a no-op.
 *
 * On phone-width screens the tab row collapses to a "Section ▾" dropdown (the
 * shared CrumbMenu listbox), so the header never overflows.
 */
/** One Site-Information-style dropdown that folds several studios behind a crumb. */
function SectionGroup({
  group,
  active,
  onGo,
}: {
  group: ResolvedGroup;
  active: StudioKey | undefined;
  onGo: (studio: StudioKey) => void;
}) {
  const containsActive = group.children.some((c) => c.key === active);
  return (
    <CrumbMenu
      ariaLabel={group.name}
      className={`ain-crumb--group${containsActive ? " is-active" : ""}`}
      // A group trigger is a nav LINK like its siblings — same type, a bare ▾
      // (study 02, Plate 13). The wrench is retired, and menu rows drop their
      // icon column: two-to-five text rows don't need wayfinding pictures.
      trigger={<span className="ain-crumb__value">{group.name}</span>}
      options={group.children.map(({ key, def }) => ({
        key,
        label: def.name,
        selected: key === active,
      }))}
      onChoose={onGo}
    />
  );
}

/**
 * The top-level nav — the tiered IA (Library increment #3b), replacing the old
 * flat studio row. Reads {@link visibleTiers} (the nav model, role-gated per
 * studio) and renders Tier 1 studios as peer buttons and Tier 2 groups as
 * dropdowns, with a divider between tiers. General is NOT here — it's the home
 * surface reached via the brand wordmark ({@link BrandLogo}).
 *
 * On narrow viewports the whole thing collapses to one crumb listing every
 * reachable studio flat (the tier grouping is a desktop nicety).
 */
function SectionMenu({
  onEnterRoom,
}: {
  onEnterRoom: (room: Room, rows: ThreadRow[]) => void;
}) {
  useRoomTick();
  const rows = useThreadRows();
  const narrow = useIsNarrow();
  const tiers = visibleTiers();
  const active = roomStudio(activeRoom());
  const go = (studio: StudioKey) => {
    // Land on the section's canonical room (Content → the List directory), not
    // just "the current studio". Guarding on studio-equality made re-picking
    // Pages a no-op while EDITING a node (the node room drives Content too), so
    // the tab couldn't take you back to the listing. Guard on the room instead:
    // only a true no-op (already ON the canonical room) is skipped.
    const target = sectionRoom(studio);
    if (sameRoom(target, activeRoom())) return;
    onEnterRoom(target, rows);
  };
  if (visibleDestinationCount(tiers) <= 1) return null;
  if (narrow) {
    // Flatten every reachable destination (tier-1 studios + group children) into
    // a single crumb — the tiering is a desktop affordance.
    const flat = tiers.flatMap((tier) =>
      tier.items.flatMap((item) =>
        item.kind === "studio" ? [item] : item.children.map((c) => ({ kind: "studio" as const, key: c.key, def: c.def })),
      ),
    );
    const activeDef = studioDef(active);
    return (
      <CrumbMenu
        ariaLabel="Section"
        className="ain-crumb--studio ain-sections__crumb"
        trigger={
          <>
            {activeDef?.Icon && <activeDef.Icon className="ain-crumb__icon" aria-hidden />}
            <span className="ain-crumb__value">{activeDef?.shortName ?? activeDef?.name ?? "Section"}</span>
          </>
        }
        options={flat.map(({ key, def }) => ({
          key,
          label: def.name,
          Icon: def.Icon,
          selected: key === active,
        }))}
        onChoose={go}
      />
    );
  }
  return (
    <nav className="ain-sections" aria-label="Sections">
      {tiers.map((tier, i) => (
        <Fragment key={tier.id}>
          {i > 0 && <span className="ain-sections__divider" aria-hidden />}
          <div className="ain-sections__tier" data-tier={tier.id}>
            {tier.items.map((item) => {
              if (item.kind === "group") {
                return <SectionGroup key={item.id} group={item} active={active} onGo={go} />;
              }
              const on = item.key === active;
              // Nav = quiet text links with an active underline (study 02,
              // Plate 13) — never pill buttons, no per-item icons.
              return (
                <button
                  key={item.key}
                  type="button"
                  className="ain-section"
                  data-active={on || undefined}
                  aria-current={on ? "page" : undefined}
                  title={item.def.name}
                  onClick={() => go(item.key)}
                >
                  <span className="ain-section__label">{item.def.name}</span>
                </button>
              );
            })}
          </div>
        </Fragment>
      ))}
    </nav>
  );
}

/* ----------------------------------------------------------------- user menu */
/**
 * Account flyout: an avatar chip — the user's initial, falling back to a
 * person glyph — replaces the bare username and Log out link in the top bar.
 * Items come from Drupal's "User account menu" (My account, Log out, plus
 * whatever a site builder adds). A kit `Menu` (Radix): arrows, Home/End and
 * typeahead move, Escape or an outside click closes, focus returns to the
 * trigger. Link entries are `MenuItem asChild` anchors.
 */
function UserMenu() {
  // Re-read on demand: the account pane mutates window.aincientChat.viewer after
  // a save, then bumps this so the flyout re-renders with the fresh card.
  const [, bumpViewer] = useState(0);
  const { viewer, accountMenu = [] } = settings();
  // Names are EARNED (study 02, Plate 14): show one only when the owner
  // entered it; otherwise the email is the single primary line — the machine
  // username never appears in chrome.
  const name = viewer?.name || "";
  const email = viewer?.email || "";
  const initial = viewer?.initial ?? (name || email).trim().charAt(0).toUpperCase();
  const [accountOpen, setAccountOpen] = useState(false);
  const btnRef = useRef<HTMLButtonElement>(null);

  if (!viewer && accountMenu.length === 0) return null;

  return (
    <div className="ain-usermenu">
      <Menu
        label="Account"
        align="end"
        sideOffset={6}
        className="ain-usermenu__menu"
        trigger={
          <button
            ref={btnRef}
            type="button"
            className="ain-btn ain-usermenu__trigger"
            aria-label={name || email ? `Account: ${name || email}` : "Account"}
          >
            {viewer?.avatarUrl ? (
              <img className="ain-usermenu__avatar ain-usermenu__avatar--img" src={viewer.avatarUrl} alt="" aria-hidden />
            ) : initial ? (
              <span className="ain-usermenu__avatar" aria-hidden>{initial}</span>
            ) : (
              <span className="ain-usermenu__avatar" aria-hidden><PersonIcon /></span>
            )}
            <ChevronDownIcon className="ain-usermenu__caret" aria-hidden />
          </button>
        }
      >
        {viewer && (
          <div className="ain-usermenu__card" role="presentation">
            {/* Plate 14: the earned name leads (email dim beneath) — or the
                email stands alone. No ACTIVE pill (a chip that can only ever
                say one thing is noise), no tenure arithmetic. */}
            <div className="ain-usermenu__cardhead">
              {viewer.avatarUrl ? (
                <img className="ain-usermenu__cardavatar ain-usermenu__cardavatar--img" src={viewer.avatarUrl} alt="" />
              ) : initial ? (
                <span className="ain-usermenu__cardavatar" aria-hidden>{initial}</span>
              ) : null}
              <div className="ain-usermenu__ident">
                {name ? (
                  <>
                    <strong className="ain-usermenu__name">{name}</strong>
                    {email && <div className="ain-usermenu__email">{email}</div>}
                  </>
                ) : (
                  email && <strong className="ain-usermenu__name">{email}</strong>
                )}
              </div>
            </div>
            {((viewer.roles?.length ?? 0) > 0 || viewer.since) && (
              <div className="ain-usermenu__roles">
                {(viewer.roles ?? []).map((r) => (
                  <span key={r} className="ain-usermenu__role">{r}</span>
                ))}
                {viewer.since && <span className="ain-usermenu__since">since {viewer.since}</span>}
              </div>
            )}
          </div>
        )}
        {viewer && <MenuItem onSelect={() => setAccountOpen(true)}>Manage account</MenuItem>}
        {/* System (/admin — the curated Atelier landing, the basement). Named
            "System" so it never collides with the studios that live INSIDE the
            console (Content/Globals/…). A plain same-tab anchor is the
            declarative workspace form (surface-nav: within-workspace = same
            tab). Server-gated on canAdmin (the admin-overview permission), so a
            non-admin never sees a door they can't open. */}
        {settings().canAdmin && (
          <MenuItem asChild>
            <a href="/admin">System</a>
          </MenuItem>
        )}
        {/* Re-entry into the onboarding wizard — the v1 settings surface (Law 14).
            Server-gated on canReenter (admin on a configured site), so a non-admin
            never sees a door they can't open. */}
        {settings().onboarding?.canReenter && (
          <MenuItem onSelect={() => openSurface(`${consoleBase()}?onboarding=1`, "workspace")}>
            Set up AI providers
          </MenuItem>
        )}
        {accountMenu.map((item) => (
          <MenuItem key={item.url} asChild>
            <a href={item.url}>{item.title}</a>
          </MenuItem>
        ))}
      </Menu>
      {accountOpen && (
        <AccountPane
          onClose={() => setAccountOpen(false)}
          onViewerChange={() => bumpViewer((v) => v + 1)}
          returnFocus={btnRef}
        />
      )}
    </div>
  );
}

/**
 * The studio split-pane (editor rail + live preview), driven by the active
 * studio's registry entry. Lives in its own component rendered INSIDE the
 * AssistantRuntimeProvider so useActiveStudio's runtime-bound hooks resolve.
 * Only studios with editor components reach here (App gates on studioHasEditor).
 */
function StudioPane({ studioKey, onClose }: { studioKey: StudioKey; onClose: () => void }) {
  // The studio's lazy half (studio-loader.ts): the chunk is usually already
  // here — the URL's studio loads before first render, the rest at idle — so
  // the skeleton shows only on a cold switch, for the one round trip.
  const { status, module, retry } = useStudioModule(studioKey);
  if (status === "failed") return <StudioLoadFailed name={studioDef(studioKey)?.name ?? studioKey} retry={retry} />;
  if (!module) return <StudioLoading />;
  const { Studio, Preview } = module;
  // A studio with both a Preview and an editor renders Preview first (centre
  // canvas), then the editor rail (right). A studio without a Preview renders
  // its Studio as the centre canvas itself. Both are flat siblings of the chat
  // inside .ain-workspace so each collapses on its own as the viewport narrows
  // — no wrapping element to fight the responsive cascade.
  return (
    <>
      {Preview && <Preview />}
      <Studio onClose={onClose} />
    </>
  );
}

/**
 * The rail while a studio's chunk is in flight: the rail's own geometry with
 * placeholder bars (Law 09 — a skeleton keeps the layout where it will be),
 * so the workspace does not jump when the real rail lands.
 */
function StudioLoading() {
  const railInert = useRailInert();
  return (
    <aside className="ain-studio__rail ain-studio-loading" inert={railInert}>
      <div className="ain-panelbar">
        <span className="ain-skeleton ain-skeleton--btn" />
      </div>
      <LoadingState variant="fields" label="Loading room" />
    </aside>
  );
}

/**
 * The rail when its chunk could not be fetched (offline, or a deploy mid-session
 * replaced the files). The chat column still works; this offers the retry.
 */
function StudioLoadFailed({ name, retry }: { name: string; retry: () => void }) {
  const railInert = useRailInert();
  return (
    <aside className="ain-studio__rail ain-studio-loading ain-studio-loading--failed" role="alert" inert={railInert}>
      <div className="ain-panelbar">
        <span className="ain-panelbar__title">{name}</span>
      </div>
      <div className="ain-studio-loading__body">
        <p className="ain-studio-loading__text">
          The {name} studio could not be loaded. Check the connection, or reload if a new version was
          just installed.
        </p>
        <button type="button" className="ain-btn" onClick={retry}>
          Try again
        </button>
      </div>
    </aside>
  );
}

/**
 * Registers every chat widget the LOADED studio modules bring
 * (StudioUiModule.ToolUIs — e.g. the Library studio's `media_result` card).
 * Mounted regardless of which studio is active or on, so cards in stored
 * threads keep rendering; re-renders as each studio's chunk lands (the loader
 * preloads them all at idle after boot).
 */
function StudioToolUIs() {
  return (
    <>
      {useLoadedStudioToolUIs().map(({ key, ToolUI }) => (
        <ToolUI key={key} />
      ))}
    </>
  );
}

/**
 * "Links are disabled in the preview" modal. The live-preview iframes are
 * interactive, but following a link would navigate the frame off the preview
 * and drop the brand overlay / unsaved page draft — so preview-nav.ts cancels
 * anchor clicks and fires here. We explain that, and offer to open the link in
 * a new tab so the user can still get where they were headed. Esc / overlay
 * click / "Got it" dismiss (the kit Dialog).
 */
function PreviewLinkBlockedModal() {
  const [href, setHref] = useState<string | null>(null);
  useEffect(() => subscribeBlockedLink(setHref), []);
  // Show a readable destination; keep the full href for the new-tab action.
  let label = href ?? "";
  try {
    if (href) {
      const u = new URL(href);
      label = u.host + u.pathname + u.search;
    }
  } catch {
    /* unparsable → show it raw */
  }
  return (
    <Dialog
      open={href !== null}
      onOpenChange={(open) => !open && setHref(null)}
      title="Links are disabled in the live preview"
      description={
        <>
          This is a working preview — following <span className="ain-confirm__code">{label}</span> would
          navigate away and lose your current changes.
        </>
      }
      actions={
        <>
          <DialogClose><Button>Got it</Button></DialogClose>
          <Button
            variant="primary"
            onClick={() => {
              if (href) openSurface(href, "output");
              setHref(null);
            }}
          >
            Open in new tab
            <ExternalIcon />
          </Button>
        </>
      }
    />
  );
}

/* ----------------------------------------------------------------- top menu */
function TopBar({
  theme,
  onToggleTheme,
  studioActive,
  onEnterRoom,
}: {
  theme: string;
  onToggleTheme: () => void;
  studioActive: boolean;
  onEnterRoom: (room: Room, rows: ThreadRow[]) => void;
}) {
  const { allowThemeSwitch = true } = settings();
  const { editOpen, toggleEdit } = useStudioUI();
  // The wordmark is the HOME affordance: it enters General (the operator-chat
  // home), which the tiered nav (increment #3b) dropped from the bar. Reuses the
  // dirty-guarded room navigation, so an unsaved draft still prompts first.
  const rows = useThreadRows();
  const goHome = () => onEnterRoom(sectionRoom("general"), rows);
  return (
    <header className="ain-topbar">
      <div className="ain-topbar__left">
        <BrandLogo className="ain-brand" onGoHome={goHome} />
        {isMock() && <span className="ain-tag">mock backend</span>}
        {/* Phase B: the SECTIONS (studios) live here now, not in the sidebar —
            the sidebar became the section's WIP list. The agent picker sits on
            the chat panel's own head (RoomAgentPicker), beside its burger + New. */}
        <SectionMenu onEnterRoom={onEnterRoom} />
      </div>
      <div className="ain-topbar__right">
        {/* Reveal the editor rail when it's a summoned sheet (tablet/phone).
            Hidden on desktop, where the rail is always in view — CSS gates it. */}
        {studioActive && (
          <Button
            className="ain-topbar__edittoggle"
            onClick={toggleEdit}
            aria-pressed={editOpen}
            aria-label="Edit values"
            title="Edit values"
          >
            <SlidersIcon /> <span className="ain-topbtn__label">Edit</span>
          </Button>
        )}
        {/* Studio actions (Discard / Publish / leave) portal into this slot from
            the active studio so they stay reachable when the rail is collapsed. */}
        <span className="ain-studio-actions" id="ain-studio-actions" />
        {allowThemeSwitch && (
          <IconButton onClick={onToggleTheme} label="Toggle theme">
            {theme === "dark" ? <SunIcon /> : <MoonIcon />}
          </IconButton>
        )}
        {/* View the live site — the console's output. New tab, always (the
            surface-nav rule: protect the open draft + thread behind it). */}
        <IconButton onClick={() => openSurface("/", "output")} label="View site">
          <GlobeIcon />
        </IconButton>
        <UserMenu />
      </div>
    </header>
  );
}

/* ---------------------------------------------------------------------- app */
/**
 * Binds the console machine and the URL to the chat runtime, and renders nothing.
 *
 * Both used to run in `App()` off the runtime object it had just constructed.
 * They now take {@link ConsoleChat} — our handle, read from the client in context
 * — and App's own body sits OUTSIDE the provider, so the work moved to a child.
 */
function RuntimeBindings({ guard }: { guard: (leave: () => void) => void }) {
  const chat = useConsoleChat();
  // (console-nav.ts) Runs before any user-driven ENTER_ROOM / SWITCH_THREAD.
  useEffect(() => bindRuntime(chat), [chat]);
  const thread = useConsoleThread();
  useEffect(() => bindQueue({ chat, thread }), [chat, thread]);
  // URL ⇄ console machine (Phase 2, D3): the room owns the path
  // (/atelier/<studio>[/…/<nid>]) and the active thread rides as ?thr=. This one
  // hook projects the machine's room/thread into the address bar and resolves
  // deep links / back-forward back into the machine (console-url is the codec).
  useConsoleUrl(chat, guard);
  return null;
}

export function App() {
  // Seed the active studio from the URL synchronously, on the very first render,
  // BEFORE `useActiveStudio()` (and thus `paneStudio`) is read below. A deep link
  // into an editor studio (Content, Library) otherwise paints once in the default
  // chat-only studio and only flips to `--studio` when `useConsoleUrl` resolves
  // the URL in a post-mount effect — and on that flip the sidebar's `transform`
  // animates from on-screen to `translateX(-100%)`, flashing the listing across
  // the screen before it slides away. Seeding here makes the shell paint in the
  // right studio with the sidebar already off-screen (no transition on mount).
  // Idempotent: `setActiveStudio` no-ops once set, and the lazy initializer runs
  // exactly once per mount.
  useState(() => {
    setActiveStudio(roomStudio(parseUrl().room));
    return null;
  });
  const runtime = useAincientRuntime();
  // The console-machine binding and the URL sync used to live here, reading the
  // runtime object App had just built. They now need the chat CLIENT, which only
  // exists inside the provider below — see {@link RuntimeBindings}.
  // The sidebar (chat/thread listing) starts closed on every fresh load, on
  // all viewports — the conversation gets the room and the listing is one
  // toggle away. On phones it already overlays the conversation (see the
  // responsive section in styles.css); on desktop we now keep it collapsed too.
  const [sidebarOpen, setSidebarOpen] = useState(false);
  const closeOnMobile = () => {
    if (window.matchMedia("(max-width: 768px)").matches) setSidebarOpen(false);
  };

  // The dirty-guard: a thread switch that would strand an unsaved page draft
  // stages a discard-confirm first (studio-navigation.md). `pendingSwitch` holds
  // the switch to run once the user confirms; `guardedSwitch` is handed to every
  // switch initiator (the room tree here, plus the thread list + New/agent-picker
  // buttons, via SwitchGuardContext).
  const [pendingSwitch, setPendingSwitch] = useState<(() => void) | null>(null);
  const guardedSwitch = useCallback((doSwitch: () => void) => {
    if (isPageDirty()) setPendingSwitch(() => doSwitch);
    else doSwitch();
  }, []);
  useEffect(() => setLeaveGuard(guardedSwitch), [guardedSwitch]);
  const confirmSwitch = () => {
    const doSwitch = pendingSwitch;
    setPendingSwitch(null);
    // Run the staged switch as-is. Don't force dirty=false here: if the switch
    // turns out to be a no-op (e.g. New chat while already on a fresh thread) the
    // draft is still open and still dirty, and the studio's effect only re-syncs
    // the flag when `dirty` CHANGES — so an optimistic clear would desync it and
    // silently disarm the next switch. A real switch clears the doc (load resets
    // the baseline, or the studio unmounts), which resets the flag on its own.
    doSwitch?.();
  };

  // Enter a room from the tree (or the New-page form): the console statechart is
  // the navigation authority now. `enterRoom` sets `context.room`, commits the
  // runtime thread switch synchronously (landing on the room's most-recent live
  // thread, or a fresh one), then DERIVES the studio + open document from the
  // room one tick later — the machine owns the emitNextTick console-crash rule
  // (see console-nav.ts). `rows` comes from the Sidebar (it owns the runtime-
  // bound thread list, which App's body sits outside of). The dirty-guard stages
  // a discard-confirm first when a switch would strand an unsaved draft.
  const navigateToRoom = useCallback(
    (room: Room, rows: ThreadRow[]) => {
      if (sameRoom(activeRoom(), room)) return;
      guardedSwitch(() => {
        const landing = roomActiveThread(room, rows);
        consoleNav.enterRoom(room, landing ?? null);
      });
    },
    [guardedSwitch],
  );

  // The console is always in exactly one studio. A studio with editor components
  // (Design System, Globals, Content) renders a split-pane beside the chat;
  // General has none, so it's full-width chat. `paneStudio` is the active studio
  // iff it has an editor. An EDITOR-ONLY studio (Settings: no chat agent) has
  // no agents in the catalog — `hasAgents` gates the chat column off so the
  // workspace is just preview + editor rail (the composer is gated by construction).
  // Subscribe to the statechart so the shell's `data-room` test anchor tracks
  // room changes WITHIN a studio (content list → node → draft), not just studio
  // switches — `useActiveStudio` alone would leave it stale.
  useRoomTick();
  const phase = useStudioPhase();
  const goingTo = useNextStudio();
  const activeStudio = useActiveStudio();
  const paneStudio = studioHasEditor(activeStudio) ? activeStudio : null;
  const hasAgents = agentsForStudio(activeStudio).length > 0;
  // A deep link to a document the user can't open (403) or that's gone (404)
  // raises a dead-end; the shell overlays the workspace with the shared
  // end-state pane so there's always a clear next action.
  const docEnd = useSyncExternalStore(subscribeDocEnd, getDocEnd);
  // Entering an editor studio collapses the sidebar so the split-pane gets the
  // room (it overlays like the mobile drawer). We no longer auto-restore it on
  // leave — the listing defaults to closed everywhere, so a studio exit keeps
  // whatever state the user last chose. Runs only when the editor presence
  // flips, so manual sidebar toggles within a studio still hold.
  useEffect(() => {
    if (paneStudio) setSidebarOpen(false);
  }, [paneStudio]);

  // Transient studio layout state: the editor rail and the conversation become
  // summoned sheets on narrow screens (see studio-ui.tsx). Mutually exclusive —
  // opening one closes the other. Reset whenever the editor studio changes so a
  // sheet never lingers across a switch.
  const [editOpen, setEditOpen] = useState(false);
  const [convoOpen, setConvoOpen] = useState(false);
  // The wide layout (room:E-01): a studio view asks for chat + itself at full
  // width (useWideLayout); the preview then opens on demand.
  const [wide, setWide] = useState(false);
  const [previewOpen, setPreviewOpen] = useState(false);
  useEffect(() => {
    setEditOpen(false);
    setConvoOpen(false);
    setPreviewOpen(false);
  }, [paneStudio]);
  const studioUI = useMemo(
    () => ({
      editOpen,
      convoOpen,
      toggleEdit: () => { setEditOpen((v) => !v); setConvoOpen(false); },
      toggleConvo: () => { setConvoOpen((v) => !v); setEditOpen(false); },
      closeSheets: () => { setEditOpen(false); setConvoOpen(false); },
      wide,
      setWide,
      previewOpen,
      setPreviewOpen,
    }),
    [editOpen, convoOpen, wide, previewOpen],
  );
  // The studio editor's close (X) drops back to chat: enter the default studio
  // room. The machine switches to a fresh conversation there, derives the studio,
  // and (via commitSwitch) closes any open doc + releases its lock — all on the
  // safe batched path (commitThreadSwitch defers the settle a tick, §1).
  const leaveStudio = useCallback(() => {
    consoleNav.enterRoom(sectionRoom(serverDefaultStudio()));
  }, []);

  // Theme: default comes from Drupal config (aincient_assistant_ui); the user's
  // runtime choice is remembered in localStorage.
  const { theme: defaultTheme = "light" } = settings();
  const [theme, setTheme] = useState<string>(
    () => localStorage.getItem("aincient-theme") || defaultTheme,
  );
  useEffect(() => {
    document.getElementById("aincient-chat-root")?.setAttribute("data-ain-theme", theme);
  }, [theme]);
  const toggleTheme = () => {
    const next = theme === "dark" ? "light" : "dark";
    localStorage.setItem("aincient-theme", next);
    setTheme(next);
  };

  return (
    <AssistantRuntimeProvider runtime={runtime}>
      {/* Binds the console statechart + the address bar to the conversation.
          First child on purpose: React runs a child's effects before its
          siblings' below it, so console-nav holds the chat handle before any
          room can be entered. */}
      <RuntimeBindings guard={guardedSwitch} />
      {/* Registers the human-in-the-loop choice widget (FlowDrop ChoiceNode). */}
      <FlowDropChoiceToolUI />
      {/* Registers the live node-execution trail (the `aincient_progress` part). */}
      <NodeProgressToolUI />
      {/* Registers the per-turn token-usage + cost footer (the `aincient_usage` part). */}
      <UsageFooterToolUI />
      {/* Registers the weather card (the `weather_card` generative-UI tool). */}
      <WeatherCardToolUI />
      {/* Registers the generic `data_table` widget (e.g. list_pages → open in studio). */}
      <DataTableToolUI />
      {/* Every loaded studio's chat widgets (see StudioToolUIs). */}
      <StudioToolUIs />
      {/* Registers the first-run AI-connect panel (the `onboarding` generative-UI tool). */}
      <OnboardingToolUI />

      {/* The onboarding studio-tour map (the `studio_tour` generative-UI tool). */}
      <StudioTourToolUI />
      <SwitchGuardContext.Provider value={guardedSwitch}>
      <StudioUIContext.Provider value={studioUI}>
      <div
        className={`ain-shell${sidebarOpen ? "" : " ain-shell--collapsed"}${paneStudio ? " ain-shell--studio" : ""}`}
        data-studio-edit={paneStudio && editOpen ? "open" : undefined}
        data-studio-convo={paneStudio && convoOpen ? "open" : undefined}
        data-studio-layout={paneStudio && wide ? "wide" : undefined}
        data-studio-preview={paneStudio && wide && previewOpen ? "open" : undefined}
        // Test anchors (tests/e2e). The shell is the single place that knows
        // BOTH which studio is active and which room it resolved to, so the e2e
        // suite reads routing off these two attributes rather than re-deriving
        // it from visible copy. Cheap, and they cannot drift from the truth the
        // shell already renders with.
        data-testid="console-shell"
        data-studio={activeStudio}
        data-room={activeRoom().kind}
        // Where the console is on its way (console-phase.ts, 0647): CSS hides
        // and fades by these two; no navigation ever waits for them.
        data-phase={phase}
        data-next-studio={goingTo}
      >
        {/* Remount the sidebar when the layout MODE flips (chat-only ⇄ editor
            studio) so it reappears in its new closed representation WITHOUT a CSS
            transition. A persisted element would animate `transform` from the
            non-studio value (in-flow, width-collapsed → effectively 0) to the
            studio drawer's translateX(-100%), sliding the closed listing across
            the screen on the first general→pages switch. A fresh mount has no
            prior style to transition from. Toggles WITHIN a mode keep the same
            key, so the open/close drawer slide is preserved. */}
        <Sidebar
          key={paneStudio ? "studio" : "chat"}
          open={sidebarOpen}
          onNavigate={closeOnMobile}
          onEnterRoom={navigateToRoom}
        />
        {/* Mobile-only backdrop behind the overlaying sidebar (display: none
            on wider screens); a tap outside the drawer dismisses it. */}
        {sidebarOpen && <div className="ain-shell__scrim" onClick={() => setSidebarOpen(false)} aria-hidden />}
        <div className="ain-main">
          <TopBar
            theme={theme}
            onToggleTheme={toggleTheme}
            studioActive={!!paneStudio}
            onEnterRoom={navigateToRoom}
          />
          {/* What the studio says while its rail is a closed sheet (StudioMessages). */}
          <div id="ain-studio-messages" className="ain-studio-messages" />
          {/* Workspace order is chat · preview · edit: the preview is the centre
              canvas, flanked by the two ways to drive it. StudioPane renders the
              preview then the editor rail as flat siblings of the chat so the
              three collapse independently as the viewport narrows. */}
          <div className={`ain-workspace${paneStudio ? " ain-workspace--split" : ""}`}>
            {/* The chat column — hidden for an editor-only studio (no agent)
                with no history, so the workspace collapses to preview + editor
                rail; a section that HOLDS conversations keeps its column (the
                composer alone goes read-only — see ChatColumn). */}
            <ChatColumn
              section={activeStudio}
              hasAgents={hasAgents}
              onToggleSidebar={() => setSidebarOpen((v) => !v)}
              docked={!!paneStudio}
            />
            {paneStudio && <StudioPane studioKey={paneStudio} onClose={leaveStudio} />}
            {/* Scrim behind a summoned sheet (editor rail / conversation) on
                narrow screens; a tap dismisses. Inert on desktop (display:none). */}
            {paneStudio && (
              <div className="ain-studio__scrim" onClick={studioUI.closeSheets} aria-hidden />
            )}
          </div>
        </div>
        {/* Shell-level overlay: explains links are disabled in the live-preview
            iframes. Inside .ain-shell so it inherits the console font/theme. */}
        <PreviewLinkBlockedModal />
        {/* Shell-level dead-end: a deep-linked document the user can't open
            (denied) or that's gone: the end-state card IS the dialog (asChild),
            answered only by its actions, which clear the dead-end and route the
            user somewhere useful. */}
        <Dialog open={docEnd != null} onOpenChange={() => {}} dismissible={false} asChild>
          {docEnd && (
            <ThreadEndState
              variant={docEnd.kind}
              reason={docEnd.reason}
              className="ain-endstate--overlay"
              TitleAs={DialogTitle}
              actions={[
                ...(docEnd.kind === "failed" ? [{ label: "Try again", primary: true, onClick: () => consoleNav.loadAgain() }] : []),
                {
                  label: "Start a new thread",
                  primary: docEnd.kind !== "failed",
                  // Enter the default section's canonical room (sectionRoom, so a
                  // collection default lands on its browse room, never a ghost
                  // studio room) — the machine switches to a fresh thread and
                  // commitThreadSwitch clears the dead-end for us.
                  onClick: () => consoleNav.enterRoom(sectionRoom(serverDefaultStudio())),
                },
                {
                  label: "Browse pages",
                  onClick: () => consoleNav.enterRoom({ kind: "list" }),
                },
              ]}
            />
          )}
        </Dialog>
        {/* Shell-level dirty-guard: a thread switch that would drop the open
            page/block draft's unsaved edits confirms first. Cancel keeps the
            draft, Discard runs the staged switch (whose clear-on-switch then
            drops the draft). */}
        <Dialog
          open={pendingSwitch != null}
          onOpenChange={(open) => !open && setPendingSwitch(null)}
          title="Unsaved changes"
          description={dirtyWords()}
          actions={
            <>
              <DialogClose><Button>Cancel</Button></DialogClose>
              <Button variant="primary" onClick={confirmSwitch}>
                Discard &amp; leave
              </Button>
            </>
          }
        />
      </div>
      </StudioUIContext.Provider>
      </SwitchGuardContext.Provider>
    </AssistantRuntimeProvider>
  );
}
