import { useSyncExternalStore } from "react";
import { flowVersion, subscribe as subscribeFlows } from "./flow";
import { subscribeWorkingNodes, workingNodeVersion } from "./thread-working-node";
import { roomVersion, subscribeRoom } from "./console-nav";
import { getPageNode, subscribePageNode } from "./page-state";
import { getAuditNode, subscribeAuditNode } from "./audit-state";
import { sealVersion, subscribeSeals } from "./thread-seal";

/**
 * Re-render whenever anything that changes a thread's room membership or the
 * active room moves: flow pins, homing, seals, the open page, the audited node.
 * The room tree derives its whole shape from these, so every room-aware view
 * subscribes to the same tick.
 */
export function useRoomTick(): void {
  // The console statechart's room is the source of truth (activeRoom() reads it);
  // subscribe first so a room transition re-renders every room-aware view.
  useSyncExternalStore(subscribeRoom, roomVersion);
  useSyncExternalStore(subscribeFlows, flowVersion);
  useSyncExternalStore(subscribeWorkingNodes, workingNodeVersion);
  useSyncExternalStore(subscribeSeals, sealVersion);
  useSyncExternalStore(subscribePageNode, getPageNode);
  useSyncExternalStore(subscribeAuditNode, getAuditNode);
}
