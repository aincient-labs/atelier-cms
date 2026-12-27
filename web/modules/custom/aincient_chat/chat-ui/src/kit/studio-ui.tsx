import { createContext, useContext, useEffect, useState, type ReactNode } from "react";
import { createPortal } from "react-dom";

/**
 * Transient studio layout state shared across the shell.
 *
 * When an editor studio (Brand/Page) is open the workspace is a three-column
 * row — chat · preview · edit — on wide screens. As the viewport narrows the
 * panes collapse and two of them become summoned surfaces:
 *
 *  - **tablet (≤1099px):** chat + preview stay; the editor rail becomes a
 *    right-edge slide-over, revealed by the top-bar "Edit" toggle (`editOpen`).
 *  - **phone (≤767px):** the preview is the full canvas; the chat input is
 *    docked to the bottom and the conversation lifts over it on demand
 *    (`convoOpen`); the editor rail rises as a bottom sheet (`editOpen`).
 *
 * These two booleans drive `data-studio-edit` / `data-studio-convo` on the
 * shell. The CSS that reacts to them is scoped to the narrow breakpoints, so a
 * value left `true` while resizing back to desktop is simply inert. The two
 * sheets are mutually exclusive (opening one closes the other) — you never edit
 * the form and read the conversation at the same time on a small screen.
 *
 * Consumers: the top-bar Edit toggle, the composer's conversation chevron, and
 * each studio's sheet-dismiss (✕) control. Provided inline by `App`, which owns
 * the state so it can also stamp the data-attributes on the shell.
 */
export type StudioUI = {
  /** Editor rail revealed as a sheet (tablet slide-over / phone bottom sheet). */
  editOpen: boolean;
  /** Conversation lifted over the preview canvas (phone only). */
  convoOpen: boolean;
  /** Reveal/hide the editor rail; closes the conversation sheet. */
  toggleEdit: () => void;
  /** Lift/drop the conversation; closes the editor sheet. */
  toggleConvo: () => void;
  /** Force both sheets closed (sheet ✕, scrim tap, leaving the studio). */
  closeSheets: () => void;
  /**
   * The WIDE layout (room:E-01, DECISIONS 0560): the active studio asked for
   * two panels — the chat and its own view at full width — instead of chat ·
   * preview · rail. The rail element becomes the canvas (never a sheet), the
   * preview steps aside and opens on demand ({@link previewOpen}). A studio asks
   * with {@link useWideLayout}; the shell stamps `data-studio-layout="wide"`.
   */
  wide?: boolean;
  /** Ask for (or drop) the wide layout — use {@link useWideLayout}, not this. */
  setWide?: (on: boolean) => void;
  /** In the wide layout: the preview is open beside (desktop) or over (narrow) the view. */
  previewOpen?: boolean;
  /** Open or close the on-demand preview of the wide layout. */
  setPreviewOpen?: (open: boolean) => void;
};

const noop = () => {};

export const StudioUIContext = createContext<StudioUI>({
  editOpen: false,
  convoOpen: false,
  toggleEdit: noop,
  toggleConvo: noop,
  closeSheets: noop,
});

/** Read the shared studio layout state (see {@link StudioUIContext}). */
export function useStudioUI(): StudioUI {
  return useContext(StudioUIContext);
}

/** Track a CSS media query (false where `matchMedia` is unavailable). */
export function useMediaQuery(query: string): boolean {
  const get = () => typeof window !== "undefined" && typeof window.matchMedia === "function" && window.matchMedia(query).matches;
  const [matches, setMatches] = useState(get);
  useEffect(() => {
    if (typeof window.matchMedia !== "function") return;
    const mql = window.matchMedia(query);
    const sync = () => setMatches(mql.matches);
    sync();
    mql.addEventListener("change", sync);
    return () => mql.removeEventListener("change", sync);
  }, [query]);
  return matches;
}

/** The width at and below which the editor rail is a summoned sheet (styles.css). */
export const RAIL_SHEET_QUERY = "(max-width: 1099px)";

/**
 * True while the editor rail is a sheet parked off-screen: it must be `inert`
 * so keyboard focus cannot land on controls nobody can see (audit N1). On
 * desktop the rail is a column and always reachable.
 */
export function useRailInert(): boolean {
  const { editOpen, wide } = useStudioUI();
  // In the wide layout the rail element is the canvas, never a parked sheet.
  return useMediaQuery(RAIL_SHEET_QUERY) && !editOpen && !wide;
}

/**
 * Ask the shell for the wide layout while `on` (room:E-01): chat plus this
 * studio's view at full width, the preview on demand. Dropped again when `on`
 * turns false or the studio unmounts, so a studio can ask per view (the
 * Navigation & Pages tree is wide; its Header and footer view keeps the rail
 * beside the preview).
 */
export function useWideLayout(on: boolean): void {
  const { setWide, setPreviewOpen } = useStudioUI();
  useEffect(() => {
    if (!setWide) return;
    setWide(on);
    return () => {
      setWide(false);
      setPreviewOpen?.(false);
    };
  }, [on, setWide, setPreviewOpen]);
}

/** The width at and below which a studio docks the chat and lifts the conversation as a sheet. */
export const CONVO_SHEET_QUERY = "(max-width: 767px)";

/**
 * True while the phone conversation sheet is dropped (transparent, translated
 * below the dock) in an editor studio: inert for the same reason as the rail.
 */
export function useConvoInert(docked: boolean): boolean {
  const { convoOpen } = useStudioUI();
  return useMediaQuery(CONVO_SHEET_QUERY) && docked && !convoOpen;
}

/**
 * Render a studio's primary actions (Discard / Publish / leave) into the top-bar
 * slot, so they stay reachable when the editor rail is collapsed to a sheet.
 *
 * The slot (`#ain-studio-actions`) is rendered unconditionally by the top bar,
 * so it exists by the time a studio mounts; we grab it once. Children keep the
 * studio's own handlers and disabled state — this only relocates where they paint.
 */
export function StudioActionsPortal({ children }: { children: ReactNode }) {
  const [slot, setSlot] = useState<HTMLElement | null>(null);
  useEffect(() => setSlot(document.getElementById("ain-studio-actions")), []);
  return slot ? createPortal(children, slot) : null;
}

/**
 * What a studio has to say to the person: refusals, choices, the outcome of a
 * button. It stands where it is in the rail; while the rail is a closed sheet
 * it goes under the top bar instead, beside the buttons it answers. `when`
 * false: it stays in the rail.
 */
export function StudioMessages({ children, when = true }: { children: ReactNode; when?: boolean }) {
  const parked = useRailInert();
  const [slot, setSlot] = useState<HTMLElement | null>(null);
  useEffect(() => setSlot(document.getElementById("ain-studio-messages")), []);
  return parked && slot && when ? createPortal(children, slot) : <>{children}</>;
}
