import { useCallback, useEffect, useLayoutEffect, useRef, useState, useSyncExternalStore, type CSSProperties, type RefObject } from "react";
import { Button } from "./kit/button";
import { ChevronDownIcon, EyeIcon, SparkleIcon } from "./kit/icons";
import { Popover } from "./kit/popover";
import { SegmentedControl } from "./kit/segmented";
import type { DraftActor, PenChoice } from "./draft-sync";
import { brandAssistantRefusal, brandRoom } from "./brand-shared";
import { useDraftRoom, type DraftRoom } from "./draft-room";
import { assistantRefusal, subscribeSharedDraft, type WhoIsHere } from "./page-state";

/**
 * Who is writing on the open page (DECISIONS 0658), above its preview.
 *
 * A pen means: is writing right now, as the server saw it. A pen tied to
 * somebody with a string means: nobody else can write. It comes loose five
 * minutes after their last change.
 *
 * The bar shows icons (0660), one place per account with its assistant right
 * beside it; words only while a pen is tied or this person only watches.
 */

/** Offered to the holder this long before their pen comes loose. */
const WARN_SECONDS = 60;

export function useWhoIsHere(): WhoIsHere | null {
  const room = useDraftRoom();
  return useSyncExternalStore(room.subscribeSharedDraft, room.getWhoIsHere);
}

type Tied = NonNullable<WhoIsHere["tied"]>;

/** Somebody by name, in the middle of a sentence. */
const named = (a: { name: string; agent: boolean; you: boolean }): string =>
  a.you ? (a.agent ? "your assistant" : "you") : a.agent ? `${a.name}’s assistant` : a.name;
/** At the start of a sentence; a name stays the way its owner writes it. */
const capital = (text: string): string => text.replace(/^you(?=$|,| and |r assistant)/, "You");
const list = (names: string[]): string => (names.length < 2 ? (names[0] ?? "") : `${names.slice(0, -1).join(", ")} and ${names[names.length - 1]}`);
const minutes = (seconds: number): number => Math.max(1, Math.ceil(seconds / 60));

const freeIn = (tied: Tied, left: number): string => (tied.writing ? "" : `, free in ${minutes(left)} min`);

/** The one line that says it all, with or without anybody's pen tied. */
export function whoHeadline(who: Pick<WhoIsHere, "tied" | "actors">, left: number): string {
  if (who.tied) return `Only ${named(who.tied)} can write${freeIn(who.tied, left)}`;
  const writers = who.actors.filter((a) => a.writing);
  if (writers.length === 0) return "Nobody is writing";
  if (writers.length > 2) return `${writers.length} are writing`;
  return `${capital(list(writers.map(named)))} ${writers.length > 1 || (writers[0].you && !writers[0].agent) ? "are" : "is"} writing`;
}

function explained(tied: Tied | null): string {
  if (!tied) return "A pen shows who is writing right now. Several can write at the same time.";
  if (tied.you && !tied.agent) return "The pen is tied to you. Everybody else can only watch until 5 minutes after your last change.";
  if (tied.you) return "The pen is tied to your assistant until 5 minutes after its last change. You can end this at any time.";
  return `The pen is tied to ${named(tied)}. Everybody else can only watch until 5 minutes after their last change.`;
}

/** What somebody is doing, in the panel. */
export function stateOf(actor: DraftActor, tied: boolean): string {
  if (actor.holds) return actor.writing ? "Writing" : "Can write, paused";
  if (actor.writing) return "Writing";
  if (actor.watch) return "Only watches";
  return tied ? "Can’t write now" : "Not writing";
}

function whereOf(actor: DraftActor, room: DraftRoom): string {
  const section = actor.section === null ? "" : room.sectionName(actor.section);
  if (actor.writing) return section ? `In ${section}, now` : "";
  if (section) return `Last wrote in ${section}`;
  if (actor.agent) return "";
  return actor.here ? `Has the ${room.noun} open` : `Not on the ${room.noun} now`;
}

