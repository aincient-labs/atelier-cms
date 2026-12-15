import { describe, expect, it } from "vitest";
import {
  changedPairs,
  countDirty,
  kindPick,
  pairKindIds,
  pairKindWrites,
  pairMode,
  pairView,
  PAIR_PER_KIND,
  seedConstraintDraft,
  setPairKindPick,
  setPairMode,
  toSavePayload,
  type ConstraintManifest,
  type PairEntry,
  type ScopeInfo,
} from "./constraint-model";

const BUILTIN = "atelier:testimonials";
const PACK = "atelier_test_pair_pack:testimonials";

function pair(over: Partial<PairEntry> = {}): PairEntry {
  return {
    name: "testimonials",
    options: [
      { id: BUILTIN, provider: "atelier", label: "Atelier (built-in)" },
      { id: PACK, provider: "atelier_test_pair_pack", label: "Atelier test pair pack" },
    ],
    chosen: false,
    use: PACK,
    per_kind: false,
    kinds: { landing: PACK, article: PACK, blog: null },
    ...over,
  };
}

function manifest(pairs?: PairEntry[]): ConstraintManifest {
  return {
    components: [],
    pairs,
    constraint: { components: [], tones: [], variants: {} },
    vocabulary: { components: [], tones: [], variants: {} },
    effective: { placeable: [], tones: [], warnings: [] },
  };
}

const scopes: ScopeInfo[] = [
  { id: "landing", label: "Landing page", mode: "composition", fragment: false, count: 0 },
  { id: "article", label: "Article", mode: "composition", fragment: false, count: 0 },
  { id: "blog", label: "Blog post", mode: "recipe", fragment: false, count: 0 },
];

describe("pair choice: seeding and the payload", () => {
  it("a pair-free site has no pairs in the draft and sends none", () => {
    for (const m of [manifest(undefined), manifest([])]) {
      const draft = seedConstraintDraft(m);
      expect(draft.pairs).toEqual({});
      expect("pairs" in toSavePayload(draft)).toBe(false);
      expect(countDirty(draft, draft)).toBe(0);
    }
  });

  it("an undecided pair is untouched until the owner stages a choice", () => {
    const p = pair();
    const base = seedConstraintDraft(manifest([p]));
    expect(base.pairs).toEqual({});
    expect(pairView(base, p)).toEqual({ use: PACK, per_kind: false, kinds: {} });
    expect("pairs" in toSavePayload(base)).toBe(false);
  });

  it("a decided pair is seeded and sent back whole", () => {
    const p = pair({ chosen: true, use: BUILTIN, per_kind: true, kinds: { landing: PACK, article: BUILTIN, blog: null } });
    const base = seedConstraintDraft(manifest([p]));
    expect(base.pairs).toEqual({ testimonials: { use: BUILTIN, per_kind: true, kinds: { landing: PACK } } });
    expect(toSavePayload(base).pairs).toEqual({ testimonials: { use: BUILTIN, per_kind: true } });
  });
});

describe("pair choice: staging", () => {
  it("everywhere: stages use + per_kind false and counts one change", () => {
    const p = pair();
    const base = seedConstraintDraft(manifest([p]));
    const draft = setPairMode(base, p, BUILTIN);
    expect(pairMode(pairView(draft, p))).toBe(BUILTIN);
    expect(toSavePayload(draft).pairs).toEqual({ testimonials: { use: BUILTIN, per_kind: false } });
    expect(countDirty(base, draft)).toBe(1);
    expect(changedPairs(base, draft)).toEqual(["testimonials"]);
    // The baseline is never mutated.
    expect(base.pairs).toEqual({});
  });

  it("per page kind keeps use and starts every kind on it", () => {
    const p = pair();
    const base = seedConstraintDraft(manifest([p]));
    const draft = setPairMode(base, p, PAIR_PER_KIND);
    const view = pairView(draft, p);
    expect(pairMode(view)).toBe(PAIR_PER_KIND);
    expect(kindPick(view, "landing")).toBe(PACK);
    expect(kindPick(view, "article")).toBe(PACK);
  });

  it("a kind pick equal to use is no override; one that differs is", () => {
    const p = pair();
    let draft = setPairMode(seedConstraintDraft(manifest([p])), p, PAIR_PER_KIND);
    draft = setPairKindPick(draft, p, "landing", BUILTIN);
    expect(pairView(draft, p).kinds).toEqual({ landing: BUILTIN });
    expect(kindPick(pairView(draft, p), "landing")).toBe(BUILTIN);
    draft = setPairKindPick(draft, p, "landing", PACK);
    expect(pairView(draft, p).kinds).toEqual({});
  });

  it("switching back from per kind to everywhere ignores kind picks in the dirty count", () => {
    const p = pair({ chosen: true, use: PACK, per_kind: false, kinds: { landing: PACK, article: PACK } });
    const base = seedConstraintDraft(manifest([p]));
    const perKind = setPairKindPick(setPairMode(base, p, PAIR_PER_KIND), p, "landing", BUILTIN);
    const back = setPairMode(perKind, p, PACK);
    expect(changedPairs(base, back)).toEqual([]);
    expect(countDirty(base, back)).toBe(0);
  });
});

describe("pair choice: what a publish writes to the kinds", () => {
  const kindIds = (p: PairEntry) => pairKindIds(p, scopes);

  it("offers only kinds that carry the component and are not recipes", () => {
    expect(kindIds(pair())).toEqual(["landing", "article"]);
  });

  it("writes nothing while the choice is everywhere", () => {
    const p = pair();
    const base = seedConstraintDraft(manifest([p]));
    expect(pairKindWrites(base, setPairMode(base, p, BUILTIN), [p], kindIds)).toEqual([]);
  });

  it("per kind: writes only the kinds with a pick of their own", () => {
    const p = pair();
    const base = seedConstraintDraft(manifest([p]));
    const draft = setPairKindPick(setPairMode(base, p, PAIR_PER_KIND), p, "landing", BUILTIN);
    expect(pairKindWrites(base, draft, [p], kindIds)).toEqual([{ kind: "landing", pair_picks: { testimonials: BUILTIN } }]);
  });

  it("an unchanged saved per-kind choice writes nothing; undoing a pick names use again", () => {
    const p = pair({ chosen: true, use: PACK, per_kind: true, kinds: { landing: BUILTIN, article: PACK } });
    const base = seedConstraintDraft(manifest([p]));
    expect(pairKindWrites(base, base, [p], kindIds)).toEqual([]);
    const undone = setPairKindPick(base, p, "landing", PACK);
    expect(pairKindWrites(base, undone, [p], kindIds)).toEqual([{ kind: "landing", pair_picks: { testimonials: PACK } }]);
  });

  it("changing use leaves kinds that never had a pick following it", () => {
    const p = pair({ chosen: true, use: PACK, per_kind: true, kinds: { landing: BUILTIN, article: PACK } });
    const base = seedConstraintDraft(manifest([p]));
    const draft = setPairMode(base, p, PAIR_PER_KIND);
    const switched = { ...draft, pairs: { testimonials: { ...pairView(draft, p), use: BUILTIN, kinds: { landing: BUILTIN } } } };
    // landing still names BUILTIN: unchanged. article follows use, nothing to write.
    expect(pairKindWrites(base, switched, [p], kindIds)).toEqual([]);
  });
});
