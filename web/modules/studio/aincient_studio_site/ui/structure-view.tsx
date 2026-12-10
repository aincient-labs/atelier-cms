import { useMemo, useRef, useState } from "react";
import type { CSSProperties, DragEvent, FormEvent, ReactNode } from "react";
import {
  ArrowRightIcon,
  Button,
  ChevronDownIcon,
  ChevronUpIcon,
  Dialog,
  DialogClose,
  GripIcon,
  IconButton,
  Notice,
  PlusIcon,
} from "@console/kit";
import {
  apiUrl,
  type ChromeMenuLink,
  type SiteStructure,
  type StructureDraftItem,
  type StructureMove,
} from "@console/sdk";
import { moveLink, nestLink, outdentLink, reorderLink } from "./menu-tree";
import { IndentIcon, OutdentIcon } from "./menu-editor";
import {
  computePrefixes,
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
 * Moving pages follows the menu editor (`menu-editor.tsx`): the grip drags
 * (native HTML5 DnD; the upper third of a row drops before it, the lower third
 * after it, the middle nests it as the row's last child), and four buttons per
 * row are the keyboard path — Move up, Move down, "Move under previous page"
 * and "Move out one level". The tree moves themselves are `menu-tree.ts`'s.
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

/** Where an in-flight drag would land, relative to the row at `path`. */
type DropTarget = { path: string; where: "before" | "after" | "nest" } | null;

export function StructureView({
  structure,
  tree,
  draftChanged,
  headerLinks,
  onChange,
  onAddToHeader,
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
  onChange: (tree: StructureDraftItem[]) => void;
  onAddToHeader: (link: ChromeMenuLink) => void;
  onPageAdded: (added: AddedPage) => void;
  onStructureReplaced: (structure: SiteStructure) => void;
}) {
  const index = useMemo(() => indexStructure(structure?.tree), [structure]);
  const langcode = structure?.langcode ?? "en";
  const nested = structure?.nested ?? true;
  const prefixes = useMemo(() => computePrefixes(tree, langcode, index), [tree, langcode, index]);
  const rows = useMemo(() => flattenStructure(tree), [tree]);

  // "Add page here": which parent's form is open (0 = the top-level one).
  const [adding, setAdding] = useState<number | null>(null);
  const [added, setAdded] = useState<{ title: string; edit_url: string } | null>(null);
  const [updated, setUpdated] = useState(false);

  const commit = (next: StructureDraftItem[]) => {
    if (next !== tree) onChange(next);
  };

  // --- Drag (menu-editor's idiom): the source path in a ref, the indicator in state.
  const dragFrom = useRef<number[] | null>(null);
  const [drop, setDrop] = useState<DropTarget>(null);
  const endDrag = () => {
    dragFrom.current = null;
    setDrop(null);
  };
  const zoneAt = (e: DragEvent<HTMLLIElement>): "before" | "after" | "nest" => {
    const box = e.currentTarget.getBoundingClientRect();
    const y = e.clientY - box.top;
    return y < box.height / 3 ? "before" : y > (box.height * 2) / 3 ? "after" : "nest";
  };
  const runDrop = (from: number[], row: FlatRow, where: "before" | "after" | "nest") => {
    const parent = row.path.slice(0, -1);
    if (where === "nest") return moveLink(tree, from, row.path, row.item.children.length);
    return moveLink(tree, from, parent, where === "before" ? row.index : row.index + 1);
  };

  if (!structure) {
    return (
      <p className="ain-studio__groupnote">
        This site has no site structure yet, so its pages keep the addresses they have.
      </p>
    );
  }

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
      {updated && <Notice tone="success">Addresses updated. Each old address now redirects to the new one.</Notice>}

      <p className="ain-studio__groupnote">
        Every page sits in one tree. A page&apos;s address is its parents&apos; addresses plus its
        own last part, which follows the title unless you type one.
      </p>

      {added && (
        <Notice tone="success">
          Added &ldquo;{added.title}&rdquo; as a draft.{" "}
          <a className="ain-globals-structure__open" href={added.edit_url}>
            Open in Content
          </a>
        </Notice>
      )}

      {rows.length === 0 ? (
        <p className="ain-globals-menu__empty">No pages yet.</p>
      ) : (
        <ul
          className="ain-globals-structure__list"
          aria-label="Site structure"
          onDragLeave={(e) => {
            if (!e.currentTarget.contains(e.relatedTarget as Node | null)) setDrop(null);
          }}
        >
          {rows.map((row) => {
            const info = index.get(row.item.page);
            const title = info?.title?.trim() || `Page ${row.item.page}`;
            const key = row.path.join(".");
            const inHeader = menuLinksTo(headerLinks, row.item.page);
            return (
              <StructureRow
                key={row.item.page}
                row={row}
                title={title}
                published={info?.published ?? true}
                prefix={nested ? (prefixes.get(row.item.page) ?? "/") : "/"}
                currentAddress={nested ? null : (info?.address ?? null)}
                segment={row.item.segments[langcode] ?? ""}
                placeholder={info?.title_segment ?? ""}
                drop={drop?.path === key ? drop.where : undefined}
                inHeader={inHeader}
                adding={adding === row.item.page}
                onSegment={(v) => onChange(setSegment(tree, row.item.page, langcode, v))}
                onMove={(delta) => commit(reorderLink(tree, row.path.slice(0, -1), row.index, row.index + delta))}
                onNest={() => commit(nestLink(tree, row.path.slice(0, -1), row.index, row.index - 1))}
                onOutdent={() => commit(outdentLink(tree, row.path))}
                onAddHere={() => setAdding(adding === row.item.page ? null : row.item.page)}
                onAddToHeader={() =>
                  onAddToHeader({ title, url: pageLinkUrl(row.item.page), enabled: true, children: [] })
                }
                addForm={
                  adding === row.item.page ? (
                    <AddPageForm
                      parent={row.item.page}
                      parentTitle={title}
                      onCancel={() => setAdding(null)}
                      onAdded={(res, newTitle) => {
                        setAdding(null);
                        setAdded({ title: newTitle, edit_url: res.edit_url });
                        onPageAdded(res);
                      }}
                    />
                  ) : null
                }
                onDragStart={(e) => {
                  e.dataTransfer.effectAllowed = "move";
                  e.dataTransfer.setData("text/plain", key);
                  dragFrom.current = row.path;
                }}
                onDragEnd={endDrag}
                onDragOver={(e) => {
                  const from = dragFrom.current;
                  if (from === null) return;
                  e.preventDefault();
                  e.dataTransfer.dropEffect = "move";
                  const where = zoneAt(e);
                  // No indicator on the dragged row itself or inside its own branch.
                  const own = from.every((v, i) => row.path[i] === v);
                  const next: DropTarget = own ? null : { path: key, where };
                  if (JSON.stringify(next) !== JSON.stringify(drop)) setDrop(next);
                }}
                onDrop={(e) => {
                  e.preventDefault();
                  const from = dragFrom.current;
                  const where = zoneAt(e);
                  endDrag();
                  if (from !== null) commit(runDrop(from, row, where));
                }}
              />
            );
          })}
        </ul>
      )}

      {adding === 0 ? (
        <AddPageForm
          parent={0}
          parentTitle={null}
          onCancel={() => setAdding(null)}
          onAdded={(res, newTitle) => {
            setAdding(null);
            setAdded({ title: newTitle, edit_url: res.edit_url });
            onPageAdded(res);
          }}
        />
      ) : (
        <button type="button" className="ain-btn ain-globals-menu__add" onClick={() => setAdding(0)}>
          <PlusIcon /> Add page
        </button>
      )}
    </div>
  );
}

/** One page row: grip + move buttons, title + address (prefix + segment input), actions. */
function StructureRow({
  row,
  title,
  published,
  prefix,
  currentAddress,
  segment,
  placeholder,
  drop,
  inHeader,
  adding,
  addForm,
  onSegment,
  onMove,
  onNest,
  onOutdent,
  onAddHere,
  onAddToHeader,
  onDragStart,
  onDragEnd,
  onDragOver,
  onDrop,
}: {
  row: FlatRow;
  title: string;
  published: boolean;
  prefix: string;
  currentAddress: string | null;
  segment: string;
  placeholder: string;
  drop?: "before" | "after" | "nest";
  inHeader: boolean;
  adding: boolean;
  addForm: ReactNode;
  onSegment: (value: string) => void;
  onMove: (delta: number) => void;
  onNest: () => void;
  onOutdent: () => void;
  onAddHere: () => void;
  onAddToHeader: () => void;
  onDragStart: (e: DragEvent<HTMLSpanElement>) => void;
  onDragEnd: () => void;
  onDragOver: (e: DragEvent<HTMLLIElement>) => void;
  onDrop: (e: DragEvent<HTMLLIElement>) => void;
}) {
  const isFirst = row.index === 0;
  const isLast = row.index === row.siblings - 1;
  return (
    <li
      className="ain-globals-structure__row"
      data-drop={drop}
      data-page={row.item.page}
      style={{ "--ain-globals-structure-depth": row.depth } as CSSProperties}
      onDragOver={onDragOver}
      onDrop={onDrop}
    >
      <span
        className="ain-globals-menu__grip"
        draggable
        aria-hidden
        title="Drag to move (drop in the middle of a page to put it under that page)"
        onDragStart={onDragStart}
        onDragEnd={onDragEnd}
      >
        <GripIcon />
      </span>
      <div className="ain-globals-menu__reorder">
        <IconButton label={`Move ${title} up`} className="ain-globals-menu__move" onClick={() => onMove(-1)} disabled={isFirst}>
          <ChevronUpIcon />
        </IconButton>
        <IconButton label={`Move ${title} under previous page`} className="ain-globals-menu__move" onClick={onNest} disabled={isFirst}>
          <IndentIcon />
        </IconButton>
        <IconButton label={`Move ${title} down`} className="ain-globals-menu__move" onClick={() => onMove(1)} disabled={isLast}>
          <ChevronDownIcon />
        </IconButton>
        <IconButton label={`Move ${title} out one level`} className="ain-globals-menu__move" onClick={onOutdent} disabled={row.depth === 0}>
          <OutdentIcon />
        </IconButton>
      </div>
      <div className="ain-globals-structure__body">
        <div className="ain-globals-structure__head">
          <span className="ain-globals-structure__title">{title}</span>
          {!published && <span className="ain-globals-structure__draft">Draft</span>}
        </div>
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
        <div className="ain-globals-structure__actions">
          <Button variant="quiet" size="sm" onClick={onAddHere} aria-expanded={adding}>
            <PlusIcon /> Add page here
          </Button>
          {!inHeader && (
            <Button variant="quiet" size="sm" onClick={onAddToHeader}>
              Add to header
            </Button>
          )}
        </div>
        {addForm}
      </div>
    </li>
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
