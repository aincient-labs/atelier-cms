// @vitest-environment jsdom
/** What could not be loaded is neither empty nor "as saved" (0681). */
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";

vi.mock("@console/sdk", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@console/sdk")>()),
  useConsoleChat: () => ({ activeThread: () => ({ remoteId: null }) }),
}));

import { resetChromeDraft } from "@console/sdk";
import { GlobalsStudio } from "./globals-studio";
import { SettingsStudio } from "./settings-studio";
import { SnapshotsSection } from "./snapshots-section";

const chrome = {
  chrome: { header: {}, footer: {} },
  registry: { header: [], footer: [] },
  identity: { guidelines: {}, footer_note: "", logo: "", favicon: "", site: { mail: "", front: "", page_403: "", page_404: "" } },
  privacy: { fonts: [], banner_active: false },
  menus: { main: [], footer: [] },
};

let up: boolean;
let asked: string[];
beforeEach(() => {
  up = false;
  asked = [];
  vi.stubGlobal(
    "fetch",
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      asked.push(`${init?.method ?? "GET"} ${url.replace(/^.*\/atelier/, "")}`);
      if (!up) return new Response("", { status: 503 });
      if (url.endsWith("/chrome/manifest")) return new Response(JSON.stringify(chrome));
      if (url.endsWith("/snapshots")) return new Response(JSON.stringify({ serving: "live", snapshots: [] }));
      return new Response("{}", { status: 404 });
    }),
  );
});
afterEach(() => {
  cleanup();
  resetChromeDraft();
  vi.unstubAllGlobals();
});

describe.each([
  ["Settings", SettingsStudio, "The settings could not be loaded.", "Matches the saved settings"],
  ["Navigation", GlobalsStudio, "The navigation could not be loaded.", "Matches the saved chrome"],
] as const)("%s", (_, Studio, words, asSaved) => {
  it("does not claim to match what it never read", async () => {
    render(<Studio onClose={() => undefined} />);
    await screen.findByText(new RegExp(words));
    expect(screen.queryByText(asSaved)).toBeNull();
    up = true;
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    await screen.findByText(asSaved);
    expect(screen.queryByText(new RegExp(words))).toBeNull();
  });
});

it("snapshots: what visitors see is not known, and nothing can be frozen", async () => {
  render(<SnapshotsSection />);
  await screen.findByText(/The snapshots could not be loaded/);
  expect(screen.queryByText(/Visitors see/)).toBeNull();
  expect((screen.getByRole("button", { name: /Freeze/ }) as HTMLButtonElement).disabled).toBe(true);
});

it("a freeze without an answer: the list is read again", async () => {
  up = true;
  render(<SnapshotsSection />);
  await screen.findByText("Visitors see the live site.");
  const usual = vi.mocked(fetch).getMockImplementation()!;
  vi.mocked(fetch).mockImplementation(async (url, init) => {
    if (init?.method === "POST") throw new TypeError("line");
    return usual(url, init);
  });
  asked = [];
  fireEvent.click(screen.getByRole("button", { name: /Freeze/ }));
  await waitFor(() => expect(asked).toContain("GET /snapshots"));
  await screen.findByText(/It may be done all the same/);
});
