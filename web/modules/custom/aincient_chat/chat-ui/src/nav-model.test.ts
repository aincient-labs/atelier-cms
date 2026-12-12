/**
 * The Site menu's rooms, in order (DECISIONS 0560 room:D-03: Redirects is its
 * own room, right after Navigation & Pages).
 */
import { describe, expect, it } from "vitest";
import { NAV_MODEL } from "./nav-model";

describe("NAV_MODEL", () => {
  it("lists Redirects in the Site menu right after Navigation & Pages", () => {
    const site = NAV_MODEL.flatMap((t) => t.items).find((i) => i.kind === "group" && i.id === "site_information");
    expect(site && site.kind === "group" ? site.children : []).toEqual(["design_system", "globals", "redirects", "settings", "components"]);
  });
});