/** Counts down on its own clock while a pen is tied; the server only says how
 *  long is left when it is asked. */
function useSecondsLeft(who: WhoIsHere | null): number {
  const until = who?.tied ? who.at + who.tied.left * 1000 : 0;
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    setNow(Date.now());
    if (until === 0) return;
    const timer = setInterval(() => setNow(Date.now()), 5000);
    return () => clearInterval(timer);
  }, [until]);
  return until === 0 ? 0 : Math.max(0, Math.round((until - Math.max(now, who!.at)) / 1000));
}

/** The pen everybody knows from a counter in an office: tied to its owner. */
const Pen = () => (
  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.4" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
    <path d="M4 20l1-5L16 4l4 4L9 19z" />
    <path d="M13.5 6.5l4 4" />
  </svg>
);

/** The same pen on its string, small enough for a button. */
const TiedPen = () => (
  <svg className="ain-who__tiedpen" viewBox="0 0 32 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
    <circle cx="3.5" cy="7" r="2.2" fill="currentColor" />
    <path d="M3.5 7C3.5 26 17 25 17 16" />
    <g transform="translate(13 0) scale(.78)" strokeWidth="2.6">
      <path d="M4 20l1-5L16 4l4 4L9 19z" />
      <path d="M13.5 6.5l4 4" />
    </g>
  </svg>
);

const accountOf = (actor: DraftActor): string => actor.key.split("-")[0];

/** An account's own colour: the same for everybody who sees it, dark enough
 *  for white letters in both modes. The assistant has its person's. */
const colours = (actor: DraftActor): CSSProperties => ({ "--ain-who-hue": (Number(accountOf(actor)) * 137) % 360 }) as CSSProperties;

type Order = { accounts: string[]; writing: string[] };
const NOBODY: Order = { accounts: [], writing: [] };

/**
 * The accounts in the order of the icons: whoever starts to write comes to the
 * front and stays there, nobody else moves. Newcomers go last, on the first
 * look those who wrote lately before the others.
 */
export function arrange(before: Order, actors: DraftActor[]): Order {
  const accounts = [...new Set(actors.map(accountOf))];
  const having = (test: (a: DraftActor) => boolean): string[] => accounts.filter((id) => actors.some((a) => accountOf(a) === id && test(a)));
  const writing = having((a) => a.writing);
  const lately = having((a) => a.lately);
  return {
    writing,
    accounts: [
      ...new Set([
        ...writing.filter((id) => !before.writing.includes(id)),
        ...before.accounts.filter((id) => accounts.includes(id)),
        ...lately,
        ...accounts,
      ]),
    ],
  };
}

/** Everybody by account, the holder of a tied pen first. Nothing changes places
 *  while `still`: under an open panel somebody may be about to press a button. */
function useAccounts(who: WhoIsHere | null, still: boolean): DraftActor[][] {
  const [seen, setSeen] = useState<{ who: WhoIsHere | null; order: Order; holder: string[] }>({ who: null, order: NOBODY, holder: [] });
  let { order, holder } = seen;
  if (seen.who !== who && (!who || !still)) {
    // Between two pages there is nobody: the next one starts afresh.
    order = who ? arrange(order, who.actors) : NOBODY;
    holder = who ? who.actors.filter((a) => a.holds).map(accountOf) : [];
    setSeen({ who, order, holder });
  }
  if (!who) return [];
  return [...new Set([...holder, ...order.accounts, ...who.actors.map(accountOf)])]
    .map((id) => who.actors.filter((a) => accountOf(a) === id).sort((a, b) => Number(a.agent) - Number(b.agent)))
    .filter((account) => account.length > 0);
}

