import { useId, useLayoutEffect, useMemo, useRef, useState } from "react";
import type { CSSProperties, DragEvent, FormEvent, KeyboardEvent, ReactNode } from "react";
import {
  ArrowRightIcon,
  Button,
  ChevronDownIcon,
  Dialog,
  DialogClose,
  ChevronRightIcon,
  GripIcon,
  Menu,
  MenuItem,
  Notice,
  PlusIcon,
  RAIL_SHEET_QUERY,
  useMediaQuery,
  invalidatePageIndex,
} from "@console/kit";
import {
  apiUrl,
  type ChromeMenuLink,
  type SiteStructure,
  type StructureDraftItem,
  type StructureMove,
} from "@console/sdk";
import { levelAt, moveLink, nestLink, outdentLink, reorderLink } from "./menu-tree";
import { RedirectsLink } from "./room-links";
import {
  computePrefixes,
  effectiveSegment,
  flattenStructure,
  indexStructure,
  menuLinksTo,
  pageLinkUrl,
  setSegment,
  type FlatRow,
} from "./structure-tree";

/**
 * The Structure view of Navigation & Pages (DECISIONS 0556, C-10): every page
 * of the site in one tree, the site structure. A page's address is its
 * parents' segments plus its own (`/services/web-design`), so the tree is also
 * the sitemap preview.
 *
 * The component owns no draft: the studio holds the draft tree (in the chrome
 * draft, published with everything else) and re-renders on every `onChange`.
 * Display facts — title, draft state, the title's own segment, the live
 * address — come from the manifest's decorated `structure`, looked up by page.
 *
 * Rows are for reading (room:D-02): one line each — the title, then the
 * address with its parents' part muted and the page's own part plain (the full
 * address is the row's tooltip and sits in the opened row). Branches fold, and
 * "Find a page" narrows the tree to the matches and their parents. Selecting a
 * row opens it in place — the address segment, the special-page role, header
 * placement, the Move menu and Add page here; below 1100px those details rise
 * as a sheet instead (room:D-04). There is no preview here (owner, 2026-12-11).
 *
 * Moving pages: the grip drags (native HTML5 DnD). The upper quarter of a row
 * drops before it, the lower quarter after it (or, on an unfolded parent, in
 * as its first sub-page), the middle in as its last sub-page; a labelled
 * marker at the landing depth says which (owner, 2026-12-11). Also the opened
 * row's Move menu, and Alt+arrow on the focused row (room:C-03) — focus stays
 * on the moved row and a live region says where it went. The tree moves
 * themselves are `menu-tree.ts`'s.
 *
 * Two actions write at once, outside the draft: "Add page here" creates an
 * empty draft page already placed (the studio adds it to draft AND baseline),
 * and the one-time "Update addresses" for a site whose addresses don't follow
 * the structure yet.
 */

const PREVIEW_URL = apiUrl("/structure/preview");
const UPDATE_URL = apiUrl("/structure/update-addresses");
const ADD_URL = apiUrl("/structure/add-page");

/** The reply of POST /structure/add-page. */
export type AddedPage = { page: number; parent: number; edit_url: string; structure: SiteStructure };

async function json<T>(url: string, init?: RequestInit): Promise<T> {
  const res = await fetch(url, { credentials: "same-origin", ...init });
  const data = await res.json().catch(() => null);
  if (!res.ok) throw new Error(data?.error ?? `HTTP ${res.status}`);
  return data as T;
}

const post = <T,>(url: string, body: unknown) =>
  json<T>(url, {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify(body),
  });

/** What a draft tree would move, without writing (D-03's first step). */
export function previewStructure(tree: StructureDraftItem[]): Promise<{ moves: StructureMove[]; error: string | null }> {
  return post(PREVIEW_URL, { tree });
}

/** "Web design: /web-design → /services/web-design" — one line per moved address. */
function MoveList({ moves }: { moves: StructureMove[] }) {
  return (
    <ul className="ain-globals-structure__moves">
      {moves.map((m) => (
        <li key={`${m.page}-${m.langcode}`}>
          <span className="ain-globals-structure__movetitle">{m.title}</span>: <code>{m.from}</code>{" "}
          <ArrowRightIcon />
          <span className="ain-sr-only">to</span> <code>{m.to}</code>
        </li>
      ))}
    </ul>
  );
}

