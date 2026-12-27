import { useSyncExternalStore } from "react";
import { consoleNav } from "./console-nav";
import { getDocEnd, subscribeDocEnd } from "./doc-end-state";
import { activeStudioKey, subscribe as subscribeFlows } from "./flow";
import { isPageLoading, subscribePageNode } from "./page-state";
import { isPackLoading, subscribePackLoading } from "./mount/pack-phase";
import { studioLoader } from "./studio-loader";
import { studioDef } from "./studio-registry";
import type { StudioKey } from "./studios";

/**
 * Where the console is on its way to showing a studio (DECISIONS 0647):
 *
 *  - `leaving`   a navigation is committed; the studio on screen is about to go.
 *                Never before the question about unsaved changes is answered.
 *  - `entering`  the studio is chosen, its code is still on its way.
 *  - `loading`   the studio is there, its page, block or picture is not; or a
 *                pack's studio says it is not (`mount()` returned `loading`).
 *  - `ready`     nothing is on its way.
 *  - `missing`   what was asked for cannot be shown (gone, denied, failed).
 *
 * Derived, never set: the stores below stay the owners. It is a state to read,
 * not an event to wait for: a studio that mounts late still sees where things
 * are, and nothing can hold a navigation up. The shell carries it as
 * `data-phase`, so CSS alone can hide or fade.
 */
export type ConsolePhase = "leaving" | "entering" | "loading" | "ready" | "missing";

export function consolePhase(): ConsolePhase {
  // First: a dead end is still set while the person is on the way out of it.
  if (consoleNav.inNav("switching")) return "leaving";
  if (consoleNav.inNav("deadEnd") || getDocEnd() !== null) return "missing";
  const studio = activeStudioKey();
  // A chat-only studio has no code to wait for.
  if (studioDef(studio)?.load) {
    const status = studioLoader.status(studio);
    if (status === "failed") return "missing";
    if (status !== "ready") return "entering";
  }
  // A page is there before the navigation is over: its shared draft opens last.
  const picture = consoleNav.room().kind === "media" && consoleNav.inNav("loadingDoc");
  if (picture || isPageLoading() || isPackLoading()) return "loading";
  return "ready";
}

/** The studio being left FOR, while `leaving` to another one; else undefined. */
export function nextStudio(): StudioKey | undefined {
  if (!consoleNav.inNav("switching")) return undefined;
  const next = consoleNav.studio();
  return next === activeStudioKey() ? undefined : next;
}

export function subscribePhase(cb: () => void): () => void {
  const offs = [
    consoleNav.subscribe(cb),
    subscribeDocEnd(cb),
    subscribeFlows(cb),
    subscribePageNode(cb),
    studioLoader.subscribe(cb),
    subscribePackLoading(cb),
  ];
  return () => offs.forEach((off) => off());
}

/** The phase, for a component that shows it. Only ever read it: nothing waits. */
export function useStudioPhase(): ConsolePhase {
  return useSyncExternalStore(subscribePhase, consolePhase);
}

export function useNextStudio(): StudioKey | undefined {
  return useSyncExternalStore(subscribePhase, nextStudio);
}
