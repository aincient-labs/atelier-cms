import { OwnWords } from "./draft-own-words";
import type { DraftChannel, DraftRequest, DraftResponse } from "./draft-channel";
import { DraftRequestError } from "./draft-channel";
import { typedText, type DocOps, type DraftOp, type Offer, sameValue } from "./draft-ops";
import { draftWords, isOldTab, passes, refusedBy, UPDATED, type Refused } from "./draft-words";

/**
 * Keeps one open page in step with its shared draft (docs/shared-drafts.md).
 *
 * The editor hands over every edit; one batch is on its way at a time, and
 * what is typed meanwhile goes in the next. The page the person sees is always
 * the server's, plus what they typed since: an edit the server refused, or one
 * inside a section somebody removed, is taken out and reported, never dropped
 * without a word.
 */

/** The document a draft is of: for a page its node id, and its language ("" = the source). */
export type DraftTarget = { kind: string; name: string; variant: string };
export type DraftStatus =
  /** Everything typed is in the shared draft. */
  | "saved"
  /** Edits are waiting or on their way. */
  | "saving"
  /** The server cannot be reached or asked to wait; it is tried again. */
  | "retrying"
  /** Refused as it is (say, too big): sent again after the next edit. */
  | "refused"
  /** The person only watches for now (somebody else's pen is tied, or it is
   *  their own choice). What they typed stays here, and goes out by itself once
   *  they may write again. */
  | "watching"
  /** The draft is locked, the language is off, or editing is no longer
   *  allowed. Nothing is sent until the page is opened again. */
  | "stopped";
export type DraftState = { status: DraftStatus; reason: string; code: string; draft: number; version: number; /** Names the saved page; another value, another save. */ page: string };
/** Edits that did not make it: why, and the words that were in them. `page` is
 *  the title of the page they were for, once it is not the open one. */
export type DraftRefusal = { reason: string; text: string[]; page?: string; /** What stands before the text, where it is not that it is missing in the draft. */ lead?: string };
/** One who wrote in the draft since this tab last read it. `name` says "You" or
 *  "Ben’s assistant" as it is. */
export type DraftWriter = { name: string; you: boolean; agent: boolean };
/** Somebody at the draft: a person, or a person's assistant. */
export type DraftActor = {
  key: string;
  name: string;
  /** The URL of their photo; never on an assistant. */
  picture: string | null;
  agent: boolean;
  /** The person themselves, or their own assistant. */
  you: boolean;
  here: boolean;
  writing: boolean;
  /** Their pen is tied: nobody else may write. */
  holds: boolean;
  /** Chose to only watch. */
  watch: boolean;
  /** Asked the holder to let them write. */
  asks: boolean;
  /** Changed something in the last five minutes. */
  lately: boolean;
  /** The section they last changed. */
  section: string | null;
};
export type DraftWho = {
  /** Whose pen is tied, and the seconds until it comes loose by itself. */
  tied: { name: string; agent: boolean; you: boolean; writing: boolean; left: number } | null;
  /** Why this person may not write now, in words, or "". */
  refusal: string;
  actors: DraftActor[];
};
/** The same as the server says it. */
export type DraftWhoAnswer = Omit<DraftWho, "refusal"> & { refusal: Refused | null };
export type PenChoice = "tie" | "untie" | "ask" | "unask" | "decline" | "watch" | "write";
export type DraftChange = { result: "done" } | ({ result: "rejected" } & Refused);
export type DraftAnswer = {
  kind: string;
  state: string;
  seq: number;
  version: number | null;
  refetch: boolean;
  /** The version this batch made; `version` is the draft's by now. */
  stored?: number | null;
  locked: boolean;
  who?: DraftWhoAnswer;
  changes: DraftChange[];
  dropped?: { path: string; value: unknown }[];
  /** The source's text as it is now, where it changed while this was translated. */
  borrowed?: { path: string; value: unknown }[];
  /** For a Record: the page version it saved, `vid:<n>:…`. */
  page?: string | null;
};

/** What became of the agent's edits: the page around them, the ones that were
 *  refused (`reason` in the person's words), and why it had to stop ("" when it did not). */
export type AgentEdit<D> = { before: D; after: D; refused: ({ op: DraftOp } & Refused)[]; stopped: string };

export type DraftSyncOptions<D extends object> = {
  request: DraftRequest;
  channel: DraftChannel;
  ops: DocOps<D>;
  /** The page to show changed by something else than this editor's typing. */
  onPage: (schema: D) => void;
  onState?: (state: DraftState) => void;
  onRefused?: (refusal: DraftRefusal) => void;
  /** Texts somebody else changed too, which the person has yet to choose about. */
  onOffers?: (offers: readonly Offer[]) => void;
  /** Who is at the draft, each time the server says. */
  onWho?: (who: DraftWho) => void;
  /** How long typing pauses before it is sent. */
  delay?: number;
  /** At least this long between two batches of somebody who goes on typing. */
  gap?: number;
  /** Give up after this many tries instead of going on for ever. */
  tries?: number;
  /** Resolves when the page may be replaced: no character is being composed. */
  quiet?: () => Promise<void>;
  sleep?: (ms: number) => Promise<void>;
};

/** Typing pauses this long, or has gone on for GAP, before it is sent. */
const GAP = 1500;
/** Changes sent at once (a choice, leaving a field) wait for GAP too when this
 *  many batches went out in the last minute: the server takes 60, and then
 *  nothing for a minute. */
const BUSY = 15;

const UNDER_WAY = "The earlier one is still under way. Try again in a moment.";

const CHOOSE = "Somebody else changed a text that you changed too. Choose which one to keep first.";

/** Below the server's 200: a big paste goes as several batches. */
const BATCH = 100;

/** Thrown inside the loop to end it with a state for the person. */
class Halt extends Error {
  constructor(public readonly status: "refused" | "stopped", public readonly reason: string, public readonly code = "") {
    super(reason);
  }

