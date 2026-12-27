import { useEffect, useRef, useState } from "react";
import { isAway, request } from "./request";

/** How long a run of draft changes may go on before it is rendered. */
export const PREVIEW_DEBOUNCE_MS = 220;
/** Between two tries while the line or the server is down. */
const RETRY_MS = 5000;
/** Crossfade duration: keep in sync with `.ain-preview__frame` transition. */
const FADE_MS = 260;

/**
 * Ask the server for a rendered preview. While the line or the server is down it
 * is asked again, also as soon as the line is back; a refusal is said once.
 * `wanted` turns false when a newer one was asked for, and ends it.
 */
export async function askPreview(
  url: string,
  json: unknown,
  { wanted, show, failed }: { wanted: () => boolean; show: (html: string) => void; failed: (why: string) => void },
): Promise<void> {
  for (;;) {
    const said = await request<string>(url, { json, as: "text", reads: true });
    if (!wanted()) return;
    if (said.kind === "ok") return show(said.data);
    const away = isAway(said);
    failed(`Couldn’t render the preview: ${away ? "the server can’t be reached right now. Trying again…" : said.reason}`);
    if (!away) return;
    await new Promise<void>((go) => {
      const on = () => {
        clearTimeout(timer);
        window.removeEventListener("online", on);
        go();
      };
      const timer = setTimeout(on, RETRY_MS);
      window.addEventListener("online", on);
    });
    if (!wanted()) return;
  }
}

/** One stacked preview document. `shown` flips on once it has loaded + had the
 *  scroll position carried over, which fades it in over the layer below. */
export type PreviewLayer = { key: number; html: string; shown: boolean };

/**
 * The double-buffered preview of a draft: a new render mounts in a second iframe
 * on top at opacity 0; once it loads (`loaded`), the outgoing frame's scroll is
 * carried onto it, it fades in, and the old one goes. No white blink, and the
 * reader stays where they were.
 *
 * `read` gives what to render now, or null for nothing to show; it is read again
 * at every `render` and `soon` (debounced, after a change of the draft).
 */
export function usePreviewLayers(url: string, read: () => unknown | null) {
  const [layers, setLayers] = useState<PreviewLayer[]>([]);
  const [error, setError] = useState<string | null>(null);
  // From the moment a change is seen until the new preview has painted.
  const [updating, setUpdating] = useState(false);
  // Only the last one asked for counts.
  const seq = useRef(0);
  const keys = useRef(0);
  // Identical markup: nothing to swap.
  const last = useRef<string | null>(null);
  // Readable inside the deferred callbacks.
  const now = useRef<PreviewLayer[]>([]);
  now.current = layers;
  const readNow = useRef(read);
  readNow.current = read;
  /** The live iframes by layer. */
  const frames = useRef<Map<number, HTMLIFrameElement>>(new Map());
  const timer = useRef<number | undefined>(undefined);

  const [api] = useState(() => ({
    render() {
      const mine = ++seq.current;
      const body = readNow.current();
      if (body === null) {
        setLayers([]);
        frames.current.clear();
        setError(null);
        setUpdating(false);
        last.current = null;
        return;
      }
      void askPreview(url, body, {
        wanted: () => mine === seq.current,
        show: (html) => {
          setError(null);
          if (html === last.current) return setUpdating(false);
          last.current = html;
          const key = ++keys.current;
          setLayers((prev) => [...prev, { key, html, shown: false }]);
        },
        failed: (why) => {
          setError(why);
          setUpdating(false);
          // The frames go while the error is up: the same markup is shown anew.
          last.current = null;
          setLayers([]);
        },
      });
    },
    soon() {
      // At once, so it tracks the intent; not for a draft that was emptied.
      setUpdating(readNow.current() !== null);
      window.clearTimeout(timer.current);
      timer.current = window.setTimeout(() => api.render(), PREVIEW_DEBOUNCE_MS);
    },
    frame: (key: number) => (el: HTMLIFrameElement | null) => {
      if (el) frames.current.set(key, el);
      else frames.current.delete(key);
    },
    loaded(key: number) {
      const el = frames.current.get(key);
      const prev = now.current.find((l) => l.shown && l.key !== key);
      const prevEl = prev ? frames.current.get(prev.key) : undefined;
      try {
        const win = prevEl?.contentWindow;
        if (win && el?.contentWindow) el.contentWindow.scrollTo(win.scrollX, win.scrollY);
      } catch {
        // srcdoc is same-origin so this is allowed; ignore if a browser ever blocks it.
      }
      setUpdating(false);
      setLayers((all) => all.map((l) => (l.key === key ? { ...l, shown: true } : l)));
      window.setTimeout(() => {
        // What is beneath it goes; a newer one that came meanwhile stays.
        setLayers((all) => (all.some((l) => l.key < key) && all.some((l) => l.key === key) ? all.filter((l) => l.key >= key) : all));
      }, FADE_MS);
    },
  }));

  useEffect(
    () => () => {
      window.clearTimeout(timer.current);
      // Nothing of it is wanted any more.
      seq.current++;
    },
    [],
  );
  return { layers, error, updating, frames, ...api };
}
