import { useCallback, useEffect, useId, useState } from "react";
import { AlertCircleIcon, Button, EyeIcon, FailedState, Field, Notice, PlusIcon, Select, TrashIcon } from "@console/kit";
import { apiUrl, request, type NotOk } from "@console/sdk";

/**
 * Analytics (DECISIONS 0550) — the Settings studio's bring-your-own analytics.
 *
 * The owner connects the provider they already use (Umami, Plausible, Matomo,
 * Google Analytics, PostHog,
 * or a Custom one given as one https script URL plus named data-* attributes).
 * Atelier renders one tag for it on public pages, gated behind the consent
 * banner's Analytics category unless the owner waives that for a cookieless
 * provider. Owner-only (a restricted permission); no assistant capability.
 *
 * Owns its own state and Save, like the sections beside it: nothing here
 * touches the chrome draft or the studio's Publish. The server validates every
 * field and answers per-field errors; this form only shows them.
 */

export type AnalyticsAttribute = { name: string; value: string };

export type AnalyticsSettings = {
  provider: string;
  waive_consent: boolean;
  umami: { script_url: string; website_id: string };
  plausible: { domain: string; script_url: string };
  matomo: { url: string; site_id: string };
  google: { measurement_id: string };
  posthog: { api_key: string; host: string };
  custom: { script_url: string; attributes: AnalyticsAttribute[] };
};

type StateResponse = {
  settings: AnalyticsSettings;
  providers: Record<string, string>;
  waivable: string[];
  plausible_default_script: string;
  max_attributes: number;
  frozen: boolean;
};

type SaveResponse = Partial<StateResponse> & { ok: boolean; error?: string; errors?: Record<string, string> };

const STATE_URL = apiUrl("/analytics");
const SAVE_URL = apiUrl("/analytics/save");

function clone(s: AnalyticsSettings): AnalyticsSettings {
  return JSON.parse(JSON.stringify(s)) as AnalyticsSettings;
}

/** Where to find each provider's values, for the hint under its fields. */
const PROVIDER_HINT: Record<string, string> = {
  umami: "Both values are in Umami's tracking code for your website: the script's src and its data-website-id.",
  plausible: "The domain as you added it in Plausible. Leave the script URL empty for Plausible's own; set it if you host Plausible yourself.",
  matomo: "Your Matomo address and this site's ID, from Matomo's tracking code. Atelier loads Matomo with its own small loader.",
  google: "The Measurement ID of your web data stream, in Google Analytics under Admin, Data streams. Atelier loads Google's tag with its own small loader.",
  posthog: "Your project API key (starts with phc_) and PostHog address, from your PostHog project settings. Leave the address empty for PostHog's EU cloud; use https://us.i.posthog.com for the US cloud, or your own address if you host PostHog yourself.",
  custom: "One https script and the data-* attributes its tracking code needs. No other markup or code is accepted.",
};