/** Whoever changes places slides there, so the eye can follow. */
function useSlide(): RefObject<HTMLSpanElement | null> {
  const row = useRef<HTMLSpanElement>(null);
  const places = useRef(new Map<string, number>());
  useLayoutEffect(() => {
    const now = new Map<string, number>();
    for (const el of row.current?.querySelectorAll<HTMLElement>("[data-account]") ?? []) {
      if (!el.offsetParent) continue; // Not shown on a narrow preview.
      const id = el.dataset.account!;
      now.set(id, el.offsetLeft);
      const by = (places.current.get(id) ?? el.offsetLeft) - el.offsetLeft;
      if (by !== 0 && !window.matchMedia?.("(prefers-reduced-motion: reduce)").matches) {
        el.animate?.([{ transform: `translateX(${by}px)` }, { transform: "none" }], { duration: 240, easing: "ease-out" });
      }
    }
    places.current = now;
  });
  return row;
}

/** The server says "not now" while it makes a photo's small version, so one
 *  that does not load is asked for again, this often. */
const PHOTO_RETRIES = 3;
const PHOTO_RETRY_MS = 3000;

function Photo({ src, initial }: { src: string; initial: string }) {
  const [failed, setFailed] = useState(0);
  const [waiting, setWaiting] = useState(false);
  useEffect(() => {
    if (!waiting || failed > PHOTO_RETRIES) return;
    const timer = setTimeout(() => setWaiting(false), PHOTO_RETRY_MS);
    return () => clearTimeout(timer);
  }, [waiting, failed]);
  if (waiting) return initial;
  return (
    <img
      className="ain-who__photo"
      src={src}
      alt=""
      onError={() => {
        setFailed((n) => n + 1);
        setWaiting(true);
      }}
    />
  );
}

/** Their photo in a frame of their colour, else the first letter of their name. */
function Face({ actor }: { actor: DraftActor }) {
  const initial = (Array.from(actor.name.trim())[0] ?? "?").toUpperCase();
  return actor.picture ? <Photo key={actor.picture} src={actor.picture} initial={initial} /> : initial;
}

export function WhoAvatar({ actor, tied, title }: { actor: DraftActor; tied: boolean; title?: string }) {
  const watches = !actor.writing && !actor.holds && (actor.watch || tied);
  return (
    <span className="ain-who__avatar" data-watches={watches || undefined} data-tied={actor.holds || undefined} style={colours(actor)} title={title} aria-hidden="true">
      {actor.agent ? <SparkleIcon /> : <Face actor={actor} />}
      {actor.holds && (
        // From a knot on the avatar, sagging, up to the pen beside it.
        <svg className="ain-who__string" viewBox="0 0 18 30" fill="none" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round">
          <path d="M2 10C2 32 17 32 17 17" />
          <circle cx="2" cy="10" r="2.4" fill="currentColor" />
        </svg>
      )}
      {(actor.writing || actor.holds) && (
        <span className="ain-who__badge ain-who__badge--pen" data-writing={actor.writing || undefined}>
          <Pen />
        </span>
      )}
      {watches && (
        <span className="ain-who__badge">
          <EyeIcon />
        </span>
      )}
    </span>
  );
}

/** At most this many accounts in the bar, and on a narrow preview; the panel
 *  has them all. */
const SHOWN = 4;
const SHOWN_NARROW = 2;

/** Whether the preview is as narrow as in who-is-writing.css. */
function useNarrow(row: RefObject<HTMLElement | null>, there: boolean): boolean {
  const [narrow, setNarrow] = useState(false);
  const measure = useCallback((): void => {
    const preview = row.current?.closest<HTMLElement>(".ain-preview");
    if (preview) setNarrow(preview.clientWidth <= (preview.querySelector(".ain-panelbar--lensed") ? 760 : 480));
  }, [row]);
  // With every render too: the Checks lenses come and go without a resize.
  useLayoutEffect(measure);
  useEffect(() => {
    const preview = row.current?.closest(".ain-preview");
    if (!preview || typeof ResizeObserver === "undefined") return;
    const observer = new ResizeObserver(measure);
    observer.observe(preview);
    return () => observer.disconnect();
  }, [row, there, measure]);
  return narrow;
}

