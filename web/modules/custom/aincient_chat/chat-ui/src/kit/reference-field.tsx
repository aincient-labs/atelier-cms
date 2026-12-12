import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import type { ReactNode } from "react";
import { Button } from "./button";
import { Dialog } from "./dialog";
import { CheckIcon, CopyIcon, DocumentIcon, ImageIcon, MoreHorizontalIcon, PlusIcon, SpinnerIcon, UploadIcon } from "./icons";
import { Menu, MenuItem, MenuLabel, MenuRadioGroup, MenuRadioItem, MenuSeparator } from "./menu";
import { NewTabMark } from "./new-tab";
import { filterPages, usePageIndex } from "./page-index";
import { Popover } from "./popover";
import { Skeleton } from "./skeleton";
import { apiUrl } from "../console-config";
import { LoadingState } from "./loading-state";
import { Notice } from "./notice";

/**
 * The studio's ONE reference control — media, embeddable nodes, global blocks.
 *
 * Every page-schema reference is a plain text TOKEN (`media:<id>`,
 * `entity:node:<id>[@vm]`, `block:<id>`) resolved at render. The control is one
 * compact ROW (0563 m7): the thumbnail, the name and a description derived live
 * from the token (GET /atelier/reference/resolve), never stored. The row opens
 * the picker: a dialog for images (a grid needs room), a pop-over for pages
 * (the page index, kit/page-index.ts) and other types (the catalog search,
 * GET /atelier/reference/search). Its ⋯ menu holds Replace, Edit, the view
 * mode (embeds), Reference token (copy or paste the raw token) and Remove, so
 * the token is there for whoever needs it and in nobody else's way. A token
 * pasted into a picker's search box is offered as-is.
 *
 * Per-type behaviour is layered through props: `allowUpload` (media),
 * `viewModes` (embed → composes a `@vm` suffix), and `onEdit`/`onCreate` (blocks,
 * which edit in-studio rather than at a URL).
 */

const SEARCH_URL = apiUrl("/reference/search");
const RESOLVE_URL = apiUrl("/reference/resolve");
const UPLOAD_URL = apiUrl("/media/upload");

/** The uniform shape every reference resolves to (mirrors ReferenceDescriptor.php). */
export type ReferenceDescriptor = {
  token: string;
  type: string;
  label: string;
  description: string;
  thumb: string | null;
  status: "published" | "unpublished" | null;
  edit_url: string | null;
  meta: Record<string, unknown>;
};

export type ViewMode = { id: string; label: string };

/** Split a token into its base (`entity:node:<id>`/`media:<id>`) + `@<vm>`. */
function parseToken(token: string): { base: string; viewMode: string } | null {
  const m = /^(entity:[a-z][a-z0-9_]*:\d+|media:\d+)(?:@([a-z0-9_]+))?$/.exec(token.trim());
  return m ? { base: m[1], viewMode: m[2] ?? "" } : null;
}

/** The status badge: a page that is not published is a Draft (0563). */
const statusLabel = (item: ReferenceDescriptor): string | null =>
  item.status !== "unpublished" ? null : item.type === "node" ? "Draft" : "unpublished";

/** Picker rows shown per batch; "Show more" fetches the next batch. */
export const PICKER_BATCH = 24;

/**
 * Search results kept for the browser session, keyed by types + query + limit,
 * so reopening a picker shows the last list at once while it refreshes. An
 * upload clears it (the library changed).
 */
const searchCache = new Map<string, ReferenceDescriptor[]>();

/** Forget cached search results (tests; after an upload). */
export function clearReferenceSearchCache(): void {
  searchCache.clear();
}

/** Compose a base token + view mode into the stored token string. */
const compose = (base: string, viewMode: string): string => (viewMode ? `${base}@${viewMode}` : base);

