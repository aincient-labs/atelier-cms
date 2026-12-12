import { useCallback, useEffect, useId, useRef, useState } from "react";
import type { ChangeEvent, FormEvent, ReactNode } from "react";
import {
  ArrowRightIcon,
  Button,
  Dialog,
  DialogClose,
  EmptyState,
  LinkField,
  LoadingState,
  Notice,
  PenIcon,
  PlusIcon,
  ReferenceField,
  StudioGroup,
  TrashIcon,
  IconButton,
} from "@console/kit";
import { apiUrl } from "@console/sdk";
import { subscribeRedirectsChanged } from "./redirects-events";
import { loadSiteTree, type TreePage } from "./room-links";

/**
 * The Redirects room (DECISIONS 0556 D-09, 0560 room:D-03): old
 * addresses and where they go, a spreadsheet import, and the addresses
 * visitors asked for that the site could not find.
 *
 * Unlike the rest of the studio, every write here is saved at once (a
 * redirect is a deliberate one-row live write) — nothing goes through the
 * draft or Publish. A refused write answers HTTP 422 `{error}`, shown next to
 * the form that sent it.
 *
 * A target is typed (`/x` or `https://…`) or picked as a page with the shared
 * LinkField / ReferenceField; a picked page (`entity:node:<id>`) is sent as
 * `page: <id>`, so the redirect follows the page when it moves.
 */

// GET has its own path: GET /atelier/redirects is the Redirects room itself.
const LIST_URL = apiUrl(`/redirects/list`);
export const ADD_URL = apiUrl("/redirects");
// A template literal: in double quotes, the studio fence would read this path as an import statement.
const IMPORT_URL = apiUrl(`/redirects/import`);
const MISSING_URL = apiUrl("/redirects/missing");
export const itemUrl = (id: number) => apiUrl(`/redirects/${id}`);

const PAGE_SIZE = 50;

export type Redirect = {
  id: number;
  from: string;
  to: string;
  page: number | null;
  page_title: string | null;
  status: number;
  langcode: string;
  created: number;
};

export type MissingAddress = { path: string; langcode: string; count: number; last_seen: number };

type ImportResult = { created: number; updated: number; skipped: { line: number; text: string; reason: string }[] };

export async function call<T>(url: string, init?: RequestInit & { json?: unknown }): Promise<T> {
  const { json: body, ...rest } = init ?? {};
  const res = await fetch(url, {
    credentials: "same-origin",
    ...rest,
    ...(body !== undefined
      ? { headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) }
      : {}),
  });
  const data = await res.json().catch(() => null);
  if (!res.ok) throw new Error(data?.error ?? `HTTP ${res.status}`);
  return data as T;
}

const message = (e: unknown) => (e instanceof Error ? e.message : String(e));

/** The page id a picked target token names (`entity:node:12`, `entity:node:12@teaser`), or null. */
export function pageOfToken(value: string): number | null {
  const m = /^entity:node:(\d+)(?:@[a-z0-9_]+)?$/.exec(value.trim());
  return m ? Number(m[1]) : null;
}

/** The request fields for a target: `{page}` for a picked page, else `{to}`. */
export function targetFields(value: string): { page: number } | { to: string } {
  const page = pageOfToken(value);
  return page !== null ? { page } : { to: value.trim() };
}

/** A redirect's target as the LinkField value: the page token, else the address. */
const targetValue = (r: Redirect) => (r.page ? `entity:node:${r.page}` : r.to);

export const statusLabel = (status: number) => (status === 302 ? "Temporary (302)" : "Permanent (301)");

/** "3 days ago" — `seen` and `now` in unix seconds. */
export function relativeTime(seen: number, now: number = Date.now() / 1000): string {
  const s = Math.max(0, Math.round(now - seen));
  const units: [number, string][] = [
    [365 * 86400, "year"],
    [30 * 86400, "month"],
    [7 * 86400, "week"],
    [86400, "day"],
    [3600, "hour"],
    [60, "minute"],
  ];
  for (const [size, name] of units) {
    if (s >= size) {
      const n = Math.floor(s / size);
      return `${n} ${name}${n === 1 ? "" : "s"} ago`;
    }
  }
  return "just now";
}

