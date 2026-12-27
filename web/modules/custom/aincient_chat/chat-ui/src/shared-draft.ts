import { draftChannel, draftRequest, type DraftChannel, type DraftRequest, type DraftResponse } from "./draft-channel";
import { caretIn } from "./draft-text";
import { textAt, type DocOps, type DraftOp, type Offer } from "./draft-ops";
import { DraftSync, wish, type AgentEdit, type DraftAnswer, type DraftRefusal, type DraftState, type DraftTarget, type DraftWho, type PenChoice, type Wish } from "./draft-sync";
import { draftWords, isOldTab, refusedBy, updateHelps, type Refused, passes } from "./draft-words";
import { composed, keepingCaret } from "./quiet-field";
import { HeldBackError, NotYetError, WAITS, within } from "./wait";

/**
 * The shared draft of the document a studio has open: joining it (or asking
 * first), who is there, the pen, refused edits, locked drafts, leaving it
 * (docs/shared-drafts.md). {@link DraftSync} keeps one draft in step; this is
 * what a studio has around it. It knows the document only through its
 * {@link DraftHost}, so any kind of document can have one (0665).
 */

/** What the shared draft asks of, and tells, the studio's open document. */
export type DraftHost<D extends object> = {
  /** What is special about its kind of document. */
  ops: DocOps<D>;
  /** What the document is called, for what is told after it was left. */
  title: () => string;
  /** The open document as the server names it; null: none, or never saved. */
  target: () => DraftTarget | null;
  /** Remember which document is open; the check says whether it still is. */
  watch: () => () => boolean;
  /** The document as it is on the screen, and as it was last saved. */
  current: () => D | null;
  saved: () => D | null;
  empty: D;
  /** Somebody else's edits are in: show this. */
  show: (document: D) => void;
  /** The chat agent changed the document from one to the other. */
  agentEdited: (before: D, after: D) => void;
  /** The fields the agent wrote in it by itself. */
  agentWrote: (paths: string[]) => void;
  /** Read the saved version of the draft's document, and compare with that from now on. */
  adopt: (sync: DraftSync<D>, here: () => boolean) => Promise<unknown>;
  /** Whether this saved version (its fingerprint) is the one `saved` is. */
  isShown: (version: string) => boolean;
};

/** Who is at the open page's draft, and when the server said so. */
export type WhoIsHere = DraftWho & { at: number };
/** How long an open page waits between two looks for other people's edits:
 *  while somebody else is in the draft, and while nobody is (0662). */
const LOOK_IN_COMPANY_MS = 3_000;
const LOOK_ALONE_MS = 10_000;

/** What a person is told before joining a draft other people work in (0626). */
export type DraftProgress = {
  active: { draft: number; people: { name: string; agent: boolean; you: boolean; last: number; live: boolean }[]; unrecorded: boolean };
  /** Earlier drafts, locked, that still hold work never saved as a version. */
  locked: number;
  may_start_new: boolean;
  /** Who may start a new draft, when this person may not. */
  owners: string[];
  /** The server could not be asked: there may be somebody, or nobody. */
  unknown?: boolean;
};
const UNKNOWN: DraftProgress = { active: { draft: 0, people: [], unrecorded: true }, locked: 0, may_start_new: false, owners: [], unknown: true };

export type LockedDraft = { draft: number; reason: string };
export type LockedDraftContent<D = unknown> = LockedDraft & { document: D; changes: { label: string; text: string }[] };

export type EarlierVersion = { version: number; saved: number; by: string; state: string; what: string };
/** What putting it into the draft does; `seen`: the draft it was compared with. */
export type EarlierVersionContent<D = unknown> = { version: number; seen: number; document: D; changes: { label: string; text: string }[] };