export function ReferenceField({
  label,
  meaning,
  value,
  onChange,
  disabled = false,
  types,
  allowUpload = false,
  viewModes,
  onEdit,
  onCreate,
  createLabel = "New",
  dirty = false,
  revert,
  adornment,
  hideLabel = false,
  thumb = "photo",
  whenUnpublished,
}: {
  label: string;
  meaning?: string;
  value: unknown;
  onChange: (value: unknown) => void;
  disabled?: boolean;
  /** The reference types this prop accepts, e.g. ["media"] or ["node"]. */
  types: string[];
  /** Media only: offer an upload button in the picker. */
  allowUpload?: boolean;
  /** Embed only: view-mode options; selecting one composes a `@vm` suffix. */
  viewModes?: ViewMode[];
  /** In-studio edit (blocks have no edit URL); receives the current token. */
  onEdit?: (token: string) => void;
  /** Create action (e.g. "New block"); shown in the picker bar. */
  onCreate?: () => void;
  createLabel?: string;
  /** This field differs from the saved baseline (page studio per-field dirty). */
  dirty?: boolean;
  /** The pre-built per-field revert marker, shown beside the label when dirty. */
  revert?: ReactNode;
  /** A static badge shown beside the label (e.g. the hands-on marker). */
  adornment?: ReactNode;
  /** Kept for older hosts: the row is compact everywhere now (0563 m7). */
  compact?: boolean;
  /** How the thumbnail shows the image: `photo` fills the square (the default);
   *  `mark` shows a logo whole; `mark-on-dark` does so on a dark tile, for a
   *  light logo that would vanish on the light square (DECISIONS 0559). */
  thumb?: "photo" | "mark" | "mark-on-dark";
  /** Suppress the label row — the HOST already labels this control (LinkField
   *  puts the label on its own line above it). `label` is still required, and
   *  still names the control for assistive tech. */
  hideLabel?: boolean;
  /** Shown under the control while the chosen reference is unpublished, for a
   *  slot where that has a consequence visitors see (the front page, 0562). */
  whenUnpublished?: ReactNode;
}) {
  const current = typeof value === "string" ? value.trim() : "";
  const parsed = parseToken(current);
  const selectedToken = parsed ? parsed.base : current;
  const [open, setOpen] = useState(false);
  const [tokenOpen, setTokenOpen] = useState(false);
  // The resolved descriptor, kept with the token it is for: a stale one (the
  // value changed, the new one is still resolving) reads as "loading", not as
  // a missing reference.
  const [resolved, setResolved] = useState<{ token: string; item: ReferenceDescriptor | null } | null>(null);
  const preview = resolved && resolved.token === current ? resolved.item : undefined;
  const rowRef = useRef<HTMLButtonElement>(null);

  // Resolve the current token → descriptor (the row's preview), debounced so a
  // pasted token doesn't hammer the endpoint.
  useEffect(() => {
    if (current === "") return;
    let live = true;
    const t = window.setTimeout(() => {
      fetch(`${RESOLVE_URL}?token=${encodeURIComponent(current)}`, { credentials: "same-origin" })
        .then((r) => (r.ok ? r.json() : Promise.reject(new Error(`HTTP ${r.status}`))))
        .then((data) => live && setResolved({ token: current, item: (data?.item as ReferenceDescriptor | null) ?? null }))
        .catch(() => live && setResolved({ token: current, item: null }));
    }, 200);
    return () => {
      live = false;
      window.clearTimeout(t);
    };
  }, [current]);

  // A picked / uploaded / pasted token: compose the current view mode if the field has one.
  const pickToken = useCallback(
    (token: string) => {
      const picked = parseToken(token);
      onChange(viewModes && picked && !picked.viewMode ? compose(picked.base, parsed?.viewMode ?? "") : token);
      setOpen(false);
    },
    [onChange, viewModes, parsed],
  );

  const setViewMode = useCallback(
    (vm: string) => {
      if (parsed) onChange(compose(parsed.base, vm));
    },
    [onChange, parsed],
  );

  const isMedia = types.length === 1 && types[0] === "media";
  const isPage = types.length === 1 && types[0] === "node" && !viewModes;
  const noun = isMedia ? "an image" : isPage ? "a page" : "an item";
  const Icon = isMedia ? ImageIcon : DocumentIcon;
  const status = preview ? statusLabel(preview) : null;
  const name = current === "" ? `Choose ${noun}…` : preview === undefined ? "" : preview ? preview.label || "Untitled" : "Not found";
  const vmLabel = parsed && viewModes ? viewModes.find((vm) => vm.id === parsed.viewMode)?.label : undefined;
  const sub =
    current === ""
      ? ""
      : preview === null
        ? `${current}: it may have been deleted`
        : [preview?.description, vmLabel && `Shown as ${vmLabel}`].filter(Boolean).join(" · ");
  const editUrl = preview?.edit_url ?? null;
  // A menu item that opens another layer waits for the menu to close and hand
  // focus back to its trigger, or that focus move would close the new layer.
  const afterMenu = (fn: () => void) => window.setTimeout(fn, 0);

  const thumbClass = `ain-media__thumb${thumb === "photo" ? "" : " ain-media__thumb--mark"}${thumb === "mark-on-dark" ? " ain-media__thumb--on-dark" : ""}`;
  const main = (
    <button
      ref={rowRef}
      type="button"
      className="ain-btn ain-ref__main"
      data-empty={current === "" || undefined}
      disabled={disabled}
      aria-haspopup="dialog"
      aria-expanded={open}
      aria-busy={name === "" || undefined}
      aria-label={`${label}: ${name || current}${status ? ` (${status})` : ""}`}
      title={disabled ? "Inherited from the source layout" : current ? `Change ${label.toLowerCase()}` : undefined}
      onClick={isMedia ? () => setOpen((o) => !o) : undefined}
    >
      <span className={thumbClass} aria-hidden="true">
        {preview?.thumb ? <img src={preview.thumb} alt="" /> : <Icon className="ain-media__thumbicon" />}
      </span>
      <span className="ain-ref__text">
        <span className="ain-ref__name">
          {name === "" ? <Skeleton variant="short" /> : <span className="ain-ref__label">{name}</span>}
          {status && <span className="ain-ref__status">{status}</span>}
        </span>
        {sub && <span className="ain-ref__desc">{sub}</span>}
      </span>
    </button>
  );

  const picker = isPage ? (
    <PageIndexPicker selected={selectedToken} onPick={pickToken} />
  ) : (
    <ReferencePicker
      types={types}
      selected={selectedToken}
      allowUpload={allowUpload}
      onCreate={onCreate}
      createLabel={createLabel}
      onPick={pickToken}
    />
  );

  return (
    <div className="ain-field ain-media ain-ref" data-dirty={dirty || undefined} title={meaning}>
      {!hideLabel && (
        <span className="ain-field__label">
          {adornment}
          <span className="ain-field__labeltext">{label}</span>
          {revert}
        </span>
      )}
      <div className="ain-ref__row">
        {isMedia ? (
          main
        ) : (
          <Popover trigger={main} open={open && !disabled} onOpenChange={setOpen} label={`Choose ${label.toLowerCase()}`} className="ain-ref__pop">
            {picker}
          </Popover>
        )}
        {current !== "" && !disabled && (
          <Menu
            label={`${label} actions`}
            trigger={
              <button type="button" className="ain-btn ain-iconbtn ain-ref__more" aria-label={`More for ${label.toLowerCase()}`} title="More">
                <MoreHorizontalIcon />
              </button>
            }
          >
            <MenuItem onSelect={() => afterMenu(() => setOpen(true))}>Replace…</MenuItem>
            {editUrl ? (
              <MenuItem asChild>
                <a className="ain-menu__item" href={editUrl} target="_blank" rel="noreferrer">
                  {isMedia ? "Edit in Library" : "Edit"}
                  <NewTabMark />
                </a>
              </MenuItem>
            ) : onEdit ? (
              <MenuItem onSelect={() => onEdit(current)}>
                Edit
                <NewTabMark />
              </MenuItem>
            ) : null}
            {parsed && viewModes && (
              <>
                <MenuSeparator />
                <MenuLabel>Show as</MenuLabel>
                <MenuRadioGroup value={parsed.viewMode} onValueChange={setViewMode}>
                  {viewModes.map((vm) => (
                    <MenuRadioItem key={vm.id} value={vm.id}>
                      {vm.label}
                    </MenuRadioItem>
                  ))}
                </MenuRadioGroup>
                <MenuSeparator />
              </>
            )}
            <MenuItem onSelect={() => afterMenu(() => setTokenOpen(true))}>Reference token…</MenuItem>
            <MenuItem danger onSelect={() => onChange("")}>
              Remove
            </MenuItem>
          </Menu>
        )}
      </div>
      {preview?.status === "unpublished" &&
        (whenUnpublished ??
          (preview.type === "node" ? (
            <Notice tone="warning">
              {viewModes
                ? "This page is a draft: visitors see it here once it is published."
                : "This page is a draft: the link stays hidden from visitors until it is published."}
            </Notice>
          ) : null))}
      {isMedia && (
        <Dialog
          open={open && !disabled}
          onOpenChange={setOpen}
          title={`Choose ${label.toLowerCase()}`}
          closeButton
          returnFocus={rowRef}
          className="ain-ref__dialog"
        >
          {picker}
        </Dialog>
      )}
      {tokenOpen && (
        <TokenDialog
          token={current}
          onClose={() => setTokenOpen(false)}
          onUse={(token) => {
            onChange(token);
            setTokenOpen(false);
          }}
          returnFocus={rowRef}
        />
      )}
    </div>
  );
}