export function RedirectsView() {
  // Bumped after a write elsewhere in the view so each list reads again: the
  // old addresses after an import or a mapped missing address, the missing
  // addresses after any redirect is saved (saving one clears its log row).
  const [version, setVersion] = useState(0);
  const [missingVersion, setMissingVersion] = useState(0);
  // The two lists' sizes, shown beside their titles.
  const [oldCount, setOldCount] = useState<number | null>(null);
  const [missingCount, setMissingCount] = useState<number | null>(null);
  const changed = useCallback(() => setVersion((v) => v + 1), []);
  const redirectSaved = useCallback(() => setMissingVersion((v) => v + 1), []);
  const imported = useCallback(() => {
    changed();
    redirectSaved();
  }, [changed, redirectSaved]);
  // A draft the chat proposed was applied (room:D-05): re-read both lists.
  useEffect(() => subscribeRedirectsChanged(imported), [imported]);
  return (
    <div className="ain-globals-redirects">
      <StudioGroup
        title={<GroupTitle text="Old addresses" count={oldCount} />}
        note="Visitors who ask for an old address are sent to the new one. Changes here are saved at once."
      >
        <OldAddresses version={version} onSaved={redirectSaved} onCount={setOldCount} />
      </StudioGroup>
      <StudioGroup
        title="Import from a spreadsheet"
        note="One redirect per line: old address, new address, and optionally 301 or 302."
        collapsible
        defaultOpen={false}
      >
        <ImportRedirects onImported={imported} />
      </StudioGroup>
      <StudioGroup
        title={<GroupTitle text="Addresses visitors could not find" count={missingCount} />}
        note="Kept for 90 days. Only the live site records these; a frozen site answers from its snapshot."
      >
        <MissingAddresses version={missingVersion} onMapped={changed} onCount={setMissingCount} />
      </StudioGroup>
    </div>
  );
}

/** A group title with its list's size beside it, once known. */
function GroupTitle({ text, count }: { text: string; count: number | null }) {
  return (
    <>
      {text}
      {count !== null && <span className="ain-globals-redirects__count">{count}</span>}
    </>
  );
}

/* --- Old addresses ------------------------------------------------------- */