  static by(status: "refused" | "stopped", refused: Refused, noun: string): Halt {
    return new Halt(status, draftWords(refused, noun), refused.code);
  }
}
/** The draft or its version is no longer there: open the page and go on. */
class Reopen extends Error {}
/** The server keeps no U+0000 (pasted from a PDF, say): with it here, its answer
 *  would look like somebody else's words. */
function withoutNul<D>(value: D): D {
  const text = JSON.stringify(value);
  return text?.includes("\\u0000") ? JSON.parse(text, (_, v) => (typeof v === "string" ? v.split("\0").join("") : v)) : value;
}

/** The sender may not write right now; what was sent is not lost. */
class Watching extends Error {}
/** Whoever asked for it does not wait any more, and it has not left yet. */
class Withdrawn extends Error {}

/** Something a person waits for: `gone` when they gave up, `way.sent` while the
 *  server may have it and has not said so. */
export type Wish = { gone?: AbortSignal; way: { sent: boolean } };
export const wish = (gone?: AbortSignal): Wish => ({ gone, way: { sent: false } });
const givenUp = ({ gone, way }: Wish): boolean => gone?.aborted === true && !way.sent;

export class DraftSync<D extends object> {
  /** The page as the server has it, as far as this editor knows. */
  private base: D | null = null;
  /** What the person was shown before the draft was there. */
  private shown: D | null = null;
  private opening: Promise<D> | null = null;
  /** Changes over the size limit, and why: they stay on the page, unsent,
   *  until they are edited again. The others go on. */
  private readonly held = new Map<string, string>();
  private local: D | null = null;
  /** Texts somebody else changed too: mine are on the page and stay here until
   *  the person chose (0652). */
  private offers: Offer[] = [];
  private state: DraftState = { status: "saved", reason: "", code: "", draft: 0, version: 0, page: "" };
  private running: Promise<void> | null = null;
  private timer: ReturnType<typeof setTimeout> | null = null;
  /** When the batches of the last minute went out. */
  private times: number[] = [];
  private urgent = false;
  /** Why the person may not write now, as the server last said; "" when they may. */
  private refusal = "";
  /** What a discard put on the page, on the page as it is by now, until all of
   *  it is in the draft. */
  private discarding: { page: D } | null = null;
  /** The page as it is on its way, and the discard in it, if any. */
  private sending: { page: D; discard: { page: D } | null } | null = null;
  /** What the person added to this draft, and the version it was last read at. */
  private readonly own = new OwnWords();
  private readAt = { draft: 0, version: 0 };
  private closed = false;
  /** Actions that are not answered yet. */
  private readonly actions = new Set<{ what: string; wish: Wish; work: Promise<DraftAnswer | null> }>();
  /** Who is there, as the server last said. */
  private who: DraftWhoAnswer | null = null;
  private readonly sleep: (ms: number) => Promise<void>;

  constructor(
    public readonly target: DraftTarget,
    private readonly opts: DraftSyncOptions<D>,
  ) {
    this.sleep = opts.sleep ?? ((ms) => new Promise((r) => setTimeout(r, ms)));
  }

  getState(): DraftState {
    return this.state;
  }

  /** Whether the draft was ever there. */
  opened(): boolean {
    return this.base !== null;
  }

  /** Whether something typed is not in the shared draft yet. */
  pending(): boolean {
    return this.unsent().length > 0 || this.offers.length > 0;
  }

  /** The words that were typed and are not in the shared draft yet. */
  unsentText(): string[] {
    const mine = this.base && this.local ? this.opts.ops.withOffers(this.base, this.local, this.offers).mine : [];
    return [...new Set([...typedText(this.unsent()), ...mine])];
  }

  /** What was typed and is not in the shared draft yet, without the texts the
   *  person has yet to choose about. */
  unsent(): DraftOp[] {
    const base = this.base ?? this.shown;
    return base !== null && this.local !== null ? this.opts.ops.opsBetween(base, this.sendable()) : [];
  }

  private sendable(): D {
    return this.base ? this.opts.ops.withOffers(this.base, this.local!, this.offers).page : this.local!;
  }

  /** `more` came in; one whose text is gone, or the same by now, is over. */
  private offer(more: Offer[] = []): void {
    const all = [...this.offers, ...more.filter((o) => !this.offers.some((was) => was.path === o.path && was.theirs === o.theirs))];
    const open = this.base && this.local ? this.opts.ops.withOffers(this.base, this.local, all).open : [];
    if (open.length === this.offers.length && open.every((o, i) => o.path === this.offers[i].path && o.theirs === this.offers[i].theirs)) return;
    this.offers = open;
    this.opts.onOffers?.(open);
  }

  /** The person chose between their own text and somebody else's. */
  choose(offer: Offer, mine: boolean): void {
    if (!this.base || !this.local || !this.offers.includes(offer)) return;
    if (!mine) this.local = this.opts.ops.withOffers(this.base, this.local, [offer], this.offers).page;
    this.offers = this.offers.filter((o) => o !== offer);
    this.opts.onOffers?.(this.offers);
    if (!mine) this.opts.onPage(this.local);
    this.edit(this.local, true);
  }

  /** The page as the draft has it at the version of `getState()`: without what
   *  is not shared yet, or not until the person chose. */
  stored(): D | null {
    return this.base;
  }

  /** Whether going from the page on the screen to `after` takes back only what
   *  this person did here. */
  onlyMine(after: D): boolean {
    if (!this.base || !this.local) return true;
    const [stored, wanted] = [this.opts.ops.values(this.base), this.opts.ops.values(after)];
    return this.opts.ops
      .changedPaths(this.local, after)
      .every((p) => sameValue(stored.get(p), wanted.get(p)) || this.own.only(p, wanted.get(p), stored.get(p)));
  }

  /** What of it can be sent. */
  private waiting(): DraftOp[] {
    return this.base === null || this.refusal !== "" ? [] : this.unsent().filter((op) => !this.held.has(JSON.stringify(op)));
  }

