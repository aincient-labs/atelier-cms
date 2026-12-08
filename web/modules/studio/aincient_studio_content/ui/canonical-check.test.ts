import { describe, expect, it } from "vitest";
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
  const respond = (status: number) => (async () => new Response(null, { status })) as unknown as typeof fetch;

  it("reports a 404 as missing", async () => {
    expect(await checkCanonicalTarget("/nope", undefined, respond(404))).toBe("missing");
  });

  it("reports a found page as elsewhere", async () => {
    expect(await checkCanonicalTarget("/about", undefined, respond(200))).toBe("elsewhere");
  });

  it("never claims missing when the request fails", async () => {
    const fail = (async () => {
      throw new TypeError("offline");
    }) as unknown as typeof fetch;
    expect(await checkCanonicalTarget("/about", undefined, fail)).toBe("elsewhere");
  });
});
