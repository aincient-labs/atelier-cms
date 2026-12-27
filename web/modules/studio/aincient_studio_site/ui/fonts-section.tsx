import { useState } from "react";
import { Button, Notice, ShieldCheckIcon } from "@console/kit";
import { ask, apiUrl, fieldAnchorId, reloadChromePreview, useOldFontsFrozen, type ChromeManifest } from "@console/sdk";

/**
 * Brand fonts (DECISIONS 0663): every font comes from this site, so there is
 * nothing to choose here. The section says where each font stands, and offers
 * another try for one that could not be downloaded. Own state + API; nothing
 * here touches the chrome draft or its Publish.
 */

type Privacy = ChromeManifest["privacy"];

const STATE_COPY: Record<string, string> = {
  bundled: "Ships with Atelier",
  downloaded: "Downloaded to this site",
  failed: "Not on this site yet",
  missing: "Not on this site yet",
};

export function FontsSection({ privacy: initial }: { privacy: Privacy }) {
  const [privacy, setPrivacy] = useState(initial);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const oldFrozen = useOldFontsFrozen();
  const fonts = privacy.fonts ?? [];
  const missing = fonts.filter((f) => f.state === "failed" || f.state === "missing");

  const retry = async () => {
    setBusy(true);
    setError(null);
    try {
      const data = await ask<{ privacy: Privacy }>(apiUrl("/chrome/fonts/retry"), { method: "POST", limit: "long" });
      setPrivacy(data.privacy);
      reloadChromePreview();
    } catch (e) {
      setError(`Couldn’t try again: ${e instanceof Error ? e.message : e}`);
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="ain-field" id={fieldAnchorId("privacy.fonts")}>
      <span className="ain-field__label">
        <span className="ain-field__labeltext">Brand fonts</span>
      </span>
      <p className="ain-studio__groupnote">
        Visitors get every font from this site, never from Google. A font that doesn’t ship with
        Atelier is downloaded once, when you publish it.
      </p>
      {fonts.length > 0 && (
        <ul className="ain-settings-fonts">
          {fonts.map((f) => (
            <li key={f.name}>
              <span>{f.name}</span>
              <span className="ain-settings-fonts__state">{STATE_COPY[f.state] ?? f.state}</span>
            </li>
          ))}
        </ul>
      )}
      {oldFrozen && (
        <Notice tone="warning">
          Your visitors still get a frozen copy from before this was so: it can load fonts from Google. Freeze the
          site again under Snapshots.
        </Notice>
      )}
      {missing.length > 0 && (
        <Notice tone="warning">
          {missing.map((f) => f.reason || `“${f.name}” has not been downloaded yet.`).join(" ")} Visitors
          see another font until it arrives. Atelier also tries again by itself.
        </Notice>
      )}
      {error && <Notice tone="error">{error}</Notice>}
      {missing.length > 0 && (
        <div>
          <Button onClick={() => void retry()} disabled={busy}>
            {busy ? "Trying again…" : "Try again"}
          </Button>
        </div>
      )}
      <p className="ain-globals__consent-status" data-active={privacy.banner_active || undefined}>
        <ShieldCheckIcon />{" "}
        {privacy.banner_active
          ? "Consent banner shown: your analytics service asks visitors first."
          : "No consent banner: nothing third-party loads from your public pages."}
      </p>
    </div>
  );
}
