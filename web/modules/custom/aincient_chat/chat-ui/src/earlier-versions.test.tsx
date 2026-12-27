// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";

const store = vi.hoisted(() => ({ state: { status: "saved" }, versions: [] as unknown[], read: vi.fn(), take: vi.fn() }));
vi.mock("./page-state", () => ({
  subscribeSharedDraft: () => () => undefined,
  getSharedDraft: () => store.state,
  getPageLang: () => null,
  getPageNode: () => "8",
  listVersions: async () => store.versions,
  readVersion: store.read,
  takeVersion: store.take,
}));
import { EarlierVersions, viewEarlierVersions } from "./earlier-versions";

const put = () => screen.getByRole<HTMLButtonElement>("button", { name: "Put this version into the draft" });

beforeEach(() => {
  store.state = { status: "saved" };
  store.versions = [
    { version: 12, saved: 1766000000, by: "Ana", state: "Published", what: "About us" },
    { version: 9, saved: 1765000000, by: "Ben", state: "Draft", what: "About" },
  ];
  store.read.mockReset().mockImplementation(async (version: number) => ({ version, seen: 4, document: {}, dropped: [], changes: version === 9 ? [] : [{ label: "Heading", text: `Text ${version}` }] }));
  store.take.mockReset().mockResolvedValue(undefined);
  vi.stubGlobal("fetch", vi.fn(async () => new Response("<p>page</p>")));
});
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

it("shows what a version changes, and puts it into the draft", async () => {
  render(<EarlierVersions />);
  expect(screen.queryByRole("dialog")).toBeNull();
  act(() => viewEarlierVersions());
  expect(await screen.findByText("Text 12")).toBeTruthy();
  expect(await screen.findByTitle("The page as it was in this version")).toBeTruthy();
  expect(screen.getByRole("option", { name: /Ana · Published · About us/ })).toBeTruthy();
  fireEvent.click(put());
  await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
  expect(store.take).toHaveBeenCalledWith(expect.objectContaining({ version: 12, seen: 4 }));
});

it("offers nothing where the version is what the draft holds, or somebody else writes", async () => {
  render(<EarlierVersions />);
  act(() => viewEarlierVersions());
  await screen.findByText("Text 12");
  fireEvent.change(screen.getByLabelText("Version"), { target: { value: "9" } });
  expect(await screen.findByText(/already says the same/)).toBeTruthy();
  expect(put().disabled).toBe(true);
  cleanup();
  store.state = { status: "watching" };
  render(<EarlierVersions />);
  act(() => viewEarlierVersions());
  await screen.findByText("Text 12");
  expect(put().disabled).toBe(true);
});

it("reads the version again when the draft changed meanwhile", async () => {
  store.take.mockRejectedValueOnce(new Error("The draft was changed since you looked."));
  render(<EarlierVersions />);
  act(() => viewEarlierVersions());
  await screen.findByText("Text 12");
  fireEvent.click(put());
  expect(await screen.findByText("The draft was changed since you looked.")).toBeTruthy();
  await waitFor(() => expect(store.read).toHaveBeenCalledTimes(2));
  await waitFor(() => expect(put().disabled).toBe(false));
});

it("says when there is none", async () => {
  store.versions = [];
  render(<EarlierVersions />);
  act(() => viewEarlierVersions());
  expect(await screen.findByText("This page has no earlier version yet.")).toBeTruthy();
});