/* ------------------------------------------------------------- token dialog */

/**
 * The reference as stored, for the few who need it: copy it, or paste another
 * one. Behind the ⋯ menu so the token never stands in a person's way (0563 m7).
 */
function TokenDialog({
  token,
  onClose,
  onUse,
  returnFocus,
}: {
  token: string;
  onClose: () => void;
  onUse: (token: string) => void;
  returnFocus: React.RefObject<HTMLElement | null>;
}) {
  const [draft, setDraft] = useState(token);
  const [copied, setCopied] = useState(false);
  const copy = () => {
    navigator.clipboard
      ?.writeText(token)
      .then(() => {
        setCopied(true);
        window.setTimeout(() => setCopied(false), 1200);
      })
      .catch(() => {});
  };
  return (
    <Dialog
      open
      onOpenChange={(o) => !o && onClose()}
      title="Reference token"
      description="What the page stores for this reference. Paste another token to point it somewhere else."
      returnFocus={returnFocus}
      onSubmit={(e) => {
        e.preventDefault();
        onUse(draft.trim());
      }}
      actions={
        <>
          <Button onClick={copy}>
            {copied ? <CheckIcon /> : <CopyIcon />}
            <span>{copied ? "Copied" : "Copy"}</span>
          </Button>
          <Button type="submit" variant="primary" disabled={draft.trim() === "" || draft.trim() === token}>
            Use this token
          </Button>
        </>
      }
    >
      <input
        className="ain-field__input ain-ref__token"
        aria-label="Reference token"
        value={draft}
        onChange={(e) => setDraft(e.target.value)}
        spellCheck={false}
      />
    </Dialog>
  );
}

