import { useEffect, useState } from "react";
import { apiUrl } from "./console-config";
import { request } from "./request";
import { consoleNav } from "./console-nav";
import { Button } from "./kit/button";
import { ArrowRightIcon } from "./kit/icons";
import { isStudioAccessible } from "./studios";

/**
 * Goes with every "published": on a frozen site visitors do not see it yet.
 * Read when it is shown, as somebody else may have frozen the site meanwhile,
 * and again when a snapshot was made or chosen here ({@link snapshotsChanged}).
 * `here`: the snapshots are on the same page, so there is nowhere to go.
 * Nothing is shown when that cannot be read: the publish itself is done.
 */
const CHANGED = "ain-snapshots-changed";
export const snapshotsChanged = (): void => void window.dispatchEvent(new Event(CHANGED));

type Snapshots = { serving?: string; snapshots?: { id: string; frozen_at: string | null; google_fonts?: boolean }[] };

/** Read the snapshots now and after each change here; returns the way to stop. */
function followSnapshots(seen: (state: Snapshots) => void): () => void {
  const left = new AbortController();
  const read = async (): Promise<void> => {
    const got = await request<Snapshots>(apiUrl("/snapshots"), { signal: left.signal });
    if (!left.signal.aborted && got.kind === "ok" && got.data?.serving) seen(got.data);
  };
  const again = (): void => void read();
  again();
  window.addEventListener(CHANGED, again);
  return () => {
    left.abort();
    window.removeEventListener(CHANGED, again);
  };
}

/**
 * Whether visitors get a frozen copy from before every font came from the site:
 * it can still load them from Google.
 */
export function useOldFontsFrozen(): boolean {
  const [old, setOld] = useState(false);
  useEffect(() => followSnapshots(({ serving, snapshots }) => setOld(snapshots?.find((s) => s.id === serving)?.google_fonts === true)), []);
  return old;
}

export function FrozenNote({ here = false }: { here?: boolean }) {
  const [copy, setCopy] = useState<string | null>(null);
  useEffect(() => {
    /** The snapshots there were when it was published: none of them has it. */
    let before: string[] | null = null;
    return followSnapshots(({ serving, snapshots }) => {
      if (!serving) return;
      before ??= [serving, ...(snapshots ?? []).map((s) => s.id)];
      if (serving === "live" || !before.includes(serving)) return setCopy(null);
      const at = new Date(snapshots?.find((s) => s.id === serving)?.frozen_at ?? "");
      setCopy(Number.isNaN(at.getTime()) ? "" : ` of ${at.toLocaleDateString(undefined, { day: "numeric", month: "long", year: "numeric" })}`);
    });
  }, []);
  if (copy === null) return null;
  return (
    <>
      {" "}
      <span>Visitors still see the frozen copy{copy}: freeze a new one to show them this.</span>
      {!here && isStudioAccessible("settings") && (
        <Button size="sm" variant="quiet" onClick={() => consoleNav.enterRoom({ kind: "studio", studio: "settings" })} title="Open Settings, where the snapshots are">
          Snapshots <ArrowRightIcon />
        </Button>
      )}
    </>
  );
}