  /** Open the page's draft. After a lock this starts the next one; what was
   *  not sent yet is carried onto it. `shown` is the page the person has
   *  before the draft is there: what they typed on it meanwhile is kept. */
  open(shown: D | null = null): Promise<D> {
    this.shown ??= shown;
    this.opening ??= this.enter().finally(() => (this.opening = null));
    return this.opening;
  }

  private async enter(): Promise<D> {
    try {
      await this.fetch(this.base ?? this.shown, this.local, { first: this.base === null });
    } catch (e) {
      if (e instanceof Halt) this.halt(e);
      throw e;
    }
    if (this.closed) return this.local!;
    this.settle();
    if (this.waiting().length > 0) this.schedule();
    return this.local!;
  }

  /** The person changed the page. `now`: a finished change (a choice, a
   *  switch, a section moved) is sent at once, typing at a steady pace. */
  edit(schema: D, now = false): void {
    this.local = withoutNul(schema);
    if (this.offers.length > 0) this.offer();
    if (this.closed || this.state.status === "stopped") return;
    if (this.waiting().length === 0) {
      if (!this.running) this.settle();
      return;
    }
    if (this.state.status !== "retrying") {
      this.set({ status: "saving", reason: "", code: "" });
      // Ready before the first batch, which may be the last words of `leave()`.
      void this.opts.channel.id().catch(() => undefined);
    }
    this.schedule(now);
  }

  /**
   * Put the page back to `schema` for everybody, now or never: held back until
   * the person may write again it would take away what others did by then.
   */
  discard(schema: D): void {
    this.discarding = { page: schema };
    if (this.offers.length > 0) {
      this.offers = [];
      this.opts.onOffers?.([]);
    }
    this.edit(schema, true);
  }

  /** Send what was typed without waiting for a pause: the field was left. */
  now(): void {
    if (!this.closed && this.state.status !== "stopped" && this.state.status !== "refused" && this.waiting().length > 0) this.schedule(true);
  }

  /**
   * The tab may be gone in a moment: send what is waiting right now, without a
   * timer, which would not run any more. While a batch is on its way (or the
   * page is being read) the rest follows right after its answer: what became of
   * it is not known before, and guessing could write over somebody else's text.
   * Whoever stays goes on as ever.
   */
  leave(): void {
    if (this.dropLook && this.running && this.waiting().length > 0) {
      // Only asking what others did: the last words do not wait for that.
      const under = this.running;
      this.dropLook();
      void under.then(() => this.leave()).catch(() => undefined);
      return;
    }
    if (this.opening) this.urgent = true;
    if (this.running || this.opening || this.state.status === "refused") return this.now();
    if (this.timer) clearTimeout(this.timer);
    this.timer = null;
    void this.tick();
  }

  /** Send what is waiting now; TRUE once everything typed is in the draft. */
  async flush(): Promise<boolean> {
    if (this.timer) clearTimeout(this.timer);
    this.timer = null;
    if (this.opening) await this.opening.catch(() => undefined);
    while (!this.closed && this.base !== null && this.state.status !== "stopped" && (this.running || this.waiting().length > 0)) {
      this.running ??= this.run().finally(() => (this.running = null));
      await this.running;
      if (this.state.status === "refused" && this.waiting().length > 0) return false;
    }
    return !this.pending() && this.state.status !== "stopped";
  }

  private others = false;

  /** Go on without the look that is under way, as if it had no answer. */
  private dropLook: (() => void) | null = null;

  /** Whether anybody else is in the draft, the person's own assistant too. */
  company(): boolean {
    return this.others;
  }

  /** Look for other people's changes, when nothing of mine is waiting. */
  async refresh(): Promise<void> {
    if (this.closed || this.base === null || this.opening || this.running || this.waiting().length > 0 || !["saved", "refused", "watching"].includes(this.state.status)) return;
    await this.exclusive(() => this.look());
  }

  /**
   * Whether a draft that waits (the page is in review or archived) can be edited
   * again: then it is to be opened. Another reason to wait is taken over.
   */
  async over(): Promise<boolean> {
    const { code, draft } = this.state;
    if (this.closed || this.opening || this.running || this.state.status !== "stopped" || !passes(code)) return false;
    const res = await this.opts.request("POST", "/look", { target: this.target, draft }).catch(() => null);
    if (!res || res.status === 429 || res.status >= 500) return false;
    if (this.closed || this.opening || this.state.status !== "stopped" || this.state.code !== code) return false;
    if (res.status === 200 && !res.body?.locked) return true;
    const refused = res.status === 200 ? (res.body!.locked as Refused) : refusedBy(res);
    // It was never open here, or is gone: there is one to open.
    if (refused.code === "reopen") return true;
    this.halt(Halt.by("stopped", refused, this.opts.ops.noun));
    return false;
  }

  /**
   * Tie the person's pen or their assistant's, untie it, ask for it, or only
   * watch. Throws with what to tell them when it cannot be. Not sent any more
   * once they gave up.
   */
  async pen(choice: PenChoice, whose: "me" | "assistant", hold: Wish = wish()): Promise<void> {
    // What was typed before goes in before.
    await this.flush();
    if (this.closed || this.state.status === "stopped" || hold.gone?.aborted) return;
    let res: DraftResponse;
    try {
      hold.way.sent = true;
      res = await this.opts.request("POST", "/pen", { target: this.target, draft: this.state.draft, do: choice, who: whose });
    } catch (e) {
      // It has no number to ask about: who holds the pen says what became of it.
      await this.refresh();
      if (this.isSo(choice, whose === "assistant")) return;
      throw e;
    }
    if (this.closed) return;
    if (res.body?.who) this.meet(res.body.who as DraftWhoAnswer);
    if (res.status === 200) return;
    const refused = Halt.by("stopped", refusedBy(res), this.opts.ops.noun);
    if (isOldTab(refused.code)) this.halt(refused);
    throw new Error(refused.reason);
  }

