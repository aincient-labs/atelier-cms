import { useCallback, useEffect, useId, useMemo, useRef, useState } from "react";
import type { ReactNode } from "react";
import { PanelBar, ReferenceField, Tabs, StudioActionsPortal, DraftActions, XIcon, useStudioUI, IconButton, Notice, StudioStatus, LoadingState, useRailInert, useWideLayout, invalidatePageIndex } from "@console/kit";
import {
  HandsOnMarker,
  apiUrl,
  cloneChromeDraft,
  fieldAnchorId,
  focusStudioField,
  getChromeDraft,
  offerWrapup,
  reloadChromePreview,
  takeRequestedFieldAnchor,
  seedChromeDraft,
  setChromeDraft,
  subscribeChromeDraft,
  subscribeChromeReset,
  titleCase,
  useConsoleChat,
  type ChromeDraft,
  type ChromeManifest,
  type ChromeMenuLink,
  type RegistrySetting,
  type SiteStructure,
  type StructureDraftItem,
  type StructureMove,
} from "@console/sdk";
import { MenuEditor } from "./menu-editor";
import { RedirectsLink } from "./room-links";
import { StructureMovesDialog, StructureView, previewStructure, type AddedPage, type PageRole } from "./structure-view";
import { appendPage, sameStructure, seedStructure } from "./structure-tree";

/**
 * The Navigation & Pages studio (machine id `globals`; DECISIONS 0372).
 *
 * Three views: Structure (every page in one tree — addresses, order, Add
 * page), Header and footer, and Special pages (front/404/403; owner,
 * 2026-12-11; a page's role can also be set on its opened row).
 * Redirects left for a room of their own in 0.38.0 (DECISIONS 0560, room:D-03).
 *
 * What's left of the old Globals studio after the identity half moved to Identity
 * (design_system) and email/privacy to Settings: the two chrome MENUS (main +
 * footer), the front/404/403 page ROUTING, and the header/footer ARRANGEMENT
 * knobs (sticky, nav alignment, footer layout, show tagline/credit). The logo
 * layout knobs (`logo_position`, `logo_size`) went WITH the logo to Identity, so
 * they're filtered out of the arrangement lists here.
 *
 * One rail, one draft: every edit writes the whole draft into globals-state, which
 * the live preview (a server re-render) subscribes to. Nothing is live until
 * Publish, which sends ONLY this surface's slice to /atelier/chrome/save — the
 * save merges by provided key, so the omitted identity/logo/settings fields the
 * other two surfaces own are never touched.
 */

const MANIFEST_URL = apiUrl("/chrome/manifest");
const SAVE_URL = apiUrl("/chrome/save");

/** The header/footer arrangement keys THIS surface owns (the logo knobs
 *  `logo_position` / `logo_size` moved to Identity). */
const NAV_LAYOUT_KEYS: Record<"header" | "footer", string[]> = {
  header: ["sticky", "nav_alignment", "breadcrumbs"],
  footer: ["layout", "show_tagline", "show_credit"],
};

/** The page-routing slots this surface owns (front/404/403 — NOT `mail`). */
const ROUTING_KEYS = ["front", "page_404", "page_403"] as const;

type Tab = "structure" | "chrome" | "special";

/** The number of changed fields vs the saved baseline (drives the dirty badge).
 *  Scoped to THIS surface: arrangement knobs, menus, and the routing slots. */
function countDirty(base: ChromeDraft, draft: ChromeDraft): number {
  let n = 0;
  for (const section of ["header", "footer"] as const) {
    for (const key of NAV_LAYOUT_KEYS[section]) {
      if ((draft.chrome[section]?.[key]) !== (base.chrome[section]?.[key])) n++;
    }
  }
  if (JSON.stringify(draft.menus.main) !== JSON.stringify(base.menus.main)) n++;
  if (JSON.stringify(draft.menus.footer) !== JSON.stringify(base.menus.footer)) n++;
  for (const key of ROUTING_KEYS) {
    if ((draft.identity.site?.[key] ?? "") !== (base.identity.site?.[key] ?? "")) n++;
  }
  if (!sameStructure(base.structure, draft.structure)) n++;
  return n;
}

