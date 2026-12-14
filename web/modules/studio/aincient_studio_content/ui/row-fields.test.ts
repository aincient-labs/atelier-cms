import { describe, expect, it } from "vitest";
import { canAddRow, isOn, isOnWithDefault, listText, newRow, propShown } from "./row-fields";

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

describe("propShown (D-04: variant-limited props)", () => {
  it("shows a prop with no variant limit everywhere", () => {
    expect(propShown(undefined, "centered", ["centered", "split"])).toBe(true);
  });

  it("hides the hero image on a centered hero and shows it on split", () => {
    expect(propShown(["split"], "centered", ["centered", "split"])).toBe(false);
    expect(propShown(["split"], "split", ["centered", "split"])).toBe(true);
  });

  it("reads an absent variant as the enum's first (the SDC default)", () => {
    expect(propShown(["split"], undefined, ["centered", "split"])).toBe(false);
    expect(propShown(["split"], "", ["split", "centered"])).toBe(true);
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