/** In the bar an assistant shows only while it matters; the panel always has it. */
const inBar = (actor: DraftActor): boolean => !actor.agent || actor.writing || actor.holds || actor.lately;

/**
 * The icons, for the end of a preview's bar. Nothing on a page without a shared
 * draft. A screen reader always gets the words.
 */
export function WhoIsWriting() {
  const { noun } = useDraftRoom();
  const who = useWhoIsHere();
  const left = useSecondsLeft(who);
  const [open, setOpen] = useState(false);
  const accounts = useAccounts(who, open);
  const row = useSlide();
  const places = useNarrow(row, who !== null) ? SHOWN_NARROW : SHOWN;
  if (!who && open) setOpen(false);
  if (!who) return null;
  const headline = whoHeadline(who, left);
  const title = `Who is on this ${noun}`;
  const tied = who.tied !== null;
  const watching = !tied && who.actors.some((a) => a.you && !a.agent && a.watch);
  // This person and whoever holds the pen always have a place.
  const always = accounts.filter((account) => account.some((a) => a.you || a.holds));
  const placed = new Set([...always, ...accounts].filter((account, i, all) => all.indexOf(account) === i).slice(0, places));
  const shown = accounts.filter((account) => placed.has(account));
  const hidden = accounts.filter((account) => !shown.includes(account));
  const hiddenWriters = hidden.filter((account) => account.some((a) => a.writing)).length;
  return (
    <Popover
      open={open}
      onOpenChange={setOpen}
      align="end"
      label={title}
      className="ain-who__panel"
      trigger={
        <button type="button" className="ain-who" data-said={tied || undefined} title={title}>
          {who.tied ? (
            <span className="ain-who__headline">
              Only {named(who.tied)} can write
              <span className="ain-who__left">{freeIn(who.tied, left)}</span>
            </span>
          ) : (
            <>
              {watching && <span className="ain-who__headline">You only watch</span>}
              <span className="ain-sr-only">{headline}</span>
            </>
          )}
          <span className="ain-who__avatars" ref={row}>
            {shown.map((account) => (
              <span key={accountOf(account[0])} className="ain-who__account" data-account={accountOf(account[0])} data-holds={account.some((a) => a.holds) || undefined}>
                {account.filter(inBar).map((actor) => (
                  <WhoAvatar key={actor.key} actor={actor} tied={tied} title={`${capital(named(actor))}: ${stateOf(actor, tied).toLowerCase()}`} />
                ))}
              </span>
            ))}
            {hidden.length > 0 && (
              <span className="ain-who__more" aria-hidden="true" title={`${hidden.length} more${hiddenWriters ? `, ${hiddenWriters} writing` : ""}`}>
                <span className="ain-who__count">+{hidden.length}</span>
                {hiddenWriters > 0 && (
                  <>
                    <span className="ain-who__badge ain-who__badge--pen" data-writing="true">
                      <Pen />
                    </span>
                    {hiddenWriters}
                  </>
                )}
              </span>
            )}
          </span>
          <ChevronDownIcon />
        </button>
      }
    >
      <WhoPanel who={who} actors={accounts.flat()} headline={headline} />
    </Popover>
  );
}

/** Runs one choice at a time and keeps what went wrong. */
function usePen(): { busy: boolean; error: string | null; choose: (choice: PenChoice, whose?: "me" | "assistant") => void } {
  const { choosePen } = useDraftRoom();
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  return {
    busy,
    error,
    choose: (choice, whose) => {
      setBusy(true);
      setError(null);
      choosePen(choice, whose)
        .catch((e: unknown) => setError(e instanceof Error ? e.message : String(e)))
        .finally(() => setBusy(false));
    },
  };
}

