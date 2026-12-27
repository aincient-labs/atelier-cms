import { useEffect, useRef, useState, type ReactNode } from "react";
import {
  subscribePageDraft,
  subscribePreviewReload,
  subscribePageLoad,
  subscribePageNode,
  getPageDraft,
  getPageUrl,
  getPageKind,
  getPageNode,
  getPageLang,
  getAuthoringNew,
  getPageBaseline,
  subscribePageBaseline,
  setSelectedSection,
  getSelectedSection,
  subscribeSelectedSection,
  type PageSchema,
} from "./page-state";
import {
  interceptPreviewLinks,
  interceptPreviewClicks,
  injectPreviewScrollbar,
  injectSelectionStyles,
  neutralizePreviewTabbing,
  paintSelection,
} from "./preview-nav";
import { ComposingState } from "./kit/composing-state";
import { EmptyState } from "./kit/empty-state";
import { Notice } from "./kit/notice";
import { PanelBar } from "./kit/panel-bar";
import { NewTabMark } from "./kit/new-tab";
import { SegmentedControl } from "./kit/segmented";
import { cx } from "./kit/cx";
import { ContentBrowser } from "./content-browser";
import { PresencePreview } from "./presence-preview";
import { WhoIsWriting, WhoNews, useWhoIsHere } from "./who-is-writing";
import { useFacet } from "./page-facet";
import { activeStudioKey } from "./flow";
import { consoleNav } from "./console-nav";
import { useStudioPhase } from "./console-phase";
import { requestNewPage } from "./new-page-request";
import { openPageInPlace } from "./url-sync";
import { apiUrl } from "./console-config";
import { usePreviewLayers } from "./preview-render";

/**
 * The live page preview: an iframe whose `srcdoc` is the chrome-less HTML the
 * server renders from the current draft schema. Unlike the brand preview (which
 * reskins a fixed demo page live with inline CSS vars), a page is a full
 * re-render — every draft change re-POSTs the schema to the stateless
 * /atelier/page/preview endpoint and renders the returned HTML.
 *
 * Re-rendering is DOUBLE-BUFFERED: instead of swapping `srcdoc` on one iframe
 * (which tears the document down — a white blink, and the scroll jumps to top),
 * we mount the new HTML in a second iframe stacked on top at opacity 0, wait for
 * its `load`, copy the outgoing frame's scroll position onto it, then crossfade
 * it in and drop the old one. The result: no blink, and the viewer stays put
 * where they were reading. Two iframes never collide — each is its own document,
 * so duplicate ids/styles are isolated, and the preview runs no stateful logic
 * of its own, so a brief overlap of two frames is harmless.
 *
 * `srcdoc` (not `src`) means the preview inherits the parent's origin, so
 * reading/writing the frame's `scrollY` is same-origin-allowed. Links, though,
 * are NOT inert — srcdoc resolves hrefs against the parent's URL, so a click
 * would navigate the frame and lose the unsaved draft; `interceptPreviewLinks`
 * (wired in each layer's onLoad) cancels anchor navigation and surfaces a modal.
 * The render is debounced so dragging a value or the agent emitting several ops
 * doesn't fire a request per keystroke.
 */
const PREVIEW_URL = apiUrl("/page/preview");

/**
 * A second way to look at the open page, contributed by a studio (DECISIONS
 * 0453, S3): the preview bar offers "Page" plus each lens, and an active lens
 * paints over the rendered page (the page frames stay mounted underneath, so
 * switching back keeps the scroll). `render` gets the working draft and its
 * saved baseline — a lens compares them — and is called again on every draft
 * or baseline change. `count` badges the lens's switch (e.g. findings in it).
 */
export type PreviewLens = {
  id: string;
  label: string;
  count?: number;
  render: (draft: PageSchema | null, base: PageSchema | null) => ReactNode;
};

/** A marker over one section of the rendered page — a studio's annotation
 *  (Checks: a failing or changed section). `section` is the slot id the
 *  preview render stamps as `data-ain-sec`. */
export type PreviewPin = {
  section: string;
  tone: "fail" | "warn" | "fixed" | "changed";
  label: string;
};

/** The lens id of the rendered page itself — always first in the switch. */
export const PAGE_LENS = "page";

/**
 * What a studio adds to the shared preview. All optional: Content passes none
 * and gets the plain preview.
 *  - `lenses` + `lens` / `onLensChange` — the lens switch (controlled when
 *    `lens` is given, so a studio can switch it from its rail);
 *  - `pins` / `onPin` — section markers over the page, outside the iframe (its
 *    inner tab stops stay neutralized, 0199); a pin click reports its section;
 *  - `focus` — scroll the page to a section; `seq` re-fires the same section.
 */
