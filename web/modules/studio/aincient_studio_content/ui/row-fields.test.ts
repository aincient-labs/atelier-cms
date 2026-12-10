import { describe, expect, it } from "vitest";
import { isOn, listText } from "./row-fields";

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
