import { notThrough, useSharedDraft } from "./shared-draft-notices";
import { useEffect, useMemo, useRef, useState } from "react";
import { Button } from "./kit/button";
import { Dialog } from "./kit/dialog";
import { ArrowRightIcon, ChevronDownIcon } from "./kit/icons";
import { Menu, MenuItem, MenuLabel, MenuSeparator } from "./kit/menu";
import { usePhoneTopBar } from "./kit/draft-actions";
import { carriesEdits, planLifecycle } from "./page-lifecycle";
import { FrozenNote } from "./frozen-note";
import { GoingLiveDialog } from "./going-live";
import type { GoingLive, Moderation, Shown, Transition } from "./page-state";

/**
 * The page's lifecycle in the top bar (DECISIONS 0454): the state chip, Save
 * draft, and ONE primary transition with a menu for the rest. Every studio that
 * edits a page renders this same bar through `StudioActionsPortal`, so the
 * buttons that move the page sit in the same place and read the same way in
 * Content and in Checks. A studio's own verbs (Checks' Re-run) live in its rail,
 * never here.
 *
 * Presentational: the studio owns the writes (its notices, wrap-up, re-audit)
 * and passes them in. The ordering is {@link planLifecycle}'s, so a site-built
 * workflow with a dozen transitions takes the same space as the shipped one.
 */
export type PageLifecycleBarProps = {
  moderation: Moderation;
  docNoun?: "page" | "block";
  /** Which document this is about: a question about another one is over. */
  doc: string;
  /** A never-saved draft: its one action is the first Publish. */
  isNew?: boolean;
  dirty: boolean;
  /** The chip's qualifier while dirty ("unsaved changes", "fix staged"). */
  dirtyLabel?: string;
  /** A write is in flight — every control waits. */
  busy: boolean;
  /** The user may write the draft (holds the lock, not sealed, has access). */
  canWrite: boolean;
  /** Not now, but soon: somebody else's pen is tied (0658). The controls stay
   *  where they are, off. */
  paused?: boolean;
  /** There is something to save / publish (a bare empty draft isn't). */
  hasContent?: boolean;
  /** Why the page is in this state / what to do — the chip's tooltip. */
  note?: string | null;
  /** Omit to offer no Discard. */
  onDiscard?: () => void;
  /** Locked drafts of the page with unsaved work, and how to read them. */
  lockedDrafts?: { count: number; view: () => void };
  /** Open the page's earlier versions; absent where it has no shared draft. */
  onEarlier?: () => void;
  /** What Save draft does, where it is not the usual (its tooltip). */
  saveTitle?: string;
  onSaveDraft: () => void;
  /** What goes live, read before Publish and before a step forward (0653).
   *  Null: it could not be read, and the studio has said why. */
  compare: (opts: { saved: boolean }) => Promise<GoingLive | null>;
  /** Save the draft and go live (`/publish`): what was `shown`, nothing else. */
  onPublish: (shown: Shown) => Promise<Outcome>;
  /** Run a pure transition; `saveFirst` = carry the unsaved edits with it. */
  onTransition: (t: Transition, opts: { saveFirst: boolean; shown?: Shown }) => Promise<Outcome>;
};

/** "changed": not done, as it is not what was shown any more; asked again. */
export type Outcome = "changed" | void;

/** What the open question is about; `transition` null: Publish. */
type Asking = { doc: string; transition: Transition | null; saveFirst: boolean; list: GoingLive | null; again: boolean };

