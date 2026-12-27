import { useState } from "react";
import { selectAgent, useActiveThreadWorkflow, useSelectedWorkflowId, type WorkflowRef } from "./flow";
import { Button } from "./kit/button";
import { Dialog, DialogClose } from "./kit/dialog";
import { activeRoom, roomAgents, roomStudio } from "./rooms";
import { consoleNav } from "./console-nav";
import { useGuardedNewChat } from "./switch-guard";
import { useRoomTick } from "./room-tick";
import { CrumbMenu } from "./crumb-menu";

/**
 * Run a flow-store emit (studio / agent change) on the NEXT tick, after the
 * current click's thread switch has committed.
 *
 * Leaving or switching a studio fires a thread switch AND a studio/agent store
 * emit from the same click. The thread switch must run the way the "New" button
 * (ThreadListPrimitive.New) does — synchronously inside the click handler — so
 * React batches it and unmounts the old thread's message-bound tool widgets
 * (the weather card, the brand/page preview appliers) cleanly as the thread
 * empties. If the studio/agent emit lands in that SAME batch, assistant-ui
 * re-renders one of those widgets against the not-yet-populated new thread
 * before it unmounts — it reads a message index that no longer exists and
 * throws during render ("tapClientLookup: Index N out of bounds (length: 0)"),
 * white-screening the whole console (the "crash switching to the brand studio").
 * Deferring the EMIT keeps the switch in the safe batched path and runs the
 * emit in isolation a tick later.
 *
 * (An earlier version deferred the SWITCH instead. But a setTimeout'd switch
 * runs OUTSIDE React's batching, so the store notify hit the still-mounted tool
 * widget synchronously and crashed for any thread carrying one — a plain-text
 * thread has nothing at the stale index, which is why that looked safe.)
 */
function emitNextTick(emit: () => void): void {
  setTimeout(emit, 0);
}

/**
 * The chat-head AGENT picker (the studio switcher retired with the breadcrumb —
 * navigation is the resource tree now). A room's studio may offer more than one
 * agent (Content: page agent + operator); this lets you pick which one a NEW
 * conversation runs. It only renders when the active room has a real CHOICE (>1
 * agent) — a single-agent room shows a static label, and an agentless room
 * (Settings, editor-only) shows nothing.
 *
 * A conversation pins its agent at start and can't switch midway, so choosing a
 * different agent on a pinned thread confirms, then starts a fresh conversation
 * (the current one stays in the sidebar). The switch follows the same safe
 * batched path as everywhere else — thread switch synchronous, selectAgent emit
 * deferred a tick (see {@link emitNextTick}).
 */
export function RoomAgentPicker() {
  const guardedNewChat = useGuardedNewChat();
  useRoomTick();
  const pinned = useActiveThreadWorkflow();
  const selectedId = useSelectedWorkflowId();
  const [confirming, setConfirming] = useState<WorkflowRef | null>(null);

  const room = activeRoom();
  const studio = roomStudio(room);
  const agents = roomAgents(room);
  const agentValue = pinned?.id ?? selectedId ?? "";
  const currentAgent = agents.find((a) => a.id === agentValue) ?? agents[0];

  const pickAgent = (id: string) => {
    if (pinned) {
      // An active thread can't switch agents midway — confirm a new chat.
      if (id !== pinned.id) setConfirming(agents.find((a) => a.id === id) ?? null);
      return;
    }
    selectAgent(studio, id);
  };

  const startNewChat = () => {
    if (!confirming) return;
    const agentId = confirming.id;
    setConfirming(null);
    // Fresh thread in the SAME room via the statechart (a same-room switch — no
    // studio/doc re-derive), then record the new chat's agent a tick later: the
    // selectAgent emit + the thread switch must not land in one batch (see
    // emitNextTick). The empty new thread isn't sent until the pick has settled,
    // so the deferred selectAgent still pins the right agent. Guarded so a
    // pending unsaved page draft isn't dropped without a confirm.
    guardedNewChat(() => {
      consoleNav.newThread();
      emitNextTick(() => selectAgent(studio, agentId));
    });
  };

  if (agents.length === 0) return null;
  return (
    <>
      {agents.length > 1 ? (
        <CrumbMenu
          ariaLabel="Agent"
          className="ain-crumb--agent"
          trigger={<span className="ain-crumb__value">{currentAgent?.label ?? "Select assistant"}</span>}
          options={agents.map((a) => ({ key: a.id, label: a.label, selected: a.id === agentValue }))}
          onChoose={(id) => pickAgent(id)}
        />
      ) : (
        <span className="ain-crumb ain-crumb--agent ain-crumb--static">
          <span className="ain-crumb__value">{currentAgent?.label}</span>
        </span>
      )}
      <Dialog
        open={confirming != null}
        onOpenChange={(open) => !open && setConfirming(null)}
        title="Switch assistant?"
        description={
          <>
            This conversation runs on <strong>{pinned?.label}</strong> and can&apos;t switch agents midway.
            Start a <strong>new conversation</strong> on <strong>{confirming?.label}</strong>? The current one stays in the sidebar.
          </>
        }
        actions={
          <>
            <DialogClose><Button>Cancel</Button></DialogClose>
            <Button variant="primary" onClick={startNewChat}>Start new chat</Button>
          </>
        }
      />
    </>
  );
}
