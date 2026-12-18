import { describe, expect, it } from "vitest";
import { duplicateSection } from "./duplicate-section";

const page = () => [
  { id: "a1", component: "hero", props: { heading: "Hi" } },
  { id: "b2", component: "pricing", props: { anchor: "plans", columns: 4, tiers: [{ name: "Pro", features: ["x"] }] } },
  { id: "c3", component: "cta", props: {} },
];

describe("duplicateSection", () => {
  it("puts a copy right under the original with a new id", () => {
    const next = duplicateSection(page(), 1, "ffff0001");
    expect(next.map((s) => s.id)).toEqual(["a1", "b2", "ffff0001", "c3"]);
    expect(next[2].component).toBe("pricing");
    expect(next[2].props.columns).toBe(4);
    expect(next[2].props.tiers).toEqual([{ name: "Pro", features: ["x"] }]);
  });

  it("drops the anchor on the copy only", () => {
    const next = duplicateSection(page(), 1, "ffff0001");
    expect(next[1].props.anchor).toBe("plans");
    expect("anchor" in next[2].props).toBe(false);
  });

  it("copies deeply: editing the copy never touches the original", () => {
    const sections = page();
    const next = duplicateSection(sections, 1, "ffff0001");
    (next[2].props.tiers as { name: string }[])[0].name = "Changed";
    expect((sections[1].props.tiers as { name: string }[])[0].name).toBe("Pro");
  });

  it("is a no-op (same reference) out of range", () => {
    const sections = page();
    expect(duplicateSection(sections, 3, "x")).toBe(sections);
    expect(duplicateSection(sections, -1, "x")).toBe(sections);
  });
});