/** The drafts this tab is in already: a reload does not ask again. */
const JOINED = "ain_drafts_joined";
function joined(): number[] {
  try {
    return JSON.parse(window.sessionStorage.getItem(JOINED) ?? "[]") as number[];
  } catch {
    return [];
  }
}
function remember(draft: number): void {
  try {
    window.sessionStorage.setItem(JOINED, JSON.stringify([...new Set([...joined(), draft])].slice(-50)));
  } catch {
    /* no storage: it asks again after a reload */
  }
}

/** Whether changes in this element come bit by bit, as keystrokes or a drag;
 *  what a preview frame has in it cannot be told. */
function isTextField(el: EventTarget | null): boolean {
  if (el instanceof HTMLInputElement) return !["checkbox", "radio", "button", "submit", "reset", "file"].includes(el.type);
  return el instanceof HTMLTextAreaElement || el instanceof HTMLIFrameElement || (el instanceof HTMLElement && (el.isContentEditable || el.getAttribute("contenteditable") === "true"));
}
/** Whether the page is being typed on: anything else (a choice, a switch, a
 *  section added or moved) is a finished change. */
const typing = (): boolean => isTextField(document.activeElement);

/** Take the cursor out of a field whose text is replaced by somebody else's:
 *  the rest of the sentence would go into theirs. The notice has the words. */
export function leaveReplacedField(): void {
  const field = document.activeElement;
  if (!(field instanceof HTMLInputElement || field instanceof HTMLTextAreaElement)) return;
  // The page is set already, and shown with the next render.
  const [typed, caret] = [field.value, field.selectionStart ?? field.value.length];
  setTimeout(() => {
    // Not when only another paragraph of the same text was replaced.
    if (document.activeElement === field && field.value !== typed && !field.value.startsWith(typed) && !caretIn(typed, field.value, caret).same) field.blur();
  }, 50);
}

/** Why somebody is told to wait no longer. */
const LATE = {
  words: "Your last edits are not in the shared draft yet, because the server does not answer. They are kept and sent again by themselves. Try this again in a moment.",
  /** It left, and nobody knows what became of it. */
  sent: "The server has not answered yet, so this may still happen. Look again in a moment before you repeat it.",
  not: "The server does not answer. Nothing was changed. Try again in a moment.",
};

/** Something the person asked for, with an end: what has not left by then never does. */
async function inTime<T>(sync: Pick<DraftSync<object>, "pending">, work: (mine: Wish) => Promise<T>): Promise<T> {
  const mine = wish();
  try {
    return await within((gone) => ((mine.gone = gone), work(mine)), WAITS.action);
  } catch (e) {
    throw e instanceof NotYetError ? new NotYetError(mine.way.sent ? LATE.sent : sync.pending() ? LATE.words : LATE.not) : e;
  }
}

/** Stopped by an update of Atelier: the words that did not get in are in a
 *  notice already. */
const toldToCopy = (sync: Pick<DraftSync<object>, "getState">): boolean => isOldTab(sync.getState().code);

/** Why an edit of the agent is not done: another page is open by its turn. */
export const PAGE_LEFT = "The page was left before this edit got in. Open it and ask again.";

/** The server would not save the draft as a version. */
export class SharedRecordError extends Error {
  /** Whether {@link updateFromPage} is the way on. */
  readonly updateHelps: boolean;
  /** Something changed since the person was shown what would be saved. */
  readonly notAsShown: boolean;
  constructor(refused: Refused, noun = "page") {
    super(draftWords(refused, noun));
    this.name = "SharedRecordError";
    this.updateHelps = updateHelps(refused.code);
    this.notAsShown = refused.code === "not_as_shown";
  }
}

/** What the tab's one line to the server needs to know of each shared draft. */
type Room = { sync: () => Pick<DraftSync<object>, "leave" | "now" | "company"> | null; look: () => Promise<void>; holdsWork: () => boolean };
const rooms = new Set<Room>();
let line: { request: DraftRequest; channel: DraftChannel; agent: DraftChannel } | null = null;

