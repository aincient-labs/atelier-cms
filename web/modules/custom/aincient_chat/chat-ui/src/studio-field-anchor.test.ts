// @vitest-environment jsdom
import { describe, expect, it, beforeEach, vi } from "vitest";
import {
  FIELD_ANCHOR_PARAM,
  fieldAnchorId,
  focusStudioField,
  requestedFieldAnchor,
  REVEAL_FIELD_EVENT,
} from "./studio-field-anchor";

/**
 * The per-field deep-link anchor scheme (DECISIONS 0372) — the durable contract
 * Phase 3 leans on to route "use this as my logo" → Identity → Logo.
 */
describe("studio-field-anchor", () => {
  it("maps a namespaced key to a stable, selector-safe id", () => {
    expect(fieldAnchorId("identity.logo")).toBe("ain-fa--identity-logo");
    expect(fieldAnchorId("site.page_404")).toBe("ain-fa--site-page-404");
    // Idempotent shape: dots and underscores both collapse to hyphens.
    expect(fieldAnchorId("chrome.header.logo_size")).toBe("ain-fa--chrome-header-logo-size");
  });

  it("reads the requested field off the ?field= query axis", () => {
    expect(requestedFieldAnchor(`?${FIELD_ANCHOR_PARAM}=identity.logo`)).toBe("identity.logo");
    expect(requestedFieldAnchor("?thr=7")).toBeNull();
    expect(requestedFieldAnchor("")).toBeNull();
  });

  describe("focusStudioField", () => {
    beforeEach(() => {
      document.body.innerHTML = "";
    });

    it("a missing field asks collapsed cards to reveal it, so the retry can land", () => {
      const asked: string[] = [];
      const listen = (e: Event) => asked.push(String((e as CustomEvent<string>).detail));
      window.addEventListener(REVEAL_FIELD_EVENT, listen);
      expect(focusStudioField("identity.logo")).toBe(false);
      window.removeEventListener(REVEAL_FIELD_EVENT, listen);
      expect(asked).toEqual(["identity.logo"]);
    });

    it("finds an anchored field and reports a hit", () => {
      const wrap = document.createElement("div");
      wrap.id = fieldAnchorId("identity.logo");
      const input = document.createElement("input");
      wrap.appendChild(input);
      document.body.appendChild(wrap);
      expect(focusStudioField("identity.logo", document)).toBe(true);
    });

    it("is a no-op miss when the field isn't mounted yet", () => {
      expect(focusStudioField("identity.logo", document)).toBe(false);
    });
  });
});

describe("takeRequestedFieldAnchor", () => {
  it("returns the boot ?field= once, after url-sync has dropped it", async () => {
    window.history.replaceState(null, "", "/atelier/checks/node/5?field=meta.description");
    vi.resetModules();
    const mod = await import("./studio-field-anchor");
    // url-sync canonicalises the address bar before the studio mounts.
    window.history.replaceState(null, "", "/atelier/checks/node/5");
    expect(mod.takeRequestedFieldAnchor()).toBe("meta.description");
    expect(mod.takeRequestedFieldAnchor()).toBeNull();
  });

  it("prefers the live ?field=", async () => {
    window.history.replaceState(null, "", "/atelier/checks/node/5?field=title");
    vi.resetModules();
    const mod = await import("./studio-field-anchor");
    expect(mod.takeRequestedFieldAnchor()).toBe("title");
    window.history.replaceState(null, "", "/atelier/checks/node/5");
  });

  it("hands an in-place hop's request to the next studio, once", async () => {
    window.history.replaceState(null, "", "/atelier/content/node/5");
    vi.resetModules();
    const mod = await import("./studio-field-anchor");
    expect(mod.takeRequestedFieldAnchor()).toBeNull();
    mod.requestStudioField("menus.footer");
    expect(mod.takeRequestedFieldAnchor()).toBe("menus.footer");
    expect(mod.takeRequestedFieldAnchor()).toBeNull();
  });
});
