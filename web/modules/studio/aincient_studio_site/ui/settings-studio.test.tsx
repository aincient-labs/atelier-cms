// @vitest-environment jsdom
/**
 * The Settings studio's font-delivery status line.
 *
 * The line must tell the truth about the consent banner: Google delivery shows
 * one only when some brand font does not ship with Atelier. A brand made only of
 * bundled fonts (e.g. Playfair Display + Lora) is served from the site in every
 * mode, so promising a banner there was wrong.
 */

import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { cleanup, render, screen } from "@testing-library/react";

vi.mock("@console/sdk", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@console/sdk")>()),
  useConsoleChat: () => ({ activeThread: () => ({ remoteId: null }) }),
  offerWrapup: () => {},
  reloadChromePreview: () => {},
}));

import { resetChromeDraft } from "@console/sdk";
import { SettingsStudio } from "./settings-studio";

const manifest = (font_delivery: string, remote_fonts?: boolean) => ({
  chrome: { header: {}, footer: {} },
  registry: { header: [], footer: [] },
  identity: {
    guidelines: { name: "", tagline: "", description: "", tone: "", imagery_style: "", imagery_avoid: "" },
    footer_note: "",
    logo: "",
    favicon: "",
    site: { mail: "", front: "", page_403: "", page_404: "" },
  },
  privacy: {
    font_delivery,
    options: ["selfhost", "google"],
    banner_active: false,
    ...(remote_fonts === undefined ? {} : { remote_fonts }),
  },
  menus: { main: [], footer: [] },
});

let served: unknown;

beforeEach(() => {
  vi.stubGlobal(
    "fetch",
    vi.fn(async (input: RequestInfo | URL) => {
      const ok = String(input).endsWith("/chrome/manifest");
      return { ok, status: ok ? 200 : 404, json: async () => (ok ? served : {}), text: async () => "" } as unknown as Response;
    }),
  );
});

afterEach(() => {
  cleanup();
  resetChromeDraft();
  vi.unstubAllGlobals();
});

const statusLine = async () => {
  await screen.findByText("Font delivery");
  return document.querySelector(".ain-globals__consent-status") as HTMLElement;
};

describe("SettingsStudio font delivery status", () => {
  it("promises a banner under Google delivery when a brand font loads from Google", async () => {
    served = manifest("google", true);
    render(<SettingsStudio onClose={() => {}} />);
    const line = await statusLine();
    expect(line.textContent).toContain("Consent banner shown");
    expect(line.dataset.active).toBe("true");
  });

  it("promises no banner under Google delivery when every brand font is bundled", async () => {
    served = manifest("google", false);
    render(<SettingsStudio onClose={() => {}} />);
    const line = await statusLine();
    expect(line.textContent).toContain("No consent banner — your brand fonts ship with Atelier");
    expect(line.dataset.active).toBeUndefined();
  });

  it("promises no banner under self-host", async () => {
    served = manifest("selfhost", true);
    render(<SettingsStudio onClose={() => {}} />);
    const line = await statusLine();
    expect(line.textContent).toContain("No consent banner — nothing third-party loads");
  });

  it("keeps the old reading for a backend without remote_fonts", async () => {
    served = manifest("google");
    render(<SettingsStudio onClose={() => {}} />);
    const line = await statusLine();
    expect(line.textContent).toContain("Consent banner shown");
  });
});