function openLine(): NonNullable<typeof line> {
  if (!line) {
    const request = draftRequest();
    line = { request, channel: draftChannel(request), agent: draftChannel(request, { who: "chat" }) };
    // Closing the tab sends the last words along (0661), and still asks: they
    // may not get through. A phone often does not ask, it only hides the page.
    const last = (): void => rooms.forEach((room) => room.sync()?.leave());
    window.addEventListener("pagehide", last);
    window.addEventListener("beforeunload", (e) => {
      last();
      if ([...rooms].some((room) => room.holdsWork())) e.preventDefault();
    });
    // Other people's edits: on coming back to the tab, and while it is open.
    // The pause starts with the answer, so a slow server is not asked faster
    // than it can say.
    let looked = Date.now();
    const look = async (): Promise<void> => {
      if (document.visibilityState !== "visible") return;
      looked = Date.now();
      // One at a time: a draft that is still being asked answers at once.
      await Promise.all([...rooms].map((room) => room.look().catch(() => undefined)));
      looked = Date.now();
    };
    window.addEventListener("focus", () => void look());
    // Leaving a text field sends what was typed at once, after the field has
    // handed over its last value. `focusout`, as `blur` does not bubble. Only
    // sooner, never the only way: a browser may leave it out (a focused field
    // that is removed), and then the steady pace sends it.
    document.addEventListener("focusout", (e) => {
      if (isTextField(e.target)) setTimeout(() => rooms.forEach((room) => room.sync()?.now()));
    });
    document.addEventListener("visibilitychange", () => {
      if (document.visibilityState === "hidden") last();
    });
    // Asked every second, as somebody may join or leave during a pause.
    setInterval(() => {
      if (Date.now() - looked >= ([...rooms].some((room) => room.sync()?.company()) ? LOOK_IN_COMPANY_MS : LOOK_ALONE_MS)) void look();
    }, 1000);
  }
  return line;
}

