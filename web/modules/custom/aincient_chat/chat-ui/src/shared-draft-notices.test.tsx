// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import type { DraftRefusal, DraftState } from "./draft-sync";
import type { Offer } from "./draft-ops";

const store = vi.hoisted(() => ({
  draft: null as DraftState | null,
  refusals: [] as DraftRefusal[],
  offers: [] as Offer[],
  chooseText: vi.fn(),
  title: "Home",
  pending: false,
  createSharedTranslation: vi.fn(async () => undefined),
  dismissDraftRefusal: vi.fn(),
  reopenSharedDraft: vi.fn(async () => undefined),
  replaceUnreadableDraft: vi.fn(async () => undefined),
  updateFromPage: vi.fn(async () => 2),
}));
vi.mock("./page-state", () => ({ ...store, subscribeSharedDraft: () => () => undefined, getSharedDraft: () => store.draft, getDraftRefusals: () => store.refusals, getOffers: () => store.offers, getPageDraft: () => null, sharedEditsPending: () => store.pending, hasTitle: () => store.title !== "", createSharedTranslation: store.createSharedTranslation }));
import { SharedDraftNotices, sharedDraftLine } from "./shared-draft-notices";

const state = (over: Partial<DraftState> = {}): DraftState => ({ status: "saved", reason: "", code: "", draft: 1, version: 1, page: "", ...over });
const failed = (message: string, updateHelps = false) => Object.assign(new Error(message), { updateHelps, notAsShown: false });
beforeEach(() => {
  store.draft = state();
  store.refusals = [];
  store.title = "Home";
});
afterEach(cleanup);

it("is silent while all is well, and without a shared draft", () => {
  const { container, rerender } = render(<SharedDraftNotices recordError={null} onUpdated={() => undefined} />);
  expect(container.innerHTML).toBe("");
  store.draft = null;
  rerender(<SharedDraftNotices recordError={failed("x")} onUpdated={() => undefined} />);
  expect(container.innerHTML).toBe("");
});

it("says a draft was locked, and opens the current one on request", () => {
  store.draft = state({ status: "stopped", code: "locked", reason: "Locked by Ana." });
  render(<SharedDraftNotices recordError={null} onUpdated={() => undefined} />);
  expect(screen.getByRole("alert").textContent).toContain("Locked by Ana.");
  fireEvent.click(screen.getByRole("button", { name: "Open the current draft" }));
  expect(store.reopenSharedDraft).toHaveBeenCalled();
});

it("offers a new draft for one that cannot be read, and a reload after an update", () => {
  store.draft = state({ status: "stopped", code: "unreadable", reason: "Could not be converted." });
  const { rerender } = render(<SharedDraftNotices recordError={null} onUpdated={() => undefined} />);
  fireEvent.click(screen.getByRole("button", { name: "Start a new draft" }));
  expect(store.replaceUnreadableDraft).toHaveBeenCalled();
  store.draft = state({ status: "stopped", code: "format", reason: "Atelier was updated." });
  rerender(<SharedDraftNotices recordError={null} onUpdated={() => undefined} />);
  expect(screen.getByRole("button", { name: "Load the page again" })).toBeTruthy();
  expect(screen.queryByRole("button", { name: "Try again" })).toBeNull();
});

it("offers the missing translation", () => {
  store.draft = state({ status: "stopped", code: "unwritten", reason: "Not in German." });
  render(<SharedDraftNotices recordError={null} onUpdated={() => undefined} />);
  fireEvent.click(screen.getByRole("button", { name: "Create translation" }));
  expect(store.createSharedTranslation).toHaveBeenCalled();
});

it("shows the text of edits that got lost", () => {
  store.refusals = [{ reason: "Someone removed the part.", text: ["My words"] }, { reason: "Ana changed this in version 4.", text: [] }];
  render(<SharedDraftNotices recordError={null} onUpdated={() => undefined} />);
  const [lost, clash] = screen.getAllByRole("alert").map((n) => n.textContent);
  expect(lost).toContain("“My words”");
  expect(clash).toContain("Ana changed this in version 4.");
});

