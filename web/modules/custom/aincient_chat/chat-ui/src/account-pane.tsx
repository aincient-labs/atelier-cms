import { ask } from "./ask";
import { useEffect, useRef, useState, type RefObject } from "react";
import { settings } from "./adapter";
import type { AincientSettings } from "./adapter";
import { Button } from "./kit/button";
import { SpinnerIcon } from "./kit/icons";
import { Dialog } from "./kit/dialog";
import { FilterSelect, type FilterSelectOption } from "./kit/filter-select";
import { apiUrl } from "./console-config";
import { request } from "./request";
import { acceptOf, tooLarge } from "./uploads";

/**
 * The in-console self-service "My Account" pane (DECISIONS 0157, Tier 2).
 *
 * A modal over the console shell — opened from the account flyout's identity
 * card — that lets the operator edit their own email, password, timezone and
 * avatar without ever landing on Drupal's /user/N/edit form. It is a THIN
 * client: every security decision (current-password re-auth, email/password
 * validation, upload limits) is enforced server-side by AccountController; this
 * only renders the fields and surfaces the per-field errors the API returns.
 *
 * The text fields (email/password/timezone) save together under one button.
 * Avatar upload/remove are immediate, dedicated calls (they move bytes, so they
 * can't ride a JSON body) with their own affordances. On any successful write
 * the server hands back a refreshed `viewer` card, which we fold into
 * `window.aincientChat.viewer` + notify the caller so the flyout updates live.
 */

type Grouped = Record<string, string | Record<string, string>>;

type AccountData = {
  /** The earned display name ('' until the owner offers one). */
  name: string;
  mail: string;
  timezone: string;
  avatarUrl: string | null;
  timezones: Grouped;
  requiresCurrentPassword: boolean;
  viewer: NonNullable<AincientSettings["viewer"]>;
};

type Errors = Record<string, string>;

/** Push a refreshed identity card into the shell config so the flyout re-reads it. */
function applyViewer(viewer: AccountData["viewer"]) {
  const w = window as unknown as { aincientChat?: AincientSettings };
  if (w.aincientChat) w.aincientChat.viewer = viewer;
}


/** Flatten the server's grouped timezone map into ordered options. */
function flattenTimezones(groups: Grouped): FilterSelectOption[] {
  const out: FilterSelectOption[] = [];
  for (const [key, value] of Object.entries(groups)) {
    if (typeof value === "string") out.push({ value: key, label: value, group: null });
    else for (const [zone, label] of Object.entries(value)) out.push({ value: zone, label, group: key });
  }
  return out;
}