  /** Whether the pen is as chosen, as far as the server last said. */
  private isSo(choice: PenChoice, agent: boolean): boolean {
    if (!this.who) return false;
    const { tied, actors } = this.who;
    const me = actors.find((a) => a.you && a.agent === agent);
    if (choice === "tie") return tied?.you === true && tied.agent === agent;
    if (choice === "untie") return !(tied?.you === true && tied.agent === agent);
    if (choice === "watch" || choice === "write") return me !== undefined && me.watch === (choice === "watch");
    if (choice === "ask" || choice === "unask") return me !== undefined && me.asks === (choice === "ask");
    return false;
  }

  /** The server said who is at the draft, and whether the person may write. */
  private meet(said: DraftWhoAnswer): void {
    if (this.closed) return;
    this.who = said;
    const who: DraftWho = { ...said, refusal: said.refusal ? draftWords(said.refusal, this.opts.ops.noun) : "" };
    this.refusal = who.refusal;
    this.others = who.actors.some((a) => (!a.you || a.agent) && (a.here || a.writing));
    // One on its way is answered by itself.
    if (this.refusal !== "" && this.discarding !== (this.sending?.discard ?? null)) this.dropDiscard(this.sending?.page ?? this.base);
    this.opts.onWho?.(who);
    if (this.running || this.opening || this.state.status === "stopped") return;
    // What was held back goes out by itself.
    this.settle();
    if (this.waiting().length > 0) this.schedule();
  }

  /**
   * An action on the draft (record, update, start_new), after everything
   * typed is in it. NULL when the typing did not get in; the state says why.
   * Given up it does not leave any more: a Save nobody waits for must not
   * happen later. One that has left may: the same again then joins it, and
   * anything else is refused until its answer is there.
   */
  act(kind: "record" | "update" | "start_new" | "version", extra: Record<string, unknown> = {}, mine: Wish = wish()): Promise<DraftAnswer | null> {
    const what = JSON.stringify([kind, extra, this.local]);
    for (const action of this.actions) {
      if (givenUp(action.wish)) continue;
      if (action.what === what) {
        // Whoever pressed last waits for it now.
        action.wish.gone = mine.gone;
        mine.way = action.wish.way;
        return action.work;
      }
      if (action.wish.gone?.aborted) return Promise.reject(new Error(UNDER_WAY));
    }
    const action = { what, wish: { ...mine }, work: Promise.resolve<DraftAnswer | null>(null) };
    this.actions.add(action);
    action.work = this.perform(kind, extra, action.wish).finally(() => this.actions.delete(action));
    return action.work;
  }

  private async perform(kind: string, extra: Record<string, unknown>, hold: Wish): Promise<DraftAnswer | null> {
    if (!(await this.flush())) return null;
    let answer: DraftAnswer | null = null;
    await this.exclusive(async () => {
      const { version } = this.state;
      try {
        answer = await this.deliver({ kind, ...extra }, this.opts.channel, hold);
      } catch (e) {
        if (e instanceof Withdrawn) return;
        throw e;
      }
      // Start new locks this draft on purpose; opening gives the new one.
      const started = kind === "start_new" && refusalOf(answer) === null;
      if (answer.locked && !started) throw lockedHalt(answer);
      // Another version than the one shown: somebody was at work just before.
      if (answer.refetch || started || (answer.version !== null && answer.version !== version)) await this.fetch(this.base, this.local);
    });
    return answer;
  }

  /**
   * Lock a draft (Start new) without opening it first: it may be one that
   * cannot be opened. "" once it is locked, by whomever; else why not.
   */
  async lock(draft: number, reason = "", hold: Wish = wish()): Promise<string> {
    this.set({ draft });
    try {
      const answer = await this.deliver({ kind: "start_new", ...(reason ? { reason } : {}) }, this.opts.channel, hold);
      const refused = refusalOf(answer);
      return answer.locked || refused === null ? "" : draftWords(refused, this.opts.ops.noun);
    } catch (e) {
      if (e instanceof Reopen || (e instanceof Halt && e.code === "locked")) return "";
      if (e instanceof Halt || e instanceof Watching || e instanceof Withdrawn) return e.message || "A new draft could not be started.";
      throw e;
    }
  }

  /** The page as it was saved: show it the way the server tidied it, once
   *  nothing more is typed. */
  saved(page: D): void {
    if (this.closed || this.local === null || this.pending() || !this.opts.ops.sameButTidied(this.local, page)) return;
    this.base = this.local = page;
    this.opts.onPage(page);
  }

