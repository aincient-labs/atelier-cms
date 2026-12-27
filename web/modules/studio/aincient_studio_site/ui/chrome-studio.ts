import { useEffect, useState, useSyncExternalStore } from "react";
import type { ReactNode } from "react";
import { useLoad } from "@console/kit";
import {
  apiUrl,
  ask,
  clearChromeNote,
  cloneChromeDraft,
  getChromeDraft,
  getChromeNote,
  getSavedChrome,
  offerWrapup,
  publishChrome,
  reloadChromePreview,
  resetChromeDraft,
  setChromeDraft,
  subscribeChromeDraft,
  subscribeChromeReset,
  takeSavedChrome,
  useConsoleChat,
  type ChromeDraft,
  type ChromeManifest,
} from "@console/sdk";

const MANIFEST_URL = apiUrl("/chrome/manifest");

/**
 * What Navigation and Settings have in common: read the saved chrome, change the
 * shared draft, publish a slice of it, say what came of that. Each still says
 * itself which part of the draft is its own.
 */
export function useChromeStudio() {
  const runtime = useConsoleChat();
  const [manifest, setManifest] = useState<ChromeManifest | null>(null);
  const draft = useSyncExternalStore(subscribeChromeDraft, getChromeDraft);
  const baseline = useSyncExternalStore(subscribeChromeDraft, getSavedChrome);
  const meanwhile = useSyncExternalStore(subscribeChromeDraft, getChromeNote);
  const [publishing, setPublishing] = useState(false);
  const [error, setError] = useState<string | null>(null);
  // Told of the draft as it was then: the next change takes it away.
  const [told, setTold] = useState<{ text: ReactNode; of: ChromeDraft | null } | null>(null);
  const { missing } = useLoad(
    () => ask<ChromeManifest>(MANIFEST_URL),
    (data) => {
      takeSavedChrome(data);
      setManifest(data);
    },
    [],
  );

  // An agent's reset of everything, to the saved chrome. Before it is read: drop
  // the draft, the read starts a new one.
  useEffect(
    () =>
      subscribeChromeReset(() => {
        const saved = getSavedChrome();
        clearChromeNote();
        if (saved) setChromeDraft(cloneChromeDraft(saved));
        else resetChromeDraft();
      }),
    [],
  );

  return {
    manifest,
    /** Set while the saved chrome could not be read. */
    missing: manifest ? null : missing,
    draft,
    baseline,
    publishing,
    error,
    setError,
    notice: told?.of === draft ? told?.text : null,
    /** Somebody else published meanwhile: what became of the changes here. */
    meanwhile,
    /** Change the draft: `edit` gets a copy of it. */
    change: (edit: (next: ChromeDraft) => void): void => {
      if (!draft) return;
      const next = cloneChromeDraft(draft);
      edit(next);
      setChromeDraft(next);
    },
    /** Back to what is saved: `edit` puts this studio's own part back. */
    discard: (edit: (next: ChromeDraft, saved: ChromeDraft) => void): void => {
      if (!baseline || !draft) return;
      clearChromeNote();
      const next = cloneChromeDraft(draft);
      edit(next, cloneChromeDraft(baseline));
      setChromeDraft(next);
      setError(null);
    },
    /** Do one step of a Publish; `failed` starts the sentence when it does not work. */
    step: async (failed: string, work: () => Promise<void>): Promise<void> => {
      setPublishing(true);
      setError(null);
      setTold(null);
      try {
        await work();
      } catch (e) {
        setError(`${failed}: ${e instanceof Error ? e.message : e}`);
      } finally {
        setPublishing(false);
      }
    },
    /** Send one slice; what other studios have not published stays. `say` gets
     *  how many addresses moved. */
    send: async (slice: Parameters<typeof publishChrome>[0], seen: ChromeDraft, say: (moved: number) => ReactNode): Promise<void> => {
      const moved = await publishChrome(slice, seen);
      setTold({ text: say(moved), of: getChromeDraft() });
      reloadChromePreview();
      offerWrapup(runtime.activeThread().remoteId);
    },
  };
}
