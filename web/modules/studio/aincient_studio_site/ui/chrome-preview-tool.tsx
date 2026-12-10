import { useEffect, useState } from "react";
import { makeSafeAssistantToolUI } from "@console/kit";
import {
  consoleNav,
  ensureStudio,
  getChromeDraft,
  requestChromeReset,
  setChromeDraft,
  type ChromeDraft,
} from "@console/sdk";
import { placePages, type StructurePlacement } from "./structure-tree";

/**
 * Live chrome preview tool — the Globals (chrome) agent's primary edit surface,
 * the chrome parallel of brand-preview-tool / page-preview-tool.
 *
 * The `aincient_studio_site:preview_chrome` capability emits a
 * `{ "__widget__": "chrome_preview", "payload": … }` envelope; the dispatcher
 * harvests it and renders this card inline. Applying it writes NOTHING to the
 * live site: it MERGES the partial into the SAME unsaved chrome draft the Globals
 * rail edits (globals-state.ts), so the header/footer preview re-renders instantly
 * and the change shows as an unsaved edit in the studio. The one deliberate global
 * write stays the studio's Publish button.
 *
 * The payload is a true PARTIAL (only the fields the agent set):
 *   identity — { guidelines?: { name?, tagline?, description?, tone?, imagery_style?, imagery_avoid? }, footer_note? }
 *   layout   — { header?: { logo_position?, logo_size?, sticky?, nav_alignment? },
 *               footer?: { layout?, logo_size?, show_tagline? } }
 *   reset    — revert the whole draft to the saved chrome
 *   structure — { langcode, placements: [{ page, parent, after?, segment? }] }:
 *               page placements in the site structure (DECISIONS 0556, C-04),
 *               applied in order to `draft.structure.tree` (structure-tree.ts
 *               placePages). A placement that no longer fits (unknown page or
 *               parent, a page under itself) is skipped and the card says so;
 *               the rest still apply. Before the studio has seeded the
 *               structure, placements are skipped with a note.
 *
 * MENUS are still not in the agent's scope (the inline menu editor owns them),
 * so this never touches `draft.menus`. Merged once per tool call (guarded). The
 * studio subscribes to draft changes, so the agent's edit also flows into the
 * rail fields + the unsaved-change count — a placement counts as a structure
 * change, so Publish runs the address preview + moves confirmation.
 */

export type ChromePreviewPayload = {
  identity?: {
    guidelines?: Partial<ChromeDraft["identity"]["guidelines"]>;
    footer_note?: string;
  };
  layout?: {
    header?: Record<string, string | boolean>;
    footer?: Record<string, string | boolean>;
  };
  reset?: boolean;
  /** Page placements in the site structure, applied in order. */
  structure?: { langcode: string; placements: StructurePlacement[] } | null;
  rejected?: string[];
  /** A one-line framing sentence (also sent as the tool summary). */
  summary?: string;
};

/** What applying a card did to its structure placements (for the card's note). */
export type ApplyOutcome = { placed: number; skipped: number; unseeded: boolean };

/** Tool calls whose ops we've already applied this page-session (de-dupe), with
 *  their outcome, so a re-mounted card still shows its note. */
const applied = new Map<string, ApplyOutcome>();

/** A minimal empty draft, used only if the agent edits before the studio seeds. */
function emptyDraft(): ChromeDraft {
  return {
    chrome: { header: {}, footer: {} },
    identity: {
      guidelines: { name: "", tagline: "", description: "", tone: "", imagery_style: "", imagery_avoid: "" },
      footer_note: "",
      logo: "",
      favicon: "",
      // Site information is editor-only (like menus) — the agent never sets it,
      // but the skeleton must carry the full ChromeIdentity shape.
      site: { mail: "", front: "", page_403: "", page_404: "" },
    },
    privacy: { font_delivery: "google" },
    menus: { main: [], footer: [] },
  };
}

