import { describe, expect, it } from "vitest";
import {
  applicablePages,
  applyBody,
  chunk,
  emptyResult,
  lostSentences,
  mergeResults,
  problemLines,
  resultSummary,
  retryable,
  usageSentence,
  type SwapPage,
  type SwapUsage,
} from "./swap-model";

const page = (nid: number, over: Partial<SwapPage> = {}): SwapPage => ({ nid, title: `P${nid}`, vid: nid * 10, can_apply: true, ...over });
const whose = (id: string) => (id.startsWith("atelier:") ? "Atelier’s" : "the pack’s");

describe("swap batching and what is sent", () => {
  it("sends only pages the server said can apply, each with its previewed revision", () => {
    const pages = [page(1), page(2, { can_apply: false }), page(3, { error: "boom" }), page(4, { vid: undefined }), page(5)];
    const ok = applicablePages(pages);
    expect(ok.map((p) => p.nid)).toEqual([1, 5]);
    expect(applyBody(ok)).toEqual({ pages: { "1": 10, "5": 50 } });
  });

  it("splits into batches of at most 50", () => {
    const all = Array.from({ length: 120 }, (_, i) => page(i + 1));
    expect(chunk(all).map((b) => b.length)).toEqual([50, 50, 20]);
    expect(chunk([])).toEqual([]);
    expect(chunk(all.slice(0, 50)).length).toBe(1);
  });
});

describe("what a page loses", () => {
  it("one language: a single plain sentence", () => {
    const p = page(1, { langcodes: ["en"], dropped: { en: { s1: ["quote", "author_name"], s2: ["quote"] } } });
    expect(lostSentences(p)).toEqual(["Loses: quote, author name"]);
  });
  it("nothing lost: no sentence", () => {
    expect(lostSentences(page(1, { dropped: { en: { s1: [] } } }))).toEqual([]);
    expect(lostSentences(page(1))).toEqual([]);
  });
  it("several languages: one sentence each", () => {
    const p = page(1, { langcodes: ["en", "de"], dropped: { en: { s1: ["quote"] }, de: { s1: ["author"] } } });
    expect(lostSentences(p)).toEqual(["English loses: quote", "German loses: author"]);
  });
});

describe("sentences", () => {
  const usage: SwapUsage = {
    name: "testimonials",
    pair: ["atelier:testimonials", "pack:testimonials"],
    members: { "atelier:testimonials": { pages: 3, to_switch: 3 }, "pack:testimonials": { pages: 1, to_switch: 0 } },
    to_switch: 3,
    kinds: {},
  };
  it("names which one the pages use", () => {
    expect(usageSentence(usage, whose, "Testimonials")).toBe("3 pages use Atelier’s testimonials and now offer the other one.");
    expect(usageSentence({ ...usage, to_switch: 1, members: { "atelier:testimonials": { pages: 1, to_switch: 1 } } }, whose, "Testimonials"))
      .toBe("1 page uses Atelier’s testimonials and now offers the other one.");
  });
  it("says nothing for zero or no data", () => {
    expect(usageSentence({ ...usage, to_switch: 0 }, whose, "Testimonials")).toBeNull();
    expect(usageSentence(null, whose, "Testimonials")).toBeNull();
  });

  it("summarises a run across batches", () => {
    let r = emptyResult();
    r = mergeResults(r, { done: [{ nid: 1 }, { nid: 2 }], skipped: [{ nid: 3, reason: "locked", message: "Being edited by Anna." }], failed: [] });
    r = mergeResults(r, { done: [{ nid: 4 }], skipped: [{ nid: 5, reason: "changed", message: "Changed since preview." }], failed: [{ nid: 6, error: "x" }] });
    expect(resultSummary(r)).toBe("Swapped 3 pages. 2 skipped. 1 failed.");
    expect(resultSummary({ done: [{ nid: 1 }], skipped: [], failed: [] })).toBe("Swapped 1 page.");
    expect(problemLines(r, { 3: "Home" })).toEqual([
      "Home: Being edited by Anna.",
      "Page 5: Changed since preview.",
      "Page 6: could not be saved (x).",
    ]);
    expect(retryable(r)).toEqual([5, 6]);
  });
});
