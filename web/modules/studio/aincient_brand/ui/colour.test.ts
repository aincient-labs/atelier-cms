import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { expect, it } from "vitest";
import { contrastRatio } from "./colour";

const { examples } = JSON.parse(readFileSync(resolve(__dirname, "../../../custom/aincient_pages/tests/fixtures/contrast-examples.json"), "utf8")) as { examples: [string, string, number | null][] };

it.each(examples)("contrast of %s on %s is %s, as on the server", (a, b, ratio) => {
  expect(contrastRatio(a, b)).toBe(ratio);
});