export function AnalyticsSection() {
  const labelId = useId();
  const [state, setState] = useState<StateResponse | null>(null);
  const [draft, setDraft] = useState<AnalyticsSettings | null>(null);
  /** Why the settings could not be read. */
  const [missing, setMissing] = useState<NotOk | null>(null);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [notice, setNotice] = useState<string | null>(null);

  const adopt = useCallback((d: Partial<StateResponse> | null | undefined) => {
    if (d && d.settings && d.providers) {
      setState(d as StateResponse);
      setDraft(clone(d.settings));
    }
  }, []);

  const load = useCallback(
    async (signal?: AbortSignal): Promise<void> => {
      const got = await request<StateResponse>(STATE_URL, { signal });
      if (signal?.aborted) return;
      setMissing(got.kind === "ok" ? null : got);
      if (got.kind === "ok") adopt(got.data);
    },
    [adopt],
  );
  useEffect(() => {
    const left = new AbortController();
    void load(left.signal);
    return () => left.abort();
  }, [load]);

  // Refused = not the owner (the permission is restricted): no section at all.
  if (missing && missing.kind !== "refused") {
    return (
      <FailedState reason={missing.reason} onRetry={() => void load()}>
        The analytics settings could not be loaded.
      </FailedState>
    );
  }
  if (!state || !draft) return null;

  const dirty = JSON.stringify(draft) !== JSON.stringify(state.settings);
  const waivable = state.waivable.includes(draft.provider);

  const edit = (mutate: (next: AnalyticsSettings) => void) => {
    const next = clone(draft);
    mutate(next);
    setDraft(next);
    setNotice(null);
  };

  const save = async () => {
    setSaving(true);
    setError(null);
    setErrors({});
    setNotice(null);
    const sent = await request<SaveResponse>(SAVE_URL, { json: { settings: draft } });
    setSaving(false);
    if (sent.kind !== "ok" || !sent.data?.ok) {
      const said = (sent.kind === "ok" || sent.kind === "refused" ? sent.data : null) as SaveResponse | null;
      if (said?.errors) setErrors(said.errors);
      const why = sent.kind === "ok" ? (said?.error ?? "") : sent.reason;
      setError(sent.kind === "unknown" ? `${why} It may have been saved: reload to see, or save again.` : `Couldn’t save: ${why}`);
      return;
    }
    const d = sent.data;
    adopt(d);
    const connected = d.settings?.provider && d.settings.provider !== "none";
    const frozenNote = d.frozen ? " Visitors are served a frozen snapshot: freeze a new one so they get this change." : "";
    setNotice((connected ? "Analytics saved." : "Analytics turned off.") + frozenNote);
  };

  const field = (path: string, label: string, value: string, set: (v: string) => void, placeholder = "") => {
    const id = `${labelId}-${path}`;
    const err = errors[path];
    return (
      <div className="ain-field" key={path}>
        <label className="ain-field__label" htmlFor={id}>
          <span className="ain-field__labeltext">{label}</span>
        </label>
        <input
          id={id}
          className="ain-field__input"
          type="text"
          value={value}
          placeholder={placeholder}
          aria-invalid={err ? true : undefined}
          aria-describedby={err ? `${id}-err` : undefined}
          onChange={(e) => set(e.target.value)}
        />
        {err && (
          <span id={`${id}-err`} className="ain-field__error" role="status">
            <AlertCircleIcon className="ain-field__error-icon" aria-hidden="true" /> {err}
          </span>
        )}
      </div>
    );
  };

  const attrs = draft.custom.attributes;

  return (
    <section className="ain-settings-analytics" aria-labelledby={`${labelId}-title`} data-testid="analytics-section">
      <div className="ain-settings-analytics__head">
        <h3 className="ain-settings-analytics__title" id={`${labelId}-title`}>
          <EyeIcon /> Analytics
        </h3>
        <p className="ain-settings-analytics__explainer">
          Count visits with the analytics service you already use. Atelier adds its tracking script to your
          public pages and, unless you say otherwise, loads it only after a visitor accepts Analytics in the
          consent banner.
        </p>
      </div>

      <Field label="Provider" error={errors.provider}>
        <Select value={draft.provider} onChange={(e) => edit((n) => { n.provider = e.target.value; })}>
          {[["none", "None"], ...Object.entries(state.providers)].map(([id, label]) => (
            <option key={id} value={id}>{label}</option>
          ))}
        </Select>
      </Field>

      {draft.provider !== "none" && (
        <p className="ain-settings-analytics__hint">{PROVIDER_HINT[draft.provider]}</p>
      )}

      {draft.provider === "umami" && (
        <>
          {field("umami.script_url", "Script URL", draft.umami.script_url, (v) => edit((n) => { n.umami.script_url = v; }), "https://cloud.umami.is/script.js")}
          {field("umami.website_id", "Website ID", draft.umami.website_id, (v) => edit((n) => { n.umami.website_id = v; }), "4f8e2c1a-1b2c-4d3e-8f90-123456789abc")}
        </>
      )}

      {draft.provider === "plausible" && (
        <>
          {field("plausible.domain", "Domain", draft.plausible.domain, (v) => edit((n) => { n.plausible.domain = v; }), "example.com")}
          {field("plausible.script_url", "Script URL (optional)", draft.plausible.script_url, (v) => edit((n) => { n.plausible.script_url = v; }), state.plausible_default_script)}
        </>
      )}

      {draft.provider === "matomo" && (
        <>
          {field("matomo.url", "Matomo address", draft.matomo.url, (v) => edit((n) => { n.matomo.url = v; }), "https://matomo.example.com/")}
          {field("matomo.site_id", "Site ID", draft.matomo.site_id, (v) => edit((n) => { n.matomo.site_id = v; }), "1")}
        </>
      )}

      {draft.provider === "google" && (
        <>
          {field("google.measurement_id", "Measurement ID", draft.google.measurement_id, (v) => edit((n) => { n.google.measurement_id = v; }), "G-AB12CD34EF")}
        </>
      )}

      {draft.provider === "posthog" && (
        <>
          {field("posthog.api_key", "Project API key", draft.posthog.api_key, (v) => edit((n) => { n.posthog.api_key = v; }), "phc_…")}
          {field("posthog.host", "PostHog address (optional)", draft.posthog.host, (v) => edit((n) => { n.posthog.host = v; }), "https://eu.i.posthog.com")}
        </>
      )}

      {draft.provider === "custom" && (
        <>
          {field("custom.script_url", "Script URL", draft.custom.script_url, (v) => edit((n) => { n.custom.script_url = v; }), "https://stats.example.com/script.js")}
          <div className="ain-settings-analytics__attrs">
            <span className="ain-field__label"><span className="ain-field__labeltext">Attributes</span></span>
            {attrs.map((a, i) => (
              <div key={i} className="ain-settings-analytics__attr">
                {field(`custom.attributes.${i}.name`, "Name", a.name, (v) => edit((n) => { n.custom.attributes[i].name = v; }), "data-site")}
                {field(`custom.attributes.${i}.value`, "Value", a.value, (v) => edit((n) => { n.custom.attributes[i].value = v; }))}
                <Button
                  type="button"
                  className="ain-settings-analytics__attrremove"
                  aria-label={`Remove attribute ${i + 1}`}
                  title="Remove this attribute"
                  onClick={() => edit((n) => { n.custom.attributes.splice(i, 1); })}
                >
                  <TrashIcon />
                </Button>
              </div>
            ))}
            {errors["custom.attributes"] && <span className="ain-field__error" role="status">{errors["custom.attributes"]}</span>}
            {attrs.length < state.max_attributes && (
              <Button type="button" onClick={() => edit((n) => { n.custom.attributes.push({ name: "data-", value: "" }); })}>
                <PlusIcon /> Add attribute
              </Button>
            )}
          </div>
        </>
      )}

      {waivable && (
        <label className="ain-field ain-field--radio ain-settings-analytics__waive">
          <input
            className="ain-field__radio"
            type="checkbox"
            checked={draft.waive_consent}
            onChange={(e) => edit((n) => { n.waive_consent = e.target.checked; })}
          />
          <span className="ain-field__radiobody">
            <span className="ain-field__label">Load without asking for consent</span>
            <span className="ain-field__hint">
              Only if your provider sets no cookies and you are sure your visitors don’t need to be asked:
              that is your legal call. Even cookieless tracking sends each visitor’s IP address to the provider.
            </span>
          </span>
        </label>
      )}

      {draft.provider === "matomo" && (
        <p className="ain-settings-analytics__hint">
          Matomo sets cookies unless you configure it otherwise, so it always waits for consent.
        </p>
      )}
      {draft.provider === "google" && (
        <p className="ain-settings-analytics__hint">
          Google Analytics sets cookies and sends each visit to Google, so it always waits for consent.
        </p>
      )}
      {draft.provider === "posthog" && (
        <p className="ain-settings-analytics__hint">
          PostHog sets cookies by default, so it always waits for consent.
        </p>
      )}

      {error && <Notice tone="error">{error}</Notice>}
      {notice && <Notice tone="success">{notice}</Notice>}

      <div className="ain-settings-analytics__actions">
        <Button type="button" variant="primary" disabled={!dirty || saving} onClick={() => void save()}>
          {saving ? "Saving…" : "Save analytics"}
        </Button>
      </div>
    </section>
  );
}