  /**
   * The chat agent's edits, on its own channel. They are applied by the
   * server on the page as it is by then, so nothing somebody else typed
   * meanwhile is put back. An edit that is refused is left out and reported;
   * the others go in.
   */
  async agent(ops: DraftOp[], channel: DraftChannel, hold: Wish = wish()): Promise<AgentEdit<D>> {
    let left = ops;
    // Also waits for the draft to open.
    await this.flush();
    const out: AgentEdit<D> = { before: this.local!, after: this.local!, refused: [], stopped: "" };
    for (let tries = 0; left.length > 0 && tries < 4 && !hold.gone?.aborted && !this.closed && this.state.status !== "stopped"; tries++) {
      await this.exclusive(async () => {
        await this.look();
        while (left.length > 0) {
          const [before, version] = [this.base!, this.state.version];
          let answer: DraftAnswer;
          try {
            answer = await this.deliver({ base_version: version, changes: left }, channel, hold);
          } catch (e) {
            if (e instanceof Withdrawn) return;
            // Only the assistant may not write: the person's own state stays.
            if (!(e instanceof Watching) && (!(e instanceof Halt) || e.status !== "refused")) throw e;
            const why = { code: e instanceof Halt ? e.code : "watching", reason: e.message };
            for (const op of left) out.refused.push({ op, ...why });
            left = [];
            return;
          }
          const cause = refusalOf(answer);
          // Refused as a whole: nothing of it went in.
          if (cause !== null) hold.way.sent = false;
          if (answer.locked) throw lockedHalt(answer);
          if (cause?.code === "watching") {
            for (const op of left) out.refused.push({ op, ...worded(cause, this.opts.ops.noun) });
            left = [];
            return;
          }
          await this.fetch(this.base, this.local);
          if (cause === null) {
            [out.before, out.after, left] = [before, this.base!, []];
            return;
          }
          // Somebody was faster: the same edits again, on their page.
          if (this.state.version !== version) return;
          const mine = left.map((_, i) => ownRefusal(answer.changes[i]));
          const named = mine.some((m) => m !== null);
          left.forEach((op, i) => (!named || mine[i]) && out.refused.push({ op, ...worded(mine[i] ?? cause, this.opts.ops.noun) }));
          left = named ? left.filter((_, i) => mine[i] === null) : [];
        }
      });
    }
    if (this.state.status === "stopped") out.stopped = this.state.reason || "This draft can’t be edited right now.";
    else for (const op of left) out.refused.push({ op, code: "conflict", reason: `The ${this.opts.ops.noun} kept changing. Ask again.` });
    return out;
  }

  /** Stop. What is on its way still arrives; nothing new is sent. */
  close(): void {
    this.closed = true;
    if (this.timer) clearTimeout(this.timer);
    this.timer = null;
  }

  private schedule(now = false): void {
    this.urgent ||= now;
    // Whatever is under way schedules the rest when it is done.
    if (this.running || (this.timer && !now)) return;
    if (this.timer) clearTimeout(this.timer);
    const time = Date.now();
    this.times = this.times.filter((t) => time - t < 60_000 && t <= time);
    const since = time - (this.times[this.times.length - 1] ?? 0);
    const rest = Math.max(0, (this.opts.gap ?? GAP) - since);
    const wait = this.urgent ? (this.times.length < BUSY ? 0 : rest) : Math.max(this.opts.delay ?? 800, rest);
    this.timer = setTimeout(() => {
      this.timer = null;
      void this.tick();
    }, wait);
  }

  /** One batch; what is typed meanwhile goes in the next, at its time. */
  private async tick(): Promise<void> {
    if (this.opening) await this.opening.catch(() => undefined);
    if (this.running || this.closed || this.base === null || this.state.status === "stopped" || this.waiting().length === 0) return;
    this.urgent = false;
    this.running = this.guarded(async () => {
      await this.send();
      this.settle();
    }).finally(() => (this.running = null));
    await this.running;
    if (this.waiting().length > 0 && !this.closed && !["stopped", "refused"].includes(this.state.status)) this.schedule();
  }

  /** One thing at a time: a batch, an action or a fetch. */
  private async exclusive(work: () => Promise<void>): Promise<void> {
    while (this.running) await this.running;
    this.running = this.guarded(async () => {
      await work();
      this.settle();
    }).finally(() => (this.running = null));
    await this.running;
    if (this.waiting().length > 0 && this.state.status !== "stopped") this.schedule();
  }

  private run(): Promise<void> {
    return this.guarded(async () => {
      while (!this.closed && this.waiting().length > 0) await this.send();
      this.settle();
    });
  }

  /** A discard that may not be now is not later either: back to `page`. Before
   *  anybody else's changes are read, so what is told is the person's own. */
  private dropDiscard(page: D | null): void {
    if (this.discarding === null || page === null) return;
    const text = typedText(this.opts.ops.opsBetween(this.discarding.page, this.local!));
    this.discarding = null;
    this.local = page;
    this.opts.onPage(page);
    this.opts.onRefused?.({ reason: `${this.refusal} Nothing was discarded.`, text });
  }

  /** Say where things stand once nothing is under way. */
  private settle(): void {
    if (this.closed) return;
    const left = this.unsent();
    if (left.length === 0) {
      this.urgent = false;
      this.held.clear();
      this.discarding = null;
    }
    if (this.refusal !== "") {
      // What is left of one that only partly got in.
      this.dropDiscard(this.base);
      this.set({ status: "watching", reason: this.refusal, code: "watching" });
      return;
    }
    const why = left.map((op) => this.held.get(JSON.stringify(op))).find((reason) => reason !== undefined);
    if (left.length === 0 && this.offers.length > 0) this.set({ status: "refused", reason: CHOOSE, code: "choose" });
    else if (left.length === 0) this.set({ status: "saved", reason: "", code: "" });
    else if (this.base === null || this.waiting().length > 0) this.set({ status: "saving", reason: "", code: "" });
    else this.set({ status: "refused", reason: why ?? "", code: "too_big" });
  }

  private async guarded(work: () => Promise<void>): Promise<void> {
    try {
      await work();
    } catch (e) {
      if (e instanceof Halt) this.halt(e);
      else if (e instanceof Watching) {
        this.refusal = e.message;
        this.settle();
        // Who it is, and what they changed. Failing that, the next look asks.
        await this.guarded(async () => {
          await this.look();
          this.settle();
        });
      }
      else if (e instanceof Reopen) {
        await this.sleep(500);
        await this.guarded(async () => {
          await this.fetch(this.base, this.local);
          this.settle();
        });
      }
      else throw e;
    }
  }

  private async send(): Promise<void> {
    const discard = this.discarding;
    this.sending = { page: this.local!, discard };
    try {
      // All of it went in. One made meanwhile goes next.
      if ((await this.sendAll()) && this.discarding === discard) this.discarding = null;
    } finally {
      this.sending = null;
    }
  }

  /** The page after a refusal: a discard made since the batch left does not
   *  take what is in that batch with it. */
  private undiscarded(through: D): D {
    return this.sending && this.discarding !== this.sending.discard ? this.sending.page : through;
  }

