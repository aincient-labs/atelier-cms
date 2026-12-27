// @vitest-environment jsdom
/**
 * The Analytics section (bring-your-own analytics, DECISIONS 0550), against a
 * mocked backend.
 *
 * The contract: nothing renders without access (403); the chosen provider's
 * fields show; Save posts `{settings}` with the CSRF header and adopts the
 * reply; per-field errors from a 422 show under their field; the consent
 * waiver is offered for cookieless providers only, never Matomo; a frozen
 * site is told to freeze again.
 */

import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { AnalyticsSection, type AnalyticsSettings } from "./analytics-section";

const empty = (): AnalyticsSettings => ({
  provider: "none",
  waive_consent: false,
  umami: { script_url: "", website_id: "" },
  plausible: { domain: "", script_url: "" },
  matomo: { url: "", site_id: "" },
  google: { measurement_id: "" },
  posthog: { api_key: "", host: "" },
  custom: { script_url: "", attributes: [] },
});

const state = (settings: AnalyticsSettings, frozen = false) => ({
  settings,
  providers: { umami: "Umami", plausible: "Plausible", matomo: "Matomo", google: "Google Analytics", posthog: "PostHog", custom: "Custom" },
  waivable: ["umami", "plausible", "custom"],
  plausible_default_script: "https://plausible.io/js/script.js",
  max_attributes: 8,
  frozen,
});

type Call = { path: string; init?: RequestInit };
let calls: Call[] = [];
let routes: Record<string, (body: unknown) => { status?: number; json?: unknown; text?: string }>;

function response(status: number, json: unknown, text = ""): Response {
  return new Response(json === undefined ? text : JSON.stringify(json), { status });
}

beforeEach(() => {
  calls = [];
  (window as unknown as { aincientChat: unknown }).aincientChat = { csrfTokenUrl: "/session/token" };
  routes = { "/session/token": () => ({ text: "tok" }) };
  vi.stubGlobal(
    "fetch",
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const path = String(input).replace(/^\/atelier/, "");
      calls.push({ path, init });
      const responder = routes[path];
      if (!responder) return response(404, { ok: false });
      const body = init?.body ? JSON.parse(String(init.body)) : undefined;
      const { status = 200, json, text } = responder(body);
      return response(status, json, text);
    }),
  );
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe("AnalyticsSection", () => {
  it("renders nothing without access", async () => {
    routes["/analytics"] = () => ({ status: 403, json: {} });
    render(<AnalyticsSection />);
    await waitFor(() => expect(calls).toHaveLength(1));
    expect(screen.queryByTestId("analytics-section")).toBeNull();
  });

  it("shows the chosen provider's fields and saves them with the CSRF header", async () => {
    routes["/analytics"] = () => ({ json: state(empty()) });
    let posted: unknown = null;
    routes["/analytics/save"] = (body) => {
      posted = body;
      const s = (body as { settings: AnalyticsSettings }).settings;
      return { json: { ok: true, ...state(s) } };
    };
    render(<AnalyticsSection />);
    fireEvent.change(await screen.findByLabelText("Provider"), { target: { value: "umami" } });
    fireEvent.change(screen.getByLabelText("Script URL"), { target: { value: "https://cloud.umami.is/script.js" } });
    fireEvent.change(screen.getByLabelText("Website ID"), { target: { value: "4f8e2c1a-1b2c-4d3e-8f90-123456789abc" } });
    fireEvent.click(screen.getByText("Save analytics"));
    await screen.findByText("Analytics saved.");
    const save = calls.find((c) => c.path === "/analytics/save")!;
    expect(new Headers(save.init!.headers).get("X-CSRF-Token")).toBe("tok");
    expect((posted as { settings: AnalyticsSettings }).settings).toMatchObject({
      provider: "umami",
      umami: { script_url: "https://cloud.umami.is/script.js", website_id: "4f8e2c1a-1b2c-4d3e-8f90-123456789abc" },
    });
  });

  it("says when the settings could not be loaded, and when a save has no answer", async () => {
    routes["/analytics"] = () => ({ status: 500 });
    render(<AnalyticsSection />);
    expect((await screen.findByRole("alert")).textContent).toContain("could not be loaded");
    routes["/analytics"] = () => ({ json: state(empty()) });
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    fireEvent.change(await screen.findByLabelText("Provider"), { target: { value: "umami" } });
    routes["/analytics/save"] = () => {
      throw new TypeError("Failed to fetch");
    };
    fireEvent.click(screen.getByText("Save analytics"));
    await screen.findByText(/may have been saved/);
  });

  it("shows a 422's per-field error under its field", async () => {
    routes["/analytics"] = () => ({ json: state(empty()) });
    routes["/analytics/save"] = () => ({
      status: 422,
      json: { ok: false, error: "Some fields need fixing.", errors: { "matomo.site_id": "The site ID is a whole number, like 1." }, ...state(empty()) },
    });
    render(<AnalyticsSection />);
    fireEvent.change(await screen.findByLabelText("Provider"), { target: { value: "matomo" } });
    fireEvent.change(screen.getByLabelText("Site ID"), { target: { value: "abc" } });
    fireEvent.click(screen.getByText("Save analytics"));
    expect(await screen.findByText(/The site ID is a whole number/)).not.toBeNull();
    expect(screen.getByLabelText("Site ID").getAttribute("aria-invalid")).toBe("true");
  });

  it("offers the consent waiver for cookieless providers only", async () => {
    routes["/analytics"] = () => ({ json: state(empty()) });
    render(<AnalyticsSection />);
    fireEvent.change(await screen.findByLabelText("Provider"), { target: { value: "plausible" } });
    expect(screen.queryByText("Load without asking for consent")).not.toBeNull();
    fireEvent.change(screen.getByLabelText("Provider"), { target: { value: "matomo" } });
    expect(screen.queryByText("Load without asking for consent")).toBeNull();
    fireEvent.change(screen.getByLabelText("Provider"), { target: { value: "google" } });
    expect(screen.queryByText("Load without asking for consent")).toBeNull();
    expect(screen.getByLabelText("Measurement ID")).not.toBeNull();
    fireEvent.change(screen.getByLabelText("Provider"), { target: { value: "posthog" } });
    expect(screen.queryByText("Load without asking for consent")).toBeNull();
    expect(screen.getByLabelText("Project API key")).not.toBeNull();
    fireEvent.change(screen.getByLabelText("Provider"), { target: { value: "none" } });
    expect(screen.queryByText("Load without asking for consent")).toBeNull();
  });

  it("tells a frozen site to freeze again after saving", async () => {
    const saved = { ...empty(), provider: "plausible", plausible: { domain: "example.com", script_url: "" } };
    routes["/analytics"] = () => ({ json: state(empty(), true) });
    routes["/analytics/save"] = () => ({ json: { ok: true, ...state(saved, true) } });
    render(<AnalyticsSection />);
    fireEvent.change(await screen.findByLabelText("Provider"), { target: { value: "plausible" } });
    fireEvent.change(screen.getByLabelText("Domain"), { target: { value: "example.com" } });
    fireEvent.click(screen.getByText("Save analytics"));
    expect(await screen.findByText(/freeze a new one/)).not.toBeNull();
  });
});
