import { useState } from "react";
import { ArrowRightIcon, Button, makeSafeAssistantToolUI } from "@console/kit";
import { consoleNav, ensureStudio, getChromeDraft, leaveCustomStudio, setChromeDraft, subscribeChromeDraft, type ChromeDraft } from "@console/sdk";
import { MENU_LABEL, ROLE_LABEL, applyNavigationChanges, type NavigationChange, type RowResult } from "./navigation-draft";

/**
 * The `navigation_draft` chat card (DECISIONS 0563 m6): the menu links and
 * special pages the Navigation agent PROPOSED, in full. Nothing has changed;
 * the owner's Apply puts the applicable rows into the Navigation room's draft
 * (opening the room so they see it), and the room's Publish makes them live.
 * Rows the server refused (`error`) show their reason and are never applied.
 *
 * Shares the Redirects card's look (`ain-redirects-draft*`). It remembers it was
 * applied (localStorage, by tool call), so an old thread does not offer the
 * same Apply again.
 */

export type NavigationDraftPayload = { changes?: NavigationChange[]; summary?: string };

const storageKey = (toolCallId: string) => `ain-navigation-applied:${toolCallId}`;

// Before 0.45.0 the live cards were counted from 0 on every page load, so an old
// mark could make a new card look applied.
try {
  for (const key of Object.keys(window.localStorage)) if (/^ain-(navigation|redirects)-applied:(navigation|redirects)_draft-\d+$/.test(key)) window.localStorage.removeItem(key);
} catch {
  // Private mode: nothing was kept.
}

function remembered(toolCallId: string): RowResult[] | null {
  try {
    const raw = window.localStorage.getItem(storageKey(toolCallId));
    return raw ? (JSON.parse(raw) as RowResult[]) : null;
  } catch {
    return null;
  }
}

/** The room's draft, once the room has seeded it (it loads the saved chrome first). */
function draftWhenReady(timeoutMs = 8000): Promise<ChromeDraft | null> {
  const now = getChromeDraft();
  if (now) return Promise.resolve(now);
  return new Promise((resolve) => {
    const timer = window.setTimeout(() => {
      off();
      resolve(getChromeDraft());
    }, timeoutMs);
    const off = subscribeChromeDraft((d) => {
      if (!d) return;
      window.clearTimeout(timer);
      off();
      resolve(d);
    });
  });
}

const ACTION_LABEL: Record<NavigationChange["action"], string> = {
  add_link: "Add",
  rename_link: "Rename",
  remove_link: "Remove",
  set_special: "Set",
};

function PageName({ c }: { c: NavigationChange }) {
  return (
    <span>
      {c.page_title ?? `Page ${c.page}`} <span className="ain-redirects-draft__muted">({c.page_address ?? `entity:node:${c.page}`})</span>
      {c.page_status === "draft" && <span className="ain-ref__status">Draft</span>}
    </span>
  );
}

function What({ c }: { c: NavigationChange }) {
  const menu = c.menu ? MENU_LABEL[c.menu] : "";
  switch (c.action) {
    case "set_special":
      return (
        <span>
          {c.role ? ROLE_LABEL[c.role] : c.role} <ArrowRightIcon />
          <span className="ain-sr-only">to</span> {c.page ? <PageName c={c} /> : <span className="ain-redirects-draft__muted">the site’s default</span>}
        </span>
      );
    case "rename_link":
      return (
        <span>
          “{c.link}” <ArrowRightIcon />
          <span className="ain-sr-only">to</span> “{c.title}” <span className="ain-redirects-draft__muted">in the {menu}</span>
        </span>
      );
    case "remove_link":
      return (
        <span>
          “{c.link}” <span className="ain-redirects-draft__muted">from the {menu}</span>
        </span>
      );
    default:
      return (
        <span>
          “{c.title}” <ArrowRightIcon />
          <span className="ain-sr-only">to</span> {c.page ? <PageName c={c} /> : <code>{c.url}</code>}
          <span className="ain-redirects-draft__was">
            to the {menu}
            {c.under ? `, under “${c.under}”` : ""}
            {c.after ? `, after “${c.after}”` : ""}
          </span>
        </span>
      );
  }
}

export function NavigationDraftCard({ payload, toolCallId }: { payload: NavigationDraftPayload; toolCallId: string }) {
  const changes = payload.changes ?? [];
  const applicable = changes.filter((c) => !c.error).length;
  const [results, setResults] = useState<RowResult[] | null>(() => remembered(toolCallId));
  const [busy, setBusy] = useState(false);
  const [dismissed, setDismissed] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const apply = async () => {
    setBusy(true);
    setProblem(null);
    // Open the room: the owner reviews the draft there, and it seeds the draft.
    ensureStudio("globals");
    consoleNav.adoptRoom({ kind: "studio", studio: "globals" });
    const draft = await draftWhenReady();
    if (!draft) {
      setProblem("The Navigation room did not open. Open it, then apply again.");
      setBusy(false);
      return;
    }
    const out = applyNavigationChanges(draft, changes);
    setChromeDraft(out.draft);
    try {
      window.localStorage.setItem(storageKey(toolCallId), JSON.stringify(out.results));
    } catch {
      // Private mode: the card just forgets after a reload.
    }
    setResults(out.results);
    setBusy(false);
  };

  const done = results?.filter((r) => r.ok).length ?? 0;
  const state = results
    ? `Added ${done} of ${applicable} change${applicable === 1 ? "" : "s"} to the Navigation draft · Publish there to make ${done === 1 ? "it" : "them"} live`
    : dismissed
      ? "Dismissed — nothing changed"
      : `Proposed · ${applicable} change${applicable === 1 ? "" : "s"} · nothing changes until you apply and publish`;

  return (
    <div className="ain-redirects-draft" data-testid="navigation-draft">
      <p className="ain-redirects-draft__state">{state}</p>
      <ul className="ain-redirects-draft__list">
        {changes.map((c, i) => {
          const r = results?.[i];
          return (
            <li key={i} className="ain-redirects-draft__row" data-refused={c.error ? "" : undefined} data-result={r ? (r.ok ? "ok" : "failed") : undefined}>
              <span className="ain-redirects-draft__action">{ACTION_LABEL[c.action] ?? c.action}</span>
              <span className="ain-redirects-draft__what">
                <What c={c} />
                {c.notice && !c.error && <span className="ain-redirects-draft__notice">{c.notice}</span>}
                {(c.error || (r && !r.ok)) && <span className="ain-redirects-draft__error">Can’t apply: {r?.message ?? c.error}</span>}
              </span>
            </li>
          );
        })}
      </ul>
      {problem && <p className="ain-redirects-draft__error">{problem}</p>}
      {!results && !dismissed && applicable > 0 && (
        <div className="ain-redirects-draft__actions">
          <Button size="sm" onClick={() => setDismissed(true)} disabled={busy}>
            Dismiss
          </Button>
          <Button size="sm" variant="primary" onClick={() => leaveCustomStudio(() => void apply())} disabled={busy}>
            {busy ? "Applying…" : `Add ${applicable} change${applicable === 1 ? "" : "s"} to the draft`}
          </Button>
        </div>
      )}
    </div>
  );
}

export const NavigationDraftToolUI = makeSafeAssistantToolUI<NavigationDraftPayload, unknown>({
  toolName: "navigation_draft",
  render: ({ args, toolCallId }) => <NavigationDraftCard payload={args ?? {}} toolCallId={toolCallId} />,
});