  /** FALSE when it stopped to read the page: the rest goes in the next one. */
  private async sendAll(): Promise<boolean> {
    const sent = this.sendable();
    const ops = this.waiting();
    const all = this.unsent().length === ops.length;
    // The page with what the server took, or will not take, done to it: what
    // is not in it stays on the page as typed and is sent again.
    let through = this.base!;
    this.set({ status: "saving", reason: "", code: "" });
    // What the server stored for me, up to version `at`.
    const own: { paths: string[]; at: number } = { paths: [], at: this.state.version };
    let refetch = false;
    const queue: DraftOp[][] = [];
    for (let i = 0; i < ops.length; i += BATCH) queue.push(ops.slice(i, i + BATCH));
    for (let changes = queue.shift(); changes; changes = queue.shift()) {
      let answer: DraftAnswer;
      this.times.push(Date.now());
      try {
        answer = await this.deliver({ base_version: this.state.version, changes });
      } catch (e) {
        // What got in before the pen was tied is no longer mine to send.
        if (e instanceof Watching) {
          this.refusal = e.message;
          this.dropDiscard(this.undiscarded(through));
          await this.fetch(through, this.local, { own });
        }
        if (!(e instanceof Halt) || e.code !== "too_big") throw e;
        // One of them is too big: the others go in by themselves.
        if (changes.length > 1) queue.unshift(...changes.map((op) => [op]));
        else this.held.set(JSON.stringify(changes[0]), e.reason);
        continue;
      }
      const cause = refusalOf(answer);
      // Not opened again: that would start a new draft unasked.
      if (answer.locked) throw lockedHalt(answer);
      const reason = cause ? draftWords(cause, this.opts.ops.noun) : "";
      if (cause?.code === "watching") {
        this.refusal = reason;
        this.dropDiscard(this.undiscarded(through));
        await this.fetch(through, this.local, { own });
        throw new Watching(reason);
      }
      if (cause) {
        const named = changes.filter((_, i) => ownRefusal(answer.changes[i]) !== null);
        const refused = named.length > 0 ? named : changes;
        await this.fetch(this.opts.ops.applyOps(through, refused), this.local, { known: through, own, refused: { reason, ops: refused, clash: named.length > 0 && named.every((op) => ownRefusal(answer.changes[changes.indexOf(op)])?.code === "conflict") } });
        return false;
      }
      const next = this.opts.ops.applyOps(through, changes);
      // Read late, `version` may be somebody else's edit of the same field.
      const stored = answer.stored ?? answer.version;
      if (stored !== own.at + 1) own.paths = [];
      const paths = this.opts.ops.changedPaths(through, next);
      own.paths.push(...paths);
      if (this.discarding) this.own.clear();
      else this.own.note(paths, this.opts.ops.values(through), this.opts.ops.values(next));
      own.at = stored ?? own.at;
      through = next;
      refetch ||= answer.refetch;
      this.version(answer);
      if (refetch && queue.length > 0) {
        // The page has more than this editor saw. The rest goes out after
        // reading it: on this version the server would find no clash.
        await this.fetch(through, this.local, { own });
        return false;
      }
    }
    if (all && this.held.size === 0) through = sent;
    if (refetch) await this.fetch(through, this.local, { own });
    else {
      this.base = through;
      this.readAt = { draft: this.state.draft, version: this.state.version };
    }
    return true;
  }

  /**
   * Put a batch in the pool and wait for its answer. It is sent again, as the
   * same batch, until there is one: the server knows it by its number. One that
   * nobody waits for any more is asked about instead, and given up when it never
   * arrived: a brand must not go live hours after its Publish.
   */
  private async deliver(fields: Record<string, unknown>, line: DraftChannel = this.opts.channel, hold: Wish = wish()): Promise<DraftAnswer> {
    let batch: Record<string, unknown> | null = null;
    for (let tries = 0; ; tries++) {
      if (this.closed && batch === null) throw new Halt("stopped", "Closed.");
      if (batch !== null && hold.gone?.aborted) {
        const known = await this.answerTo(batch);
        // Pressed again meanwhile: somebody waits for it after all.
        if (known === "none" && !hold.gone?.aborted) continue;
        if (known === "none") {
          hold.way.sent = false;
          throw new Withdrawn();
        }
        if (known === "working") return this.outcome(batch);
        if (known !== null) return known;
        await this.backoff(tries, null, "");
        continue;
      }
      const wasSent = hold.way.sent;
      let res: DraftResponse;
      try {
        const channel = await line.id();
        // The last moment: from here on it may happen.
        if (givenUp(hold)) throw new Withdrawn();
        batch ??= { target: this.target, channel, seq: line.next(), draft: this.state.draft, format: this.opts.ops.format, ...fields };
        hold.way.sent = true;
        res = await this.opts.request("POST", "/push", batch);
      } catch (e) {
        if (e instanceof Withdrawn) throw e;
        if (e instanceof DraftRequestError && e.status >= 400 && e.status < 500 && e.status !== 429) throw Halt.by("stopped", e.refused, this.opts.ops.noun);
        await this.backoff(tries, e instanceof DraftRequestError ? e.retryAfter : null, e instanceof DraftRequestError && e.refused.code !== "" ? draftWords(e.refused, this.opts.ops.noun) : "");
        continue;
      }
      if (res.status === 200 && res.body) {
        const answer = res.body as unknown as DraftAnswer;
        if (answer.who) this.meet(answer.who);
        return answer;
      }
      if (res.status === 202) return this.outcome(batch);
      const refused = refusedBy(res);
      // Refused at the door: this try did not bring it in.
      if (res.status < 500) hold.way.sent = wasSent;
      const [code, reason] = [refused.code, draftWords(refused, this.opts.ops.noun)];
      if (code === "channel") {
        // Another tab has this channel: the batch was not stored, so it goes
        // out under a new one.
        line.drop(batch.channel as string);
        batch = null;
        await this.backoff(tries, null, "");
      } else if (code === "reopen") throw new Reopen(reason);
      else if (code === "watching") throw new Watching(reason);
      else if (code === "waiting") {
        // Its last batch, say from before a reload. Asking for the answer is
        // what gets it processed where nothing runs after a response.
        await this.opts.request("GET", `/status?channel=${encodeURIComponent(batch.channel as string)}&after=${(batch.seq as number) - 1}`).catch(() => null);
        await this.backoff(tries, null, "");
      } else if (res.status === 429 || res.status >= 500) await this.backoff(tries, res.retryAfter, res.status === 503 || code === "" ? "" : reason);
      else if (res.status === 400) throw new Halt("refused", reason, code);
      else throw new Halt("stopped", reason, code);
    }
  }

