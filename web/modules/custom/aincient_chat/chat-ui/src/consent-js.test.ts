// @vitest-environment jsdom
/**
 * The public site's consent.js (aincient_pages/js/consent.js) activating a
 * gated analytics script (DECISIONS 0550).
 *
 * consent.js is plain vanilla JS, not part of the console bundle; this loads
 * the shipped file as text and runs it against a jsdom page. The contract: an
 * inert <script type="text/plain" data-consent="analytics"> stays inert until
 * the visitor accepts, and the live script it becomes gets its src from data-src
 * and keeps every attribute the provider reads (data-*, defer), minus type,
 * data-consent and data-src.
 */

import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { afterEach, describe, expect, it } from "vitest";

const SOURCE = readFileSync(resolve(__dirname, "../../../aincient_pages/js/consent.js"), "utf8");
const COOKIE = "aincient_consent_test";

function page(cookieState: Record<string, unknown> | null) {
  document.cookie = `${COOKIE}=; Max-Age=0; Path=/`;
  if (cookieState) {
    document.cookie = `${COOKIE}=${encodeURIComponent(JSON.stringify(cookieState))}; Path=/`;
  }
  document.head.innerHTML = `
    <script type="application/json" id="aincient-consent-config">${JSON.stringify({
      cookie: COOKIE,
      categories: [
        { id: "necessary", label: "Necessary", required: true, active: true, desc: "" },
        { id: "analytics", label: "Analytics", required: false, active: true, desc: "" },
      ],
    })}</script>
    <script type="text/plain" data-consent="analytics" data-src="https://stats.example.com/script.js" data-website-id="4f8e2c1a-1b2c-4d3e-8f90-123456789abc" data-domains="example.com"></script>`;
  document.body.innerHTML = "";
  // jsdom has readyState "complete" here, so consent.js boots synchronously.
  new Function(SOURCE)();
}

function analyticsScripts() {
  return Array.from(document.head.querySelectorAll("script")).filter((s) =>
    (s.getAttribute("src") ?? s.getAttribute("data-src") ?? "").startsWith("https://stats."));
}

afterEach(() => {
  document.cookie = `${COOKIE}=; Max-Age=0; Path=/`;
});

describe("consent.js · gated analytics script", () => {
  it("stays inert until the visitor decides, and the banner shows", () => {
    page(null);
    const [s] = analyticsScripts();
    expect(s.getAttribute("type")).toBe("text/plain");
    expect(s.hasAttribute("src")).toBe(false);
    expect(document.querySelector(".aincient-consent")).not.toBeNull();
  });

  it("stays inert when the visitor declined analytics", () => {
    page({ v: 1, analytics: false });
    expect(analyticsScripts()[0].getAttribute("type")).toBe("text/plain");
  });

  it("goes live after Accept all, keeping src and every data-* attribute", () => {
    page(null);
    const accept = Array.from(document.querySelectorAll("button")).find((b) => b.textContent === "Accept all");
    accept!.click();
    const [s] = analyticsScripts();
    expect(s.hasAttribute("type")).toBe(false);
    expect(s.hasAttribute("data-consent")).toBe(false);
    expect(s.hasAttribute("data-src")).toBe(false);
    expect(s.getAttribute("data-website-id")).toBe("4f8e2c1a-1b2c-4d3e-8f90-123456789abc");
    expect(s.getAttribute("data-domains")).toBe("example.com");
    expect(s.getAttribute("src")).toBe("https://stats.example.com/script.js");
  });

  it("goes live on load when consent was given earlier", () => {
    page({ v: 1, analytics: true });
    const [s] = analyticsScripts();
    expect(s.hasAttribute("type")).toBe(false);
    expect(s.getAttribute("data-website-id")).toBe("4f8e2c1a-1b2c-4d3e-8f90-123456789abc");
  });
});
