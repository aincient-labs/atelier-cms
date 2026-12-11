// @vitest-environment jsdom
import { describe, expect, it } from "vitest";
import { applyLogoDraft, isDarkRgb } from "./logo-pick";

describe("isDarkRgb (DECISIONS 0559)", () => {
  it("calls black and the OSS ink dark, white and cream light", () => {
    expect(isDarkRgb(0, 0, 0)).toBe(true);
    expect(isDarkRgb(0x0d, 0x34, 0x38)).toBe(true);
    expect(isDarkRgb(255, 255, 255)).toBe(false);
    expect(isDarkRgb(0xf5, 0xf0, 0xe6)).toBe(false);
  });

  it("flips where black and white text contrast meet (luminance ~0.179)", () => {
    // #767676 (L≈0.181) is the classic AA grey on white: just light.
    expect(isDarkRgb(0x76, 0x76, 0x76)).toBe(false);
    expect(isDarkRgb(0x74, 0x74, 0x74)).toBe(true);
  });
});

function frame(): Document {
  const doc = document.implementation.createHTMLDocument("preview");
  doc.body.innerHTML =
    '<header><img data-site-logo="header" src="/saved.png"></header>' +
    '<footer><img data-site-logo="footer" src="/saved.png"></footer>';
  return doc;
}
const img = (doc: Document, s: string) => doc.querySelector<HTMLImageElement>(`img[data-site-logo="${s}"]`)!;

describe("applyLogoDraft", () => {
  it("gives automatic surfaces both candidates to re-pick from", () => {
    const doc = frame();
    applyLogoDraft(doc, { light: "/ink.png", dark: "/white.png", show: { header: "auto", footer: undefined } });
    for (const s of ["header", "footer"]) {
      expect(img(doc, s).dataset.logoLight).toBe("/ink.png");
      expect(img(doc, s).dataset.logoDark).toBe("/white.png");
    }
  });

  it("forces a surface's choice and drops the candidates", () => {
    const doc = frame();
    applyLogoDraft(doc, { light: "/ink.png", dark: "/white.png", show: { header: "logo", footer: "dark" } });
    expect(img(doc, "header").getAttribute("src")).toBe("/ink.png");
    expect(img(doc, "footer").getAttribute("src")).toBe("/white.png");
    expect(img(doc, "footer").dataset.logoLight).toBeUndefined();
  });

  it("falls back to the logo when no dark one is set, and hides when both are cleared", () => {
    const doc = frame();
    applyLogoDraft(doc, { light: "/ink.png", dark: "", show: { header: "dark", footer: "auto" } });
    expect(img(doc, "header").getAttribute("src")).toBe("/ink.png");
    expect(img(doc, "footer").getAttribute("src")).toBe("/ink.png");
    applyLogoDraft(doc, { light: "", dark: "", show: { header: "auto", footer: "auto" } });
    expect(img(doc, "header").hidden).toBe(true);
  });
});