function OldAddresses({
  version,
  onSaved,
  onCount,
}: {
  version: number;
  onSaved: () => void;
  onCount: (n: number) => void;
}) {
  const [q, setQ] = useState("");
  const [items, setItems] = useState<Redirect[] | null>(null);
  const [total, setTotal] = useState(0);
  const [loadingMore, setLoadingMore] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [adding, setAdding] = useState(false);
  const [confirmDelete, setConfirmDelete] = useState<Redirect | null>(null);
  const seq = useRef(0);
  // The size beside the title: every redirect, not just the search's matches.
  useEffect(() => {
    if (!q) onCount(total);
  }, [q, total, onCount]);

  const page = useCallback(async (query: string, offset: number) => {
    const params = new URLSearchParams({ q: query, offset: String(offset), limit: String(PAGE_SIZE) });
    return call<{ items: Redirect[]; total: number }>(`${LIST_URL}?${params}`);
  }, []);

  // (Re)load the first page on a search change or an outside write; the search
  // waits for a pause in typing.
  useEffect(() => {
    const mine = ++seq.current;
    const timer = window.setTimeout(
      () => {
        page(q, 0)
          .then((res) => {
            if (mine !== seq.current) return;
            setItems(res.items ?? []);
            setTotal(res.total ?? 0);
            setError(null);
          })
          .catch((e) => mine === seq.current && setError(`Couldn’t load the redirects: ${message(e)}`));
      },
      q ? 250 : 0,
    );
    return () => window.clearTimeout(timer);
  }, [q, version, page]);

  const loadMore = async () => {
    if (!items) return;
    setLoadingMore(true);
    try {
      const res = await page(q, items.length);
      setItems([...items, ...(res.items ?? [])]);
      setTotal(res.total ?? total);
    } catch (e) {
      setError(`Couldn’t load more redirects: ${message(e)}`);
    } finally {
      setLoadingMore(false);
    }
  };

  const replace = (r: Redirect) => {
    setItems((list) => (list ?? []).map((x) => (x.id === r.id ? r : x)));
    onSaved();
  };

  const remove = async (r: Redirect) => {
    setConfirmDelete(null);
    try {
      await call(itemUrl(r.id), { method: "DELETE" });
      setItems((list) => (list ?? []).filter((x) => x.id !== r.id));
      setTotal((t) => Math.max(0, t - 1));
    } catch (e) {
      setError(`Couldn’t delete the redirect: ${message(e)}`);
    }
  };

  return (
    <div className="ain-globals-redirects__section">
      <div className="ain-globals-redirects__toolbar">
        <input
          className="ain-field__input ain-globals-redirects__search"
          type="search"
          value={q}
          placeholder="Search old or new addresses"
          aria-label="Search redirects"
          onChange={(e) => setQ(e.target.value)}
        />
        {!adding && (
          <Button size="sm" onClick={() => setAdding(true)}>
            <PlusIcon /> Add redirect
          </Button>
        )}
      </div>

      {adding && (
        <RedirectForm
          submitLabel="Add redirect"
          onCancel={() => setAdding(false)}
          onSubmit={async (body) => {
            const created = await call<Redirect>(ADD_URL, { method: "POST", json: body });
            setItems((list) => [created, ...(list ?? []).filter((x) => x.id !== created.id)]);
            setTotal((t) => t + 1);
            setAdding(false);
            onSaved();
          }}
        />
      )}

      {error && <Notice tone="error">{error}</Notice>}
      {items === null && !error && <LoadingState variant="fields" label="Loading redirects" />}
      {items !== null &&
        (items.length === 0 ? (
          <p className="ain-globals-menu__empty">{q ? "No redirects match." : "No redirects yet."}</p>
        ) : (
          <ul className="ain-globals-redirects__list" aria-label="Redirects">
            <li className="ain-globals-redirects__head" aria-hidden>
              <span>Old address</span>
              <span />
              <span>Goes to</span>
              <span>Type</span>
            </li>
            {items.map((r) => (
              <RedirectRow key={r.id} redirect={r} onSaved={replace} onDelete={() => setConfirmDelete(r)} />
            ))}
          </ul>
        ))}
      {items !== null && items.length < total && (
        <Button size="sm" onClick={() => void loadMore()} disabled={loadingMore}>
          Load more
        </Button>
      )}

      <Dialog
        open={confirmDelete !== null}
        onOpenChange={(open) => {
          if (!open) setConfirmDelete(null);
        }}
        title="Delete this redirect?"
        description={
          confirmDelete ? (
            <>
              Visitors asking for <code>{confirmDelete.from}</code> will get the not-found page.
            </>
          ) : undefined
        }
        actions={
          <>
            <DialogClose>
              <Button>Cancel</Button>
            </DialogClose>
            <Button variant="danger" onClick={() => confirmDelete && void remove(confirmDelete)}>
              Delete
            </Button>
          </>
        }
      />
    </div>
  );
}

