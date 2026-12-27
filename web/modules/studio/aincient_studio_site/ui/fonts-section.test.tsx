// @vitest-environment jsdom
/** "Never from Google" is not true yet for a site that still shows a copy frozen before 0.45.0. */
import { cleanup, render, screen, waitFor } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import { snapshotsChanged } from "@console/sdk";
import { FontsSection } from "./fonts-section";

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});
const serving = (body: unknown) => vi.stubGlobal("fetch", vi.fn(async () => new Response(JSON.stringify(body), { status: 200 })));
const old = { id: "a", frozen_at: null, google_fonts: true };
const now = { id: "b", frozen_at: null, google_fonts: false };

it("says so, until a new copy is shown", async () => {
  serving({ serving: "a", snapshots: [old] });
  render(<FontsSection privacy={{ fonts: [], banner_active: false }} />);
  await screen.findByText(/it can load fonts from Google/);
  serving({ serving: "b", snapshots: [now, old] });
  snapshotsChanged();
  await waitFor(() => expect(screen.queryByText(/it can load fonts from Google/)).toBeNull());
});

it("says nothing about an old copy that nobody sees", async () => {
  serving({ serving: "live", snapshots: [old] });
  render(<FontsSection privacy={{ fonts: [], banner_active: false }} />);
  await new Promise((resolve) => setTimeout(resolve, 20));
  expect(screen.queryByText(/it can load fonts from Google/)).toBeNull();
});
