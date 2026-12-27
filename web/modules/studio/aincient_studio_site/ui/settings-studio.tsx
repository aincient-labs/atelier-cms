import { useEffect, useId, useMemo } from "react";
import { PanelBar, StudioActionsPortal, DraftActions, XIcon, useStudioUI, IconButton, Notice, StudioStatus, StudioMessages, FailedState, LoadingState, useRailInert } from "@console/kit";
import { HandsOnMarker, fieldAnchorId, focusStudioField, requestedFieldAnchor, type ChromeDraft, FrozenNote } from "@console/sdk";
import { useChromeStudio } from "./chrome-studio";
import { SnapshotsSection } from "./snapshots-section";
import { ExamplesSection } from "./examples-section";
import { ManagersSection } from "./managers-section";
import { AnalyticsSection } from "./analytics-section";
import { FontsSection } from "./fonts-section";

/**
 * The Settings studio (DECISIONS 0372): the operator settings that belong to
 * neither Identity nor Navigation & Pages — the site email, and where the brand
 * fonts stand. Split out of the old Globals studio.
 *
 * It shares the chrome draft store + the live chrome preview with the other two
 * chrome surfaces (only one studio is mounted at a time; each re-seeds from the
 * manifest), but COUNTS and PUBLISHES only its own slice, `mail`. The Publish
 * therefore sends a partial `{identity:{site:{mail}}}` to /atelier/chrome/save,
 * which merges by provided key, so it can never clobber the menus / routing / logo / identity the other
 * surfaces own.
 */

/** The changed-field count for this surface (mail). */
function countDirty(base: ChromeDraft, draft: ChromeDraft): number {
  let n = 0;
  if ((draft.identity.site?.mail ?? "") !== (base.identity.site?.mail ?? "")) n++;
  return n;
}

export function SettingsStudio({ onClose }: { onClose: () => void }) {
  // Off-screen sheet (≤1099px, closed) → out of the tab order (audit N1).
  const railInert = useRailInert();
  const { closeSheets } = useStudioUI();
  const mailId = useId();
  const { manifest, missing, draft, baseline, publishing, error, notice, meanwhile, change, discard, step, send } = useChromeStudio();

  // Land the operator ON a requested field (Phase 3 deep-link `?field=site.mail`).
  useEffect(() => {
    if (!draft) return;
    const key = requestedFieldAnchor();
    if (key) focusStudioField(key);
  }, [draft]);

  const dirty = useMemo(
    () => (baseline && draft ? countDirty(baseline, draft) : 0),
    [baseline, draft],
  );

  const setMail = (mail: string) => change((next) => void (next.identity.site = { ...next.identity.site, mail }));

  // Only this surface's slice: mail.
  const publish = () =>
    step("Couldn’t publish", async () => {
      if (draft) await send({ identity: { site: { mail: draft.identity.site.mail } } }, draft, () => "Settings published to the live site.");
    });

  return (
    <div className="ain-studio__rail" data-testid="studio-rail" inert={railInert} data-studio="settings">
      <StudioActionsPortal>
        <DraftActions
          dirty={dirty}
          publishing={publishing}
          canPublish={!!manifest}
          onDiscard={() => discard((next, saved) => void (next.identity.site.mail = saved.identity.site.mail))}
          onPublish={() => void publish()}
          discardTitle="Discard draft — revert to the saved settings"
          publishTitle="Publish the settings to the live site"
        />
        <IconButton
          label="Close Settings"
          className="ain-topbar__leave"
          title="Leave Settings"
          onClick={onClose}
        >
          <XIcon />
        </IconButton>
      </StudioActionsPortal>

      <PanelBar
        title="Settings"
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

      <StudioStatus dirty={dirty > 0 && <>{dirty} unsaved change{dirty === 1 ? "" : "s"} · preview only</>} saved={notice && <>{notice}<FrozenNote here /></>}>
        {manifest && "Matches the saved settings"}
      </StudioStatus>

      <StudioMessages>
        {error && <Notice tone="error" panel>{error}</Notice>}
        {meanwhile && <Notice tone="warning">{meanwhile}</Notice>}
      </StudioMessages>
      {missing && <FailedState {...missing}>The settings could not be loaded.</FailedState>}
      {!manifest && !missing && <LoadingState variant="fields" label="Loading settings" />}

      {manifest && draft && (
        <div className="ain-studio__groups">
          <div className="ain-globals__panel">
            <div className="ain-field" id={fieldAnchorId("site.mail")}>
              <label className="ain-field__label" htmlFor={mailId}>
                <HandsOnMarker reachKey="site.mail" />
                <span className="ain-field__labeltext">Site email</span>
              </label>
              <input
                id={mailId}
                className="ain-field__input"
                type="text"
                value={draft.identity.site.mail}
                placeholder="Where system mail (password resets, notifications) comes from"
                onChange={(e) => setMail(e.target.value)}
              />
            </div>

            <FontsSection privacy={manifest.privacy} />
          </div>

          {/* Analytics (DECISIONS 0550) — the owner's own provider; renders
              nothing without the restricted permission. Own state + Save. */}
          <AnalyticsSection />

          {/* Freeze & Live (DECISIONS 0416) — owns its own state + API; nothing
              here touches the chrome draft or the Publish above. */}
          <SnapshotsSection />

          {/* Example content (DECISIONS 0441) — "Clear examples"; renders nothing
              unless a studio's examples are still present. Own state + API. */}
          <ExamplesSection />

          {/* Managers (Manager Instances M4) — renders nothing unless this
              site runs the engine. Own state + API; nothing here pairs. */}
          <ManagersSection />
        </div>
      )}
    </div>
  );
}
