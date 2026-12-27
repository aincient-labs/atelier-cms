import { describe, expect, it } from "vitest";
import { canAddRow, copyProps, isOn, isOnWithDefault, listText, newProps, newRow, propShown, boxNumber } from "./row-fields";

describe("listText", () => {
  it("shows a list one item per line", () => {
    expect(listText(["Up to 3 clients", "Bank export"])).toBe("Up to 3 clients\nBank export");
  });

  it("round-trips the raw lines the textarea stores, trailing empty line included", () => {
    const typed = "One\nTwo\n";
    expect(listText(typed.split("\n"))).toBe(typed);
  });

  it("shows a legacy string as-is and nothing for empty", () => {
    expect(listText("Saved by the old text box")).toBe("Saved by the old text box");
    expect(listText(undefined)).toBe("");
    expect(listText(null)).toBe("");
  });
});

describe("isOn", () => {
  it("reads real booleans and numbers", () => {
    expect(isOn(true)).toBe(true);
    expect(isOn(false)).toBe(false);
    expect(isOn(1)).toBe(true);
    expect(isOn(0)).toBe(false);
  });

  it("matches the server's filter_var for legacy strings", () => {
    for (const on of ["true", "1", "yes", "on", " TRUE "]) expect(isOn(on)).toBe(true);
    for (const off of ["false", "0", "no", "off", "", "Most popular"]) expect(isOn(off)).toBe(false);
    expect(isOn(undefined)).toBe(false);
  });
});

const HERO = [
  { name: "variant", default: "centered" },
  { name: "image", show_when: { variant: ["split"] } },
  { name: "fit", default: "crop", initial: "whole", show_when: { variant: ["split"] } },
];

describe("propShown (0667: fields with no effect are hidden)", () => {
  it("shows a prop without a condition", () => {
    expect(propShown(HERO[0], {}, HERO)).toBe(true);
  });

  it("follows the other prop's value", () => {
    expect(propShown(HERO[1], { variant: "centered" }, HERO)).toBe(false);
    expect(propShown(HERO[1], { variant: "split" }, HERO)).toBe(true);
  });

  it("reads an unset prop as its default", () => {
    expect(propShown(HERO[1], {}, HERO)).toBe(false);
    expect(propShown(HERO[1], { variant: "" }, [{ name: "variant", default: "split" }])).toBe(true);
  });

  it("asks every condition", () => {
    const prop = { name: "x", show_when: { a: ["1"], b: ["2"] } };
    expect(propShown(prop, { a: 1, b: 2 }, [])).toBe(true);
    expect(propShown(prop, { a: 1, b: 3 }, [])).toBe(false);
  });
});

describe("newProps / copyProps (a stored picture never changes its fit)", () => {
  it("starts a new section with the value the server saves it with", () => {
    expect(newProps(HERO)).toEqual({ fit: "whole" });
  });

  it("writes out an unset fit on a copy, and leaves a set one", () => {
    expect(copyProps({ variant: "split" }, HERO)).toEqual({ variant: "split", fit: "crop" });
    expect(copyProps({ fit: "whole" }, HERO)).toEqual({ fit: "whole" });
  });
});

describe("boxNumber", () => {
  it("keeps numbers within bounds and lets the box be empty", () => {
    expect(boxNumber("6", 1, 48)).toBe(6);
    expect(boxNumber("99", 1, 48)).toBe(48);
    expect(boxNumber("0", 1, 48)).toBe(1);
    expect(boxNumber("", 1, 48)).toBe("");
    expect(boxNumber("three", 1, 48)).toBe("");
    expect(boxNumber("4.7")).toBe(4);
    expect(boxNumber("4.7", 0, 5, true)).toBe(4.7);
    expect(boxNumber("-3")).toBe(-3);
  });
});

describe("newRow / canAddRow / isOnWithDefault (slides rows, C-06)", () => {
  const fields = ["image", "heading", "overlay", "fit"];
  it("starts a slide with its defaults (overlay on, fit left to the section)", () => {
    expect(newRow(fields, new Set(), new Set(["overlay"]), { overlay: true })).toEqual({
      id: expect.stringMatching(/^[a-z0-9]{8}$/),
      image: "",
      heading: "",
      overlay: true,
      fit: "",
    });
  });

  it("ignores a default for a field the shape doesn't have", () => {
    expect(newRow(["heading"], new Set(), new Set(), { overlay: true })).toEqual({ id: expect.any(String), heading: "" });
  });

  it("gives every new row its own id (0568), so a save never re-mints it", () => {
    const a = newRow(["heading"], new Set(), new Set());
    const b = newRow(["heading"], new Set(), new Set());
    expect(a.id).toMatch(/^[a-z0-9]{8}$/);
    expect(a.id).not.toBe(b.id);
  });

  it("caps the rows at max_rows (six slides)", () => {
    expect(canAddRow(5, 6)).toBe(true);
    expect(canAddRow(6, 6)).toBe(false);
    expect(canAddRow(40, undefined)).toBe(true);
  });

  it("reads an absent overlay as on, a stored false as off", () => {
    expect(isOnWithDefault(undefined, true)).toBe(true);
    expect(isOnWithDefault(false, true)).toBe(false);
    expect(isOnWithDefault(true, undefined)).toBe(true);
  });
});
