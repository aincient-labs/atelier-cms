import { useRef, useState, useSyncExternalStore, type ReactNode } from "react";
import { Button } from "./kit/button";
import { Dialog } from "./kit/dialog";
import { Field, TextInput } from "./kit/field";
import { Notice } from "./kit/notice";
import { EarlierVersions } from "./earlier-versions";
import { LockedDrafts, viewLockedDrafts } from "./locked-drafts";
import { useDraftRoom } from "./draft-room";
import { getPageLang, getPageNode, getSharedDraft, othersInPageDraft, pageDraftProgress, startNewPageDraft, type DraftProgress, type PageSchema } from "./page-state";

/** The draft in progress the person still has to decide about, or null. */
export function useDraftGate(): DraftProgress | null {
  const room = useDraftRoom();
  return useSyncExternalStore(room.subscribeSharedDraft, room.getDraftGate);
}

const names = (list: string[], last: string): string =>
  list.length < 2 ? (list[0] ?? "") : `${list.slice(0, -1).join(", ")} ${last} ${list[list.length - 1]}`;

/** How long ago, in the coarsest unit that says something. */
export function ago(seconds: number): string {
  const units: [Intl.RelativeTimeFormatUnit, number][] = [["day", 86400], ["hour", 3600], ["minute", 60]];
  const [unit, size] = units.find(([, s]) => seconds >= s) ?? units[2];
  return new Intl.RelativeTimeFormat("en", { numeric: "auto" }).format(-Math.max(1, Math.round(seconds / size)), unit);
}

type Person = DraftProgress["active"]["people"][number];
const who = (p: Person): string => (p.agent ? (p.you ? "Your assistant" : `${p.name}’s assistant`) : p.you ? "You" : p.name);

/** The dialog's title: who is at it now, or that work is waiting. */
export function gateTitle(people: Person[], noun = "page"): string {
  const live = people.filter((p) => p.live && !p.you).map(who);
  if (live.length === 0) return `This ${noun} has work in progress`;
  return `${names(live, "and")} ${live.length > 1 ? "are" : "is"} working on this ${noun}`;
}

/**
 * Asked before joining a draft that holds other people's work (0626): leave
 * them to it, work in the same draft, or, with the permission, lock it for
 * everybody and start again from the saved page.
 */
export function DraftGate({ onLeave }: { onLeave: () => void }) {
  return (
    <>
      <GateDialog onLeave={onLeave} />
      <LockedDrafts />
      <EarlierVersions />
    </>
  );
}

function GateDialog({ onLeave }: { onLeave: () => void }) {
  const { noun, passDraftGate } = useDraftRoom();
  const gate = useDraftGate();
  const [starting, setStarting] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  if (!gate) return null;

  const { people, unrecorded } = gate.active;
  const pass = (startNew: boolean, reason = ""): Promise<void> => {
    setBusy(true);
    setError(null);
    return passDraftGate({ startNew, reason })
      .then(() => setStarting(false))
      .finally(() => setBusy(false));
  };
  const open = () => void pass(false).catch((e: unknown) => setError(e instanceof Error ? e.message : String(e)));

  if (starting) return <StartNewDialog onBack={() => setStarting(false)} onStart={(reason) => pass(true, reason)} />;

  const now = Date.now() / 1000;
  return (
    <Dialog
      open
      onOpenChange={(open) => !open && !busy && onLeave()}
      title={gate.unknown ? `Couldn’t check who is working on this ${noun}` : gateTitle(people, noun)}
      description={
        gate.unknown
          ? "Somebody may have changes in its draft that are not saved as a version yet. If you open the draft, you edit it together."
          : unrecorded
          ? "There are changes in its draft that are not saved as a version yet. If you open the draft, you edit it together."
          : "If you open the draft, you edit it together."
      }
      actions={
        <>
          <Button onClick={onLeave} disabled={busy}>
            {noun === "page" ? "Back to the list" : "Not now"}
          </Button>
          {gate.may_start_new && (
            <Button onClick={() => setStarting(true)} disabled={busy}>
              Start new…
            </Button>
          )}
          <Button variant="primary" onClick={open} disabled={busy}>
            Open the draft
          </Button>
        </>
      }
    >
      {/* One person at it now: the title said so. */}
      {people.length > 0 && !(people.length === 1 && people[0].live) && (
        <ul className="ain-confirm__text">
          {people.map((p) => (
            <li key={who(p)}>
              {who(p)}: {p.live ? "working on it now" : `last change ${ago(now - p.last)}`}
            </li>
          ))}
        </ul>
      )}
      {gate.locked > 0 && (
        <p className="ain-confirm__text">
          {gate.locked === 1 ? "An earlier, locked draft also holds" : `${gate.locked} earlier, locked drafts also hold`} changes that were never saved as a version.{" "}
          <Button variant="quiet" onClick={() => viewLockedDrafts()}>
            View
          </Button>
        </p>
      )}
      {!gate.may_start_new && gate.owners.length > 0 && <p className="ain-confirm__text">To start a new draft instead, ask {names(gate.owners, "or")}.</p>}
      {error && <Notice tone="error">{error}</Notice>}
    </Dialog>
  );
}