/** One redirect: from → to and its status, or the inline edit form. */
function RedirectRow({
  redirect: r,
  onSaved,
  onDelete,
}: {
  redirect: Redirect;
  onSaved: (r: Redirect) => void;
  onDelete: () => void;
}) {
  const [editing, setEditing] = useState(false);
  if (editing) {
    return (
      <li className="ain-globals-redirects__row" data-editing>
        <RedirectForm
          initial={r}
          submitLabel="Save"
          onCancel={() => setEditing(false)}
          onSubmit={async (body) => {
            onSaved(await call<Redirect>(itemUrl(r.id), { method: "POST", json: body }));
            setEditing(false);
          }}
        />
      </li>
    );
  }
  return (
    <li className="ain-globals-redirects__row ain-globals-redirects__redirect">
      <code className="ain-globals-redirects__from" title={r.from}>
        {r.from}
      </code>
      <span className="ain-globals-redirects__arrow">
        <ArrowRightIcon />
        <span className="ain-sr-only">to</span>
      </span>
      <span className="ain-globals-redirects__to">
        {r.page ? (
          <>
            <span className="ain-globals-redirects__totitle" title={r.page_title ?? undefined}>
              {r.page_title ?? `Page ${r.page}`}
            </span>{" "}
            <code className="ain-globals-redirects__topath" title={r.to}>
              {r.to}
            </code>
          </>
        ) : (
          <code className="ain-globals-redirects__totitle" title={r.to}>
            {r.to}
          </code>
        )}
      </span>
      <span className="ain-globals-redirects__type" data-status={r.status} title={statusLabel(r.status)}>
        <span aria-hidden>{r.status === 302 ? "302" : "301"}</span>
        <span className="ain-sr-only">{statusLabel(r.status)}</span>
      </span>
      <div className="ain-globals-menu__rowbtns">
        <IconButton label={`Edit the redirect from ${r.from}`} className="ain-globals-redirects__action" onClick={() => setEditing(true)}>
          <PenIcon />
        </IconButton>
        <IconButton label={`Delete the redirect from ${r.from}`} className="ain-globals-menu__remove" onClick={onDelete}>
          <TrashIcon />
        </IconButton>
      </div>
    </li>
  );
}

type RedirectBody = { from: string; status: number } & ({ page: number } | { to: string });

/** Add / edit: old address, new address or page, status. A 422 shows under it. */
function RedirectForm({
  initial,
  submitLabel,
  onSubmit,
  onCancel,
}: {
  initial?: Redirect;
  submitLabel: string;
  onSubmit: (body: RedirectBody) => Promise<void>;
  onCancel: () => void;
}) {
  const [from, setFrom] = useState(initial?.from ?? "");
  const [target, setTarget] = useState(initial ? targetValue(initial) : "");
  const [status, setStatus] = useState(initial?.status === 302 ? 302 : 301);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const fromId = useId();
  const statusId = useId();

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      await onSubmit({ from: from.trim(), status, ...targetFields(target) });
    } catch (err) {
      setError(message(err));
      setBusy(false);
    }
  };

  return (
    <form className="ain-globals-redirects__form" onSubmit={(e) => void submit(e)} aria-label={submitLabel}>
      <div className="ain-field">
        <label className="ain-field__label" htmlFor={fromId}>
          Old address
        </label>
        <input
          id={fromId}
          className="ain-field__input"
          type="text"
          value={from}
          placeholder="/old-page"
          spellCheck={false}
          onChange={(e) => setFrom(e.target.value)}
        />
      </div>
      <LinkField label="New address or page" value={target} onChange={setTarget} placeholder="/new-page or https://…" />
      <div className="ain-field">
        <label className="ain-field__label" htmlFor={statusId}>
          Status
        </label>
        <select id={statusId} className="ain-field__input" value={status} onChange={(e) => setStatus(Number(e.target.value))}>
          <option value={301}>{statusLabel(301)}</option>
          <option value={302}>{statusLabel(302)}</option>
        </select>
      </div>
      {error && <Notice tone="error">{error}</Notice>}
      <div className="ain-globals-structure__addactions">
        <Button size="sm" onClick={onCancel} disabled={busy}>
          Cancel
        </Button>
        <Button size="sm" type="submit" disabled={busy || from.trim() === "" || target.trim() === ""}>
          {busy ? "Saving…" : submitLabel}
        </Button>
      </div>
    </form>
  );
}

/* --- Import ---------------------------------------------------------------- */