function WhoPanel({ who, actors, headline }: { who: WhoIsHere; actors: DraftActor[]; headline: string }) {
  const { busy, error, choose } = usePen();
  const room = useDraftRoom();
  const { tied } = who;
  const mine = tied?.you ?? false;
  const others = actors.filter((a) => !a.you && !a.agent && !a.watch).map(named);
  const held = (rest: string): string =>
    `${others.length > 3 ? "Everybody else" : capital(list([...others, rest]))} can then only watch. What was typed until then is kept. You can end it at any time.`;
  return (
    <>
      <div className="ain-who__head">
        <strong>{headline}</strong>
        <span>{explained(tied)}</span>
      </div>
      <ul className="ain-who__list">
        {actors.map((actor) => {
          const whose = actor.agent ? "assistant" : "me";
          const where = whereOf(actor, room);
          return (
            <li key={actor.key} className="ain-who__row" data-agent={actor.agent || undefined}>
              <WhoAvatar actor={actor} tied={tied !== null} />
              <div className="ain-who__about">
                <div className="ain-who__line">
                  <span className="ain-who__name">{actor.you && !actor.agent ? `${actor.name} (you)` : capital(named(actor))}</span>
                  <span className="ain-who__state" data-on={actor.writing || actor.holds || undefined}>{stateOf(actor, tied !== null)}</span>
                </div>
                {where && <span className="ain-who__where">{where}</span>}
                {actor.you && !tied && (
                  <SegmentedControl
                    className="ain-who__choice"
                    label={actor.agent ? "What your assistant may do" : "What you do here"}
                    value={actor.watch ? "watch" : "write"}
                    options={[
                      { value: "write", label: "Can write", disabled: busy },
                      { value: "watch", label: <><EyeIcon /> Only watch</>, disabled: busy },
                    ]}
                    onChange={(choice) => choose(choice, whose)}
                  />
                )}
                {actor.you && !actor.holds && (!tied || mine) && (
                  <>
                    <Button disabled={busy} onClick={() => choose("tie", whose)}>
                      <TiedPen />
                      {actor.agent ? "Only my assistant can write for 5 minutes" : "Only I can write for 5 minutes"}
                    </Button>
                    <span className="ain-who__where">{held(actor.agent ? "you" : "your assistant")}</span>
                  </>
                )}
                {actor.you && actor.holds && (
                  <Button disabled={busy} onClick={() => choose("untie")}>
                    Let others write again
                  </Button>
                )}
                {actor.you && !actor.agent && tied && !mine && <AskButton who={who} busy={busy} choose={choose} />}
                {!actor.you && actor.asks && <span className="ain-who__where">Asks to write</span>}
              </div>
            </li>
          );
        })}
      </ul>
      {error && <p className="ain-who__error" role="alert">{error}</p>}
    </>
  );
}

/** Ask the holder, and take it back. */
function AskButton({ who, busy, choose }: { who: WhoIsHere; busy: boolean; choose: (choice: PenChoice) => void }) {
  if (!who.tied || who.tied.you) return null;
  const asked = who.actors.some((a) => a.you && !a.agent && a.asks);
  // An assistant's pen is its person's to give back.
  const holder = who.tied.name;
  return asked ? (
    <span className="ain-who__asked">
      Asked {holder}, waiting for an answer
      <Button disabled={busy} onClick={() => choose("unask")}>
        Cancel
      </Button>
    </span>
  ) : (
    <Button disabled={busy} onClick={() => choose("ask")}>
      Ask {holder} to let me write
    </Button>
  );
}

const HINT_KEY = "aincient-who-hint-seen";

/** Shown once, the first time somebody else's pen is seen: a pen alone could
 *  also mean "may write" (0660). */
