import { describe, expect, it } from "vitest";
import { refusalText } from "./refusal-text";

describe("refusalText", () => {
  it("words the switch-first refusal for the owner from structured data", () => {
    const text = refusalText({
      op: "update_section",
      reason: 'this page still uses an older version of 3 "testimonials" sections ... send {"op":"switch_components"} first',
      code: "switch_first",
      pairs: [{ name: "testimonials", count: 3, drops: [] }],
    });
    expect(text).toBe(
      "This page still uses Atelier's older testimonials (3 sections). Say yes to switch them, or swap every page at once in the Components studio.",
    );
  });

  it("names several pairs, singular counts and the props a switch drops", () => {
    const text = refusalText({
      code: "switch_first",
      pairs: [
        { name: "testimonials", count: 1, drops: ["logo"] },
        { name: "faq", count: 2, drops: ["logo", "icon"] },
      ],
    });
    expect(text).toContain("testimonials (1 section) and faq (2 sections)");
    expect(text).toContain("Switching drops: logo, icon.");
  });

  it("never prints raw agent JSON, even from an older server without the code", () => {
    const text = refusalText({ op: "update_section", reason: 'send {"op":"switch_components"} first' });
    expect(text).not.toContain("{");
    expect(text).toContain("couldn't be applied");
    expect(refusalText({ reason: '[{"op":"x"}]' })).not.toContain("[");
  });

  it("passes other plain reasons through", () => {
    expect(refusalText({ op: "set_meta", reason: "the page type is locked" })).toBe("the page type is locked");
    expect(refusalText({})).toBe("Unusable op.");
  });
});