export function PageLifecycleBar({
  moderation,
  docNoun = "page",
  doc,
  isNew = false,
  dirty,
  dirtyLabel = "unsaved changes",
  busy,
  canWrite,
  paused = false,
  hasContent = true,
  note,
  onDiscard,
  lockedDrafts,
  onEarlier,
  saveTitle = "Save your changes as a draft — not live yet",
  onSaveDraft,
  compare,
  onPublish,
  onTransition,
}: PageLifecycleBarProps) {
  const off = busy || paused;
  const plan = useMemo(() => planLifecycle(moderation, { isNew, dirty }), [moderation, isNew, dirty]);
  const [confirming, setConfirming] = useState<Transition | null>(null);
  // On a phone-width bar Discard folds into the primary's menu (audit N3).
  const phone = usePhoneTopBar();
  const waiting = notThrough(useSharedDraft());
  const offerDiscard = Boolean(onDiscard) && dirty && canWrite;

  // "Live" is the owner's word for published (study 02, Plate 5; 0451).
  const pending = moderation.hasPendingDraft;
  const stateText = isNew ? "New" : moderation.statePublished || pending ? "Live" : moderation.stateLabel;
  const qualifier = dirty && canWrite ? dirtyLabel : pending ? "draft pending" : null;

  const [asked, setAsking] = useState<Asking | null>(null);
  const asking = asked?.doc === doc ? asked : null;
  // Counts the questions, so that a list read for a closed one is dropped.
  const question = useRef(0);
  useEffect(() => () => {
    question.current++;
    setAsking(null);
  }, [doc]);
  const ask = async (transition: Transition | null, again = false): Promise<void> => {
    const mine = ++question.current;
    // Publish always saves. A step takes the draft along from Draft, even when
    // nothing seems unsaved: somebody may be typing.
    const saveFirst = transition === null || (canWrite && carriesEdits(plan, transition, moderation));
    setAsking({ doc, transition, saveFirst, list: null, again });
    const list = await compare({ saved: !saveFirst });
    if (mine === question.current) setAsking(list && { doc, transition, saveFirst, list, again });
  };
  const close = () => {
    question.current++;
    setAsking(null);
  };
  const yes = async (): Promise<void> => {
    if (!asking?.list) return;
    const { transition, saveFirst, list } = asking;
    close();
    const outcome = await (transition === null
      ? onPublish(list.shown)
      : onTransition(transition, { saveFirst: saveFirst && (dirty || list.shown.draft !== undefined), shown: list.shown }));
    if (outcome === "changed") setRepeat({ transition });
  };
  // Asked once more only after the studio has caught up: a new page may have
  // got its number by then, and the question is about that.
  const [repeat, setRepeat] = useState<{ transition: Transition | null } | null>(null);
  useEffect(() => {
    if (!repeat) return;
    setRepeat(null);
    void ask(repeat.transition, true);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [repeat]);
  const run = (t: Transition) => {
    if (t.to_published || t === plan.primary?.transition || plan.forward.includes(t)) void ask(t);
    else void onTransition(t, { saveFirst: false });
  };
  const groups = [
    { key: "forward", label: "Move forward", items: plan.forward, danger: false },
    { key: "back", label: "Send back", items: plan.back, danger: false },
    { key: "offline", label: "Take offline", items: plan.offline, danger: true },
  ].filter((g) => g.items.length > 0);
  // A single group needs no heading — "Move forward" over one item is noise.
  const labelled = groups.length > 1;

  const discardItem = phone && offerDiscard ? (
    <div key="discard" role="group" aria-label="Discard">
      {groups.length > 0 && <MenuSeparator />}
      <MenuItem danger disabled={off} onSelect={() => onDiscard?.()}>
        Discard changes
      </MenuItem>
    </div>
  ) : null;
  const lockedItem =
    lockedDrafts && lockedDrafts.count > 0 ? (
      <div key="locked" role="group" aria-label="Locked drafts">
        {(groups.length > 0 || discardItem) && <MenuSeparator />}
        <MenuItem onSelect={lockedDrafts.view}>View locked drafts ({lockedDrafts.count})</MenuItem>
      </div>
    ) : null;
  const earlierItem =
    onEarlier && !isNew ? (
      <div key="earlier" role="group" aria-label="Earlier versions">
        {(groups.length > 0 || discardItem || lockedItem) && <MenuSeparator />}
        <MenuItem onSelect={onEarlier}>Earlier versions…</MenuItem>
      </div>
    ) : null;
  const hasMenu = groups.length > 0 || discardItem !== null || lockedItem !== null || earlierItem !== null;

  const groupItems = groups.map((g, i) => (
    <div key={g.key} role="group" aria-label={g.label}>
      {i > 0 && <MenuSeparator />}
      {labelled && <MenuLabel>{g.label}</MenuLabel>}
      {g.items.map((t) => (
        <MenuItem key={t.id} danger={g.danger} disabled={off} onSelect={() => (g.danger ? setConfirming(t) : run(t))}>
          <span>{t.label}</span>
          <span className="ain-lifecycle__to">
            <ArrowRightIcon />
            {t.to_label}
          </span>
        </MenuItem>
      ))}
    </div>
  ));
  const menuItems = [...groupItems, discardItem, lockedItem, earlierItem].filter((item) => item !== null);

  const primary = plan.primary;
  const primaryButton = primary ? (
    primary.kind === "publish" ? (
      <Button
        variant="primary"
        onClick={() => void ask(null)}
        disabled={off || !hasContent || (!canWrite && !isNew)}
        title={docNoun === "block" ? "Publish the block — goes live everywhere it’s used" : "Publish — make this the live page"}
      >
        {busy ? "Publishing…" : "Publish"}
      </Button>
    ) : (
      <Button
        variant="primary"
        onClick={() => run(primary.transition)}
        disabled={off}
        title={`${primary.transition.label}: moves to ${primary.transition.to_label}`}
      >
        {/* The shipped Approve lands live: say so, as the bar always has. */}
        {primary.transition.id === "approve" ? "Approve & publish" : primary.transition.label}
      </Button>
    )
  ) : null;

  const saveButton = (
    <Button onClick={onSaveDraft} disabled={!dirty || off || !hasContent} title={saveTitle}>
      {busy ? "Working…" : "Save draft"}
    </Button>
  );
  const saveSplit = phone && canWrite && !primaryButton && hasMenu;

  return (
    <span className="ain-lifecycle" data-testid="page-lifecycle">
      <span
        className="ain-studio__statebadge ain-lifecycle__state"
        data-state={pending ? "published" : moderation.state}
        data-pending={pending || undefined}
        title={note ?? undefined}
      >
        {stateText}
        {qualifier && <span className="ain-studio__statebadge-sub"> · {qualifier}</span>}
      </span>
      {!phone && offerDiscard && (
        <Button variant="quiet" onClick={() => onDiscard?.()} disabled={off} title="Discard draft — revert to the last saved version">
          Discard
        </Button>
      )}
      {canWrite && !saveSplit && saveButton}
      {saveSplit ? (
        // Phone, no primary: Save draft carries the workflow menu on its caret,
        // which leaves the studio switcher room for its name (audit N3).
        <span className="ain-split">
          {saveButton}
          <Menu
            label="Workflow actions"
            trigger={
              <Button aria-label="Workflow actions" title="Workflow actions" disabled={busy}>
                <ChevronDownIcon />
              </Button>
            }
          >
            {menuItems}
          </Menu>
        </span>
      ) : primaryButton && hasMenu ? (
        <span className="ain-split">
          {primaryButton}
          <Menu
            label="More workflow actions"
            trigger={
              <Button variant="primary" aria-label="More workflow actions" title="More workflow actions" disabled={busy}>
                <ChevronDownIcon />
              </Button>
            }
          >
            {menuItems}
          </Menu>
        </span>
      ) : primaryButton ? (
        primaryButton
      ) : hasMenu ? (
        <Menu
          label="Workflow actions"
          trigger={
            <Button disabled={busy}>
              {groups.length > 0 ? "Move to…" : "More"} <ChevronDownIcon />
            </Button>
          }
        >
          {menuItems}
        </Menu>
      ) : null}
      <GoingLiveDialog
        asking={asking !== null}
        docNoun={docNoun}
        verb={asking?.transition ? (asking.transition.id === "approve" ? "Approve & publish" : asking.transition.label) : "Publish"}
        live={asking?.transition?.to_published ?? true}
        list={asking?.list ?? null}
        waiting={waiting}
        again={asking?.again ?? false}
        onYes={() => void yes()}
        onClose={close}
      />
      <Dialog
        open={confirming !== null}
        onOpenChange={(open) => !open && setConfirming(null)}
        title={confirming ? `${confirming.label} this ${docNoun}?` : undefined}
        description={
          confirming
            ? <>{`${moderation.frontPage ? "This is your front page. Until you choose another one under Navigation, Special pages, visitors who open your site no longer get it. " : ""}It moves to ${confirming.to_label} and comes off the live site.`}<FrozenNote here /></>
            : undefined
        }
        actions={
          <>
            <Button onClick={() => setConfirming(null)}>Cancel</Button>
            <Button
              variant="danger"
              disabled={off}
              onClick={() => {
                const t = confirming;
                setConfirming(null);
                if (t) run(t);
              }}
            >
              {confirming?.label ?? "Confirm"}
            </Button>
          </>
        }
      />
    </span>
  );
}
