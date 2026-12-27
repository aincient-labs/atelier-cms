import { useEffect } from "react";
import { makeSafeAssistantToolUI } from "@console/kit";
import {
  applyBrandPreviewOps,
  brandAgentWrote,
  clearBrandGlimpse,
  draftWords,
  type BrandPreviewPayload,
  ensureStudio,
  leaveCustomStudio,
  consoleNav,
} from "@console/sdk";
import { brandPreviewCardText } from "./brand-preview-card";

/**
 * Live brand preview tool — the branding agent's primary edit surface.
 *
 * The `aincient_brand:preview_brand` capability emits a
 * `{ "__widget__": "brand_preview", "payload": … }` envelope; the dispatcher
 * harvests it and renders this card inline. Nothing reaches the live site: with
 * the Identity studio open the server has written the change into the brand's
 * shared draft (`written`), and this card shows it and says what did not get in.
 * Without an open draft the card applies it to the override store
 * (brand-state.ts), which the studio takes into the draft when it opens. The one
 * deliberate global write stays the studio's Publish button.
 *
 * The payload carries `commands` — the Identity command batch the backend
 * validated (`reset`, `set_tokens`, `set_fonts`; brand-preview-ops.ts,
 * plans/studio-commands.md P1) — run as ONE batch = one undo. Cards stored
 * before the server moved to `commands` carry the legacy `{tokens, fonts,
 * reset}` maps instead; brandPreviewCommands still translates those
 * (remove after 0.18).
 *
 * Ops apply once per tool call (guarded below) and ONLY for a LIVE card — one the
 * agent just emitted as it acts. A HISTORICAL card (replayed from storage on load
 * or a thread-switch, tagged `__historical` by the adapter) is read-only history:
 * it applies NOTHING. Re-opening a thread must never mutate the live studio draft
 * or reskin the preview — a stale conversation would otherwise clobber the current
 * design. The studio loads the saved brand from the server, so a reload shows the
 * published brand rather than a draft reconstructed from chat scrollback.
 */

export type { BrandPreviewPayload };

/** Tool calls whose ops we've already applied this page-session (de-dupe). */
const applied = new Set<string>();

function BrandPreviewCard({ payload, toolCallId }: { payload: BrandPreviewPayload; toolCallId: string }) {
  // Apply once per tool call; opening the studio ensures the preview is visible.
  // A historical card (replayed from storage) is read-only: it must not re-apply
  // its ops onto the live draft or yank the user into the studio on load.
  useEffect(() => {
    if (payload.__historical) return;
    if (applied.has(toolCallId)) return;
    applied.add(toolCallId);
    if (payload.written) void brandAgentWrote(payload.written.draft).catch(() => undefined);
    else {
      applyBrandPreviewOps(payload);
      clearBrandGlimpse();
    }
    leaveCustomStudio(() => {
      ensureStudio("design_system");
      // Catch the machine up to the studio the agent yanked to (no thread switch).
      consoleNav.adoptRoom({ kind: "studio", studio: "design_system" });
    }, true);
  }, [payload, toolCallId]);

  const { historical, label, note } = brandPreviewCardText(payload);

  return (
    <div className={`ain-brandprev${historical ? " is-historical" : ""}`}>
      <span className="ain-brandprev__dot" aria-hidden="true" />
      <div className="ain-brandprev__body">
        <span className="ain-brandprev__label">{label}</span>
        <span className="ain-brandprev__hint">{note}</span>
        {payload.rejected && payload.rejected.length > 0 && (
          <span className="ain-brandprev__rejected">Skipped invalid: {payload.rejected.join(", ")}</span>
        )}
        {payload.written?.stopped && <span className="ain-brandprev__rejected">{draftWords(payload.written.stopped, "brand")}</span>}
        {!payload.written?.stopped &&
          payload.written?.refused.map((r) => (
            <span className="ain-brandprev__rejected" key={r.label}>
              {r.label}: {draftWords(r, "brand")}
            </span>
          ))}
        {payload.written?.kept && payload.written.kept.length > 0 && (
          <span className="ain-brandprev__rejected">Left alone, as other people changed them: {payload.written.kept.join(", ")}</span>
        )}
      </div>
    </div>
  );
}

/**
 * Registers the live preview tool for the `brand_preview` tool name. Mount once
 * inside the AssistantRuntimeProvider; `args` is the payload the dispatcher
 * passed through, `toolCallId` keys the apply-once guard.
 */
export const BrandPreviewToolUI = makeSafeAssistantToolUI<BrandPreviewPayload, unknown>({
  toolName: "brand_preview",
  render: ({ args, toolCallId }) => <BrandPreviewCard payload={args ?? {}} toolCallId={toolCallId} />,
});