/* ------------------------------------------------------- page index picker */

/** A token pasted into a picker's search box: picked as-is (0563 m7). */
export function pastedToken(query: string): string | null {
  const q = query.trim();
  return /^(?:media:\d+|block:\d+|entity:[a-z][a-z0-9_]*:\d+(?:@[a-z0-9_]+)?)$/.test(q) ? q : null;
}

function PageIndexPicker({ selected, onPick }: { selected: string | null; onPick: (token: string) => void }) {
  const pages = usePageIndex();
  const [query, setQuery] = useState("");
  const [shown, setShown] = useState(PICKER_BATCH);
  const hits = useMemo(() => (pages ? filterPages(pages, query) : []), [pages, query]);
  const pasted = pastedToken(query);
  useEffect(() => setShown(PICKER_BATCH), [query]);

  // No index for this person (or the request failed): the catalog search.
  if (pages === null) return <ReferencePicker types={["node"]} selected={selected} allowUpload={false} createLabel="" onPick={onPick} />;
  return (
    <div className="ain-mediapick">
      <div className="ain-mediapick__bar">
        <input
          className="ain-field__input"
          value={query}
          onChange={(e) => setQuery(e.target.value)}
          placeholder="Search pages by title or address…"
          aria-label="Search pages"
          spellCheck={false}
          autoFocus
        />
      </div>
      {pages === undefined ? (
        <LoadingState variant="fields" label="Loading pages" rows={2} className="ain-mediapick__loading" />
      ) : (
        <div className="ain-pagepick" role="listbox" aria-label="Pages">
          {pasted && (
            <button type="button" role="option" aria-selected={false} className="ain-btn ain-pagepick__item" onClick={() => onPick(pasted)}>
              <span className="ain-pagepick__title">
                Use <span className="ain-ref__tokentext">{pasted}</span>
              </span>
            </button>
          )}
          {hits.length === 0 && !pasted && <p className="ain-mediapick__empty">{query.trim() ? "No page matches." : "No pages yet."}</p>}
          {hits.slice(0, shown).map((p) => (
            <button
              key={p.page}
              type="button"
              role="option"
              aria-selected={p.token === selected}
              className="ain-btn ain-pagepick__item ain-pagepick__item--page"
              data-current={p.token === selected || undefined}
              onClick={() => onPick(p.token)}
              title={[...p.parents, p.title].join(" › ")}
            >
              <span className="ain-pagepick__title">
                {p.title || "Untitled"}
                {!p.published && <span className="ain-ref__status">Draft</span>}
              </span>
              <span className="ain-pagepick__address">{p.address}</span>
              {p.token === selected && <CheckIcon />}
            </button>
          ))}
        </div>
      )}
      {hits.length > shown && (
        <button type="button" className="ain-btn ain-topbtn ain-mediapick__more" onClick={() => setShown((n) => n + PICKER_BATCH)}>
          Show more
        </button>
      )}
    </div>
  );
}

