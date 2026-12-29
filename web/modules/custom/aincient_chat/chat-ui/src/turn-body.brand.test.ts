// @vitest-environment jsdom
import { beforeEach, expect, it, vi } from "vitest";
import { applyBrandPreset } from "./brand-preview-ops";
import { resetBrandOverrides, setBrandOverride } from "./brand-state";
import { readyTurn } from "./turn-body";

vi.mock("./flow", async (original) => ({ ...(await original<typeof import("./flow")>()), isBrandAgent: () => true }));

/** The brand assistant is told which starting preset somebody picked. */
const context = async () => (await readyTurn({ message: "it looks broken", about: { workflow: "brand_studio" }, refs: [] }, "t", "now"))().body.brand_context;

beforeEach(resetBrandOverrides);

it("names the preset, and how much of it was changed since", async () => {
  expect(await context()).toBeUndefined();
  applyBrandPreset("Editorial", { "brand-primary": "stone", density: "1" }, ["Lora"]);
  expect(await context()).toMatchObject({ overrides: { "brand-primary": "stone" }, preset: { label: "Editorial", changed: 0 } });
  setBrandOverride("density", "");
  setBrandOverride("shadow-blur", "0");
  expect(await context()).toMatchObject({ preset: { label: "Editorial", changed: 2 } });
});

it("forgets it when nothing of it is left", async () => {
  applyBrandPreset("Editorial", { "brand-primary": "stone" }, []);
  resetBrandOverrides();
  setBrandOverride("density", "1");
  expect(await context()).not.toHaveProperty("preset");
});
