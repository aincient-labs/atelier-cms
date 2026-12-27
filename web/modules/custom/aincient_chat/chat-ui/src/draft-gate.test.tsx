// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import type { DraftProgress, PageSchema } from "./page-state";

const store = vi.hoisted(() => ({
  gate: null as DraftProgress | null,
  pass: vi.fn(async () => undefined),
  node: "7",
  shared: {} as object | null,
  progress: vi.fn(),
  start: vi.fn(async () => undefined),
  others: vi.fn(),
}));
vi.mock("./locked-drafts", () => ({ LockedDrafts: () => null, viewLockedDrafts: vi.fn() }));
vi.mock("./page-state", () => ({ subscribeSharedDraft: () => () => undefined, getDraftGate: () => store.gate, passDraftGate: store.pass, getPageNode: () => store.node, getPageLang: () => "en", getSharedDraft: () => store.shared, pageDraftProgress: store.progress, startNewPageDraft: store.start, othersInPageDraft: store.others }));
import { ago, DraftGate, gateTitle, useDiscardDraft, useRevertField } from "./draft-gate";

const ana = { name: "Ana", agent: false, you: false, last: Date.now() / 1000 - 7200, live: false };
beforeEach(() => {
  vi.clearAllMocks();
  store.node = "7";
  store.shared = {};
  store.gate = { active: { draft: 1, unrecorded: true, people: [ana] }, locked: 2, may_start_new: true, owners: [] };
});
afterEach(cleanup);

it("names who is working now, or says work is waiting", () => {
  expect(gateTitle([ana])).toBe("This page has work in progress");
  expect(gateTitle([{ ...ana, live: true }])).toBe("Ana is working on this page");
  expect(gateTitle([{ ...ana, live: true }, { ...ana, name: "Ben", agent: true, live: true }, { ...ana, you: true, live: true }])).toBe("Ana and Ben’s assistant are working on this page");
  expect([ago(30), ago(7200), ago(86400)]).toEqual(["1 minute ago", "2 hours ago", "yesterday"]);
});

it("shows the draft and opens it", async () => {
  render(<DraftGate onLeave={() => undefined} />);
  const text = screen.getByRole("dialog").textContent!;
  expect(text).toContain("Ana: last change 2 hours ago");
  expect(text).toContain("2 earlier, locked drafts");
  fireEvent.click(screen.getByRole("button", { name: "Open the draft" }));
  await waitFor(() => expect(store.pass).toHaveBeenCalledWith({ startNew: false, reason: "" }));
});

it("asks also when nobody could tell who is in the draft", () => {
  store.gate = { active: { draft: 0, unrecorded: true, people: [] }, locked: 0, may_start_new: false, owners: [], unknown: true };
  render(<DraftGate onLeave={() => undefined} />);
  expect(screen.getByRole("dialog").textContent).toContain("Couldn’t check who is working on this page");
  expect(screen.queryByRole("button", { name: "Start new…" })).toBeNull();
});

it("leaves on Back and on Escape", () => {
  const leave = vi.fn();
  render(<DraftGate onLeave={leave} />);
  fireEvent.click(screen.getByRole("button", { name: "Back to the list" }));
  fireEvent.keyDown(document.activeElement ?? document.body, { key: "Escape" });
  expect(leave).toHaveBeenCalledTimes(2);
});

it("asks once more before locking everybody out, with a reason", async () => {
  render(<DraftGate onLeave={() => undefined} />);
  fireEvent.click(screen.getByRole("button", { name: "Start new…" }));
  expect(store.pass).not.toHaveBeenCalled();
  fireEvent.change(screen.getByLabelText(/Reason/), { target: { value: " Redo " } });
  store.pass.mockRejectedValueOnce(new Error("Not allowed."));
  fireEvent.click(screen.getByRole("button", { name: "Lock it and start new" }));
  await waitFor(() => expect(store.pass).toHaveBeenCalledWith({ startNew: true, reason: "Redo" }));
  expect((await screen.findByRole("alert")).textContent).toContain("Not allowed.");
});

it("says who to ask without the permission", () => {
  store.gate = { ...store.gate!, may_start_new: false, owners: ["Bea", "Carl"] };
  render(<DraftGate onLeave={() => undefined} />);
  expect(screen.queryByRole("button", { name: "Start new…" })).toBeNull();
  expect(screen.getByRole("dialog").textContent).toContain("ask Bea or Carl");
});

