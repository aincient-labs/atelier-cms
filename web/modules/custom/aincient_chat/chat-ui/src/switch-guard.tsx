import { createContext, useCallback, useContext } from "react";
import { getMediaId } from "./media-state";
import { getPageNode } from "./page-state";

/* -------------------------------------------------------------- switch guard */
/**
 * A guarded thread switch: run `doSwitch` now, unless the open page/block draft
 * has unsaved edits — then stage a discard-confirm first (studio-navigation.md
 * dirty-guard). A thread switch drops the open document (url-sync clear-on-switch)
 * and can't confirm after the fact (the switch has already committed), so every
 * switch initiator that could strand an unsaved draft routes through here. The
 * default is a pass-through so a component works with no provider above it.
 */
export const SwitchGuardContext = createContext<(doSwitch: () => void) => void>((fn) => fn());
export const useGuardedSwitch = () => useContext(SwitchGuardContext);
/** The guard for a new conversation in the same room: a saved page or a picture
 *  stays open with its edits, so only a page never saved is lost, and asked about. */
export function useGuardedNewChat() {
  const guarded = useGuardedSwitch();
  return useCallback((go: () => void) => (getPageNode() === null && getMediaId() === null ? guarded(go) : go()), [guarded]);
}
