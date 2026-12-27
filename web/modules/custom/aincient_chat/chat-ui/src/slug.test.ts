import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { expect, it } from "vitest";
import { pageOps } from "./page-ops";
import { sameValue } from "./draft-ops";
import type { PageSchema } from "./page-state";
import { addressPart, anchorOf } from "./slug";

const read = <T,>(name: string): T[] => JSON.parse(readFileSync(resolve(__dirname, "../../../aincient_pages/tests/fixtures", name), "utf8")).examples as T[];

it.each(read<[string, string | null]>("anchor-examples.json"))("anchor of %j is %j, as on the server", (text, anchor) => {
  expect(anchorOf(text)).toBe(anchor ?? "");
});

it.each(read<[unknown, unknown, boolean]>("same-value-examples.json"))("%j and %j: same is %j, as on the server", (a, b, same) => {
  expect(sameValue(a, b)).toBe(same);
});

it("an anchor with an umlaut stays as typed when the server has tidied it", () => {
  const page = (anchor: string) => ({ title: "T", sections: [{ id: "a", component: "hero", props: { anchor } }] }) as unknown as PageSchema;
  const kept = (theirs: string) => pageOps.rebase(page("Über uns"), page("Über uns"), page(theirs), { own: ["sections/a/props/anchor"] }).schema;
  expect(JSON.stringify(kept("uber-uns"))).toContain("Über uns");
  expect(JSON.stringify(kept("team"))).not.toContain("Über uns");
});

it("an address keeps its digits", () => {
  expect(addressPart("Straße 24")).toBe("strasse-24");
});
