import { useState } from "react";
import { ArrowRightIcon, Button, makeSafeAssistantToolUI } from "@console/kit";
import { ADD_URL, call, itemUrl, statusLabel } from "./redirects-view";
import { notifyRedirectsChanged } from "./redirects-events";

/**
 * The `redirects_draft` chat card (DECISIONS 0560, room:D-05): what the
 * Redirects agent PROPOSED — every add, edit and delete with the old and new
 * address in full. Nothing has changed yet; the owner's Apply saves the rows
 * one by one through the Redirects room's own routes (so the owner's
 * permission and the store's rules decide), then tells the open room to
 * re-read its lists. Rows the server already refused (`error`) are shown with
 * their reason and never sent.
 *
 * The card remembers it was applied (localStorage, by tool call), so an old
 * thread does not offer the same Apply again.
 */

export type DraftChange = {
  action: "add" | "edit" | "delete";
  id?: number | null;
  from: string;
  to?: string;
  page?: number | null;
  page_title?: string | null;
  status?: number;
  was?: { from: string; to: string; status: number };
  error?: string;
};

export type RedirectsDraftPayload = { changes?: DraftChange[]; summary?: string };

type RowResult = { ok: boolean; message?: string };

const ACTION_LABEL: Record<DraftChange["action"], string> = { add: "Add", edit: "Change", delete: "Remove" };
const storageKey = (toolCallId: string) => `ain-redirects-applied:${toolCallId}`;

function remembered(toolCallId: string): RowResult[] | null {
  try {
    const raw = window.localStorage.getItem(storageKey(toolCallId));
    return raw ? (JSON.parse(raw) as RowResult[]) : null;
  } catch {
    return null;
  }
}

/** One change as the room's routes take it. */
async function applyChange(change: DraftChange): Promise<void> {
  if (change.action === "delete") {
    await call(itemUrl(Number(change.id)), { method: "DELETE" });
    return;
  }
  const body = {
    from: change.from,
    status: change.status ?? 301,
    ...(change.page ? { page: change.page } : { to: change.to ?? "" }),
  };
  await call(change.action === "edit" ? itemUrl(Number(change.id)) : ADD_URL, { method: "POST", json: body });
}

/** Apply every applicable row in order; a failed row does not stop the rest. */
export async function applyDraft(changes: DraftChange[]): Promise<RowResult[]> {
  const out: RowResult[] = [];
  for (const change of changes) {
    if (change.error) {
      out.push({ ok: false, message: change.error });
      continue;
    }
    try {
      await applyChange(change);
      out.push({ ok: true });
    } catch (e) {
      out.push({ ok: false, message: e instanceof Error ? e.message : String(e) });
    }
  }
  return out;
}

function Target({ change }: { change: DraftChange }) {
  return change.page ? (
    <span>
      {change.page_title ?? `Page ${change.page}`} <span className="ain-redirects-draft__muted">(page {change.page})</span>
    </span>
  ) : (
    <code>{change.to}</code>
  );
}

export function RedirectsDraftCard({ payload, toolCallId }: { payload: RedirectsDraftPayload; toolCallId: string }) {
  const changes = payload.changes ?? [];
  const applicable = changes.filter((c) => !c.error).length;
  const [results, setResults] = useState<RowResult[] | null>(() => remembered(toolCallId));
  const [busy, setBusy] = useState(false);
  const [dismissed, setDismissed] = useState(false);

  const apply = async () => {
    setBusy(true);
    const out = await applyDraft(changes);
    try {
      window.localStorage.setItem(storageKey(toolCallId), JSON.stringify(out));
    } catch {
      // Private mode: the card just forgets after a reload.
    }
    setResults(out);
    setBusy(false);
    notifyRedirectsChanged();
  };

  const done = results?.filter((r) => r.ok).length ?? 0;
  const state = results
    ? `Applied ${done} of ${applicable} change${applicable === 1 ? "" : "s"}`
    : dismissed
      ? "Dismissed — nothing changed"
      : `Proposed · ${applicable} change${applicable === 1 ? "" : "s"} · nothing changes until you apply`;

  return (
    <div className="ain-redirects-draft" data-testid="redirects-draft">
      <p className="ain-redirects-draft__state">{state}</p>
      <ul className="ain-redirects-draft__list">
        {changes.map((c, i) => {
          const r = results?.[i];
          return (
            <li key={i} className="ain-redirects-draft__row" data-refused={c.error ? "" : undefined} data-result={r ? (r.ok ? "ok" : "failed") : undefined}>
              <span className="ain-redirects-draft__action">{ACTION_LABEL[c.action] ?? c.action}</span>
              <span className="ain-redirects-draft__what">
                <code>{c.from}</code> <ArrowRightIcon />
                <span className="ain-sr-only">to</span> <Target change={c} />{" "}
                {c.status && c.action !== "delete" && <span className="ain-redirects-draft__muted">{statusLabel(c.status)}</span>}
                {c.was && (
                  <span className="ain-redirects-draft__was">
                    was <code>{c.was.from}</code> <ArrowRightIcon />
                    <span className="ain-sr-only">to</span> <code>{c.was.to}</code>
                  </span>
                )}
                {(c.error || (r && !r.ok)) && (
                  <span className="ain-redirects-draft__error">Can’t apply: {r?.message ?? c.error}</span>
                )}
              </span>
            </li>
          );
        })}
      </ul>
      {!results && !dismissed && applicable > 0 && (
        <div className="ain-redirects-draft__actions">
          <Button size="sm" onClick={() => setDismissed(true)} disabled={busy}>
            Dismiss
          </Button>
          <Button size="sm" variant="primary" onClick={() => void apply()} disabled={busy}>
            {busy ? "Applying…" : `Apply ${applicable} change${applicable === 1 ? "" : "s"}`}
          </Button>
        </div>
      )}
    </div>
  );
}

export const RedirectsDraftToolUI = makeSafeAssistantToolUI<RedirectsDraftPayload, unknown>({
  toolName: "redirects_draft",
  render: ({ args, toolCallId }) => <RedirectsDraftCard payload={args ?? {}} toolCallId={toolCallId} />,
});
