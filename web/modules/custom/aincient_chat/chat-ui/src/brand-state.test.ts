/**
 * setPendingFonts notifies only on a real change (0563 m0): the Brand studio
 * calls it from an effect whose listener copies the overrides into new state,
 * so a notify on every call re-ran the effect forever.
 */

import { afterEach, describe, expect, it } from "vitest";
import { getBrandDraft, resetBrandOverrides, setPendingFonts, subscribeBrandOverrides } from "./brand-state";

afterEach(() => resetBrandOverrides());

describe("setPendingFonts", () => {
  it("is silent when the staged list is unchanged", () => {
    let calls = 0;
    const off = subscribeBrandOverrides(() => calls++);
    setPendingFonts(null);
    setPendingFonts([]);
    expect(calls).toBe(0);

    setPendingFonts(["Inter", "Lora"]);
    setPendingFonts(["Inter", "Lora"]);
    expect(calls).toBe(1);

    setPendingFonts(["Inter"]);
    setPendingFonts(null);
    expect(calls).toBe(3);
    expect(getBrandDraft().fonts).toBeNull();
    off();
  });

  it("keeps its own copy of the list", () => {
    const fonts = ["Inter"];
    setPendingFonts(fonts);
    fonts.push("Lora");
    expect(getBrandDraft().fonts).toEqual(["Inter"]);
  });
});
