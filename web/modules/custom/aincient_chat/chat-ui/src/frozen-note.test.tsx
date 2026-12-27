// @vitest-environment jsdom
import { afterEach, expect, it, vi } from "vitest";
import { cleanup, render, screen, waitFor } from "@testing-library/react";
import { FrozenNote, snapshotsChanged } from "./frozen-note";

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

const serving = (body: unknown, status = 200) => vi.stubGlobal("fetch", vi.fn(async () => new Response(JSON.stringify(body), { status })));

it("says that visitors still see the frozen copy, and of when", async () => {
  serving({ serving: "20260928-0900", snapshots: [{ id: "20261001-0900", frozen_at: "2026-10-01T09:00:00Z" }, { id: "20260928-0900", frozen_at: "2026-09-28T09:00:00Z" }] });
  render(<FrozenNote />);
  const note = await screen.findByText(/Visitors still see the frozen copy of/);
  expect(note.textContent).toContain("28");
});

it.each([
  ["a live site", { serving: "live", snapshots: [] }, 200],
  ["no answer", { serving: "20260928-0900" }, 500],
])("says nothing for %s", async (_what, body, status) => {
  serving(body, status);
  const { container } = render(<FrozenNote />);
  await new Promise((resolve) => setTimeout(resolve, 20));
  expect(container.textContent).toBe("");
});

it("goes away when a new snapshot is made and shown, not when another old one is chosen", async () => {
  const [a, b, c] = ["2026-09-28", "2026-09-30", "2026-10-02"].map((day) => ({ id: day, frozen_at: `${day}T09:00:00Z` }));
  serving({ serving: a.id, snapshots: [b, a] });
  const { container } = render(<FrozenNote />);
  await screen.findByText(/28/);
  serving({ serving: b.id, snapshots: [b, a] });
  snapshotsChanged();
  await screen.findByText(/30/);
  serving({ serving: c.id, snapshots: [c, b, a] });
  snapshotsChanged();
  await waitFor(() => expect(container.textContent).toBe(""));
});

it("follows a snapshot that is made or chosen while it is shown", async () => {
  serving({ serving: "a", snapshots: [{ id: "a", frozen_at: "2026-09-28T09:00:00Z" }] });
  const { container } = render(<FrozenNote />);
  await screen.findByText(/28/);
  serving({ serving: "live", snapshots: [] });
  snapshotsChanged();
  await waitFor(() => expect(container.textContent).toBe(""));
});