/**
 * The Publish confirmation when a structure change moves addresses (D-03):
 * every address that moves, one line per page, then Cancel / Publish.
 */
export function StructureMovesDialog({
  moves,
  onCancel,
  onConfirm,
}: {
  moves: StructureMove[] | null;
  onCancel: () => void;
  onConfirm: () => void;
}) {
  return (
    <Dialog
      open={moves !== null}
      onOpenChange={(open) => {
        if (!open) onCancel();
      }}
      title={moves?.length === 1 ? "One address will move" : `${moves?.length ?? 0} addresses will move`}
      description="Every old address will redirect to the new one."
      actions={
        <>
          <DialogClose>
            <Button>Cancel</Button>
          </DialogClose>
          <Button variant="primary" onClick={onConfirm}>
            Publish
          </Button>
        </>
      }
    >
      <MoveList moves={moves ?? []} />
    </Dialog>
  );
}

/**
 * Where an in-flight drag would land, relative to the row at `path`: beside it
 * (before / after, same level) or inside it (nest = last sub-page, first =
 * first sub-page).
 */
type DropWhere = "before" | "after" | "nest" | "first";
type DropTarget = { path: string; where: DropWhere } | null;

/** The drop marker's words: where the page lands, in plain terms. */
export function dropLabel(where: DropWhere, title: string): string {
  switch (where) {
    case "before":
      return `Before \u201c${title}\u201d, same level`;
    case "after":
      return `After \u201c${title}\u201d, same level`;
    case "first":
      return `Inside \u201c${title}\u201d, as its first sub-page`;
    default:
      return `Inside \u201c${title}\u201d, as a sub-page`;
  }
}

/** The special-page slots a row can hold (front / 404 / 403). */
export type PageRole = "front" | "page_404" | "page_403";
const ROLE_LABELS: Record<PageRole, string> = {
  front: "Front page",
  page_404: "Not-found page (404)",
  page_403: "Access-denied page (403)",
};
const ROLES = Object.keys(ROLE_LABELS) as PageRole[];

/** One of the four tree moves, by keyboard (Alt+arrow) or the Move menu (room:C-03). */
type Move = "up" | "down" | "in" | "out";
const MOVE_KEYS: Record<string, Move> = { ArrowUp: "up", ArrowDown: "down", ArrowRight: "in", ArrowLeft: "out" };

/** The row's select button for `page`, to move focus to it. */
const rowButton = (root: HTMLElement | null, page: number) =>
  root?.querySelector<HTMLButtonElement>(`[data-page="${page}"] .ain-globals-structure__select`) ?? null;

