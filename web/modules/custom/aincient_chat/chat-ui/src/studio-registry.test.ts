import { describe, expect, it } from "vitest";
import { studioName } from "./studio-registry";

describe("studioName", () => {
  it("gives a studio id's room name, as the nav shows it", () => {
    // `content` is the frozen id; the room is "Pages" (its manifest's ui.name).
    expect(studioName("content")).toBe("Pages");
    expect(studioName("general")).toBe("General");
  });

  it("falls back to the id for a studio the registry does not know", () => {
    expect(studioName("forms_x")).toBe("forms_x");
  });
});
