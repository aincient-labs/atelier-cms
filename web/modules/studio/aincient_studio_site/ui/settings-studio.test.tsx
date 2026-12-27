// @vitest-environment jsdom
/**
 * The Settings studio's brand fonts (DECISIONS 0663): where each font stands,
 * and another try for one that did not arrive.
 */

import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen } from "@testing-library/react";

vi.mock("@console/sdk", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@console/sdk")>()),
  useConsoleChat: () => ({ activeThread: () => ({ remoteId: null }) }),
  offerWrapup: () => {},
  reloadChromePreview: () => {},
}));

import { resetChromeDraft } from "@console/sdk";
import { SettingsStudio } from "./settings-studio";

const manifest = (fonts: unknown[]) => ({
  chrome: { header: {}, footer: {} },
  registry: { header: [], footer: [] },
  identity: {
    guidelines: { name: "", tagline: "", description: "", tone: "", imagery_style: "", imagery_avoid: "" },
    footer_note: "",
    logo: "",
    favicon: "",
    site: { mail: "", front: "", page_403: "", page_404: "" },
  },
  privacy: { fonts, banner_active: false },
  menus: { main: [], footer: [] },
});

let served: unknown;
let retried: unknown;

beforeEach(() => {
  vi.stubGlobal(
    "fetch",
    vi.fn(async (input: RequestInfo | URL) => {
      const url = String(input);
      const body = url.endsWith("/chrome/manifest") ? served : url.endsWith("/chrome/fonts/retry") ? retried : undefined;
      return new Response(JSON.stringify(body ?? {}), { status: body !== undefined ? 200 : 404 });
    }),
  );
});

afterEach(() => {
  cleanup();
  resetChromeDraft();
  vi.unstubAllGlobals();
});

describe("SettingsStudio brand fonts", () => {
  it("lists each font and offers nothing when all are there", async () => {
    served = manifest([
      { name: "Lora", state: "bundled", reason: "" },
      { name: "Oswald", state: "downloaded", reason: "" },
    ]);
    render(<SettingsStudio onClose={() => {}} />);
    expect((await screen.findByText("Lora")).parentElement!.textContent).toContain("Ships with Atelier");
    expect(screen.getByText("Oswald").parentElement!.textContent).toContain("Downloaded to this site");
    expect(screen.queryByRole("button", { name: "Try again" })).toBeNull();
    expect(screen.getByText(/No consent banner/)).toBeTruthy();
  });

  it("says why a font is missing and tries again", async () => {
    served = manifest([{ name: "Oswald", state: "failed", reason: "“Oswald” could not be downloaded." }]);
    retried = { privacy: { fonts: [{ name: "Oswald", state: "downloaded", reason: "" }], banner_active: false } };
    render(<SettingsStudio onClose={() => {}} />);
    expect(await screen.findByText(/could not be downloaded/)).toBeTruthy();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(await screen.findByText("Downloaded to this site")).toBeTruthy();
    expect(screen.queryByText(/could not be downloaded/)).toBeNull();
  });
});
