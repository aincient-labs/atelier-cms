// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";

const store = vi.hoisted(() => ({ drafts: [] as { draft: number; reason: string }[], read: vi.fn() }));
vi.mock("./page-state", () => ({
  subscribeSharedDraft: () => () => undefined,
  getLockedDraftCount: () => store.drafts.length,
  getPageLang: () => null,
  getPageNode: () => "8",
  listLockedDrafts: async () => store.drafts,
  readLockedDraft: store.read,
}));
import { LockedDrafts, viewLockedDrafts } from "./locked-drafts";

beforeEach(() => {
  store.drafts = [{ draft: 5, reason: "Locked by Ana: Redo" }, { draft: 3, reason: "Locked by Ben." }];
  store.read.mockReset().mockImplementation(async (draft: number) => ({ draft, reason: "", document: {}, changes: [{ label: "Page title", text: `Title ${draft}` }, { label: "Section order", text: "" }] }));
  vi.stubGlobal("fetch", vi.fn(async () => new Response("<p>page</p>")));
});
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

it("shows what was never saved, and the page as it was", async () => {
  render(<LockedDrafts />);
  expect(screen.queryByRole("dialog")).toBeNull();
  act(() => viewLockedDrafts());
  expect(await screen.findByText("Title 5")).toBeTruthy();
  expect(await screen.findByTitle("The page as it was in this draft")).toBeTruthy();
  fireEvent.change(screen.getByLabelText("Draft"), { target: { value: "3" } });
  expect(await screen.findByText("Title 3")).toBeTruthy();
  fireEvent.click(screen.getAllByRole("button", { name: "Close" })[0]);
  expect(screen.queryByRole("dialog")).toBeNull();
});

it("opens on the draft it was asked for", async () => {
  render(<LockedDrafts />);
  act(() => viewLockedDrafts(3));
  expect(await screen.findByText("Title 3")).toBeTruthy();
});

it("keeps the texts when the page can not be drawn, and says when there is nothing", async () => {
  vi.stubGlobal("fetch", vi.fn(async () => new Response("", { status: 500 })));
  render(<LockedDrafts />);
  act(() => viewLockedDrafts());
  expect(await screen.findByText("Title 5")).toBeTruthy();
  expect(screen.queryByRole("alert")).toBeNull();
  cleanup();
  store.drafts = [];
  render(<LockedDrafts />);
  act(() => viewLockedDrafts());
  await waitFor(() => expect(screen.getByRole("dialog").textContent).toContain("no locked draft"));
});