/** Lock the draft that is open for everybody and go on from the saved version. */
export function StartNewDialog({ onBack, onStart, children }: { onBack: () => void; onStart: (reason: string) => Promise<void>; children?: ReactNode }) {
  const [reason, setReason] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const start = () => {
    setBusy(true);
    setError(null);
    onStart(reason.trim())
      .catch((e: unknown) => setError(e instanceof Error ? e.message : String(e)))
      .finally(() => setBusy(false));
  };
  return (
    <Dialog
      open
      onOpenChange={(open) => !open && !busy && onBack()}
      title="Start a new draft?"
      description="The current draft is locked for everyone, and assistants working in it stop. Its changes are not carried over, and nobody can go on editing it."
      actions={
        <>
          <Button onClick={onBack} disabled={busy}>
            Back
          </Button>
          <Button variant="danger" onClick={start} disabled={busy}>
            Lock it and start new
          </Button>
        </>
      }
    >
      {children}
      <Field label="Reason (optional)" hint="Shown to the people working in the current draft.">
        <TextInput maxLength={255} value={reason} onChange={(e) => setReason(e.target.value)} />
      </Field>
      {error && <Notice tone="error">{error}</Notice>}
    </Dialog>
  );
}

/** Discard where somebody else's work is in the draft: that is not this person's
 *  to throw away, so the draft is locked and kept, and a new one starts (0672). */
export function DiscardWithOthers({ found, onBack, onStart }: { found: DraftProgress; onBack: () => void; onStart: (reason: string) => Promise<void> }) {
  const others = names([...new Set(found.active?.people.filter((p) => !p.you).map(who) ?? [])], "and");
  if (!found.may_start_new) {
    return (
      <Dialog
        open
        onOpenChange={(open) => !open && onBack()}
        title="Other people’s changes are in this draft"
        description={`${others} worked on it too, so it cannot be discarded. You can take back your own changes one by one.${found.owners.length > 0 ? ` To start a new draft instead, ask ${names(found.owners, "or")}.` : ""}`}
        actions={<Button onClick={onBack}>Back</Button>}
      />
    );
  }
  return (
    <StartNewDialog onBack={onBack} onStart={onStart}>
      <p className="ain-confirm__text">Also in it: changes by {others}.</p>
    </StartNewDialog>
  );
}

/**
 * Discard for a page in a shared draft: asks whose work is in it, then one yes
 * when it is only the person's, or {@link DiscardWithOthers}. `dialog` goes
 * anywhere in the studio.
 */
export function useDiscardDraft({ onDiscard, onError, onStarted }: { onDiscard: () => void; onError: (message: string) => void; onStarted?: () => void }): { ask: () => void; dialog: ReactNode } {
  const [found, setFound] = useState<(DraftProgress & { ask: boolean }) | null>(null);
  const page = useRef("");
  const here = (): string => JSON.stringify([getPageNode(), getPageLang()]);
  const ask = (): void => {
    page.current = here();
    pageDraftProgress().then(
      (now) => page.current === here() && setFound(now),
      (e: unknown) => page.current === here() && onError(`Couldn’t check whether somebody else’s work is in the draft, so nothing was discarded: ${e instanceof Error ? e.message : String(e)}`),
    );
  };
  const back = (): void => setFound(null);
  if (!found || page.current !== here()) return { ask, dialog: null };
  if (found.ask) {
    return { ask, dialog: <DiscardWithOthers found={found} onBack={back} onStart={(reason) => startNewPageDraft(reason).then(() => { back(); onStarted?.(); })} /> };
  }
  return {
    ask,
    dialog: (
      <Dialog
        open
        onOpenChange={(open) => !open && back()}
        title="Discard these changes?"
        description="Everything changed since the last saved version goes."
        actions={
          <>
            <Button onClick={back}>Cancel</Button>
            <Button
              variant="danger"
              onClick={() => {
                back();
                onDiscard();
              }}
            >
              Discard
            </Button>
          </>
        }
      />
    ),
  };
}

/**
 * Putting one field back to the saved value: at once when only this person
 * changed it, else after asking, as it goes back for everybody. `after`: the
 * page as it would be.
 */
export function useRevertField(onError: (message: string) => void): { revert: (field: string, after: PageSchema, run: () => void) => void; dialog: ReactNode } {
  const [asking, setAsking] = useState<{ field: string; others: string[]; run: () => void; page: string } | null>(null);
  const here = (): string => JSON.stringify([getPageNode(), getPageLang()]);
  const revert = (field: string, after: PageSchema, run: () => void): void => {
    const page = here();
    if (!getSharedDraft()) return run();
    othersInPageDraft(after).then(
      (others) => {
        if (page !== here()) return;
        if (others === null) run();
        else setAsking({ field, others, run, page });
      },
      (e: unknown) => page === here() && onError(`Couldn’t check whether somebody else worked on “${field}”, so it stays as it is: ${e instanceof Error ? e.message : String(e)}`),
    );
  };
  const back = (): void => setAsking(null);
  return {
    revert,
    dialog: asking && asking.page === here() && (
      <Dialog
        open
        onOpenChange={(open) => !open && back()}
        title={`Put “${asking.field}” back to the saved version?`}
        description={`It goes back for everybody. ${names(asking.others, "and")} also worked in this draft. Anything they wrote in this field goes too.`}
        actions={
          <>
            <Button onClick={back}>Keep it</Button>
            <Button
              variant="danger"
              onClick={() => {
                back();
                asking.run();
              }}
            >
              Put it back
            </Button>
          </>
        }
      />
    ),
  };
}