export type PagePreviewProps = {
  lenses?: readonly PreviewLens[];
  lens?: string;
  onLensChange?: (id: string) => void;
  pins?: readonly PreviewPin[];
  onPin?: (section: string) => void;
  focus?: { section: string; seq: number } | null;
};

/** Whether a draft has anything worth rendering (a fresh/empty draft shows the
 *  placeholder instead of an empty chrome shell). */
function hasContent(schema: PageSchema | null): boolean {
  if (!schema) return false;
  if (schema.type === "blog") return true;
  return Array.isArray(schema.sections) && schema.sections.length > 0;
}

export function PagePreview({ lenses, lens, onLensChange, pins, onPin, focus }: PagePreviewProps = {}) {
  // The Presence facet (Content studio, pages only) shows the SEO/social canvas
  // instead of the rendered-page iframe. Gated to Content so switching to Checks
  // (which reuses this preview) always shows the body render.
  const facet = useFacet();
  const shared = useWhoIsHere() !== null;

  // The stacked documents. At rest there's one (the visible front); during an
  // update a second rides on top until it's ready, then the front is dropped.
  const phase = useStudioPhase();
  // On the way out the picture stays what it was: from one page still loading
  // to the next, the list does not flash up in between.
  const loading = useRef(false);
  if (phase !== "leaving") loading.current = phase === "loading";
  const { layers, error, updating, frames, frame, loaded, render, soon } = usePreviewLayers(PREVIEW_URL, () => {
    const schema = getPageDraft();
    if (!hasContent(schema)) return null;
    // The open translation, so internal hrefs preview with the same language
    // prefix + alias the published translation renders (null = source/unborn).
    // The open document (null id = a new draft): the server keeps its stored
    // "No longer offered" sections in the preview, as Save will (0455 P0).
    return { schema, langcode: getPageLang(), doc: { kind: getPageKind(), id: getPageNode() } };
  });
  // The live URL of the saved page, for the "Open ↗" link in the bar. null until
  // the draft has a saved page behind it (a brand-new draft / a block has none).
  // Brand's Open points at a fixed demo page; a page's URL only exists once saved.
  const [openUrl, setOpenUrl] = useState<string | null>(null);
  // Bumped on doc-identity / New changes so the idle empty-state re-evaluates
  // whether to show the content browser (nothing open) vs the build placeholder
  // (a deliberate New). The values it reads (getPageNode/getAuthoringNew) are
  // module state, not props, so this tick is what forces the re-read.
  const [, setIdleTick] = useState(0);

  // The lens switch: controlled when the studio passes `lens`, else local. A
  // lens id the studio no longer offers falls back to the page.
  const [localLens, setLocalLens] = useState(PAGE_LENS);
  const wantLens = lens ?? localLens;
  const activeLens = lenses?.find((l) => l.id === wantLens) ?? null;
  const chooseLens = (id: string) => {
    if (lens === undefined) setLocalLens(id);
    onLensChange?.(id);
  };
  // A lens reads the draft + baseline at render: re-render on either.
  const [, setLensTick] = useState(0);
  useEffect(() => {
    if (!activeLens) return;
    const bump = () => setLensTick((t) => t + 1);
    const offDraft = subscribePageDraft(bump);
    const offBase = subscribePageBaseline(bump);
    return () => {
      offDraft();
      offBase();
    };
  }, [activeLens]);

  // Whatever is in the store on mount, then its changes (studio edit or agent op).
  useEffect(() => {
    render();
    return subscribePageDraft(soon);
  }, [render, soon]);

  // After a Publish the draft equals the saved page; re-render so the preview
  // stays authoritative (mirrors brand's reload contract).
  useEffect(() => subscribePreviewReload(render), [render]);

  // Repaint the selection outline live when it changes (click-to-focus). Paints
  // every mounted frame — harmless on the outgoing one mid-crossfade, and the
  // incoming one also paints from onLoad, so whichever wins shows the outline.
  useEffect(
    () =>
      subscribeSelectedSection((id) => {
        for (const el of frames.current.values()) paintSelection(el.contentDocument, id);
      }),
    [],
  );

  // `focus`: scroll the front page frame to a section (a row picked in a
  // studio's rail). The frame's own document scrolls; the console never does.
  const frontKey = [...layers].reverse().find((l) => l.shown)?.key ?? null;
  useEffect(() => {
    if (!focus || frontKey === null) return;
    const doc = frames.current.get(frontKey)?.contentDocument;
    sectionBox(doc, focus.section)?.scrollIntoView({ behavior: "smooth", block: "start" });
    // Only a new focus scrolls — a re-render carries the scroll over by itself.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [focus?.section, focus?.seq]);

  // Re-evaluate the idle empty-state (browser vs build placeholder) when the open
  // document or the authoring-new intent changes.
  useEffect(() => {
    const bump = () => setIdleTick((t) => t + 1);
    const unsubNode = subscribePageNode(bump);
    const unsubLoad = subscribePageLoad(bump);
    return () => {
      unsubNode();
      unsubLoad();
    };
  }, []);

  // Track the saved page's URL for the "Open ↗" link. It changes when a page is
  // loaded/switched (page-load) and when a first Publish mints one (reload). A
  // block has no standalone page, so only a `page` draft ever shows the link.
  useEffect(() => {
    const refresh = () => setOpenUrl(getPageKind() === "page" ? getPageUrl() : null);
    refresh();
    const unsubLoad = subscribePageLoad(refresh);
    const unsubReload = subscribePreviewReload(refresh);
    return () => {
      unsubLoad();
      unsubReload();
    };
  }, []);

  // Presence facet: swap the rendered-page iframe for the SEO/social canvas.
  // Only in Content and only with a page open (the switch is offered nowhere
  // else); otherwise fall through to the body render below.
  if (
    facet === "presence" &&
    activeStudioKey() === "content" &&
    getPageKind() === "page" &&
    (getPageNode() !== null || hasContent(getPageDraft()))
  ) {
    return <PresencePreview />;
  }

  return (
    <div className="ain-preview" data-testid="studio-preview" data-studio="content">
      <PanelBar
        title={updating ? "Updating preview…" : "Live preview · unsaved draft"}
        className={cx(lenses?.length ? "ain-panelbar--lensed" : null, shared && "ain-panelbar--who")}
        actions={
          lenses?.length || openUrl || shared ? (
            <>
              <WhoIsWriting />
              {lenses && lenses.length > 0 && (
                <SegmentedControl
                  className="ain-preview__lenses"
                  label="Preview lens"
                  value={activeLens?.id ?? PAGE_LENS}
                  onChange={chooseLens}
                  options={[
                    { value: PAGE_LENS, label: "Page" },
                    ...lenses.map((l) => ({
                      value: l.id,
                      label: (
                        <>
                          {l.label}
                          {l.count ? <span className="ain-preview__lenscount">{l.count}</span> : null}
                        </>
                      ),
                    })),
                  ]}
                />
              )}
              {openUrl && (
                <a className="ain-preview__open" href={openUrl} target="_blank" rel="noreferrer">
                  Open
                  <NewTabMark />
                </a>
              )}
            </>
          ) : undefined
        }
      />
      <WhoNews />
      <div
        className={`ain-preview__progress${updating ? " is-active" : ""}`}
        aria-hidden="true"
      />
      {error ? (
        <Notice tone="error" panel>{error}</Notice>
      ) : layers.length === 0 && (loading.current || (updating && hasContent(getPageDraft()))) ? (
        // A page is on its way (being fetched, or its first render requested):
        // the composing wireframe, not the listing or an empty placeholder.
        <ComposingState bare header className="ain-preview__composing-full" label="Rendering the page" />
      ) : layers.length === 0 ? (
        // Idle (nothing open, no deliberate New) → browse + pick a page from the
        // canvas. Mid-build / a deliberate New / an opened-but-empty page → the
        // "build it" placeholder, so the directory doesn't bury the intent.
        // In Checks the same canvas picks a page to audit: the pick sets the
        // audit node (the ChecksStudio rail loads the draft for THIS preview +
        // runs the audit) — and there's no "New" (you audit existing pages).
        getPageNode() === null && !getAuthoringNew() ? (
          activeStudioKey() === "checks" ? (
            // Pick a page to audit → enter its audit room (the machine sets the
            // audit node; the ChecksStudio rail loads the draft + runs the audit).
            <ContentBrowser verb="Check" currentId={getPageNode()} onPick={(id) => consoleNav.enterRoom({ kind: "audit", nid: Number(id) })} />
          ) : (
            <ContentBrowser
              verb="Open"
              currentId={getPageNode()}
              // Open a listed page → enter its Content node room (the machine loads
              // the draft + switches to the room's thread).
              onPick={(id) => openPageInPlace(undefined, id)}
              onNew={() => {
                // Open the birth form (title + TYPE) rather than seeding a draft
                // here. The type is fixed for the life of the page (DECISIONS
                // 0378), so it has to be ASKED — this button used to call
                // startNewPage(), which silently births a landing draft, making
                // a blog post uncreatable for anyone who didn't happen to use
                // the sidebar's `+`. The form mints the node and enters its room.
                requestNewPage();
              }}
            />
          )
        ) : (
          <EmptyState variant="stage" hint="Ask the assistant to build a page, or add a section yourself.">
            Your page preview appears here.
          </EmptyState>
        )
      ) : (
        <div className="ain-preview__stage">
          {layers.map((layer) => (
            <iframe
              key={layer.key}
              ref={frame(layer.key)}
              className={`ain-preview__frame${layer.shown ? " is-shown" : ""}`}
              title="Page preview"
              srcDoc={layer.html}
              onLoad={(e) => {
                const doc = e.currentTarget.contentDocument;
                interceptPreviewLinks(doc);
                // Click-to-focus: a click in the canvas selects its section (the
                // studio opens + scrolls that card); the styles + current paint
                // ride the fresh document so the outline survives re-renders.
                interceptPreviewClicks(doc, (id) => setSelectedSection(id));
                injectSelectionStyles(doc);
                paintSelection(doc, getSelectedSection());
                injectPreviewScrollbar(doc);
                neutralizePreviewTabbing(doc);
                loaded(layer.key);
              }}
            />
          ))}
          {frontKey === null && !activeLens && (
            // The first frame is still loading (it fades in when ready).
            <ComposingState bare header className="ain-preview__composing" label="Rendering the page" />
          )}
          {!activeLens && pins && pins.length > 0 && frontKey !== null && (
            <PreviewPins frame={frames.current.get(frontKey) ?? null} frameKey={frontKey} pins={pins} onPin={onPin} />
          )}
          {activeLens && (
            <div className="ain-preview__lens" data-lens={activeLens.id}>
              {activeLens.render(getPageDraft(), getPageBaseline())}
            </div>
          )}
        </div>
      )}
    </div>
  );
}

/**
 * A section's first painted box in a preview document. The `[data-ain-sec]`
 * wrapper is `display: contents` (no box of its own), so position and scroll
 * read its first element child.
 */
function sectionBox(doc: Document | null | undefined, id: string): Element | null {
  const wrap = doc?.querySelector(`[data-ain-sec="${CSS.escape(id)}"]`);
  return wrap?.firstElementChild ?? null;
}

/** Height of one pin, for clamping it inside the stage. */
const PIN_H = 22;

/**
 * The pins over the front page frame: one per section, at the section's top
 * edge, following the frame's scroll. A pin whose section is scrolled out of
 * view is dropped (the rail lists everything). The pins are console buttons
 * OVER the iframe, never inside it; they stay out of the tab order — the rail
 * is the keyboard path to the same rows — and the click reports the section.
 */
function PreviewPins({
  frame,
  frameKey,
  pins,
  onPin,
}: {
  frame: HTMLIFrameElement | null;
  frameKey: number;
  pins: readonly PreviewPin[];
  onPin?: (section: string) => void;
}) {
  const [tops, setTops] = useState<Map<string, number>>(new Map());
  useEffect(() => {
    const win = frame?.contentWindow;
    const doc = frame?.contentDocument;
    if (!win || !doc) return;
    let raf = 0;
    const measure = () => {
      raf = 0;
      const h = win.innerHeight;
      const next = new Map<string, number>();
      for (const pin of pins) {
        const r = sectionBox(doc, pin.section)?.getBoundingClientRect();
        if (!r || r.bottom <= 0 || r.top >= h) continue;
        next.set(pin.section, Math.min(Math.max(r.top, 0), h - PIN_H) + 8);
      }
      setTops(next);
    };
    const schedule = () => {
      if (!raf) raf = win.requestAnimationFrame(measure);
    };
    measure();
    win.addEventListener("scroll", schedule, { passive: true });
    win.addEventListener("resize", schedule);
    return () => {
      win.removeEventListener("scroll", schedule);
      win.removeEventListener("resize", schedule);
      if (raf) win.cancelAnimationFrame(raf);
    };
  }, [frame, frameKey, pins]);

  return (
    <div className="ain-preview__pins" data-testid="preview-pins">
      {pins.map((pin) => {
        const top = tops.get(pin.section);
        if (top === undefined) return null;
        return (
          <button
            key={pin.section}
            type="button"
            tabIndex={-1}
            className="ain-preview__pin"
            data-tone={pin.tone}
            data-section={pin.section}
            style={{ top }}
            onClick={() => onPin?.(pin.section)}
          >
            {pin.label}
          </button>
        );
      })}
    </div>
  );
}