export function StructureView({
  structure,
  tree,
  draftChanged,
  headerLinks,
  roles = {},
  onChange,
  onAddToHeader,
  onRole,
  onPageAdded,
  onStructureReplaced,
}: {
  /** The manifest's decorated structure (titles, addresses); null = no structure. */
  structure: SiteStructure | null;
  /** The draft tree (what Publish sends). */
  tree: StructureDraftItem[];
  /** Whether the draft tree differs from the saved one (blocks Update addresses). */
  draftChanged: boolean;
  headerLinks: ChromeMenuLink[];
  /** The draft's special-page slots (`entity:node:<id>` tokens, '' = default). */
  roles?: Partial<Record<PageRole, string>>;
  onChange: (tree: StructureDraftItem[]) => void;
  onAddToHeader: (link: ChromeMenuLink) => void;
  /** Make `page` the page for `role`, or (null) take every role off it. */
  onRole?: (page: number, role: PageRole | null) => void;
  onPageAdded: (added: AddedPage) => void;
  onStructureReplaced: (structure: SiteStructure) => void;
}) {
  const index = useMemo(() => indexStructure(structure?.tree), [structure]);
  const langcode = structure?.langcode ?? "en";
  const nested = structure?.nested ?? true;
  const prefixes = useMemo(() => computePrefixes(tree, langcode, index), [tree, langcode, index]);
  const rows = useMemo(() => flattenStructure(tree), [tree]);
  // Folded branches (by page id) and the "Find a page" filter.
  const [folded, setFolded] = useState<Set<number>>(() => new Set());
  const [find, setFind] = useState("");
  // Below 1100px the opened row's details rise as a sheet (room:D-04).
  const narrow = useMediaQuery(RAIL_SHEET_QUERY);

  // The open row (room:D-02): one at a time, by page id.
  const [open, setOpen] = useState<number | null>(null);
  // "Add page here": which parent's form is open (0 = the top-level one).
  const [adding, setAdding] = useState<number | null>(null);
  const [added, setAdded] = useState<{ title: string; edit_url: string } | null>(null);
  const [updated, setUpdated] = useState(false);
  // What the last keyboard move did, for screen readers.
  const [announce, setAnnounce] = useState("");
  const listRef = useRef<HTMLUListElement | null>(null);
  // The row to focus once a keyboard move has re-rendered the tree.
  const refocus = useRef<number | null>(null);

  const titleOf = (page: number) => index.get(page)?.title?.trim() || `Page ${page}`;
  const addressOf = (item: StructureDraftItem): string =>
    nested
      ? `${prefixes.get(item.page) ?? "/"}${effectiveSegment(item, langcode, index.get(item.page))}`
      : (index.get(item.page)?.address ?? `/${effectiveSegment(item, langcode, index.get(item.page))}`);
  const roleOf = (page: number): PageRole | null =>
    ROLES.find((r) => roles[r] === pageLinkUrl(page)) ?? null;

  const openRow = rows.find((r) => r.item.page === open) ?? null;

  // The rows on screen: a filter shows the matches and their parents (and
  // ignores folding); otherwise a folded branch hides its sub-pages.
  const query = find.trim().toLowerCase();
  const shown = useMemo(() => {
    if (query) {
      const keep = new Set<string>();
      for (const r of rows) {
        const hit =
          titleOf(r.item.page).toLowerCase().includes(query) || addressOf(r.item).toLowerCase().includes(query);
        if (hit) r.path.forEach((_, i) => keep.add(r.path.slice(0, i + 1).join(".")));
      }
      return rows.filter((r) => keep.has(r.path.join(".")));
    }
    const hidden: number[][] = [];
    return rows.filter((r) => {
      if (hidden.some((h) => h.every((v, i) => r.path[i] === v))) return false;
      if (folded.has(r.item.page) && r.item.children.length > 0) hidden.push(r.path);
      return true;
    });
    // titleOf/addressOf read index/prefixes, both covered by rows/tree deps.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [rows, folded, query, index, prefixes]);
  const toggleFold = (page: number) =>
    setFolded((f) => {
      const next = new Set(f);
      if (!next.delete(page)) next.add(page);
      return next;
    });

  useLayoutEffect(() => {
    if (refocus.current === null) return;
    rowButton(listRef.current, refocus.current)?.focus();
    refocus.current = null;
  });

  const commit = (next: StructureDraftItem[]) => {
    if (next !== tree) onChange(next);
  };

  const canMove = (row: FlatRow, move: Move) =>
    move === "up" || move === "in" ? row.index > 0 : move === "down" ? row.index < row.siblings - 1 : row.depth > 0;

  const moveRow = (row: FlatRow, move: Move, fromKeyboard = false) => {
    if (!canMove(row, move)) return;
    const parent = row.path.slice(0, -1);
    const next =
      move === "up" || move === "down"
        ? reorderLink(tree, parent, row.index, row.index + (move === "up" ? -1 : 1))
        : move === "in"
          ? nestLink(tree, parent, row.index, row.index - 1)
          : outdentLink(tree, row.path);
    if (next === tree) return;
    const title = titleOf(row.item.page);
    if (move === "in") {
      setAnnounce(`${title} moved under ${titleOf(levelAt(tree, parent)[row.index - 1].page)}.`);
    } else if (move === "out") {
      setAnnounce(`${title} moved out one level.`);
    } else {
      setAnnounce(`${title} moved ${move}.`);
    }
    if (fromKeyboard) refocus.current = row.item.page;
    commit(next);
  };

  // Arrow keys walk the rows; Alt+arrow moves the focused one (room:C-03).
  const onRowKey = (e: KeyboardEvent<HTMLButtonElement>, row: FlatRow, at: number) => {
    const move = MOVE_KEYS[e.key];
    if (!move) return;
    if (e.altKey) {
      e.preventDefault();
      moveRow(row, move, true);
      return;
    }
    if (move === "up" || move === "down") {
      const target = shown[at + (move === "up" ? -1 : 1)];
      if (target) {
        e.preventDefault();
        rowButton(listRef.current, target.item.page)?.focus();
      }
    }
  };

  // --- Drag (menu-editor's idiom): the source path in a ref, the indicator in state.
  const dragFrom = useRef<number[] | null>(null);
  const [drop, setDrop] = useState<DropTarget>(null);
  const [dragging, setDragging] = useState<string | null>(null);
  const endDrag = () => {
    dragFrom.current = null;
    setDrop(null);
    setDragging(null);
  };
  // Zones on the row's own line (not its opened details): a quarter each edge,
  // the middle half nests. Below an unfolded parent the next row is its first
  // sub-page, so its lower edge means "first sub-page", not "after the branch".
  const zoneAt = (e: DragEvent<HTMLLIElement>, row: FlatRow): DropWhere => {
    const line = e.currentTarget.querySelector(".ain-globals-structure__line") ?? e.currentTarget;
    const box = line.getBoundingClientRect();
    const y = e.clientY - box.top;
    if (y < box.height / 4) return "before";
    if (y <= (box.height * 3) / 4) return "nest";
    const unfolded = row.item.children.length > 0 && (query !== "" || !folded.has(row.item.page));
    return unfolded ? "first" : "after";
  };
  const runDrop = (from: number[], row: FlatRow, where: DropWhere) => {
    const parent = row.path.slice(0, -1);
    if (where === "nest") return moveLink(tree, from, row.path, row.item.children.length);
    if (where === "first") return moveLink(tree, from, row.path, 0);
    return moveLink(tree, from, parent, where === "before" ? row.index : row.index + 1);
  };

  if (!structure) {
    return (
      <p className="ain-studio__groupnote">
        This site has no site structure yet, so its pages keep the addresses they have.
      </p>
    );
  }

  const pageAdded = (res: AddedPage, newTitle: string) => {
    setAdding(null);
    setAdded({ title: newTitle, edit_url: res.edit_url });
    onPageAdded(res);
  };

  const details = (row: FlatRow) => {
    const page = row.item.page;
    const title = titleOf(page);
    const info = index.get(page);
    return (
      <RowDetails
        title={title}
        prefix={nested ? (prefixes.get(page) ?? "/") : "/"}
        currentAddress={nested ? null : (info?.address ?? null)}
        segment={row.item.segments[langcode] ?? ""}
        placeholder={info?.title_segment ?? ""}
        inHeader={menuLinksTo(headerLinks, page)}
        role={roleOf(page)}
        canMove={(m) => canMove(row, m)}
        adding={adding === page}
        onSegment={(v) => onChange(setSegment(tree, page, langcode, v))}
        onMove={(m) => moveRow(row, m)}
        onRole={onRole ? (r) => onRole(page, r) : undefined}
        onAddHere={() => setAdding(adding === page ? null : page)}
        onAddToHeader={() => onAddToHeader({ title, url: pageLinkUrl(page), enabled: true, children: [] })}
        addForm={
          adding === page ? (
            <AddPageForm parent={page} parentTitle={title} onCancel={() => setAdding(null)} onAdded={pageAdded} />
          ) : null
        }
      />
    );
  };

  return (
    <div className="ain-globals-structure">
      {!nested && (
        <UpdateAddresses
          draftChanged={draftChanged}
          onUpdated={(next) => {
            setUpdated(true);
            onStructureReplaced(next);
          }}
        />
      )}
      {updated && (
        <Notice tone="success">
          Addresses updated. Each old address now redirects to the new one. <RedirectsLink />
        </Notice>
      )}

      <p className="ain-studio__groupnote">
        A page&apos;s address is its parents&apos; address plus its own last part. Select a page to
        change it; drag the handle (or Alt and the arrow keys) to move it.
      </p>

      {rows.length > 0 && (
        <input
          className="ain-field__input ain-globals-structure__find"
          type="search"
          value={find}
          placeholder="Find a page"
          aria-label="Find a page by title or address"
          onChange={(e) => setFind(e.target.value)}
        />
      )}

      {added && (
        <Notice tone="success">
          Added &ldquo;{added.title}&rdquo; as a draft.{" "}
          <a className="ain-globals-structure__open" href={added.edit_url}>
            Open in Content
          </a>
        </Notice>
      )}

      <p className="ain-sr-only" aria-live="polite">
        {announce}
      </p>

      {rows.length === 0 ? (
        <p className="ain-globals-menu__empty">No pages yet.</p>
      ) : shown.length === 0 ? (
        <p className="ain-globals-menu__empty">No page matches &ldquo;{find.trim()}&rdquo;.</p>
      ) : (
        <ul
          ref={listRef}
          className="ain-globals-structure__list"
          aria-label="Site structure"
          onDragLeave={(e) => {
            if (!e.currentTarget.contains(e.relatedTarget as Node | null)) setDrop(null);
          }}
        >
          {shown.map((row, at) => {
            const page = row.item.page;
            const info = index.get(page);
            const key = row.path.join(".");
            const role = roleOf(page);
            const isOpen = open === page;
            const hasKids = row.item.children.length > 0;
            const isFolded = hasKids && !query && folded.has(page);
            const address = addressOf(row.item);
            const own = effectiveSegment(row.item, langcode, info);
            // Only a real parents' part is split off (not the bare leading "/").
            const cut = address.endsWith(own) ? address.slice(0, address.length - own.length) : "";
            const parentPart = cut.length > 1 ? cut : "";
            const ownPart = parentPart ? own : address;
            const dropHere = drop?.path === key ? drop.where : undefined;
            return (
              <li
                key={page}
                className="ain-globals-structure__row"
                data-drop={dropHere}
                data-dragging={dragging === key || undefined}
                data-page={page}
                data-open={isOpen || undefined}
                style={{ "--ain-globals-structure-depth": row.depth } as CSSProperties}
                onDragOver={(e) => {
                  const from = dragFrom.current;
                  if (from === null) return;
                  // Never onto the dragged row itself or into its own branch.
                  const ownBranch = from.every((v, i) => row.path[i] === v);
                  if (ownBranch) {
                    if (drop !== null) setDrop(null);
                    return;
                  }
                  e.preventDefault();
                  e.dataTransfer.dropEffect = "move";
                  const next: DropTarget = { path: key, where: zoneAt(e, row) };
                  if (JSON.stringify(next) !== JSON.stringify(drop)) setDrop(next);
                }}
                onDrop={(e) => {
                  e.preventDefault();
                  const from = dragFrom.current;
                  const where = zoneAt(e, row);
                  endDrag();
                  if (from === null || from.every((v, i) => row.path[i] === v)) return;
                  commit(runDrop(from, row, where));
                  const title = titleOf(page);
                  setAnnounce(`${titleOf(levelAt(tree, from.slice(0, -1))[from[from.length - 1]].page)}: ${dropLabel(where, title)}.`);
                  // A page dropped inside a folded branch would vanish: unfold it.
                  if ((where === "nest" || where === "first") && folded.has(page)) toggleFold(page);
                }}
              >
                {dropHere && (
                  <span className="ain-globals-structure__droplabel" aria-hidden>
                    {dropLabel(dropHere, titleOf(page))}
                  </span>
                )}
                <div className="ain-globals-structure__line">
                  <span
                    className="ain-globals-menu__grip"
                    draggable
                    aria-hidden
                    title="Drag to move. The marker says where it lands: beside a page, or inside it as a sub-page."
                    onDragStart={(e) => {
                      e.dataTransfer.effectAllowed = "move";
                      e.dataTransfer.setData("text/plain", key);
                      const line = e.currentTarget.parentElement;
                      if (line) e.dataTransfer.setDragImage(line, 12, 12);
                      dragFrom.current = row.path;
                      setDragging(key);
                    }}
                    onDragEnd={endDrag}
                  >
                    <GripIcon />
                  </span>
                  {hasKids ? (
                    <button
                      type="button"
                      className="ain-globals-structure__fold"
                      aria-expanded={!isFolded}
                      aria-label={`${isFolded ? "Show" : "Hide"} the sub-pages of ${titleOf(page)}`}
                      disabled={!!query}
                      onClick={() => toggleFold(page)}
                    >
                      <ChevronRightIcon />
                    </button>
                  ) : (
                    <span className="ain-globals-structure__fold" aria-hidden />
                  )}
                  <button
                    type="button"
                    className="ain-globals-structure__select"
                    aria-expanded={isOpen}
                    aria-keyshortcuts="Alt+ArrowUp Alt+ArrowDown Alt+ArrowLeft Alt+ArrowRight"
                    onClick={() => {
                      setOpen(isOpen ? null : page);
                      setAdding(null);
                    }}
                    onKeyDown={(e) => onRowKey(e, row, at)}
                  >
                    <span className="ain-globals-structure__name">
                      <span className="ain-globals-structure__title" title={titleOf(page)}>
                        {titleOf(page)}
                      </span>
                      {isFolded && (
                        <span className="ain-globals-structure__count">
                          {row.item.children.length === 1 ? "1 sub-page" : `${row.item.children.length} sub-pages`}
                        </span>
                      )}
                      {!(info?.published ?? true) && <span className="ain-globals-structure__draft">Draft</span>}
                      {role && <span className="ain-globals-structure__role">{ROLE_LABELS[role]}</span>}
                    </span>
                    <code className="ain-globals-structure__full" data-testid="structure-address" title={address}>
                      {parentPart && (
                        // Cut from the left (rtl box), the text itself kept in order.
                        <span className="ain-globals-structure__parentpart">
                          <bdi dir="ltr">{parentPart}</bdi>
                        </span>
                      )}
                      <span className="ain-globals-structure__ownpart">{ownPart}</span>
                    </code>
                  </button>
                </div>
                {isOpen && !narrow && <div className="ain-globals-structure__details">{details(row)}</div>}
              </li>
            );
          })}
        </ul>
      )}

      {narrow && (
        <Dialog
          open={openRow !== null}
          onOpenChange={(o) => {
            if (!o) setOpen(null);
          }}
          title={openRow ? titleOf(openRow.item.page) : ""}
          closeButton
          sheet
        >
          {openRow && details(openRow)}
        </Dialog>
      )}

      {adding === 0 ? (
        <AddPageForm parent={0} parentTitle={null} onCancel={() => setAdding(null)} onAdded={pageAdded} />
      ) : (
        <button type="button" className="ain-btn ain-globals-menu__add" onClick={() => setAdding(0)}>
          <PlusIcon /> Add page
        </button>
      )}
    </div>
  );
}

/** The opened row (room:D-02): address, special-page role, header, Move menu, Add page here. */
function RowDetails({
  title,
  prefix,
  currentAddress,
  segment,
  placeholder,
  inHeader,
  role,
  canMove,
  adding,
  addForm,
  onSegment,
  onMove,
  onRole,
  onAddHere,
  onAddToHeader,
}: {
  title: string;
  prefix: string;
  currentAddress: string | null;
  segment: string;
  placeholder: string;
  inHeader: boolean;
  role: PageRole | null;
  canMove: (move: Move) => boolean;
  adding: boolean;
  addForm: ReactNode;
  onSegment: (value: string) => void;
  onMove: (move: Move) => void;
  onRole?: (role: PageRole | null) => void;
  onAddHere: () => void;
  onAddToHeader: () => void;
}) {
  const roleId = useId();
  return (
    <div className="ain-globals-structure__body">
      <div className="ain-field">
        <span className="ain-field__label">Address</span>
        <div className="ain-globals-structure__address">
          <span className="ain-globals-structure__prefix" data-testid="structure-prefix">
            {prefix}
          </span>
          <input
            className="ain-field__input ain-globals-structure__segment"
            type="text"
            value={segment}
            placeholder={placeholder}
            aria-label={`Address of ${title}`}
            title="Empty follows the title"
            onChange={(e) => onSegment(e.target.value)}
          />
        </div>
        {currentAddress && (
          <p className="ain-globals-structure__current">
            Now at <code>{currentAddress}</code>
          </p>
        )}
      </div>
      {onRole && (
        <div className="ain-field">
          <label className="ain-field__label" htmlFor={roleId}>
            Special page
          </label>
          <select
            id={roleId}
            className="ain-field__input"
            value={role ?? ""}
            onChange={(e) => onRole((e.target.value || null) as PageRole | null)}
          >
            <option value="">None</option>
            {ROLES.map((r) => (
              <option key={r} value={r}>
                {ROLE_LABELS[r]}
              </option>
            ))}
          </select>
        </div>
      )}
      <div className="ain-globals-structure__actions">
        <Menu
          label={`Move ${title}`}
          align="start"
          trigger={
            <Button variant="quiet" size="sm" aria-label={`Move ${title}`}>
              Move <ChevronDownIcon />
            </Button>
          }
        >
          <MenuItem onSelect={() => onMove("up")} disabled={!canMove("up")}>
            Move up
          </MenuItem>
          <MenuItem onSelect={() => onMove("down")} disabled={!canMove("down")}>
            Move down
          </MenuItem>
          <MenuItem onSelect={() => onMove("in")} disabled={!canMove("in")}>
            Move under previous page
          </MenuItem>
          <MenuItem onSelect={() => onMove("out")} disabled={!canMove("out")}>
            Move out one level
          </MenuItem>
        </Menu>
        <Button variant="quiet" size="sm" onClick={onAddHere} aria-expanded={adding}>
          <PlusIcon /> Add page here
        </Button>
        {inHeader ? (
          <span className="ain-globals-structure__inheader">In the header</span>
        ) : (
          <Button variant="quiet" size="sm" onClick={onAddToHeader}>
            Add to header
          </Button>
        )}
      </div>
      {addForm}
    </div>
  );
}

/** The inline "new page title" form behind Add page / Add page here. */
function AddPageForm({
  parent,
  parentTitle,
  onCancel,
  onAdded,
}: {
  parent: number;
  parentTitle: string | null;
  onCancel: () => void;
  onAdded: (res: AddedPage, title: string) => void;
}) {
  const [title, setTitle] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const submit = async (e: FormEvent) => {
    e.preventDefault();
    const t = title.trim();
    if (!t) return;
    setBusy(true);
    setError(null);
    try {
      const res = await post<AddedPage>(ADD_URL, { title: t, parent });
      invalidatePageIndex();
      onAdded(res, t);
    } catch (err) {
      setError(`Couldn’t add the page: ${err instanceof Error ? err.message : err}`);
      setBusy(false);
    }
  };
  return (
    <form className="ain-globals-structure__addform" onSubmit={(e) => void submit(e)}>
      <input
        className="ain-field__input"
        type="text"
        value={title}
        autoFocus
        placeholder="Page title"
        aria-label={parentTitle ? `Title of the new page under ${parentTitle}` : "Title of the new page"}
        onChange={(e) => setTitle(e.target.value)}
      />
      <div className="ain-globals-structure__addactions">
        <Button size="sm" onClick={onCancel} disabled={busy}>
          Cancel
        </Button>
        <Button size="sm" type="submit" disabled={busy || title.trim() === ""}>
          {busy ? "Adding…" : "Add page"}
        </Button>
      </div>
      {error && <Notice tone="error">{error}</Notice>}
    </form>
  );
}

/**
 * The one-time "Update addresses" action, shown while addresses don't follow
 * the structure yet: list what would move, then apply (each old address gets a
 * 301 to the new one).
 */
function UpdateAddresses({
  draftChanged,
  onUpdated,
}: {
  draftChanged: boolean;
  onUpdated: (structure: SiteStructure) => void;
}) {
  const [moves, setMoves] = useState<StructureMove[] | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const list = async () => {
    setBusy(true);
    setError(null);
    try {
      const res = await json<{ nested: boolean; moves: StructureMove[] }>(UPDATE_URL);
      setMoves(res.moves ?? []);
    } catch (e) {
      setError(`Couldn’t list the address changes: ${e instanceof Error ? e.message : e}`);
    } finally {
      setBusy(false);
    }
  };

  const apply = async () => {
    setBusy(true);
    setError(null);
    try {
      const res = await post<{ moves: StructureMove[]; structure: SiteStructure }>(UPDATE_URL, {});
      onUpdated(res.structure);
    } catch (e) {
      setError(`Couldn’t update the addresses: ${e instanceof Error ? e.message : e}`);
      setBusy(false);
    }
  };

  return (
    <div className="ain-globals-structure__notice" role="region" aria-label="Update addresses">
      <p className="ain-globals-structure__noticetext">
        Addresses don&apos;t follow the structure yet. Pages keep their current addresses until you
        update them.
      </p>
      {moves === null ? (
        <Button size="sm" onClick={() => void list()} disabled={busy}>
          {busy ? "Checking…" : "Update addresses…"}
        </Button>
      ) : (
        <>
          {moves.length === 0 ? (
            <p className="ain-globals-structure__noticetext">No address changes.</p>
          ) : (
            <MoveList moves={moves} />
          )}
          {draftChanged && (
            <p className="ain-globals-structure__noticetext">
              Publish or discard your structure changes first.
            </p>
          )}
          <div className="ain-globals-structure__addactions">
            <Button size="sm" onClick={() => setMoves(null)} disabled={busy}>
              Cancel
            </Button>
            <Button size="sm" onClick={() => void apply()} disabled={busy || draftChanged}>
              {busy ? "Updating…" : "Update addresses"}
            </Button>
          </div>
        </>
      )}
      {error && <Notice tone="error">{error}</Notice>}
    </div>
  );
}