  /** What the server knows of a batch: "none" when it never arrived, null when
   *  it does not say. */
  private async answerTo(batch: Record<string, unknown>): Promise<DraftAnswer | "none" | "working" | null> {
    const seq = batch.seq as number;
    const res = await this.opts.request("GET", `/status?channel=${encodeURIComponent(batch.channel as string)}&after=${seq - 1}`).catch(() => null);
    if (res?.status !== 200) return null;
    const answer = (res.body?.answers as DraftAnswer[] | undefined)?.find((a) => a.seq === seq);
    return !answer ? "none" : answer.state === "done" ? answer : "working";
  }

  /** The answer of a batch the server is still working on. */
  private async outcome(batch: Record<string, unknown>): Promise<DraftAnswer> {
    const seq = batch.seq as number;
    for (let tries = 0; ; tries++) {
      await this.sleep(Math.min(250 * 2 ** tries, 5000));
      const res = await this.opts.request("GET", `/status?channel=${encodeURIComponent(batch.channel as string)}&after=${seq - 1}`).catch(() => null);
      const answer = (res?.body?.answers as DraftAnswer[] | undefined)?.find((a) => a.seq === seq);
      if (answer?.state === "done") return answer;
      if (res?.status === 200 && !answer) throw new Reopen("The draft is gone.");
      if (res && res.status >= 400 && res.status < 500 && res.status !== 429) throw Halt.by("stopped", refusedBy(res), this.opts.ops.noun);
      if (this.opts.tries !== undefined && tries >= this.opts.tries) throw new Halt("stopped", "The server is busy. Try again.");
      if (tries > 2) this.set({ status: "retrying", reason: "", code: "" });
    }
  }

  private async backoff(tries: number, retryAfter: number | null, reason: string): Promise<void> {
    const wait = retryAfter !== null ? retryAfter * 1000 : Math.min(500 * 2 ** tries, 30000);
    if (this.opts.tries !== undefined && (tries >= this.opts.tries || wait > 10_000)) {
      throw new Halt("stopped", reason || "The server can’t be reached right now. Try again.");
    }
    if (tries > 0 || reason) this.set({ status: "retrying", reason, code: "" });
    // A limit by the hour lets go one by one: what was typed need not wait for
    // the whole hour the server names.
    await this.sleep(Math.min(wait, 60_000));
  }

  /** Whether the draft moved on, and if so read it. A draft that was locked
   *  stops here: opening the page would start a new one, and when to go there
   *  is the person's choice. No answer is no news: the next look asks again. */
  private async look(): Promise<void> {
    const dropped = new Promise<null>((resolve) => (this.dropLook = () => resolve(null)));
    const res = await Promise.race([this.opts.request("POST", "/look", { target: this.target, draft: this.state.draft }).catch(() => null), dropped]);
    this.dropLook = null;
    if (res && [403, 404, 409].includes(res.status)) {
      throw Halt.by("stopped", refusedBy(res), this.opts.ops.noun);
    }
    if (res?.status !== 200 || !res.body) return;
    if (res.body.locked) throw Halt.by("stopped", res.body.locked as Refused, this.opts.ops.noun);
    if (res.body.who) this.meet(res.body.who as DraftWhoAnswer);
    if (res.body.version !== this.state.version || res.body.outdated) await this.fetch(this.base, this.local);
    else this.set({ page: String(res.body.page ?? "") });
  }