/** A studio's Discard, and the dot beside one of its fields. */
function Studio({ onDiscard = vi.fn(), onError = vi.fn(), onRevert = vi.fn() }) {
  const discard = useDiscardDraft({ onDiscard, onError });
  const field = useRevertField(onError);
  return (
    <>
      <button onClick={discard.ask}>Discard all</button>
      <button onClick={() => field.revert("Text", { type: "page", title: "" } as PageSchema, onRevert)}>Dot</button>
      {discard.dialog}
      {field.dialog}
    </>
  );
}
const found = (over: object = {}) => ({ active: { draft: 1, unrecorded: true, people: [ana, { ...ana, name: "Me", you: true }] }, locked: 0, may_start_new: true, owners: [], ask: true, ...over });
const press = (name: string) => fireEvent.click(screen.getByRole("button", { name }));

it("discards after one yes when the draft holds only my work", async () => {
  store.progress.mockResolvedValue(found({ ask: false }));
  const onDiscard = vi.fn();
  render(<Studio onDiscard={onDiscard} />);
  press("Discard all");
  await screen.findByRole("dialog");
  expect(onDiscard).not.toHaveBeenCalled();
  press("Discard");
  expect(onDiscard).toHaveBeenCalledOnce();
});

it("locks the draft instead when somebody else's work is in it, and names them", async () => {
  store.progress.mockResolvedValue(found());
  const onDiscard = vi.fn();
  render(<Studio onDiscard={onDiscard} />);
  press("Discard all");
  expect((await screen.findByRole("dialog")).textContent).toContain("changes by Ana.");
  press("Lock it and start new");
  await waitFor(() => expect(store.start).toHaveBeenCalledOnce());
  await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
  expect(onDiscard).not.toHaveBeenCalled();
});

it("does not discard others' work without the permission, or when it could not ask", async () => {
  store.progress.mockResolvedValue(found({ may_start_new: false, owners: ["Bea"] }));
  const [onDiscard, onError] = [vi.fn(), vi.fn()];
  render(<Studio onDiscard={onDiscard} onError={onError} />);
  press("Discard all");
  expect((await screen.findByRole("dialog")).textContent).toContain("ask Bea");
  press("Back");
  store.progress.mockRejectedValue(new Error("Offline."));
  press("Discard all");
  await waitFor(() => expect(onError.mock.calls[0][0]).toContain("nothing was discarded: Offline."));
  expect(onDiscard).not.toHaveBeenCalled();
});

it("puts a field back at once when only I changed it, or without a shared draft", async () => {
  store.others.mockResolvedValue(null);
  const onRevert = vi.fn();
  render(<Studio onRevert={onRevert} />);
  press("Dot");
  await waitFor(() => expect(onRevert).toHaveBeenCalledOnce());
  store.shared = null;
  press("Dot");
  expect(onRevert).toHaveBeenCalledTimes(2);
  expect(store.others).toHaveBeenCalledOnce();
});

it("asks before a field goes back that somebody else worked in", async () => {
  store.others.mockResolvedValue(["Ana", "Ben’s assistant"]);
  const onRevert = vi.fn();
  render(<Studio onRevert={onRevert} />);
  press("Dot");
  const text = (await screen.findByRole("dialog")).textContent;
  expect(text).toContain("Put “Text” back to the saved version?");
  expect(text).toContain("Ana and Ben’s assistant also worked in this draft");
  press("Keep it");
  expect(onRevert).not.toHaveBeenCalled();
  press("Dot");
  await screen.findByRole("dialog");
  press("Put it back");
  expect(onRevert).toHaveBeenCalledOnce();
});

it("asks nothing about a page that was left meanwhile", async () => {
  store.others.mockResolvedValue(["Ana"]);
  store.progress.mockResolvedValue(found());
  const onRevert = vi.fn();
  render(<Studio onRevert={onRevert} />);
  press("Dot");
  press("Discard all");
  store.node = "8";
  await new Promise((r) => setTimeout(r));
  expect(screen.queryByRole("dialog")).toBeNull();
  expect(onRevert).not.toHaveBeenCalled();
});