/** One header/footer layout setting (an enum select or a boolean checkbox). */
function LayoutControl({
  def,
  value,
  onChange,
}: {
  def: RegistrySetting;
  value: string | boolean | undefined;
  onChange: (v: string | boolean) => void;
}) {
  const id = useId();
  if (def.type === "bool") {
    return (
      <label className="ain-field ain-field--check">
        <input
          className="ain-field__checkbox"
          type="checkbox"
          checked={value === undefined ? !!def.default : !!value}
          onChange={(e) => onChange(e.target.checked)}
        />
        <span className="ain-field__label">{def.label}</span>
      </label>
    );
  }
  return (
    <div className="ain-field">
      <label className="ain-field__label" htmlFor={id}>
        {def.label}
      </label>
      <select
        id={id}
        className="ain-field__input"
        value={String(value ?? def.default)}
        onChange={(e) => onChange(e.target.value)}
      >
        {(def.enum ?? []).map((opt) => (
          <option key={opt} value={opt}>
            {titleCase(opt)}
          </option>
        ))}
      </select>
    </div>
  );
}

export function GlobalsStudio({ onClose }: { onClose: () => void }) {
  // Off-screen sheet (≤1099px, closed) → out of the tab order (audit N1).
  const railInert = useRailInert();
  const { closeSheets } = useStudioUI();
  const runtime = useConsoleChat();
  const [manifest, setManifest] = useState<ChromeManifest | null>(null);
  const [baseline, setBaseline] = useState<ChromeDraft | null>(null);
  const [draft, setDraft] = useState<ChromeDraft | null>(null);
  // The field this mount was asked to land on — a cold `?field=` link or an
  // in-place hop's requestStudioField() (Content's "Review in Navigation") —
  // taken once, so a later remount doesn't re-land on an old request.
  const [requestedField] = useState(() => takeRequestedFieldAnchor());
  // Structure opens first; a deep link to a menu lands on Header and footer.
  const [tab, setTab] = useState<Tab>(() => {
    const field = requestedField ?? "";
    return field.startsWith("menus.") ? "chrome" : field.startsWith("site.") ? "special" : "structure";
  });
  // The tree gets the wide layout — chat plus the tree at full width, and no
  // preview (owner, 2026-12-11: it confused more than it showed); Header and
  // footer and Special pages keep the preview + rail.
  const wide = tab === "structure";
  useWideLayout(wide);
  // The manifest's decorated structure (titles, addresses) for display; the
  // draft holds only the tree Publish sends.
  const [siteStructure, setSiteStructure] = useState<SiteStructure | null>(null);
  // The addresses a structure publish would move, while the confirmation is open.
  const [confirmMoves, setConfirmMoves] = useState<StructureMove[] | null>(null);
  const [publishing, setPublishing] = useState(false);
  const [notice, setNotice] = useState<ReactNode>(null);
  const [error, setError] = useState<string | null>(null);
  const lastPushed = useRef<ChromeDraft | null>(null);

  const pushChrome = useCallback((next: ChromeDraft) => {
    lastPushed.current = next;
    setChromeDraft(next);
  }, []);

  useEffect(() => {
    let live = true;
    fetch(MANIFEST_URL, { credentials: "same-origin" })
      .then((r) => (r.ok ? r.json() : Promise.reject(new Error(`HTTP ${r.status}`))))
      .then((data: ChromeManifest) => {
        if (!live) return;
        const seed = seedChromeDraft(data);
        setManifest(data);
        setSiteStructure(data.structure ?? null);
        setBaseline(seed);
        const existing = getChromeDraft();
        if (existing && existing.structure === undefined && seed.structure) {
          // A draft staged before the structure existed: adopt the saved tree.
          const adopted = { ...existing, structure: cloneChromeDraft(seed.structure) };
          setDraft(adopted);
          pushChrome(adopted);
        } else if (existing) {
          setDraft(existing);
          lastPushed.current = existing;
        } else {
          const working = cloneChromeDraft(seed);
          setDraft(working);
          pushChrome(working);
        }
      })
      .catch((e) => live && setError(String(e)));
    return () => {
      live = false;
    };
  }, [pushChrome]);

  // Land the operator ON a requested field (Phase 3 deep-link `?field=menus.main`).
  const landed = useRef(false);
  useEffect(() => {
    if (!draft || !requestedField || landed.current) return;
    landed.current = true;
    // The tab's panel mounts with the draft; retry once for a late render.
    if (!focusStudioField(requestedField)) {
      window.setTimeout(() => focusStudioField(requestedField), 300);
    }
  }, [draft, requestedField]);

  const dirty = useMemo(
    () => (baseline && draft ? countDirty(baseline, draft) : 0),
    [baseline, draft],
  );
  const structureDirty = !!baseline && !!draft && !sameStructure(baseline.structure, draft.structure);

  const update = useCallback(
    (next: ChromeDraft) => {
      setNotice(null);
      setDraft(next);
      pushChrome(next);
    },
    [pushChrome],
  );

  const setLayout = (section: "header" | "footer", key: string, value: string | boolean) => {
    if (!draft) return;
    const next = cloneChromeDraft(draft);
    next.chrome[section] = { ...next.chrome[section], [key]: value };
    update(next);
  };

  const setMenu = (menu: "main" | "footer", links: ChromeMenuLink[]) => {
    if (!draft) return;
    const next = cloneChromeDraft(draft);
    next.menus[menu] = links;
    update(next);
  };

  const setStructureTree = (tree: StructureDraftItem[]) => {
    if (!draft) return;
    const next = cloneChromeDraft(draft);
    next.structure = { tree };
    update(next);
  };

  const addToHeader = (link: ChromeMenuLink) => {
    if (!draft) return;
    const next = cloneChromeDraft(draft);
    next.menus.main = [...next.menus.main, link];
    update(next);
  };

  // "Add page here" already saved the page on the server, under its parent: put
  // it in the baseline AND the draft, so it is neither a change nor lost.
  const pageAdded = (added: AddedPage) => {
    setSiteStructure(added.structure);
    const place = (d: ChromeDraft): ChromeDraft =>
      d.structure ? { ...d, structure: { tree: appendPage(d.structure.tree, added.parent, added.page) } } : d;
    setBaseline((b) => (b ? place(b) : b));
    if (draft) update(place(cloneChromeDraft(draft)));
  };

  // The one-time Update addresses rewrote the saved structure: reseed its slice.
  const structureReplaced = (fresh: SiteStructure) => {
    setSiteStructure(fresh);
    const seeded = seedStructure(fresh);
    setBaseline((b) => (b ? { ...b, structure: seeded } : b));
    if (draft) update({ ...cloneChromeDraft(draft), structure: cloneChromeDraft(seeded) });
  };

  const setRouting = (key: (typeof ROUTING_KEYS)[number], value: string) => {
    if (!draft) return;
    const next = cloneChromeDraft(draft);
    next.identity.site = { ...next.identity.site, [key]: value };
    update(next);
  };

  // A row's Special page (room:D-02): the page takes `role`, and gives up any
  // other role it held; null takes every role off it.
  const setPageRole = (page: number, role: PageRole | null) => {
    if (!draft) return;
    const token = `entity:node:${page}`;
    const next = cloneChromeDraft(draft);
    const site = { ...next.identity.site };
    for (const key of ROUTING_KEYS) {
      if (key === role) site[key] = token;
      else if (site[key] === token) site[key] = "";
    }
    next.identity.site = site;
    update(next);
  };

  const save = useCallback(async () => {
    if (!draft) return;
    setPublishing(true);
    setError(null);
    setNotice(null);
    try {
      // Only this surface's slice — arrangement knobs (never the logo knobs),
      // the two menus, and the routing slots (never `mail`). The chrome save
      // merges by provided key, so the identity/logo/settings fields are safe.
      const pick = (section: "header" | "footer") =>
        Object.fromEntries(
          NAV_LAYOUT_KEYS[section]
            .filter((k) => k in (draft.chrome[section] ?? {}))
            .map((k) => [k, draft.chrome[section][k]]),
        );
      const site = Object.fromEntries(
        ROUTING_KEYS.map((k) => [k, draft.identity.site[k]]),
      );
      const body = {
        chrome: { header: pick("header"), footer: pick("footer") },
        identity: { site },
        menus: draft.menus,
        // The structure only when it changed: the WHOLE tree, in order.
        ...(structureDirty && draft.structure ? { structure: { tree: draft.structure.tree } } : {}),
      };
      const res = await fetch(SAVE_URL, {
        method: "POST",
        credentials: "same-origin",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(body),
      });
      const data = await res.json().catch(() => null);
      if (!res.ok) throw new Error(data?.error ?? `HTTP ${res.status}`);
      // The structure may have moved, added or renamed pages: page pickers re-read.
      invalidatePageIndex();
      const seed = seedChromeDraft(data);
      const working = cloneChromeDraft(seed);
      if (data && "structure" in data) setSiteStructure(data.structure ?? null);
      setBaseline(seed);
      setDraft(working);
      pushChrome(working);
      const moved = Array.isArray(data?.moved) ? data.moved.length : 0;
      setNotice(
        moved > 0 ? (
          <>
            Published to the live site. {moved === 1 ? "One address moved" : `${moved} addresses moved`}; the old{" "}
            {moved === 1 ? "address redirects" : "addresses redirect"} to the new. <RedirectsLink />
          </>
        ) : (
          "Published to the live site."
        ),
      );
      reloadChromePreview();
      offerWrapup(runtime.activeThread().remoteId);
    } catch (e) {
      setError(`Couldn’t publish: ${e instanceof Error ? e.message : e}`);
    } finally {
      setPublishing(false);
    }
  }, [draft, pushChrome, runtime, structureDirty]);

  // Publish (D-03): when the structure changed, first ask what it would move.
  // A refused segment stops here; moved addresses need a confirmation.
  const publish = useCallback(async () => {
    if (!draft) return;
    if (structureDirty && draft.structure) {
      setPublishing(true);
      setError(null);
      setNotice(null);
      try {
        const check = await previewStructure(draft.structure.tree);
        if (check.error) {
          setError(check.error);
          setPublishing(false);
          return;
        }
        if ((check.moves ?? []).length > 0) {
          setConfirmMoves(check.moves);
          setPublishing(false);
          return;
        }
      } catch (e) {
        setError(`Couldn’t check the address changes: ${e instanceof Error ? e.message : e}`);
        setPublishing(false);
        return;
      }
    }
    await save();
  }, [draft, save, structureDirty]);

  const discard = useCallback(() => {
    if (!baseline) return;
    const seed = cloneChromeDraft(baseline);
    setDraft(seed);
    pushChrome(seed);
    setNotice(null);
    setError(null);
  }, [baseline, pushChrome]);

  useEffect(() => {
    const unsubDraft = subscribeChromeDraft((incoming) => {
      if (incoming && incoming !== lastPushed.current) {
        lastPushed.current = incoming;
        setDraft(incoming);
        setNotice(null);
      }
    });
    const unsubReset = subscribeChromeReset(() => discard());
    return () => {
      unsubDraft();
      unsubReset();
    };
  }, [discard]);

  // The arrangement defs THIS surface renders, in registry order, minus the logo
  // knobs that moved to Identity.
  const layoutDefs = (section: "header" | "footer"): RegistrySetting[] =>
    (manifest?.registry[section] ?? []).filter((d) => NAV_LAYOUT_KEYS[section].includes(d.key));

  return (
    <div className="ain-studio__rail" data-testid="studio-rail" inert={railInert} data-studio="globals">
      <StudioActionsPortal>
        <DraftActions
          dirty={dirty}
          publishing={publishing}
          onDiscard={discard}
          onPublish={() => void publish()}
          discardTitle="Discard draft — revert the preview to the saved chrome"
          publishTitle="Publish the draft to the live site"
        />
        <IconButton
          label="Close Navigation & Pages"
          className="ain-topbar__leave"
          title="Leave Navigation & Pages"
          onClick={onClose}
        >
          <XIcon />
        </IconButton>
      </StudioActionsPortal>

      <PanelBar
        title="Navigation & Pages"
        actions={
          <IconButton
            label="Hide editor"
            className="ain-studio__sheetclose"
            onClick={closeSheets}
          >
            <XIcon />
          </IconButton>
        }
      />

      <StudioStatus dirty={dirty > 0 && <>{dirty} unsaved change{dirty === 1 ? "" : "s"} · preview only</>} saved={notice}>
        Matches the saved chrome
      </StudioStatus>

      {error && <Notice tone="error" panel>{error}</Notice>}
      {!manifest && !error && <LoadingState variant="fields" label="Loading navigation" />}

      {manifest && draft && (
        <>
          <Tabs
            className="ain-globals__tabs"
            listClassName="ain-globals__tablist"
            panelClassName="ain-studio__groups"
            label="Navigation & Pages sections"
            value={tab}
            onValueChange={setTab}
            items={[
              {
                value: "structure",
                label: "Structure",
                content: (
                  <div className="ain-globals__panel">
                    <StructureView
                      structure={siteStructure}
                      tree={draft.structure?.tree ?? []}
                      draftChanged={structureDirty}
                      headerLinks={draft.menus.main}
                      roles={draft.identity.site}
                      onChange={setStructureTree}
                      onAddToHeader={addToHeader}
                      onRole={setPageRole}
                      onPageAdded={pageAdded}
                      onStructureReplaced={structureReplaced}
                    />
                  </div>
                ),
              },
              {
                value: "chrome",
                label: "Header and footer",
                content: (
                  <div className="ain-globals__panel">
                    <section className="ain-globals__section" aria-label="Header">
                      <h3 className="ain-studio__subtitle">Header</h3>
                      {layoutDefs("header").map((def) => (
                        <LayoutControl
                          key={def.key}
                          def={def}
                          value={draft.chrome.header[def.key]}
                          onChange={(v) => setLayout("header", def.key, v)}
                        />
                      ))}
                      <div className="ain-studio__subgroup" id={fieldAnchorId("menus.main")}>
                        <h4 className="ain-studio__subtitle">
                          <HandsOnMarker reachKey="menus.main" />
                          Navigation
                        </h4>
                        <p className="ain-studio__groupnote">
                          The header menu (Drupal&apos;s <code>main</code> menu).
                        </p>
                        <MenuEditor
                          links={draft.menus.main}
                          onChange={(links) => setMenu("main", links)}
                          addLabel="Add header link"
                          rootLabel="Header menu"
                        />
                      </div>
                    </section>
                    <section className="ain-globals__section" aria-label="Footer">
                      <h3 className="ain-studio__subtitle">Footer</h3>
                      {layoutDefs("footer").map((def) => (
                        <LayoutControl
                          key={def.key}
                          def={def}
                          value={draft.chrome.footer[def.key]}
                          onChange={(v) => setLayout("footer", def.key, v)}
                        />
                      ))}
                      <div className="ain-studio__subgroup" id={fieldAnchorId("menus.footer")}>
                        <h4 className="ain-studio__subtitle">
                          <HandsOnMarker reachKey="menus.footer" />
                          Navigation
                        </h4>
                        <p className="ain-studio__groupnote">
                          The footer menu (Drupal&apos;s <code>footer</code> menu).
                        </p>
                        <MenuEditor
                          links={draft.menus.footer}
                          onChange={(links) => setMenu("footer", links)}
                          addLabel="Add footer link"
                          rootLabel="Footer menu"
                        />
                      </div>
                    </section>
                  </div>
                ),
              },
              {
                value: "special",
                label: "Special pages",
                content: (
                  <div className="ain-globals__panel">
                    <p className="ain-studio__groupnote">
                      Which page answers each special URL. Anything left empty falls back
                      to the shipped default — set only what you want to own.
                    </p>
                    <div id={fieldAnchorId("site.front")}>
                      <ReferenceField
                        label="Front page"
                        meaning="The page shown at your site’s root URL. Empty = the default front page."
                        value={draft.identity.site.front}
                        onChange={(v) => setRouting("front", typeof v === "string" ? v : "")}
                        types={["node"]}
                        adornment={<HandsOnMarker reachKey="site.front" />}
                        whenUnpublished={
                          <Notice tone="warning">
                            This page isn’t published, so visitors to your site’s address get the
                            access-denied page until you publish it.
                          </Notice>
                        }
                      />
                    </div>
                    <div id={fieldAnchorId("site.page_404")}>
                      <ReferenceField
                        label="Not-found page (404)"
                        meaning="Shown when a visitor hits a URL that doesn’t exist."
                        value={draft.identity.site.page_404}
                        onChange={(v) => setRouting("page_404", typeof v === "string" ? v : "")}
                        types={["node"]}
                        adornment={<HandsOnMarker reachKey="site.page_404" />}
                      />
                    </div>
                    <div id={fieldAnchorId("site.page_403")}>
                      <ReferenceField
                        label="Access-denied page (403)"
                        meaning="Shown when a visitor isn’t allowed to see a page."
                        value={draft.identity.site.page_403}
                        onChange={(v) => setRouting("page_403", typeof v === "string" ? v : "")}
                        types={["node"]}
                        adornment={<HandsOnMarker reachKey="site.page_403" />}
                      />
                    </div>
                  </div>
                ),
              },
            ]}
          />
          <StructureMovesDialog
            moves={confirmMoves}
            onCancel={() => setConfirmMoves(null)}
            onConfirm={() => {
              setConfirmMoves(null);
              void save();
            }}
          />
        </>
      )}
    </div>
  );
}