export function AccountPane({
  onClose,
  onViewerChange,
  returnFocus,
}: {
  onClose: () => void;
  onViewerChange: () => void;
  /** Where focus goes on close — the flyout's trigger; the menu item that opened us is gone by then. */
  returnFocus?: RefObject<HTMLElement | null>;
}) {
  const [data, setData] = useState<AccountData | null>(null);
  const [loadError, setLoadError] = useState<string | null>(null);

  // Editable fields.
  const [name, setName] = useState("");
  const [mail, setMail] = useState("");
  const [timezone, setTimezone] = useState("");
  const [newPass, setNewPass] = useState("");
  const [confirmPass, setConfirmPass] = useState("");
  const [currentPass, setCurrentPass] = useState("");
  const [avatarUrl, setAvatarUrl] = useState<string | null>(null);

  const [errors, setErrors] = useState<Errors>({});
  const [saving, setSaving] = useState(false);
  const [avatarBusy, setAvatarBusy] = useState(false);
  const [saved, setSaved] = useState(false);
  // A photo is stored on its own, without "Save changes": say so.
  const [avatarNote, setAvatarNote] = useState("");

  const fileRef = useRef<HTMLInputElement>(null);

  // Load the current values when the pane opens.
  useEffect(() => {
    let live = true;
    ask<AccountData>(apiUrl("/account"))
      .then((d) => {
        if (!live) return;
        setData(d);
        setName(d.name ?? "");
        setMail(d.mail ?? "");
        setTimezone(d.timezone ?? "");
        setAvatarUrl(d.avatarUrl ?? null);
      })
      .catch((e) => live && setLoadError(e instanceof Error ? e.message : String(e)));
    return () => {
      live = false;
    };
  }, []);

  const nameChanged = data != null && name.trim() !== data.name;
  const mailChanged = data != null && mail.trim() !== data.mail;
  const passChanged = newPass !== "";
  const tzChanged = data != null && timezone !== data.timezone;
  // The "Confirm it's you" group appears the moment a protected field (email /
  // password) is touched — the server demands the current password, so the
  // form asks VISIBLY instead of surprising at save (study 02, Plate 15).
  const needsCurrentPass = !!data?.requiresCurrentPassword && (mailChanged || passChanged);
  const dirty = nameChanged || mailChanged || passChanged || tzChanged;

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!data || !dirty || saving) return;
    setSaved(false);

    // The one thing the client owns: the two password boxes must agree. (The
    // server never sees a mismatch — it only takes a single new password.)
    if (passChanged && newPass !== confirmPass) {
      setErrors({ confirmPass: "The two passwords don’t match." });
      return;
    }

    setSaving(true);
    setErrors({});
    const body: Record<string, string> = {};
    if (nameChanged) body.name = name.trim();
    if (mailChanged) body.mail = mail.trim();
    if (tzChanged) body.timezone = timezone;
    if (passChanged) body.newPass = newPass;
    if (needsCurrentPass) body.currentPass = currentPass;

    try {
      const said = await request<{ ok?: boolean; mail?: string; timezone?: string; viewer?: AccountData["viewer"]; errors?: Errors }>(apiUrl("/account"), { json: body });
      if (said.kind !== "ok") {
        const errors = said.kind === "refused" ? (said.data?.errors as Errors | undefined) : undefined;
        setErrors(errors ?? { form: said.kind === "unknown" ? `${said.reason} It may be saved all the same: you can save again.` : `Couldn’t save. ${said.reason}` });
        return;
      }
      const payload = said.data;
      // Success: reset the transient password boxes, refresh the card, confirm.
      setNewPass("");
      setConfirmPass("");
      setCurrentPass("");
      // The server may have sanitized the name away (paste-accident guard) —
      // reflect what was actually stored.
      const storedName = (payload as { name?: string }).name ?? name.trim();
      setName(storedName);
      setData({ ...data, name: storedName, mail: payload.mail ?? mail, timezone: payload.timezone ?? timezone });
      if (payload.viewer) {
        applyViewer(payload.viewer);
        onViewerChange();
      }
      setSaved(true);
    } catch (err) {
      setErrors({ form: err instanceof Error ? err.message : String(err) });
    } finally {
      setSaving(false);
    }
  };

  const onPickAvatar = async (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    e.target.value = ""; // allow re-picking the same file
    if (!file) return;
    const why = tooLarge(file, "avatar");
    if (why) return setErrors((x) => ({ ...x, avatar: why }));
    setAvatarBusy(true);
    setAvatarNote("");
    setErrors((x) => ({ ...x, avatar: "", user_picture: "" }));
    try {
      const form = new FormData();
      form.append("file", file);
      const said = await request<{ avatarUrl?: string | null; viewer?: AccountData["viewer"] }>(apiUrl("/account/avatar"), { form });
      if (said.kind !== "ok") {
        const errors = said.kind === "refused" ? (said.data?.errors as Errors | undefined) : undefined;
        setErrors((x) => ({ ...x, ...(errors ?? { avatar: said.kind === "unknown" ? `${said.reason} The photo may be saved all the same: load this page again and look.` : said.reason }) }));
        return;
      }
      const payload = said.data;
      setAvatarUrl(payload.avatarUrl ?? null);
      setAvatarNote("Photo saved.");
      if (payload.viewer) {
        applyViewer(payload.viewer);
        onViewerChange();
      }
    } catch (err) {
      setErrors((x) => ({ ...x, avatar: err instanceof Error ? err.message : String(err) }));
    } finally {
      setAvatarBusy(false);
    }
  };

  const removeAvatar = async () => {
    setAvatarBusy(true);
    setAvatarNote("");
    setErrors((x) => ({ ...x, avatar: "" }));
    try {
      const said = await request<{ viewer?: AccountData["viewer"] }>(apiUrl("/account/avatar"), { method: "DELETE" });
      if (said.kind !== "ok") {
        setErrors((x) => ({ ...x, avatar: `Couldn’t remove the photo. ${said.reason}` }));
        return;
      }
      const payload = said.data;
      setAvatarUrl(null);
      setAvatarNote("Photo removed.");
      if (payload.viewer) {
        applyViewer(payload.viewer);
        onViewerChange();
      }
    } catch (err) {
      setErrors((x) => ({ ...x, avatar: err instanceof Error ? err.message : String(err) }));
    } finally {
      setAvatarBusy(false);
    }
  };

  const initial = data?.viewer.initial ?? settings().viewer?.initial ?? "?";

  return (
    <Dialog
      open
      onOpenChange={(open) => !open && onClose()}
      title="My account"
      titleClassName="ain-account__title"
      closeButton
      onSubmit={save}
      returnFocus={returnFocus}
      className="ain-account"
    >

      {loadError && (
        <p className="ain-account__error" role="alert">
          Couldn’t load your account ({loadError}).
        </p>
      )}

      {/* Law 09 — Paper before ink. Before the values land the pane arrives at
          its real size with labels set and value bars as dim placeholders — never
          a header floating over nothing, no layout jump on populate. The reveal is
          delayed 150ms in CSS so a fast load never flashes the skeleton. */}
      {!data && !loadError && (
        <div className="ain-account__skeleton" aria-hidden="true">
          <div className="ain-field">
            <span className="ain-field__label">
              <span className="ain-field__labeltext">Name</span>
            </span>
            <span className="ain-skeleton ain-skeleton--input" />
          </div>
          <div className="ain-account__avatarrow">
            <span className="ain-skeleton ain-skeleton--avatar" />
            <span className="ain-skeleton ain-skeleton--btn" />
          </div>
          <div className="ain-field">
            <span className="ain-field__label">
              <span className="ain-field__labeltext">Email</span>
            </span>
            <span className="ain-skeleton ain-skeleton--input" />
          </div>
          <div className="ain-field">
            <span className="ain-field__label">
              <span className="ain-field__labeltext">Timezone</span>
            </span>
            <span className="ain-skeleton ain-skeleton--input" />
          </div>
          <div className="ain-account__pw">
            <div className="ain-account__pwlegend">Change password</div>
            <div className="ain-field">
              <span className="ain-field__label">
                <span className="ain-field__labeltext">New password</span>
              </span>
              <span className="ain-skeleton ain-skeleton--input" />
            </div>
          </div>
        </div>
      )}

      {data && (
        <>
          {/* The Name field leads (Plate 15): this is where the EARNED name
              (the onboarding "What should we call you?") lives and is edited. */}
          <label className="ain-field">
            <span className="ain-field__label">
              <span className="ain-field__labeltext">Name · optional</span>
            </span>
            <input
              className="ain-field__input"
              type="text"
              value={name}
              onChange={(e) => setName(e.target.value)}
              autoComplete="name"
              placeholder="What should we call you?"
              maxLength={60}
            />
            {/* No hint: "· optional" + the placeholder already say it all —
                explaining the obvious is noise (Plate 15 feedback). */}
            {errors.name && (
              <span className="ain-field__error" role="alert">
                {errors.name}
              </span>
            )}
          </label>

          {/* Avatar — immediate upload / remove; QUIET, TEXT-ONLY actions
              (the upload/trash glyphs belonged to the plate's "as shipped"
              autopsy — the cut is words alone). Format specs appear only
              when a file is refused — the server's error names them. */}
          <div className="ain-account__avatarrow">
            {avatarUrl ? (
              <img className="ain-account__avatar ain-account__avatar--img" src={avatarUrl} alt="" />
            ) : (
              <span className="ain-account__avatar" aria-hidden>
                {initial}
              </span>
            )}
            <div className="ain-account__avatarctl">
              <div className="ain-account__avatarbtns">
                <Button
                  variant="quiet"
                  onClick={() => fileRef.current?.click()}
                  disabled={avatarBusy}
                >
                  {avatarBusy && <SpinnerIcon />}
                  <span>{avatarUrl ? "Replace photo" : "Add a photo"}</span>
                </Button>
                {avatarUrl && (
                  <Button variant="quiet" onClick={removeAvatar} disabled={avatarBusy}>
                    <span>Remove</span>
                  </Button>
                )}
              </div>
              {avatarNote && (
                <p className="ain-account__hint" role="status">
                  {avatarNote}
                </p>
              )}
              {errors.avatar && (
                <p className="ain-field__error" role="alert">
                  {errors.avatar}
                </p>
              )}
              {errors.user_picture && (
                <p className="ain-field__error" role="alert">
                  {errors.user_picture}
                </p>
              )}
            </div>
            <input ref={fileRef} type="file" accept={acceptOf("avatar")} hidden onChange={onPickAvatar} />
          </div>

          <label className="ain-field">
            <span className="ain-field__label">
              <span className="ain-field__labeltext">Email</span>
            </span>
            <input
              className="ain-field__input"
              type="email"
              value={mail}
              onChange={(e) => setMail(e.target.value)}
              autoComplete="email"
            />
            {errors.mail && (
              <span className="ain-field__error" role="alert">
                {errors.mail}
              </span>
            )}
          </label>

          <label className="ain-field">
            <span className="ain-field__label">
              <span className="ain-field__labeltext">Timezone</span>
            </span>
            <FilterSelect
              label="Timezone"
              filterLabel="Filter timezones"
              placeholder="Filter timezones…"
              options={flattenTimezones(data.timezones)}
              value={timezone}
              onChange={setTimezone}
            />
            {errors.timezone && (
              <span className="ain-field__error" role="alert">
                {errors.timezone}
              </span>
            )}
          </label>

          <div className="ain-account__pw">
            <div className="ain-account__pwlegend">Change password</div>
            <label className="ain-field">
              <span className="ain-field__label">
                <span className="ain-field__labeltext">New password</span>
              </span>
              <input
                className="ain-field__input"
                type="password"
                value={newPass}
                onChange={(e) => setNewPass(e.target.value)}
                autoComplete="new-password"
              />
              {/* Rules live in help text, permanently visible — never in a
                  placeholder that vanishes on the first keystroke (Plate 15). */}
              <span className="ain-field__hint">Leave blank to keep your current password.</span>
              {errors.pass && (
                <span className="ain-field__error" role="alert">
                  {errors.pass}
                </span>
              )}
            </label>
            {passChanged && (
              <label className="ain-field">
                <span className="ain-field__label">
                  <span className="ain-field__labeltext">Confirm new password</span>
                </span>
                <input
                  className="ain-field__input"
                  type="password"
                  value={confirmPass}
                  onChange={(e) => setConfirmPass(e.target.value)}
                  autoComplete="new-password"
                />
                {errors.confirmPass && (
                  <span className="ain-field__error" role="alert">
                    {errors.confirmPass}
                  </span>
                )}
              </label>
            )}
          </div>

          {needsCurrentPass && (
            <div className="ain-account__reauth">
              <label className="ain-field">
                <span className="ain-field__label">
                  <span className="ain-field__labeltext">Confirm it’s you</span>
                </span>
                <input
                  className="ain-field__input"
                  type="password"
                  value={currentPass}
                  onChange={(e) => setCurrentPass(e.target.value)}
                  autoComplete="current-password"
                  placeholder="Current password"
                />
                <span className="ain-field__hint">Required when changing your email or password.</span>
                {errors.currentPass && (
                  <span className="ain-field__error" role="alert">
                    {errors.currentPass}
                  </span>
                )}
              </label>
            </div>
          )}

          {errors.form && (
            <p className="ain-account__error" role="alert">
              {errors.form}
            </p>
          )}

          <div className="ain-confirm__actions">
            {saved && !dirty && (
              <span className="ain-account__saved" role="status">
                Saved.
              </span>
            )}
            {/* Close is QUIET (plate footer: quiet Close · primary Save) —
                a raised Close reads same-weight as a resting Save. */}
            <Button variant="quiet" onClick={onClose} disabled={saving}>
              Close
            </Button>
            <Button type="submit" variant="primary" disabled={!dirty || saving}>
              {saving ? "Saving…" : "Save changes"}
            </Button>
          </div>
        </>
      )}
    </Dialog>
  );
}