/* --------------------------------------------------------------- picker panel */

function ReferencePicker({
  types,
  selected,
  allowUpload,
  onCreate,
  createLabel,
  onPick,
}: {
  types: string[];
  selected: string | null;
  allowUpload: boolean;
  onCreate?: () => void;
  createLabel: string;
  onPick: (token: string) => void;
}) {
  const [items, setItems] = useState<ReferenceDescriptor[] | null>(null);
  const [query, setQuery] = useState("");
  const [shown, setShown] = useState(PICKER_BATCH);
  const [error, setError] = useState<string | null>(null);
  const [uploading, setUploading] = useState(false);
  const fileInput = useRef<HTMLInputElement>(null);
  // A pure media field shows the thumbnail grid; anything else, a titled list.
  const grid = types.length === 1 && types[0] === "media";
  // Hosts pass `types` as an inline array literal (a new identity every
  // render); key the search on its content so a re-render doesn't refetch.
  const typesKey = types.join(",");

  // A new search starts from the first batch.
  useEffect(() => setShown(PICKER_BATCH), [query, typesKey]);

  useEffect(() => {
    const q = query.trim();
    // One more than shown, so the reply says whether there is a next batch.
    const params = new URLSearchParams({ types: typesKey, limit: String(shown + 1) });
    if (q) params.set("q", q);
    const key = params.toString();
    const cached = searchCache.get(key);
    if (cached) setItems(cached);
    const controller = new AbortController();
    const t = window.setTimeout(
      () => {
        fetch(`${SEARCH_URL}?${key}`, { credentials: "same-origin", signal: controller.signal })
          .then((r) => (r.ok ? r.json() : Promise.reject(new Error(`HTTP ${r.status}`))))
          .then((data) => {
            const rows: ReferenceDescriptor[] = Array.isArray(data?.items) ? data.items : [];
            searchCache.set(key, rows);
            setItems(rows);
            setError(null);
          })
          .catch((e) => {
            if (!controller.signal.aborted) setError(String(e));
          });
      },
      cached ? 0 : 180,
    );
    return () => {
      window.clearTimeout(t);
      controller.abort();
    };
  }, [query, typesKey, shown]);

  const upload = useCallback(
    async (file: File) => {
      setUploading(true);
      setError(null);
      try {
        const body = new FormData();
        body.append("file", file);
        const res = await fetch(UPLOAD_URL, { method: "POST", credentials: "same-origin", body });
        const data = await res.json().catch(() => null);
        if (!res.ok || !data?.item?.token) throw new Error(data?.error ?? `HTTP ${res.status}`);
        clearReferenceSearchCache();
        onPick(data.item.token as string);
      } catch (e) {
        setError(`Upload failed: ${e instanceof Error ? e.message : e}`);
      } finally {
        setUploading(false);
      }
    },
    [onPick],
  );

  const onFile = (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    if (file) void upload(file);
    e.target.value = "";
  };

  return (
    <div className="ain-mediapick">
      <div className="ain-mediapick__bar">
        <input
          className="ain-field__input"
          value={query}
          onChange={(e) => setQuery(e.target.value)}
          placeholder="Search…"
          aria-label="Search"
          spellCheck={false}
          autoFocus
        />
        {allowUpload && (
          <button
            type="button"
            className="ain-btn ain-topbtn"
            onClick={() => fileInput.current?.click()}
            disabled={uploading}
            title="Upload a new image"
          >
            {uploading ? <SpinnerIcon className="ain-spin" /> : <UploadIcon />}
            <span>Upload</span>
          </button>
        )}
        {onCreate && (
          <button type="button" className="ain-btn ain-topbtn" onClick={onCreate} title={createLabel}>
            <PlusIcon />
            <span>{createLabel}</span>
          </button>
        )}
        {allowUpload && <input ref={fileInput} type="file" accept="image/*" hidden onChange={onFile} />}
      </div>

      {error && <p className="ain-mediapick__error">{error}</p>}
      {pastedToken(query) && (
        <button type="button" className="ain-btn ain-pagepick__item" onClick={() => onPick(pastedToken(query) as string)}>
          <span className="ain-pagepick__title">
            Use <span className="ain-ref__tokentext">{pastedToken(query)}</span>
          </span>
        </button>
      )}

      {items === null ? (
        <LoadingState variant="fields" label="Loading the library" rows={2} className="ain-mediapick__loading" />
      ) : items.length === 0 ? (
        <p className="ain-mediapick__empty">{query.trim() ? "Nothing matches." : "Nothing here yet."}</p>
      ) : grid ? (
        <div className="ain-mediapick__grid" role="listbox" aria-label="Reference library">
          {items.slice(0, shown).map((item) => (
            <button
              key={item.token}
              type="button"
              role="option"
              aria-selected={item.token === selected}
              className="ain-btn ain-mediapick__cell"
              data-current={item.token === selected || undefined}
              onClick={() => onPick(item.token)}
              title={item.description ? `${item.label} — ${item.description}` : item.label}
            >
              {item.thumb ? <img src={item.thumb} alt="" loading="lazy" /> : <ImageIcon />}
              {item.token === selected && (
                <span className="ain-mediapick__check">
                  <CheckIcon />
                </span>
              )}
            </button>
          ))}
        </div>
      ) : (
        <div className="ain-pagepick" role="listbox" aria-label="References">
          {items.slice(0, shown).map((item) => (
            <button
              key={item.token}
              type="button"
              role="option"
              aria-selected={item.token === selected}
              className="ain-btn ain-pagepick__item"
              data-current={item.token === selected || undefined}
              onClick={() => onPick(item.token)}
              title={item.label}
            >
              <span className="ain-pagepick__title">
                {item.label || "Untitled"}
                {item.description && <span className="ain-ref__desc"> — {item.description}</span>}
                {statusLabel(item) && <span className="ain-ref__status">{statusLabel(item)}</span>}
              </span>
              {item.token === selected && <CheckIcon />}
            </button>
          ))}
        </div>
      )}
      {items !== null && items.length > shown && (
        <button type="button" className="ain-btn ain-topbtn ain-mediapick__more" onClick={() => setShown((n) => n + PICKER_BATCH)}>
          Show more
        </button>
      )}
    </div>
  );
}
