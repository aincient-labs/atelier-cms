// @vitest-environment jsdom
/**
 * The quick brand picker: a preset is a whole look. What it does not name goes
 * back to the shipped value, whatever the saved brand and the draft hold.
 */

import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";

const TOKENS = [
  { name: "brand_primary", css_var: "brand-primary", current: "#0000f2", default: "#b94430" },
  { name: "neutral_muted_foreground", css_var: "neutral-muted-foreground", current: "#ffffff", default: "#63605a" },
  { name: "font_family_base", css_var: "font-family-base", current: "Schibsted", default: "Schibsted" },
  { name: "density", css_var: "density", current: "1.15", default: "1" },
];
const ensureStudio = vi.fn();
vi.mock("@console/sdk", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@console/sdk")>()),
  ask: async () => ({ tokens: TOKENS, palette: [] }),
  ensureStudio: (...a: unknown[]) => ensureStudio(...a),
  consoleNav: { adoptRoom: () => undefined },
  leaveCustomStudio: (go: () => void) => go(),
}));

import { brandCommands, getBrandDraft, resetBrandOverrides, setBrandOverride } from "@console/sdk";
import { BrandPicker } from "./brand-picker";

const preset = (id: string, label: string, tokens: Record<string, string>, fonts: string[] = []) => ({ id, label, blurb: "", primary: "#111111", accent: "#222222", tokens, fonts });
const PRESETS = [
  preset("playful", "Playful", { brand_primary: "fuchsia", font_family_base: "Poppins" }, ["Poppins"]),
  preset("editorial", "Editorial", { brand_primary: "stone" }, ["Playfair Display"]),
];
const button = (name: string) => screen.getByRole("button", { name });
const pressed = (name: string) => button(name).getAttribute("aria-pressed");

async function show(over: object = {}) {
  render(<BrandPicker presets={PRESETS} manifestUrl="/m" {...over} />);
  await act(async () => undefined);
}

beforeEach(() => {
  resetBrandOverrides();
  ensureStudio.mockClear();
});
afterEach(cleanup);

it("replaces the whole look, with nothing left of the saved brand or the preset before", async () => {
  await show();
  fireEvent.click(button("Playful"));
  fireEvent.click(button("Editorial"));
  expect(getBrandDraft()).toEqual({
    tokens: { "brand-primary": "stone", "neutral-muted-foreground": "#63605a", density: "1" },
    fonts: ["Playfair Display"],
  });
  expect(ensureStudio).toHaveBeenCalledWith("design_system");
});

it("is one step to undo", async () => {
  await show();
  setBrandOverride("density", "0.85");
  fireEvent.click(button("Editorial"));
  brandCommands.undo();
  expect(getBrandDraft()).toEqual({ tokens: { density: "0.85" }, fonts: null });
});

it("marks the preset that is on screen", async () => {
  await show();
  expect([pressed("Playful"), pressed("Editorial")]).toEqual(["false", "false"]);
  fireEvent.click(button("Editorial"));
  expect([pressed("Playful"), pressed("Editorial")]).toEqual(["false", "true"]);
  act(() => setBrandOverride("density", "0.85"));
  expect(pressed("Editorial")).toBe("false");
});

it("applies nothing from an earlier conversation", async () => {
  await show({ __historical: true });
  fireEvent.click(button("Editorial"));
  expect(getBrandDraft()).toEqual({ tokens: {}, fonts: null });
});
