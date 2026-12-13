import { useCallback, useEffect, useRef, useState } from "react";
import { PanelBar, Button, NewTabMark, ArrowLeftRightIcon } from "@console/kit";
import {
  subscribeBrandOverrides,
  subscribeBrandPreviewReload,
  getBrandOverrides,
  getPendingFonts,
  type BrandOverrides,
  apiUrl,
  getChromeDraft,
  subscribeChromeDraft,
  type ChromeDraft,
  interceptPreviewLinks,
  injectPreviewScrollbar,
  neutralizePreviewTabbing,
} from "@console/sdk";
import { applyLogoDraft, syncAutoLogos, type LogoDraft } from "./logo-pick";

/**
 * Same-origin stylesheets for the curated families (family => URL), from the
 * Brand manifest's `font_hrefs`. The brand studio sets it once the manifest
 * loads; until then (or for a family outside the curated set) the preview
 * falls back to Google Fonts.
 */
let localFontHrefs: Record<string, string> = {};
export function setLocalFontHrefs(map: Record<string, string> | null | undefined): void {
  localFontHrefs = map ?? {};
}

/**
 * The stylesheets that load the staged families: the bundled same-origin file
 * for each curated family, plus one Google Fonts URL for any others. Mirrors
 * BrandRepository::fontLinkHref for the Google part — the names are also
 * validated server-side, and we build the URL ourselves, so this can't carry an
 * injected URL.
 */
export function fontHrefs(fonts: string[] | null): string[] {
  if (!fonts || fonts.length === 0) return [];
  const names = [...new Set(fonts.map((f) => f.trim()).filter(Boolean))];
  const local = names.filter((f) => localFontHrefs[f]).map((f) => localFontHrefs[f]);
  const remote = names
    .filter((f) => !localFontHrefs[f])
    .map((f) => `family=${f.replace(/ /g, "+")}:wght@400;500;600;700;800`);
  const out = [...new Set(local)];
  if (remote.length) out.push(`https://fonts.googleapis.com/css2?${remote.join("&")}&display=swap`);
  return out;
}

/** Whether the staged draft differs from the saved brand (gates Compare). */
export function draftHasDiff(overrides: BrandOverrides, fonts: string[] | null): boolean {
  return Object.keys(overrides).length > 0 || !!fonts;
}

/**
 * Bring a just-mounted preview up to date with a draft that was staged BEFORE it
 * existed.
 *
 * The brand agent's `brand_preview` card writes its tokens into the shared store
 * and only *then* calls `ensureStudio("design_system")`, which is what mounts this
 * preview. So on the first brand turn of a session the staged tokens were emitted
 * with no live subscriber: the card said "Applied to preview" while the frame kept
 * rendering the saved brand. Every later turn emits into a subscriber, which is
 * why it only ever misfired the first time.
 *
 * Applying (not merely counting) the existing draft on mount closes that window,
 * whichever way the mount interleaves with the iframe's first `load`: if the
 * document isn't parsed yet both writes bail and `onLoad` re-applies; if `load`
 * already landed this is the apply that lands. Split out from the effect so the
 * ordering contract is unit-testable in a DOM-less env.
 */
export function primePreviewFromDraft(deps: {
  getOverrides: () => BrandOverrides;
  getFonts: () => string[] | null;
  apply: (overrides: BrandOverrides) => void;
  syncFonts: () => void;
  setHasDiff: (value: boolean) => void;
}): void {
  const overrides = deps.getOverrides();
  deps.setHasDiff(draftHasDiff(overrides, deps.getFonts()));
  deps.apply(overrides);
  deps.syncFonts();
}

// Divider travel is clamped a little inside the edges so the handle always has a
// sliver of each side to grab and neither label is fully covered.
const MIN_POS = 2;
const MAX_POS = 98;
const clampPos = (p: number) => Math.min(MAX_POS, Math.max(MIN_POS, p));

/**
 * The live brand preview: an iframe of the brand demo page, reskinned in real
 * time. Overrides are written as inline custom properties on the iframe's <html>
 * — inline styles beat the page's own :root brand block regardless of source
 * order, so the repaint is instant and the saved brand is never touched.
 *
 * Same-origin (both served from this Drupal site), so we reach contentDocument
 * directly; no postMessage handshake needed.
 *
 * Compare mode ("before/after") stacks a SECOND iframe of the same demo page
 * underneath, loaded clean so it renders the brand exactly as the server has it
 * saved. The draft frame on top is wiped away from the left with a clip so the
 * draggable divider reveals Saved on the left and Draft on the right — a direct
 * visual diff of unsaved edits against what's live. The two frames are
 * scroll-synced so the seam always lines up.
 */
