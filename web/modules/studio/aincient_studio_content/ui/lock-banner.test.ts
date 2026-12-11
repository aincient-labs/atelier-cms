import { describe, expect, it } from "vitest";
import { lockBannerText } from "./lock-banner";

const other = { name: "Mia", studio: "content", mine: false };
// Stands in for the console's `studioName` (its own test pins content → Pages):
// the sdk barrel needs a browser window, this suite runs in node.
const studioName = (id: string) => ({ content: "Pages", checks: "Checks" })[id] ?? id;

describe("lockBannerText", () => {
  it("names the room, not the studio id (content → Pages)", () => {
    expect(lockBannerText(other, "1:49 AM", studioName)).toBe(
      "Mia is editing this page in Pages, since 1:49 AM. Take over to make changes — their unsaved edits will be lost.",
    );
  });

  it("falls back to the id for a studio the console does not know", () => {
    expect(lockBannerText({ ...other, studio: "forms_x" }, null, studioName)).toBe(
      "Mia is editing this page in forms_x. Take over to make changes — their unsaved edits will be lost.",
    );
  });

  it("omits the room when the holder row carries no studio", () => {
    expect(lockBannerText({ ...other, studio: "" }, "1:49 AM", studioName)).toBe(
      "Mia is editing this page, since 1:49 AM. Take over to make changes — their unsaved edits will be lost.",
    );
  });

  it("speaks to the current user about their other tab", () => {
    expect(lockBannerText({ ...other, mine: true }, "1:49 AM", studioName)).toMatch(
      /^You’re editing this page in another tab \(opened 1:49 AM\)\./,
    );
  });
});