/** The shared draft of one studio's open document. */
export function sharedDraft<D extends object>(host: DraftHost<D>) {
  /** The open page's shared draft; null when the page has none open here (the
   *  feature is off, a block, a new page, no edit access). */
  let shared: DraftSync<D> | null = null;
  /** On its way into the open page's draft; a save waits for it. */
  let joining: Promise<void> | null = null;
  /** Drafts of pages left, while what was typed on them is still arriving. */
  const leaving = new Set<DraftSync<D>>();
  let who: WhoIsHere | null = null;
  let loosens: ReturnType<typeof setTimeout> | null = null;

  function getWhoIsHere(): WhoIsHere | null {
    return who;
  }

  function setWho(next: DraftWho | null): void {
    if (loosens) clearTimeout(loosens);
    who = next && { ...next, at: Date.now() };
    // A tied pen comes loose by itself: ask right then, not at the next look.
    loosens = next?.tied ? setTimeout(() => void shared?.refresh().catch(() => undefined), next.tied.left * 1000 + 500) : null;
    emitShared();
  }

  /** Tie the pen to the person or their assistant, untie it, ask for it, or only
   *  watch. Throws with what to tell them when it cannot be. */
  async function choosePen(choice: PenChoice, whose: "me" | "assistant" = "me"): Promise<void> {
    const sync = shared;
    if (sync) await inTime(sync, (mine) => sync.pen(choice, whose, mine));
  }

  /** Why the chat assistant can change nothing on the open page now, or "". */
  function assistantRefusal(): string {
    if (!who) return "";
    if (who.tied) return who.tied.you && who.tied.agent ? "" : who.tied.you ? "Only you can write right now." : who.refusal;
    return who.actors.some((a) => a.you && a.agent && a.watch) ? `Your assistant only watches this ${host.ops.noun} right now.` : "";
  }

  /** Edits that did not get in, until the person has read them. */
  let refusals: readonly DraftRefusal[] = [];
  const sharedSubscribers = new Set<() => void>();
  const emitShared = (): void => sharedSubscribers.forEach((cb) => cb());

  /** Subscribe to the shared draft's state and refusals. */
  function subscribeSharedDraft(cb: () => void): () => void {
    sharedSubscribers.add(cb);
    return () => {
      sharedSubscribers.delete(cb);
    };
  }

  /** Where the open page's shared draft stands, or null when it has none. The
   *  same object until something changed. */
  function getSharedDraft(): DraftState | null {
    return shared?.getState() ?? null;
  }

  /** The edits that did not make it into a shared draft, oldest first; also of
   *  pages the person has left. */
  function getDraftRefusals(): readonly DraftRefusal[] {
    return refusals;
  }

  function dismissDraftRefusal(refusal: DraftRefusal): void {
    refusals = refusals.filter((r) => r !== refusal);
    emitShared();
  }

  function refuse(refusal: DraftRefusal): void {
    refusals = [...refusals, refusal];
    emitShared();
  }

  /** Texts somebody else changed too; the person's own stay unshared until they
   *  chose. The same list until it changed. */
  let offers: readonly Offer[] = [];
  function getOffers(): readonly Offer[] {
    return offers;
  }

  function setOffers(next: readonly Offer[]): void {
    offers = next;
    emitShared();
  }

  /** Keep the person's own text (`mine`), or take the other one. */
  function chooseText(offer: Offer, mine: boolean): void {
    shared?.choose(offer, mine);
  }

  /** Whether something typed on the open page is not in its shared draft yet. */
  function sharedEditsPending(): boolean {
    return shared?.pending() ?? false;
  }

  /** Whether something typed would be lost by leaving the page: it is not in
   *  the shared draft, and will not get there by itself. */
  function sharedEditsStuck(): boolean {
    const status = shared?.getState().status;
    return status !== undefined && status !== "saved" && status !== "saving" && shared!.pending();
  }

  /** Set while the person has yet to choose what to do with a draft in progress:
   *  the saved page is shown, and nothing can be edited. */
  let gate: DraftProgress | null = null;

  /** How many locked drafts of the open page hold work never saved as a version. */
  let lockedCount = 0;

  function getLockedDraftCount(): number {
    return lockedCount;
  }

  /** The open page's locked drafts that hold unsaved work, newest first. */
  async function listLockedDrafts(): Promise<LockedDraft[]> {
    const said = (await askLocked()) as { drafts: ({ draft: number } & Refused)[] };
    const drafts = said.drafts.map((d) => ({ draft: d.draft, reason: draftWords(d, host.ops.noun) }));
    lockedCount = drafts.length;
    emitShared();
    return drafts;
  }

  /** What one locked draft holds, to read and copy from. */
  async function readLockedDraft(draft: number): Promise<LockedDraftContent<D>> {
    const found = (await askLocked(draft)) as LockedDraftContent<D> & Refused;
    return { ...found, reason: draftWords(found, host.ops.noun) };
  }

  async function askLocked(draft?: number): Promise<unknown> {
    const target = host.target();
    const res = await openLine().request("POST", "/locked", draft === undefined ? { target } : { target, draft });
    if (res.status !== 200 || !res.body) throw new Error(draftWords(refusedBy(res), host.ops.noun));
    return res.body;
  }

  /** The open document's saved versions before the current one, newest first. */
  async function listVersions(): Promise<EarlierVersion[]> {
    return ((await askVersions({})) as { versions: EarlierVersion[] }).versions;
  }

  /** What one of them would change in the draft, once everything typed is in it. */
  async function readVersion(version: number): Promise<EarlierVersionContent<D>> {
    await settle();
    return (await askVersions({ version, draft: shared?.getState().draft })) as EarlierVersionContent<D>;
  }

  async function askVersions(which: Record<string, unknown>): Promise<unknown> {
    const res = await openLine().request("POST", "/versions", { target: host.target(), ...which });
    if (res.status !== 200 || !res.body) throw new Error(draftWords(refusedBy(res), host.ops.noun));
    return res.body;
  }

  /** Put it into the draft, as it was read. */
  async function takeVersion({ version, seen }: EarlierVersionContent): Promise<void> {
    const here = host.watch();
    const { answer } = await actShared("version", { from: version, seen });
    const text = (answer.dropped ?? []).flatMap((d) => textAt(d.path, d.value));
    if (text.length > 0) refuse({ reason: "The earlier version is in the draft, except for parts that no longer fit.", lead: "Left out:", text, ...(here() ? {} : { page: host.title() }) });
  }

  function getDraftGate(): DraftProgress | null {
    return gate;
  }

  /** Whose work the open document's draft holds; `ask`: somebody else's too. */
  async function progress(): Promise<DraftProgress & { ask: boolean }> {
    const res = await openLine().request("POST", "/progress", { target: host.target() });
    if (res.status !== 200 || !res.body) throw new Error(draftWords(refusedBy(res), host.ops.noun));
    return res.body as DraftProgress & { ask: boolean };
  }

  /** Who else has work in the draft, when putting it to `after` would take back
   *  more than this person did here; null: only their own. */
  async function othersIn(after: D): Promise<string[] | null> {
    if (!shared || shared.onlyMine(after)) return null;
    const found = await progress();
    return found.ask ? [...new Set(found.active.people.filter((p) => !p.you).map((p) => (p.agent ? `${p.name}’s assistant` : p.name)))] : null;
  }

  /** Join the page's draft, or first ask when other people's work is in it. */
  async function enterShared(target: DraftTarget): Promise<void> {
    const here = host.watch();
    const ask = () => within(() => openLine().request("POST", "/progress", { target }), WAITS.open).catch(() => null);
    const failed = (r: DraftResponse | null): boolean => r === null || r.status === 429 || r.status >= 500;
    let res = await ask();
    if (failed(res)) {
      await new Promise((r) => setTimeout(r, 1000));
      res = await ask();
    }
    if (!here() || shared) return;
    const found = res?.status === 200 ? (res.body as (DraftProgress & { ask: boolean }) | null) : null;
    lockedCount = found?.locked ?? 0;
    // Never join unasked because the question could not be asked.
    if (failed(res) || (found?.ask && !joined().includes(found.active.draft))) {
      gate = found ?? UNKNOWN;
      emitShared();
      return;
    }
    await joinShared(target);
  }

  async function lockDraft(target: DraftTarget, draft: number, reason?: string): Promise<void> {
    const { request, channel } = openLine();
    const sync = new DraftSync(target, { request, channel, ops: host.ops, onPage: () => undefined, tries: 4 });
    const refused = await inTime(sync, (mine) => sync.lock(draft, reason, mine));
    if (refused) throw new Error(refused);
  }

  /** Go on with a new draft from the saved document; the one that is open is
   *  locked for everybody and kept. */
  async function startNewDraft(reason?: string): Promise<void> {
    const [sync, here] = [shared, host.watch()];
    if (!sync) return;
    await lockDraft(sync.target, sync.getState().draft, reason);
    if (here()) await reopenSharedDraft();
  }

  /** The same where the open one cannot be read. */
  const replaceUnreadableDraft = (): Promise<void> => startNewDraft();

  /** The person's choice at the gate: work in the draft, or lock it for everybody
   *  and start a new one from the saved page. */
  async function passDraftGate(choice: { startNew: boolean; reason?: string }): Promise<void> {
    const [found, target] = [gate, host.target()];
    if (!found || !target) return;
    if (choice.startNew) {
      // Lock the draft the person was told about, not one somebody started since.
      await lockDraft(target, found.active.draft, choice.reason);
    }
    if (gate !== found) return;
    gate = null;
    if (!choice.startNew) return join(joinShared(target));
    // Somebody else may have started one first, and be at work in it.
    await join(enterShared(target));
    if (!gate) await listLockedDrafts().catch(() => undefined);
  }

  /** Join the open page's shared draft and show it. */
  async function joinShared(target: DraftTarget): Promise<void> {
    let page = "";
    let waits = "";
    const title = host.title();
    const sync: DraftSync<D> = new DraftSync<D>(
      target,
      {
        ...openLine(),
        ops: host.ops,
        quiet: composed,
        onPage: (schema) => {
          if (shared !== sync) return;
          keepingCaret(() => host.show(schema));
        },
        onState: (state) => {
          if (shared !== sync) return;
          // Somebody saved or published the page: compare with that from now on.
          if (page !== "" && state.page !== page) void host.adopt(sync, host.watch()).catch(() => undefined);
          // In review, archived: its state on the screen is the one from before.
          const why = state.status === "stopped" && passes(state.code) ? state.code : "";
          if (why !== "" && why !== waits && (page !== "" || waits !== "")) void host.adopt(sync, host.watch()).catch(() => undefined);
          [page, waits] = [state.page, why];
          emitShared();
        },
        onWho: (now) => {
          if (shared === sync) setWho(now);
        },
        onOffers: (next) => {
          if (shared === sync) setOffers(next);
        },
        onRefused: (r) => {
          if (shared === sync) leaveReplacedField();
          refuse(shared === sync ? r : { ...r, page: title });
        },
      },
    );
    shared = sync;
    emitShared();
    // Typed on the saved page before the draft was there.
    const [current, saved] = [host.current(), host.saved()];
    if (current && saved && current !== saved) sync.edit(current);
    const joined = sync.open(saved ?? current).catch(() => undefined).then(async () => {
      // Saved again since it was read here, say while the person was at the gate.
      if (shared === sync && !host.isShown(sync.getState().page)) await host.adopt(sync, host.watch()).catch(() => undefined);
      if (sync.getState().draft) remember(sync.getState().draft);
      emitShared();
    });
    // A server that keeps failing holds nobody up; it is asked again and again.
    await within(() => joined, WAITS.open).catch(() => undefined);
  }

  /**
   * The chat agent's edits to the open page, sent as the agent (0641). NULL when
   * the page has no shared draft here: the caller stages them itself.
   */
  async function applyAgentOps(ops: DraftOp[], here: () => boolean = host.watch()): Promise<AgentEdit<D> | null> {
    // The draft may be opening: staged on the saved page, the edits would take
    // everybody's unrecorded work back.
    let late = "";
    await entering().catch((e) => {
      if (!(e instanceof NotYetError)) throw e;
      late = e.message;
    });
    const page = host.current() ?? host.empty;
    if (here() && late) return { before: page, after: page, refused: [], stopped: late };
    if (!here()) {
      return { before: page, after: page, refused: ops.map((op) => ({ op, code: "page_left", reason: PAGE_LEFT.replace("page", host.ops.noun) })), stopped: "" };
    }
    const [sync, current] = [shared, host.current()];
    if (gate && current) return { before: current, after: current, refused: [], stopped: `Somebody else’s work is in this ${host.ops.noun}’s draft. Choose what to do with it first.` };
    if (!sync) return null;
    try {
      return await inTime(sync, async (mine) => {
        const edit = await sync.agent(ops, openLine().agent, mine);
        if (shared === sync) host.agentEdited(edit.before, edit.after);
        return edit;
      });
    } catch (e) {
      if (!(e instanceof NotYetError) || !current) throw e;
      return { before: current, after: current, refused: [], stopped: e.message };
    }
  }

  /** Waits until the draft is open, or the person was asked. Throws when that takes too long. */
  async function entering(): Promise<void> {
    const way = joining;
    if (!way) return;
    await within(() => way, WAITS.words).catch((e) => {
      throw e instanceof NotYetError ? new NotYetError(`The ${host.ops.noun}’s draft is still being opened. Try again in a moment.`) : e;
    });
  }

  /** Waits until everything typed is in the draft; false: it did not get in,
   *  and the state says why. Throws when that takes too long. */
  async function settle(): Promise<boolean> {
    const sync = shared;
    if (!sync) return true;
    return within(() => sync.flush(), WAITS.words).catch((e) => {
      throw e instanceof NotYetError ? new NotYetError(sync.pending() ? LATE.words : LATE.not) : e;
    });
  }

  /** Writes and the agent wait for this: on the way into the page's draft. */
  function join(work: Promise<void>): Promise<void> {
    const entering: Promise<void> = work.finally(() => {
      if (joining === entering) joining = null;
    });
    joining = entering;
    return entering;
  }

  /** Leave the draft: what is still on its way arrives, then it is quiet. FALSE
   *  when there was none to leave. `page`: what the document is called, for what
   *  is told later; `title`: the same when it never had a draft here. */
  function leave(page: string, title: string): boolean {
    lockedCount = 0;
    if (gate) {
      gate = null;
      emitShared();
    }
    const sync = shared;
    if (!sync) {
      // What the agent's edits replaced here.
      if (refusals.some((r) => r.page === undefined)) {
        refusals = refusals.map((r) => (r.page === undefined ? { ...r, page: title } : r));
        emitShared();
      }
      return false;
    }
    shared = null;
    offers = [];
    setWho(null);
    refusals = refusals.map((r) => (r.page === undefined ? { ...r, page } : r));
    if (!sync.opened()) {
      // Its draft was never there, and may not be for long: nothing to wait for.
      const text = sync.unsentText();
      sync.close();
      if (text.length > 0 && !toldToCopy(sync)) refuse({ reason: `The ${host.ops.noun}’s draft could not be opened, so your changes are not in it.`, text, page });
      emitShared();
      return true;
    }
    leaving.add(sync);
    const typed = sync.pending();
    void sync
      .flush()
      .then((ok) => {
        const text = ok ? [] : sync.unsentText();
        if (text.length > 0 && !toldToCopy(sync)) refuse({ reason: (sync.getState().code !== "choose" && sync.getState().reason) || "Your last changes are not in the shared draft.", text, page });
      })
      .finally(() => {
        leaving.delete(sync);
        sync.close();
        // The same page, read again meanwhile: show those words now.
        if (typed) void Promise.resolve(joining).finally(() => shared?.refresh());
      });
    emitShared();
    return true;
  }

  /** Open the page's draft again after it stopped (a lock starts the next one);
   *  what was typed comes along. */
  async function reopenSharedDraft(): Promise<void> {
    const [sync, here] = [shared, host.watch()];
    if (!sync) return;
    await within(() => sync.open(host.saved()), WAITS.open).catch(() => undefined);
    if (sync.getState().draft) remember(sync.getState().draft);
    await host.adopt(sync, here);
    if (!here()) return;
    emitShared();
    await listLockedDrafts().catch(() => undefined);
  }

  /** Take in what others did, and go on by itself where the draft had to wait. */
  async function look(): Promise<void> {
    const sync = shared;
    if (!sync) return;
    if (!(await sync.over())) await sync.refresh();
    else if (shared === sync) await reopenSharedDraft();
  }

  /** Have the document written in the language of the open draft. */
  async function translate(): Promise<void> {
    if (!shared) return;
    const res = await openLine().request("POST", "/translate", { target: shared.target });
    if (res.status !== 200 && res.status !== 201) throw new Error(draftWords(refusedBy(res), host.ops.noun));
  }

  /** Take the page's newer values into the shared draft; returns how many of the
   *  draft's own values they replaced. */
  async function updateFromPage(): Promise<number> {
    const here = host.watch();
    const { answer, sync } = await actShared("update");
    const dropped = answer.dropped ?? [];
    const text = dropped.flatMap((d) => textAt(d.path, d.value));
    if (text.length > 0) refuse({ reason: `The ${host.ops.noun}’s newer values replaced these changes of the draft.`, text, ...(here() ? {} : { page: host.title() }) });
    await host.adopt(sync, here);
    return dropped.length;
  }

  async function actShared(kind: "record" | "update" | "version", extra?: Record<string, unknown>): Promise<{ answer: DraftAnswer; sync: DraftSync<D> }> {
    const [sync, here] = [shared!, host.watch()];
    const answer = await inTime(sync, (mine) => sync.act(kind, extra, mine));
    if (!answer) throw new Error(sync.getState().reason || "Your last edits are not in the shared draft yet.");
    const rejected = answer.changes.find((c) => c.result === "rejected");
    if (rejected?.result === "rejected") throw new SharedRecordError(rejected, host.ops.noun);
    const source = [...new Set((answer.borrowed ?? []).flatMap((b) => textAt(b.path, b.value)))];
    if (source.length > 0) refuse({ reason: "The original text changed while it was translated here. Your translation stays. The original is now:", lead: "", text: source, ...(here() ? {} : { page: host.title() }) });
    return { answer, sync };
  }

  rooms.add({
    sync: () => shared,
    look,
    holdsWork: () => shared?.pending() === true || [...leaving].some((sync) => sync.pending()) || refusals.some((r) => r.page !== undefined),
  });

  return {
    /** The draft that is open here, or null. */
    sync: (): DraftSync<D> | null => shared,
    entering,
    /** Everything typed goes into the draft; `discard`: back to `saved`. */
    edit: (document: D, discard = false): void => (discard ? shared?.discard(document) : shared?.edit(document, !typing())),
    /** Join the open document's draft, or ask first. */
    enter: async (): Promise<void> => {
      const target = host.target();
      if (target) await enterShared(target);
    },
    /** Join it without asking: it was just made here. */
    joinOpen: async (): Promise<void> => {
      const target = host.target();
      if (target) await joinShared(target);
    },
    join,
    leave,
    refuse,
    act: actShared,
    /** The server wrote the agent's edits into draft `id` (0655): show them. */
    agentWrote: async (id: number, paths: string[]): Promise<void> => {
      const sync = shared;
      if (!sync || sync.getState().draft !== id) return;
      await sync.refresh();
      if (shared === sync) host.agentWrote(paths);
    },
    /** Everything typed is in the draft; throws why not, a {@link NotYetError}
     *  where it goes on being sent. */
    settled: async (): Promise<void> => {
      const sync = shared;
      if (!(await settle())) throw new Error(sync?.getState().reason || "Your last edits are not in the shared draft yet.");
    },
    /** Before a chat turn (see `draftForChat`): the draft is open, and what was
     *  typed is in it, or the person is asked. */
    readyForChat: async (patience: "wait" | "ask" | "now"): Promise<void> => {
      if (patience === "now") return;
      await entering();
      if (gate) return;
      const sync = shared;
      if (!(await settle()) && patience === "ask") throw new HeldBackError(sync?.getState().reason || "Your last edits are not in the shared draft.");
    },
    translate,
    getWhoIsHere,
    choosePen,
    assistantRefusal,
    subscribeSharedDraft,
    getSharedDraft,
    getDraftRefusals,
    getOffers,
    chooseText,
    dismissDraftRefusal,
    sharedEditsPending,
    sharedEditsStuck,
    getLockedDraftCount,
    listLockedDrafts,
    readLockedDraft,
    listVersions,
    readVersion,
    takeVersion,
    getDraftGate,
    replaceUnreadableDraft,
    startNewDraft,
    othersIn,
    progress,
    passDraftGate,
    applyAgentOps,
    reopenSharedDraft,
    updateFromPage,
  };
}