it("tells it of a page that was left too, with no draft open", () => {
  store.draft = null;
  store.refusals = [{ reason: "Locked by Ana.", text: ["Last words"], page: "About" }];
  render(<SharedDraftNotices recordError={null} onUpdated={() => undefined} />);
  expect(screen.getByRole("alert").textContent).toContain("On “About”: Locked by Ana. Not in the draft: “Last words”.");
  fireEvent.click(screen.getByRole("button", { name: "Dismiss" }));
  expect(store.dismissDraftRefusal).toHaveBeenCalledWith(store.refusals[0]);
});

it("does not call an emptied title shared", () => {
  store.title = "";
  expect(sharedDraftLine(state(), true)).toContain("needs a title");
});

it("offers Update from page only where that helps", async () => {
  const updated = vi.fn();
  const { rerender } = render(<SharedDraftNotices recordError={failed("Update from page is only named here.")} onUpdated={updated} />);
  expect(screen.queryByRole("button")).toBeNull();
  rerender(<SharedDraftNotices recordError={failed("Both changed the title.", true)} onUpdated={updated} />);
  fireEvent.click(screen.getByRole("button", { name: "Update from page" }));
  await waitFor(() => expect(updated).toHaveBeenCalledWith(2));
});

it("says in one line where the edits are", () => {
  expect(sharedDraftLine(state({ status: "saving" }), true)).toBe("Sharing your changes…");
  expect(sharedDraftLine(state(), true)).toContain("All changes shared");
  expect(sharedDraftLine(state(), false)).toBeNull();
  // A stopped draft may hold typed text that went nowhere: never "matches".
  expect(sharedDraftLine(state({ status: "stopped" }), false)).toContain("paused");
});

it("offers somebody else's text beside mine, and says that mine is not shared", () => {
  const offer = { path: "sections/@aaaa/props/text", theirs: "Theirs" };
  store.draft = { status: "refused", reason: "Choose.", code: "choose", draft: 1, version: 2, page: "" };
  store.refusals = [];
  store.offers = [offer];
  render(<SharedDraftNotices recordError={null} onUpdated={() => undefined} />);
  expect(screen.getAllByRole("alert")).toHaveLength(1);
  expect(screen.getByRole("alert").textContent).toContain("Yours is not shared until you choose. Theirs: “Theirs”");
  fireEvent.click(screen.getByRole("button", { name: "Keep mine" }));
  fireEvent.click(screen.getByRole("button", { name: "Use theirs" }));
  expect(store.chooseText.mock.calls).toEqual([[offer, true], [offer, false]]);
  store.offers = [];
});

it("tells whose text replaced mine, with mine to copy", () => {
  store.refusals = [
    { reason: "Ben replaced text you wrote, so it is no longer in the draft.", lead: "Your text:", text: ["Fresh bread daily."] },
    { reason: "The original is now:", lead: "", text: ["A page about the shop."] },
  ];
  store.offers = [{ path: "title", theirs: "Bakery", by: "Ben" }];
  render(<SharedDraftNotices recordError={null} onUpdated={() => undefined} />);
  const said = screen.getAllByRole("alert").map((e) => e.textContent);
  expect(said.some((t) => t!.includes("no longer in the draft. Your text: “Fresh bread daily.”."))).toBe(true);
  expect(said.some((t) => t!.includes("The original is now: “A page about the shop.”."))).toBe(true);
  expect(said.some((t) => t!.includes("Ben changed this text while you did."))).toBe(true);
});

it("says in review that the last words are not in it, and where they go", () => {
  store.draft = state({ status: "stopped", code: "needs_review", reason: "Ana sent this page to review." });
  const { rerender } = render(<SharedDraftNotices recordError={null} onUpdated={() => undefined} />);
  expect(screen.getAllByRole("alert")[0].textContent).not.toContain("typed last");
  store.pending = true;
  rerender(<SharedDraftNotices key="again" recordError={null} onUpdated={() => undefined} />);
  expect(screen.getAllByRole("alert")[0].textContent).toContain("What you typed last is not in it yet.");
  store.pending = false;
});