export function BrandPreview() {
  const frameRef = useRef<HTMLIFrameElement>(null); // draft (front, carries the override overlay)
  const savedRef = useRef<HTMLIFrameElement>(null); // saved (back, clean server brand — compare only)
  // CSS-var keys we've written, so a cleared override removes its inline prop.
  const applied = useRef<Set<string>>(new Set());

  // Before/after compare state. `compare` is the toggle; `pos` is the divider
  // position as a percentage from the left; `hasDiff` gates the toggle (nothing
  // to compare when the draft matches the saved brand).
  const [compare, setCompare] = useState(false);
  const [pos, setPos] = useState(50);
  const [hasDiff, setHasDiff] = useState(false);
  const [dragging, setDragging] = useState(false);
  const stageRef = useRef<HTMLDivElement>(null);
  // The last scroll-Y we *programmatically* wrote into each frame. A frame's own
  // scroll handler ignores an event that lands on exactly that value — it's the
  // echo of our write, not a user scroll — which is what stops the two panes
  // fighting each other and drifting out of sync. Unlike a timed lock it can't
  // release mid-momentum (the old drift) and can't get stuck if no event fires.
  const echoY = useRef<{ draft: number; saved: number }>({ draft: -1, saved: -1 });

  // The Identity card's draft logos, resolved to URLs (null = none staged yet).
  // The server renders the SAVED logos; the preview swaps in the draft ones and
  // re-picks by background whenever either the logos or the colours change.
  const logoDraft = useRef<LogoDraft | null>(null);
  const applyLogos = useCallback(() => {
    const doc = frameRef.current?.contentDocument;
    if (logoDraft.current) applyLogoDraft(doc, logoDraft.current);
    syncAutoLogos(doc);
  }, []);

  const apply = useCallback((overrides: BrandOverrides) => {
    const root = frameRef.current?.contentDocument?.documentElement;
    if (!root) return;
    // Remove props that are no longer present.
    for (const key of applied.current) {
      if (!(key in overrides)) root.style.removeProperty(`--${key}`);
    }
    const next = new Set<string>();
    for (const [key, value] of Object.entries(overrides)) {
      root.style.setProperty(`--${key}`, value);
      next.add(key);
    }
    applied.current = next;
    // Draft colours can flip a surface dark or light: re-pick its logo (0559).
    applyLogos();
  }, [applyLogos]);

  // Follow the Identity card's logo draft (0559). Tokens resolve to the same
  // display-size derivative the server renders (SiteIdentity::LOGO_STYLE).
  useEffect(() => {
    let seq = 0;
    const urls = new Map<string, string>();
    const resolve = async (token: string): Promise<string> => {
      if (!token) return "";
      const known = urls.get(token);
      if (known !== undefined) return known;
      try {
        const res = await fetch(apiUrl(`/media/url?token=${encodeURIComponent(token)}&style=large`), {
          credentials: "same-origin",
        });
        const data = res.ok ? await res.json() : null;
        const url = typeof data?.url === "string" ? data.url : "";
        urls.set(token, url);
        return url;
      } catch {
        return "";
      }
    };
    const onDraft = async (draft: ChromeDraft | null) => {
      const mine = ++seq;
      if (!draft) {
        logoDraft.current = null;
        return;
      }
      const [light, dark] = await Promise.all([
        resolve(draft.identity.logo ?? ""),
        resolve(draft.identity.logo_dark ?? ""),
      ]);
      if (mine !== seq) return;
      logoDraft.current = {
        light,
        dark,
        show: {
          header: draft.chrome.header?.logo_variant as string | undefined,
          footer: draft.chrome.footer?.logo_variant as string | undefined,
        },
      };
      applyLogos();
    };
    void onDraft(getChromeDraft());
    return subscribeChromeDraft((d) => void onDraft(d));
  }, [applyLogos]);

  // A preset stages web fonts that can't be expressed as a CSS var. Load the
  // matching Google Fonts stylesheet into the iframe so the font-family override
  // actually renders in the chosen typeface (not a fallback) before Publish.
  // Keyed by a data attribute so a cleared/discarded draft removes the link.
  const syncFonts = useCallback(() => {
    // contentDocument can exist while the iframe's document is still loading,
    // so head may be null mid-navigation — bail until it's parsed. onLoad
    // re-runs this once the document settles, so nothing is lost by bailing.
    const doc = frameRef.current?.contentDocument;
    if (!doc?.head) return;
    const hrefs = fontHrefs(getPendingFonts());
    // Re-set the font-family overrides once the web fonts finish loading. The
    // font-family token repaints synchronously, but the @font-face files arrive
    // async; without this the preview can paint the fallback and never swap —
    // the intermittent "font didn't apply" race. Re-applying after the stylesheet
    // loads (so the faces are registered) and again on fonts.ready forces the
    // chosen typeface to render.
    const reapplyWhenReady = () => {
      doc.fonts?.ready.then(() => apply(getBrandOverrides())).catch(() => {});
    };
    // One link per stylesheet, keyed by its URL: drop the ones the draft no
    // longer needs, add the missing ones.
    const existing = [...doc.head.querySelectorAll<HTMLLinkElement>("link[data-ain-fonts]")];
    for (const link of existing) {
      if (!hrefs.includes(link.getAttribute("data-ain-fonts") ?? "")) link.remove();
    }
    if (hrefs.length === 0) return;
    for (const href of hrefs) {
      if (existing.some((l) => l.isConnected && l.getAttribute("data-ain-fonts") === href)) continue;
      const link = doc.createElement("link");
      link.rel = "stylesheet";
      link.setAttribute("data-ain-fonts", href);
      link.addEventListener("load", reapplyWhenReady);
      link.href = href;
      doc.head.appendChild(link);
    }
    reapplyWhenReady();
  }, [apply]);

  // setBrandOverride and setPendingFonts both emit, so one subscription keeps
  // the token overrides and the font link in sync with the draft — and tracks
  // whether there's any diff at all (the Compare toggle's enabled state).
  useEffect(() => {
    const recompute = (ov: BrandOverrides) => setHasDiff(draftHasDiff(ov, getPendingFonts()));
    // A draft staged before this preview mounted had no subscriber to emit into,
    // so adopt it now — flag AND paint (see primePreviewFromDraft).
    primePreviewFromDraft({
      getOverrides: getBrandOverrides,
      getFonts: getPendingFonts,
      apply,
      syncFonts,
      setHasDiff,
    });
    return subscribeBrandOverrides((ov) => {
      apply(ov);
      syncFonts();
      recompute(ov);
    });
  }, [apply, syncFonts]);

  // A Publish (or a discard) clears the diff; there's then nothing to compare,
  // so drop back to the plain single-frame preview.
  useEffect(() => {
    if (!hasDiff && compare) setCompare(false);
  }, [hasDiff, compare]);

  // After a Publish the draft is cleared and this fires: reload the frame(s) so
  // they re-pull the freshly-saved brand from the server (the inline overlay is
  // gone, so the preview reflects the persisted brand exactly). onLoad re-applies
  // the now-empty draft + fonts.
  useEffect(
    () =>
      subscribeBrandPreviewReload(() => {
        frameRef.current?.contentWindow?.location.reload();
        savedRef.current?.contentWindow?.location.reload();
      }),
    [],
  );

  // Mirror one frame's scroll onto the other so the diff seam lines up. clip-path
  // passes pointer events through to whatever is painted underneath, so the user
  // can scroll on either side of the divider; either pane can be the source.
  const mirrorScroll = useCallback((from: "draft" | "saved") => {
    const to = from === "draft" ? "saved" : "draft";
    const fromWin = (from === "draft" ? frameRef : savedRef).current?.contentWindow;
    const toWin = (to === "draft" ? frameRef : savedRef).current?.contentWindow;
    if (!fromWin || !toWin) return;
    const y = fromWin.scrollY;
    if (echoY.current[from] === y) return; // this event is the echo of our own write — ignore
    toWin.scrollTo(fromWin.scrollX, y);
    // Record where `to` actually landed (scrollTo clamps to its own height, which
    // can differ when a density/size token changes the layout) so its upcoming
    // scroll event is recognised as the echo and not bounced back.
    echoY.current[to] = toWin.scrollY;
  }, []);

  // The draft frame reloads with the saved brand; re-apply the working diff +
  // fonts on top so the preview survives navigation/reload within the demo page.
  const onLoad = useCallback(() => {
    applied.current = new Set();
    apply(getBrandOverrides());
    syncFonts();
    // Each (re)load is a fresh document; following a link would navigate the
    // frame off /demo/brand and lose the live override overlay. Block it.
    interceptPreviewLinks(frameRef.current?.contentDocument);
    injectPreviewScrollbar(frameRef.current?.contentDocument);
    neutralizePreviewTabbing(frameRef.current?.contentDocument);
    const win = frameRef.current?.contentWindow;
    if (win) win.addEventListener("scroll", () => mirrorScroll("draft"), { passive: true });
  }, [apply, syncFonts, mirrorScroll]);

  // The saved (back) frame: a clean render of the server brand — no overrides.
  // Snap it to the draft's current scroll on load so the two start aligned.
  const onSavedLoad = useCallback(() => {
    const doc = savedRef.current?.contentDocument;
    interceptPreviewLinks(doc);
    injectPreviewScrollbar(doc);
    neutralizePreviewTabbing(doc);
    const win = savedRef.current?.contentWindow;
    const draft = frameRef.current?.contentWindow;
    if (win && draft) {
      win.scrollTo(draft.scrollX, draft.scrollY);
      echoY.current.saved = win.scrollY; // suppress the echo from this initial align
    }
    if (win) win.addEventListener("scroll", () => mirrorScroll("saved"), { passive: true });
  }, [mirrorScroll]);

  const startDrag = useCallback(() => setDragging(true), []);
  const endDrag = useCallback(() => setDragging(false), []);
  const onOverlayMove = useCallback((e: React.PointerEvent) => {
    const rect = stageRef.current?.getBoundingClientRect();
    if (!rect || rect.width === 0) return;
    setPos(clampPos(((e.clientX - rect.left) / rect.width) * 100));
  }, []);

  // Keyboard nudge for the divider so the diff is operable without a pointer.
  const onHandleKey = useCallback((e: React.KeyboardEvent) => {
    const step = e.shiftKey ? 10 : 2;
    if (e.key === "ArrowLeft") setPos((p) => clampPos(p - step));
    else if (e.key === "ArrowRight") setPos((p) => clampPos(p + step));
    else if (e.key === "Home") setPos(MIN_POS);
    else if (e.key === "End") setPos(MAX_POS);
    else return;
    e.preventDefault();
  }, []);

  const toggleCompare = useCallback(() => {
    setCompare((c) => {
      if (!c) setPos(50); // re-centre each time compare is entered
      return !c;
    });
  }, []);

  return (
    <div className="ain-preview" data-testid="studio-preview" data-studio="design_system">
      <PanelBar
        title="Live preview"
        actions={
          <>
            <Button
              size="sm"
              className="ain-preview__compare"
              onClick={toggleCompare}
              disabled={!hasDiff}
              pressed={compare}
              title={
                hasDiff
                  ? "Compare your unsaved changes against the saved brand"
                  : "No unsaved changes to compare"
              }
            >
              Compare
            </Button>
            <a className="ain-preview__open" href="/demo/brand" target="_blank" rel="noreferrer">
              Open
              <NewTabMark />
            </a>
          </>
        }
      />
      {/* The stage is the iframe's positioning context: `.ain-preview__frame`
          is `position: absolute; inset: 0` (a contract shared with the
          double-buffered page preview), so without this `position: relative`
          wrapper the iframe escapes to fill the whole app and swallows every
          click — the studio looks frozen. In compare mode a second (saved)
          frame stacks underneath and the draft frame on top is clipped. */}
      <div className="ain-preview__stage" ref={stageRef}>
        {compare && (
          <iframe
            ref={savedRef}
            className="ain-preview__frame is-shown"
            src="/demo/brand"
            title="Saved brand"
            onLoad={onSavedLoad}
          />
        )}
        <iframe
          ref={frameRef}
          className="ain-preview__frame is-shown"
          src="/demo/brand"
          title="Brand preview"
          onLoad={onLoad}
          style={compare ? { clipPath: `inset(0 0 0 ${pos}%)` } : undefined}
        />
        {compare && (
          <>
            <span className="ain-preview__tag ain-preview__tag--saved">Saved</span>
            <span className="ain-preview__tag ain-preview__tag--draft">Draft</span>
            <div className="ain-preview__divider" style={{ left: `${pos}%` }}>
              <button
                type="button"
                className="ain-preview__handle"
                onPointerDown={startDrag}
                onKeyDown={onHandleKey}
                role="slider"
                aria-label="Compare divider: drag to wipe between saved and draft"
                aria-orientation="horizontal"
                aria-valuemin={0}
                aria-valuemax={100}
                aria-valuenow={Math.round(pos)}
              >
                <ArrowLeftRightIcon />
              </button>
            </div>
            {/* While dragging, an overlay above both frames captures pointer
                moves — without it the iframes swallow the events and the drag
                stalls the moment the cursor crosses a frame. */}
            {dragging && (
              <div
                className="ain-preview__overlay"
                onPointerMove={onOverlayMove}
                onPointerUp={endDrag}
                onPointerLeave={endDrag}
              />
            )}
          </>
        )}
      </div>
    </div>
  );
}