  /** Read the draft, and put what was typed since `sent` back on it. Where
   *  somebody else changed the same, theirs stays and mine is reported. */
  private async fetch(
    sent: D | null,
    mine: D | null,
    { known, own, refused, first }: { first?: boolean; known?: D; own?: { paths: string[]; at: number }; refused?: { reason: string; ops: DraftOp[]; clash?: boolean } } = {},
  ): Promise<void> {
    let res: DraftResponse | null = null;
    for (let tries = 0; res === null || res.status === 429 || res.status >= 500; tries++) {
      if (tries > 0) await this.backoff(tries - 1, res?.retryAfter ?? null, "");
      if (this.closed) return;
      res = await this.opts.request("POST", "/open", { target: this.target, ...(this.readAt.version > 0 ? { since: this.readAt } : {}) }).catch(() => null);
    }
    if (res.status !== 200 || !res.body) {
      const refused = refusedBy(res);
      if (refused.code !== "unreadable") throw Halt.by("stopped", refused, this.opts.ops.noun);
      // Who may start a new one is told which draft it is that cannot be opened.
      const draft = refused.facts?.draft as number | undefined;
      if (draft === undefined) throw new Halt("stopped", draftWords(refused, this.opts.ops.noun));
      this.set({ draft });
      throw new Halt("stopped", `${draftWords(refused, this.opts.ops.noun)} You can also start a new draft; this one is kept, locked.`, "unreadable");
    }
    await this.opts.quiet?.();
    // Atelier was updated under this tab: its own code is the old one, too.
    if (res.body.format !== this.opts.ops.format) throw new Halt("stopped", UPDATED, "format");
    this.set({ page: String(res.body.page ?? "") });
    if (res.body.who) this.meet(res.body.who as DraftWhoAnswer);
    const theirs = res.body.document as D;
    this.set({ draft: res.body.draft as number, version: res.body.version as number });
    // In another draft nobody replaced anything: it began without it.
    if (this.readAt.draft !== this.state.draft) this.own.clear();
    this.readAt = { draft: this.state.draft, version: this.state.version };
    const by = writers(res.body.by as DraftWriter[] | undefined);
    const typed = this.local ?? mine;
    if (sent === null || typed === null) {
      this.base = this.local = theirs;
      this.opts.onPage(theirs);
      return;
    }
    // None of a batch that only clashed got in: what fits goes out again, and
    // for the rest the person chooses.
    const clash = refused?.clash && known && !this.discarding ? refused.reason : null;
    if (clash !== null) [sent, refused] = [known!, undefined];
    // Past the version of my last batch a difference may be anybody's.
    const mineAt = { known, own: own && own.at === res.body.version ? own.paths : [], ...(this.base ? { before: this.base } : {}), mineStays: !this.discarding, open: this.offers };
    const { schema, lost, clashes, clashed, offered, gone, kept } = this.opts.ops.rebase(sent, typed, theirs, mineAt);
    const mineOf = (paths: string[]): string[] => [...new Set(paths.flatMap((p) => clashed.get(p) ?? []))];
    if (this.discarding) this.discarding.page = this.opts.ops.rebase(sent, this.discarding.page, theirs, mineAt).schema;
    // Spacing the server trimmed is no difference to send again.
    this.base = this.opts.ops.rebase(sent, sent, theirs).schema;
    this.local = schema;
    this.offer(by.name ? offered.map((o) => ({ ...o, by: by.name })) : offered);
    this.opts.onPage(schema);
    if (this.discarding) this.own.clear();
    const taken = this.own.lost(this.opts.ops.values(schema)).filter((t) => !lost.includes(t));
    // What their own assistant replaced, they asked for.
    if (taken.length > 0 && !by.assistant) this.opts.onRefused?.({ reason: `${by.tab ? "You replaced this text in another tab" : `${by.name || "Somebody else"} replaced text you wrote`}, so it is no longer in the draft.`, lead: "Your text:", text: taken });
    let others = clashes;
    if (refused) {
      // In one notice, as typed by now: they may have gone on in that field.
      const paths = this.opts.ops.changedPaths(known ?? sent, sent);
      others = clashes.filter((p) => !paths.includes(p));
      const text = [...mineOf(paths), ...this.opts.ops.textOf(sent, paths.filter((p) => !clashes.includes(p)))];
      this.opts.onRefused?.({ reason: refused.reason, text: paths.length > 0 ? [...new Set(text)] : typedText(refused.ops) });
    }
    if (others.length > 0) this.opts.onRefused?.({ reason: clash ?? (first ? "The draft already had another text here." : `Someone else changed the same part of the ${this.opts.ops.noun}.`), text: mineOf(others) });
    if (kept) this.opts.onRefused?.({ reason: `Someone else changed a part of the ${this.opts.ops.noun} you removed, so it is still there.`, text: [] });
    if (gone) {
      this.opts.onRefused?.({ reason: `Someone removed the part of the ${this.opts.ops.noun} you were ${lost.length > 0 ? "typing in" : "changing"}.`, text: lost });
    }
  }

  private halt(e: Halt): void {
    // Left while it was opening: whoever closed it has told the words.
    if (this.closed) return;
    const old = isOldTab(e.code);
    const first = old && !isOldTab(this.state.code);
    this.set({ status: e.status, reason: old ? UPDATED : e.reason, code: e.code });
    if (!first) return;
    // This tab cannot send it any more, and loading the page again drops it.
    const undone = this.discarding !== null;
    const text = this.discarding ? typedText(this.opts.ops.opsBetween(this.discarding.page, this.local!)) : this.unsentText();
    const copy = text.length > 0 ? "Copy your last changes before you load the page again." : "";
    if (undone || copy) this.opts.onRefused?.({ reason: [undone ? "Nothing was discarded." : "", copy].filter(Boolean).join(" "), text });
  }

  private version(answer: DraftAnswer): void {
    if (answer.version !== null) this.set({ version: answer.version });
  }

  private set(change: Partial<DraftState>): void {
    const next = { ...this.state, ...change };
    if ((Object.keys(next) as (keyof DraftState)[]).every((key) => next[key] === this.state[key])) return;
    this.state = next;
    this.opts.onState?.(next);
  }
}

/** Who changed the draft meanwhile: the others by name; the person themselves,
 *  or their assistant, only when nobody else did. */
function writers(by: DraftWriter[] = []): { name: string; tab: boolean; assistant: boolean } {
  const others = by.filter((w) => !w.you).map((w) => w.name);
  const assistant = others.length === 0 && by.some((w) => w.agent);
  return { name: others.join(" or "), assistant, tab: others.length === 0 && !assistant && by.length > 0 };
}

/** Why this change was refused; null when it was not, or only went down with
 *  another one. */
function ownRefusal(change: DraftChange | undefined): Refused | null {
  return change?.result === "rejected" && change.code !== "with_others" ? change : null;
}

/** Why the batch was rejected: the change that caused it, not the others that
 *  went down with it. Null when it was not. */
function refusalOf(answer: DraftAnswer): Refused | null {
  const cause = answer.changes.find((c) => ownRefusal(c) !== null) ?? answer.changes.find((c) => c.result === "rejected");
  return cause?.result === "rejected" ? cause : null;
}

/** The same refusal, its sentence in the person's words. */
const worded = ({ code, reason, facts }: Refused, noun: string): Refused => ({ code, reason: draftWords({ code, reason, facts }, noun), ...(facts ? { facts } : {}) });

function lockedHalt(answer: DraftAnswer): Halt {
  const cause = refusalOf(answer);
  return new Halt("stopped", cause ? draftWords(cause) : "This draft is locked.", "locked");
}