function ImportRedirects({ onImported }: { onImported: () => void }) {
  const [csv, setCsv] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [result, setResult] = useState<ImportResult | null>(null);
  const textId = useId();

  const pick = async (e: ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    if (!file) return;
    try {
      setCsv(await file.text());
      setResult(null);
    } catch (err) {
      setError(`Couldn’t read the file: ${message(err)}`);
    }
  };

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setError(null);
    setResult(null);
    try {
      const res = await call<ImportResult>(IMPORT_URL, { method: "POST", json: { csv } });
      setResult(res);
      if (res.created || res.updated) onImported();
    } catch (err) {
      setError(message(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <form className="ain-globals-redirects__form" onSubmit={(e) => void submit(e)}>
      <div className="ain-field">
        <label className="ain-field__label" htmlFor={textId}>
          Lines to import
        </label>
        <textarea
          id={textId}
          className="ain-field__input ain-globals-redirects__csv"
          rows={5}
          value={csv}
          spellCheck={false}
          placeholder={"/old-page,/new-page\n/old-offer;/offers;302"}
          onChange={(e) => setCsv(e.target.value)}
        />
      </div>
      <label className="ain-globals-redirects__file">
        <span>Or pick a .csv file</span>
        <input type="file" accept=".csv,text/csv,text/plain" onChange={(e) => void pick(e)} />
      </label>
      {error && <Notice tone="error">{error}</Notice>}
      {result && (
        <div className="ain-globals-redirects__result">
          <Notice tone="success">
            {result.created} added, {result.updated} updated
          </Notice>
          {result.skipped.length > 0 && (
            <>
              <p className="ain-globals-redirects__meta">
                {result.skipped.length === 1 ? "One line was skipped:" : `${result.skipped.length} lines were skipped:`}
              </p>
              <ul className="ain-globals-structure__moves" aria-label="Skipped lines">
                {result.skipped.map((s) => (
                  <li key={s.line}>
                    Line {s.line}: <code>{s.text}</code> ({s.reason})
                  </li>
                ))}
              </ul>
            </>
          )}
        </div>
      )}
      <div className="ain-globals-structure__addactions">
        <Button size="sm" type="submit" disabled={busy || csv.trim() === ""}>
          {busy ? "Importing…" : "Import"}
        </Button>
      </div>
    </form>
  );
}

/* --- Addresses visitors could not find ------------------------------------- */

function MissingAddresses({
  version,
  onMapped,
  onCount,
}: {
  version: number;
  onMapped: () => void;
  onCount: (n: number) => void;
}) {
  const [items, setItems] = useState<MissingAddress[] | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    let live = true;
    call<{ items: MissingAddress[] }>(MISSING_URL)
      .then((res) => live && setItems(res.items ?? []))
      .catch((e) => live && setError(`Couldn’t load the list: ${message(e)}`));
    return () => {
      live = false;
    };
  }, [version]);

  useEffect(() => {
    if (items !== null) onCount(items.length);
  }, [items, onCount]);

  const drop = (path: string, langcode: string) =>
    setItems((list) => (list ?? []).filter((m) => !(m.path === path && m.langcode === langcode)));

  if (error) return <Notice tone="error">{error}</Notice>;
  if (items === null) return <LoadingState variant="fields" label="Loading addresses" />;
  if (items.length === 0) return <EmptyState>No missing addresses recorded.</EmptyState>;

  return (
    <ul className="ain-globals-redirects__list" aria-label="Addresses visitors could not find">
      {items.map((m) => (
        <MissingRow
          key={`${m.langcode}:${m.path}`}
          item={m}
          onDone={() => drop(m.path, m.langcode)}
          onMapped={onMapped}
        />
      ))}
    </ul>
  );
}

