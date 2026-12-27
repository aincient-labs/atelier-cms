import { useEffect, useId, useMemo, useRef, useState, useSyncExternalStore } from "react";
import { PanelBar, ReferenceField, Tabs, StudioActionsPortal, DraftActions, XIcon, useStudioUI, IconButton, Notice, StudioStatus, StudioMessages, FailedState, LoadingState, useRailInert, useWideLayout, invalidatePageIndex, words } from "@console/kit";
import {
  HandsOnMarker,
  fieldAnchorId,
  focusStudioField,
  takeRequestedFieldAnchor,
  sameChrome,
  takeSavedStructure,
  subscribeChromeDraft,
  type ChromeDraft,
  type ChromeMenuLink,
  type RegistrySetting,
  type StructureDraftItem,
  type StructureMove,
  getSavedStructure,
  FrozenNote,
} from "@console/sdk";
import { MenuEditor } from "./menu-editor";
import { useChromeStudio } from "./chrome-studio";
import { RedirectsLink } from "./room-links";
import { StructureMovesDialog, StructureView, previewStructure, type PageRole } from "./structure-view";
import { sameStructure } from "./structure-tree";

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
  if (!sameChrome(draft.menus.main, base.menus.main)) n++;
  if (!sameChrome(draft.menus.footer, base.menus.footer)) n++;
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
            {words(opt)}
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
  const { manifest, missing, draft, baseline, publishing, error, setError, notice, meanwhile, change, discard, step, send } = useChromeStudio();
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
  const siteStructure = useSyncExternalStore(subscribeChromeDraft, getSavedStructure);
  // The addresses a structure publish would move, while the confirmation is open.
  const [confirmMoves, setConfirmMoves] = useState<{ moves: StructureMove[]; of: ChromeDraft } | null>(null);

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

  const setLayout = (section: "header" | "footer", key: string, value: string | boolean) =>
    change((next) => void (next.chrome[section] = { ...next.chrome[section], [key]: value }));

  const setMenu = (menu: "main" | "footer", links: ChromeMenuLink[]) => change((next) => void (next.menus[menu] = links));

  const setStructureTree = (tree: StructureDraftItem[]) => change((next) => void (next.structure = { tree }));

  const addToHeader = (link: ChromeMenuLink) => change((next) => void (next.menus.main = [...next.menus.main, link]));

  // "Add page here" and the one-time Update addresses saved the structure on the
  // server: it is what the draft's changes sit on now.
  const structureSaved = takeSavedStructure;

  const setRouting = (key: (typeof ROUTING_KEYS)[number], value: string) =>
    change((next) => void (next.identity.site = { ...next.identity.site, [key]: value }));

  // A row's Special page (room:D-02): the page takes `role`, and gives up any
  // other role it held; null takes every role off it.
  const setPageRole = (page: number, role: PageRole | null) =>
    change((next) => {
      const token = `entity:node:${page}`;
      const site = { ...next.identity.site };
      for (const key of ROUTING_KEYS) {
        if (key === role) site[key] = token;
        else if (site[key] === token) site[key] = "";
      }
      next.identity.site = site;
    });

  const save = () =>
    step("Couldn’t publish", async () => {
      if (!draft || !baseline) return;
      // Only this surface's slice, and of it only what changed: arrangement knobs
      // (never the logo knobs), the menus, the routing slots (never `mail`), the
      // structure as the whole tree in order.
      const pick = (section: "header" | "footer") =>
        Object.fromEntries(
          NAV_LAYOUT_KEYS[section].filter((k) => draft.chrome[section]?.[k] !== baseline.chrome[section]?.[k]).map((k) => [k, draft.chrome[section][k]]),
        );
      const menus = (["main", "footer"] as const).filter((menu) => !sameChrome(draft.menus[menu], baseline.menus[menu]));
      const slice = {
        chrome: { header: pick("header"), footer: pick("footer") },
        identity: { site: Object.fromEntries(ROUTING_KEYS.filter((k) => draft.identity.site[k] !== baseline.identity.site[k]).map((k) => [k, draft.identity.site[k]])) },
        ...(menus.length > 0 ? { menus: Object.fromEntries(menus.map((menu) => [menu, draft.menus[menu]])) } : {}),
        ...(structureDirty && draft.structure ? { structure: draft.structure } : {}),
      };
      await send(slice, draft, (moved) =>
        moved > 0 ? (
          <>
            Published to the live site. {moved === 1 ? "One address moved" : `${moved} addresses moved`}; the old{" "}
            {moved === 1 ? "address redirects" : "addresses redirect"} to the new. <RedirectsLink />
          </>
        ) : (
          "Published to the live site."
        ),
      );
      // The structure may have moved, added or renamed pages: page pickers re-read.
      invalidatePageIndex();
    });

  // Publish (D-03): when the structure changed, first ask what it would move.
  // A refused segment stops here; moved addresses need a confirmation.
  const publish = async () => {
    if (!draft) return;
    if (structureDirty && draft.structure) {
      const { tree } = draft.structure;
      let clear = false;
      await step("Couldn’t check the address changes", async () => {
        const check = await previewStructure(tree);
        if (check.error) setError(check.error);
        else if ((check.moves ?? []).length > 0) setConfirmMoves({ moves: check.moves, of: draft });
        else clear = true;
      });
      if (!clear) return;
    }
    await save();
  };

  // Only this surface's slice: what is unsaved in Settings and of the brand stays.
  const discardNavigation = () =>
    discard((next, saved) => {
      for (const section of ["header", "footer"] as const) {
        for (const key of NAV_LAYOUT_KEYS[section]) {
          if (key in saved.chrome[section]) next.chrome[section][key] = saved.chrome[section][key];
          else delete next.chrome[section][key];
        }
      }
      for (const key of ROUTING_KEYS) next.identity.site[key] = saved.identity.site[key];
      next.menus = saved.menus;
      next.structure = saved.structure;
    });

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
          canPublish={!!manifest}
          onDiscard={discardNavigation}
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

      <StudioStatus dirty={dirty > 0 && <>{dirty} unsaved change{dirty === 1 ? "" : "s"} · preview only</>} saved={notice && <>{notice}<FrozenNote /></>}>
        {manifest && "Matches the saved chrome"}
      </StudioStatus>

      <StudioMessages>
        {error && <Notice tone="error" panel>{error}</Notice>}
        {meanwhile && <Notice tone="warning">{meanwhile}</Notice>}
      </StudioMessages>
      {missing && <FailedState {...missing}>The navigation could not be loaded.</FailedState>}
      {!manifest && !missing && <LoadingState variant="fields" label="Loading navigation" />}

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
                      onPageAdded={(added) => structureSaved(added.structure)}
                      onStructureReplaced={structureSaved}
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
            moves={confirmMoves?.moves ?? null}
            onCancel={() => setConfirmMoves(null)}
            onConfirm={() => {
              setConfirmMoves(null);
              // Changed under the question: other addresses may move now.
              void (confirmMoves?.of === draft ? save() : publish());
            }}
          />
        </>
      )}
    </div>
  );
}
