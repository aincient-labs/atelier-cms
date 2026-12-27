import { describe, expect, it } from "vitest";
import { draftWords, refusedBy, UPDATED } from "./draft-words";

const say = (code: string, facts?: Record<string, unknown>): string => draftWords({ code, reason: "The server's own sentence.", facts });

describe("draftWords", () => {
  it("tells from the code and the facts, whatever the sentence says", () => {
    expect(say("conflict", { path: "sections/@a/props/heading", by: "Ben", version: 3 })).toBe("Ben changed this in version 3.");
    expect(say("update_first", { path: "sections/@ab12/props/cta_label" })).toContain("both changed the field “cta label”. Update from page first");
    expect(say("update_first", { path: "sections/@ab12/props/cta_label", field: "Button text" })).toContain("both changed the field “Button text”.");
    expect(say("update_first", { path: "sections/#" })).toContain("both changed the sections.");
    expect(say("update_first")).toContain("the draft does not fit with it any more. Update from page first");
    expect(say("protocol", { speaks: "2" })).toBe(UPDATED);
    expect(say("format")).toBe(UPDATED);
  });

  it("names whoever holds the pen as this person sees them", () => {
    const held = (name: string, holder: object, agent = false): string => say("watching", { holder: { name, agent: false, you: false, ...holder }, agent });
    expect(held("Ben", {})).toBe("Only Ben can write right now.");
    expect(held("Ben", { agent: true })).toBe("Only Ben’s assistant can write right now.");
    expect(held("Anna", { you: true, agent: true })).toBe("Only your assistant can write right now.");
    // Told to Anna's assistant, read by Anna.
    expect(held("Anna", { you: true }, true)).toBe("Only you can write right now.");
    expect(say("watching", { holder: null, agent: false })).toBe("You only watch this page right now.");
    expect(say("watching", { holder: null, agent: true })).toBe("Your assistant only watches this page right now.");
  });

  it("says who locked a draft, when and why", () => {
    const at = 1_766_300_000;
    expect(say("locked", { by: "Ana", at, why: "Redo" })).toMatch(/^Locked by Ana, \d+ Dec 2025, \d\d:\d\d: Redo$/);
    expect(say("locked", { by: null, at, why: "" })).toMatch(/^Ended, \d+ Dec 2025, \d\d:\d\d\.$/);
  });

  it("leaves a code it does not know, and missing facts, to the server's sentence", () => {
    for (const code of ["follows_layout", "paused", "", "locked", "watching", "too_big"]) expect(say(code)).toBe("The server's own sentence.");
  });
});

it("reads a refusal, also one from before the drafts code", () => {
  expect(refusedBy({ status: 409, body: { error: "No.", code: "locked", facts: { at: 1 } }, retryAfter: null })).toEqual({ code: "locked", reason: "No.", facts: { at: 1 } });
  expect(refusedBy({ status: 403, body: { message: "Access denied" }, retryAfter: null }).reason).toContain("signed out");
  expect(refusedBy({ status: 502, body: null, retryAfter: null })).toEqual({ code: "", reason: "The server has a problem right now (HTTP 502). Try again in a moment." });
});

it("says who closed the page for editing", () => {
  const at = new Date(2026, 11, 24, 9, 5).getTime() / 1000;
  expect(draftWords({ code: "needs_review", reason: "x", facts: { by: "Ben", you: false, at } })).toBe(
    "Ben sent this page to review (24 Dec 2026, 09:05). It can be edited again once it is approved or taken back to draft.",
  );
  expect(draftWords({ code: "archived", reason: "x", facts: { by: null, you: true, at } })).toMatch(/^You archived this page/);
  expect(draftWords({ code: "needs_review", reason: "The sentence.", facts: {} })).toBe("The sentence.");
});

it("calls the document what it is", () => {
  expect(draftWords({ code: "update_first", reason: "" }, "brand")).toContain("Update from brand first");
  // A tab from before an update has to load the page again, whatever is on it.
  expect(draftWords({ code: "format", reason: "" }, "brand")).toBe(UPDATED);
});