function MissingRow({ item: m, onDone, onMapped }: { item: MissingAddress; onDone: () => void; onMapped: () => void }) {
  const [mapping, setMapping] = useState(false);
  const [page, setPage] = useState<number | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const send = async (body: Record<string, unknown>, after?: () => void) => {
    setBusy(true);
    setError(null);
    try {
      await call(MISSING_URL, { method: "POST", json: { path: m.path, ...body } });
      after?.();
      onDone();
    } catch (e) {
      setError(message(e));
      setBusy(false);
    }
  };

  return (
    <li className="ain-globals-redirects__row ain-globals-redirects__missing" data-path={m.path}>
      <div className="ain-globals-redirects__body">
        <div className="ain-globals-redirects__missingline">
          <code className="ain-globals-redirects__from" title={m.path}>
            {m.path}
          </code>
          <MetaLine
            parts={[
              `Asked ${m.count === 1 ? "once" : `${m.count} times`}`,
              `last seen ${relativeTime(m.last_seen)}`,
              m.langcode ? `Language: ${m.langcode}` : null,
            ]}
          />
          {!mapping && (
            <div className="ain-globals-redirects__missingactions">
              <Button variant="quiet" size="sm" onClick={() => setMapping(true)} disabled={busy}>
                Send to a page
              </Button>
              <Button variant="quiet" size="sm" onClick={() => void send({ dismiss: true })} disabled={busy}>
                Dismiss
              </Button>
            </div>
          )}
        </div>
        {mapping && (
          <div className="ain-globals-redirects__form">
            <TreePagePicker label={`Page for ${m.path}`} onChange={setPage} />
            <div className="ain-globals-structure__addactions">
              <Button size="sm" onClick={() => setMapping(false)} disabled={busy}>
                Cancel
              </Button>
              <Button size="sm" onClick={() => page !== null && void send({ page }, onMapped)} disabled={busy || page === null}>
                {busy ? "Saving…" : "Send here"}
              </Button>
            </div>
          </div>
        )}
        {error && <Notice tone="error">{error}</Notice>}
      </div>
    </li>
  );
}

function MetaLine({ parts }: { parts: (ReactNode | null)[] }) {
  const shown = parts.filter((p) => p != null);
  return (
    <p className="ain-globals-redirects__meta">
      {shown.map((p, i) => (
        <span key={i}>
          {i > 0 && <span className="ain-globals-redirects__dot" aria-hidden="true">·</span>}
          {p}
        </span>
      ))}
    </p>
  );
}

/* --- A page from the site tree (m5-18) ----------------------------------- */

const OTHER = "other";

/**
 * Pick a page the way the site is arranged: the Navigation & Pages tree, in
 * order and indented, each with its address. "Another page" (or a person who
 * cannot read the tree) falls back to the page search.
 */
function TreePagePicker({ label, onChange }: { label: string; onChange: (page: number | null) => void }) {
  const id = useId();
  const [tree, setTree] = useState<TreePage[] | null | undefined>(undefined);
  const [value, setValue] = useState("");
  const [search, setSearch] = useState("");
  useEffect(() => {
    let live = true;
    void loadSiteTree().then((t) => live && setTree(t));
    return () => {
      live = false;
    };
  }, []);

  if (tree === undefined) return <LoadingState label="Loading pages" />;
  const searching = !tree?.length || value === OTHER;
  return (
    <>
      {!!tree?.length && (
        <div className="ain-field">
          <label className="ain-field__label" htmlFor={id}>
            {label}
          </label>
          <select
            id={id}
            className="ain-field__input"
            value={value}
            onChange={(e) => {
              setValue(e.target.value);
              onChange(e.target.value && e.target.value !== OTHER ? Number(e.target.value) : pageOfToken(search));
            }}
          >
            <option value="">Choose a page</option>
            {tree.map((p) => (
              <option key={p.page} value={String(p.page)}>
                {"\u00a0\u00a0\u00a0".repeat(p.depth)}
                {p.title} · {p.address}
                {p.published ? "" : " (draft)"}
              </option>
            ))}
            <option value={OTHER}>Another page (search)…</option>
          </select>
        </div>
      )}
      {searching && (
        <ReferenceField
          label={tree?.length ? "Search pages" : label}
          value={search}
          onChange={(v) => {
            const next = typeof v === "string" ? v : "";
            setSearch(next);
            onChange(pageOfToken(next));
          }}
          types={["node"]}
        />
      )}
    </>
  );
}
