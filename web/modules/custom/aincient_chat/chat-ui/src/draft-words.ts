import type { DraftResponse } from "./draft-channel";

/**
 * What a person is told when the drafts endpoints say no (docs/shared-drafts.md,
 * "Refusals"). The server sends a code with its facts, and one English sentence
 * for agents and logs. The words here come from the code and the facts; nothing
 * reads the sentence to find out what happened. It is shown as it is for the
 * codes left to the server, a kind's own among them, and when facts are missing.
 */
export type Refused = { code: string; reason: string; facts?: Record<string, any> };

/** Why a tab from before an update stops. */
export const UPDATED = "Atelier was updated while this page was open. Load the page again to go on editing.";

/** This tab's code is older than the server's: only loading it again helps. */
export const isOldTab = (code: string): boolean => code === "protocol" || code === "format";

/** Whether taking the page's newer values into the draft is the way on. */
export const updateHelps = (code: string): boolean => code === "update_first";

type Facts = Record<string, any>;

export const moment = (at: number): string => new Date(at * 1000).toLocaleString("en-GB", { day: "numeric", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit" });

/** The engine's codes. `null`: the server's sentence is the best there is. */
const WORDS: Record<string, ((f: Facts) => string | undefined) | null> = {
  protocol: () => UPDATED,
  format: () => UPDATED,
  malformed: null,
  too_big: ({ kb }) => (kb ? `It is too big: one change can have at most ${kb} KB.` : undefined),
  rate: ({ seconds }) => (seconds ? `That was a lot at once. It goes on in ${seconds > 60 ? "a while" : "a minute"}.` : undefined),
  channel: null,
  waiting: null,
  busy: null,
  signed_out: () => "You are signed out. Sign in again to go on.",
  not_allowed: () => "You may not edit this page.",
  not_granted: null,
  watching: ({ holder, agent }) => {
    if (holder === undefined) return undefined;
    if (holder === null) return agent ? "Your assistant only watches this page right now." : "You only watch this page right now.";
    if (holder.you) return holder.agent ? "Only your assistant can write right now." : "Only you can write right now.";
    return `Only ${holder.name}${holder.agent ? "’s assistant" : ""} can write right now.`;
  },
  missing: () => "This page does not exist any more.",
  paused: null,
  unwritten: () => "This page has no version in this language yet.",
  locked: ({ by, at, why }) => {
    if (!at) return undefined;
    return `${by ? `Locked by ${by}` : "Ended"}, ${moment(at)}${why ? `: ${why}` : "."}`;
  },
  reopen: () => "This draft is not there any more. Open the page again.",
  unreadable: null,
  conflict: ({ by, version }) => (by ? `${by} changed this in version ${version}.` : "Someone else changed this in the meantime."),
  misfit: () => "This does not fit with what others changed in the meantime.",
  with_others: () => "Another change sent together with this one was refused.",
  rule: null,
  update_first: ({ path, field }) =>
    `The page was saved outside this draft, and ${path ? `both changed ${field ? `the field “${field}”` : fieldAt(path)}` : "the draft does not fit with it any more"}. Update from page first (the page’s values win), then save again.`,
  no_base: () => "The version of the page this draft started from is not kept any more, so the draft cannot be saved. Copy what you need, then start a new draft.",
  not_as_shown: () => "It was changed since you looked at the list. Look at it again.",
  saved_meanwhile: () => "The page was saved by someone else in between. Save again.",
  internal: () => "Something went wrong on the server, and nothing was changed. The site log says more.",
};

/** The codes of a page nobody edits right now (0654). */
const CLOSED: Record<string, (f: Facts) => string | undefined> = {
  needs_review: ({ by, you, at }) =>
    by || you ? `${you ? "You" : by} sent this page to review${at ? ` (${moment(at)})` : ""}. It can be edited again once it is approved or taken back to draft.` : undefined,
  archived: ({ by, you, at }) => (by || you ? `${you ? "You" : by} archived this page${at ? ` (${moment(at)})` : ""}. It can be edited again once it is restored.` : undefined),
};

/** Whether what stopped the draft passes without this person: the page is in
 *  review or archived, or the site is paused. */
export const passes = (code: string): boolean => code in CLOSED || code === "paused";

/** The field a path names, in words: `sections/@ab12/props/cta_label`. */
function fieldAt(path: string): string {
  const name = path.split("/").filter((s) => !/^[@#]/.test(s)).pop() ?? "";
  return name === "" || name === "sections" ? "the sections" : `the field “${name.replace(/_/g, " ")}”`;
}

/** What to tell the person. `noun`: what the document is called; only the words
 *  from here say "page" for it, the server's own sentence stays. */
export function draftWords({ code, reason, facts = {} }: Refused, noun = "page"): string {
  const words = (WORDS[code] ?? CLOSED[code])?.(facts);
  return words === undefined ? reason : noun === "page" || isOldTab(code) ? words : words.replace(/\bpage\b/g, noun);
}

/** What a request was refused for. One stopped before the drafts code saw it
 *  (Drupal's own page) has no code, only its status. */
export function refusedBy(res: DraftResponse): Refused {
  const { error, code, facts } = res.body ?? {};
  if (error !== undefined) return { code: String(code ?? ""), reason: String(error), facts };
  return { code: "", reason: res.status === 403 ? "You are signed out, or may no longer edit this page." : res.status >= 500 ? `The server has a problem right now (HTTP ${res.status}). Try again in a moment.` : `The server did not accept this (HTTP ${res.status}).` };
}