/** Merge one chrome preview op into the shared draft store. */
export function applyOps(payload: ChromePreviewPayload): ApplyOutcome {
  const outcome: ApplyOutcome = { placed: 0, skipped: 0, unseeded: false };
  if (payload.reset) {
    // Only the studio holds the saved baseline — ask it to revert.
    requestChromeReset();
    return outcome;
  }
  // Build on the current draft (the studio seeds it on mount); fall back to a
  // skeleton on the rare cold path (the studio adopts it once it mounts).
  const cur = getChromeDraft() ?? emptyDraft();
  const next: ChromeDraft = JSON.parse(JSON.stringify(cur));

  const g = payload.identity?.guidelines;
  if (g) {
    for (const k of ["name", "tagline", "description", "tone", "imagery_style", "imagery_avoid"] as const) {
      if (typeof g[k] === "string") next.identity.guidelines[k] = g[k] as string;
    }
  }
  if (typeof payload.identity?.footer_note === "string") {
    next.identity.footer_note = payload.identity.footer_note;
  }

  for (const sec of ["header", "footer"] as const) {
    const incoming = payload.layout?.[sec];
    if (incoming) next.chrome[sec] = { ...next.chrome[sec], ...incoming };
  }

  const placements = payload.structure?.placements ?? [];
  if (placements.length > 0) {
    if (next.structure) {
      const r = placePages(next.structure.tree, placements, payload.structure?.langcode ?? "");
      next.structure = { tree: r.tree };
      outcome.skipped = r.skipped.length;
      outcome.placed = placements.length - r.skipped.length;
    } else {
      // The studio hasn't seeded the structure yet: nothing to place into.
      outcome.unseeded = true;
    }
  }

  setChromeDraft(next);
  return outcome;
}

/** Count the leaf changes the payload carries, for the card label. */
function changeCount(payload: ChromePreviewPayload): number {
  let n = 0;
  const g = payload.identity?.guidelines;
  if (g) n += Object.keys(g).length;
  if (typeof payload.identity?.footer_note === "string") n++;
  for (const sec of ["header", "footer"] as const) {
    const s = payload.layout?.[sec];
    if (s) n += Object.keys(s).length;
  }
  return n;
}

export function ChromePreviewCard({ payload, toolCallId }: { payload: ChromePreviewPayload; toolCallId: string }) {
  const [outcome, setOutcome] = useState<ApplyOutcome | null>(() => applied.get(toolCallId) ?? null);
  // Apply once per tool call; opening the studio ensures the preview is visible.
  useEffect(() => {
    if (applied.has(toolCallId)) return;
    applied.set(toolCallId, { placed: 0, skipped: 0, unseeded: false });
    ensureStudio("globals");
    const result = applyOps(payload);
    applied.set(toolCallId, result);
    setOutcome(result);
    // Catch the machine up to the studio the agent yanked to (no thread switch).
    consoleNav.adoptRoom({ kind: "studio", studio: "globals" });
  }, [payload, toolCallId]);

  const count = changeCount(payload) + (outcome?.placed ?? 0);
  const label = payload.reset
    ? "Reverted the preview to the saved chrome"
    : `Applied to preview · ${count} change${count === 1 ? "" : "s"}`;

  return (
    <div className="ain-brandprev">
      <span className="ain-brandprev__dot" aria-hidden="true" />
      <div className="ain-brandprev__body">
        <span className="ain-brandprev__label">{label}</span>
        <span className="ain-brandprev__hint">Preview only — Publish in the room to apply it site-wide</span>
        {outcome && outcome.skipped > 0 && (
          <span className="ain-brandprev__rejected">
            Skipped {outcome.skipped === 1 ? "one placement that no longer fits" : `${outcome.skipped} placements that no longer fit`} the structure.
          </span>
        )}
        {outcome?.unseeded && (
          <span className="ain-brandprev__rejected">Open the Structure view to stage page placements.</span>
        )}
        {payload.rejected && payload.rejected.length > 0 && (
          <span className="ain-brandprev__rejected">Skipped invalid: {payload.rejected.join(", ")}</span>
        )}
      </div>
    </div>
  );
}

/**
 * Registers the live preview tool for the `chrome_preview` tool name. Mount once
 * inside the AssistantRuntimeProvider; `args` is the payload the dispatcher
 * passed through, `toolCallId` keys the apply-once guard.
 */
export const ChromePreviewToolUI = makeSafeAssistantToolUI<ChromePreviewPayload, unknown>({
  toolName: "chrome_preview",
  render: ({ args, toolCallId }) => <ChromePreviewCard payload={args ?? {}} toolCallId={toolCallId} />,
});
