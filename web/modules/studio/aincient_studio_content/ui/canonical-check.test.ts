// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from "vitest";
import { canonicalTarget, checkCanonicalTarget } from "./canonical-check";

const O = "https://example.test";

describe("canonicalTarget", () => {
  it("ignores a blank value", () => {
    expect(canonicalTarget("  ", "/about", O)).toBeNull();
  });

  it("ignores this page's own address, absolute or relative, with or without a trailing slash", () => {
    expect(canonicalTarget("/about", "/about", O)).toBeNull();
    expect(canonicalTarget("/about/", "/about", O)).toBeNull();
    expect(canonicalTarget(`${O}/about`, "/about", O)).toBeNull();
  });

  it("ignores another site (pointing at an original elsewhere is the field's purpose)", () => {
    expect(canonicalTarget("https://other.test/post", "/about", O)).toBeNull();
  });

  it("returns the same-site path when it differs from this page (the #41 case)", () => {
    expect(canonicalTarget("/section/page", "/page", O)).toBe("/section/page");
    expect(canonicalTarget(`${O}/section/page/`, "/page", O)).toBe("/section/page");
    expect(canonicalTarget("section/page", "/page", O)).toBe("/section/page");
  });

  it("still returns the path for an unpublished page with no address yet", () => {
    expect(canonicalTarget("/elsewhere", null, O)).toBe("/elsewhere");
  });
});

describe("checkCanonicalTarget", () => {
  const respond = (answer: () => Promise<Response>) => vi.stubGlobal("fetch", vi.fn(answer));
  afterEach(() => vi.unstubAllGlobals());

  it("reports a 404 as missing", async () => {
    respond(async () => new Response(null, { status: 404 }));
    expect(await checkCanonicalTarget("/nope")).toBe("missing");
  });

  it("reports a found page as elsewhere", async () => {
    respond(async () => new Response(null, { status: 200 }));
    expect(await checkCanonicalTarget("/about")).toBe("elsewhere");
  });

  it("never claims missing when the request fails", async () => {
    respond(async () => {
      throw new TypeError("offline");
    });
    expect(await checkCanonicalTarget("/about")).toBe("elsewhere");
  });
});