function SeveralCanWrite({ who }: { who: WhoIsHere }) {
  const [hint, setHint] = useState<"due" | "on" | "off">(() => {
    try {
      return localStorage.getItem(HINT_KEY) === "1" ? "off" : "due";
    } catch {
      return "off";
    }
  });
  const writer = who.refusal === "" && !who.tied ? who.actors.find((a) => a.writing && !a.you) : undefined;
  const next = hint === "due" && writer ? "on" : hint === "on" && !writer ? "off" : hint;
  if (next !== hint) setHint(next);
  useEffect(() => {
    if (hint !== "on") return;
    try {
      localStorage.setItem(HINT_KEY, "1");
    } catch {
      /* Storage is off: it was shown, and is gone with this tab. */
    }
  }, [hint]);
  if (hint !== "on" || !writer) return null;
  return (
    <div className="ain-who__news" role="status">
      <span>{named(writer)} is writing. You can write at the same time.</span>
      <span className="ain-who__newsbtns">
        <Button onClick={() => setHint("off")}>OK</Button>
      </span>
    </div>
  );
}

/**
 * Under the preview's bar: what the holder of a tied pen has to decide. Also
 * tells a screen reader when a pen is tied or comes loose.
 */
export function WhoNews() {
  const who = useWhoIsHere();
  const left = useSecondsLeft(who);
  const { busy, error, choose } = usePen();
  const tied = who?.tied ?? null;
  const said = tied ? `Only ${named(tied)} can write now.` : "";
  const [news, setNews] = useState({ said, text: "" });
  if (news.said !== said) setNews({ said, text: said || (!who ? "" : who.refusal ? "The pen is loose again." : "Everybody can write again.") });
  const asking = tied?.you ? (who?.actors ?? []).filter((a) => a.asks && !a.you).map((a) => a.name) : [];
  const ending = tied !== null && tied.you && !tied.writing && left <= WARN_SECONDS;
  return (
    <>
      <span className="ain-sr-only" role="status">{news.text}</span>
      {who && <SeveralCanWrite who={who} />}
      {asking.length > 0 && (
        <div className="ain-who__news" role="status">
          <span>
            <strong>{list(asking)}</strong> {asking.length > 1 ? "ask" : "asks"} to write.
          </span>
          <span className="ain-who__newsbtns">
            <Button variant="primary" disabled={busy} onClick={() => choose("untie")}>
              Let everybody write
            </Button>
            <Button disabled={busy} onClick={() => choose("decline")}>
              Not now
            </Button>
          </span>
        </div>
      )}
      {ending && (
        <div className="ain-who__news" role="status">
          <span>Everybody can write again in less than a minute.</span>
          <span className="ain-who__newsbtns">
            <Button disabled={busy} onClick={() => choose("tie", tied.agent ? "assistant" : "me")}>
              5 more minutes
            </Button>
          </span>
        </div>
      )}
      {error && <div className="ain-who__news" role="alert">{error}</div>}
    </>
  );
}

/** Above the editor of somebody who may not write now: why, and the way back. */
export function WatchingNotice({ unsent }: { unsent: boolean }) {
  const who = useWhoIsHere();
  const { busy, error, choose } = usePen();
  if (!who || who.refusal === "") return null;
  return (
    <div className="ain-studio__conflict" role="status">
      <span className="ain-studio__conflictmsg">
        {who.refusal}
        {unsent && " What you typed last is kept, and goes into the draft when you can write again."}
        {error && ` ${error}`}
      </span>
      <div className="ain-studio__confirmbtns">
        {!who.tied ? (
          <Button disabled={busy} onClick={() => choose("write")}>
            Start writing
          </Button>
        ) : who.tied.you ? (
          <Button disabled={busy} onClick={() => choose("untie")}>
            Let everybody write again
          </Button>
        ) : (
          <AskButton who={who} busy={busy} choose={choose} />
        )}
      </div>
    </div>
  );
}

/** Above the chat's composer while the assistant can change nothing here. */
export function AssistantWatches() {
  const page = useSyncExternalStore(subscribeSharedDraft, assistantRefusal);
  const brand = useSyncExternalStore(brandRoom.subscribeSharedDraft, brandAssistantRefusal);
  const refusal = brand || page;
  return refusal === "" ? null : (
    <p className="ain-who__chat" role="status">{refusal} You can ask questions, but nothing on the {brand ? "brand" : "page"} changes.</p>
  );
}
