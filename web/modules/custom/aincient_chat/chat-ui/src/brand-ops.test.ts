import { expect, it } from "vitest";
import { brandOps, type BrandDocument } from "./brand-ops";

const brand = (tokens: Record<string, string>, identity: Record<string, string> = {}): BrandDocument => ({ tokens, identity, layout: { header: {}, footer: {} } });

it("applies the changes it finds between two brands", () => {
  const before = brand({ a: "", b: "1px" }, { name: "Aurora" });
  const after: BrandDocument = { tokens: { a: "red", b: "" }, identity: { name: "Zenith" }, layout: { header: { logo_size: "large" }, footer: { logo_size: "small" } } };
  expect(brandOps.applyOps(before, brandOps.opsBetween(before, after))).toEqual(after);
  // A token the older draft does not have yet is not set.
  expect(brandOps.opsBetween(brand({}), brand({ a: "" }))).toEqual([]);
});

it("merges two people's changes, and a long text by paragraph", () => {
  const sent = brand({ a: "", b: "" }, { tone: "Warm\n\nCalm" });
  const both = brandOps.rebase(sent, brand({ a: "red", b: "" }, { tone: "Very warm\n\nCalm" }), brand({ a: "", b: "2px" }, { tone: "Warm\n\nQuiet" }));
  expect(both.schema).toMatchObject({ tokens: { a: "red", b: "2px" }, identity: { tone: "Very warm\n\nQuiet" } });
  expect(both.clashes).toEqual([]);
});
