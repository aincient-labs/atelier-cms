// @vitest-environment jsdom
/**
 * The page lifecycle bar (DECISIONS 0454), rendered: the state chip, Save draft,
 * one primary and the grouped menu. One menu is OPENED in this file, on
 * purpose — jsdom stops toggling a second Radix DropdownMenu (kit/menu.test.tsx).
 */

import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { PageLifecycleBar, type Outcome, type PageLifecycleBarProps } from "./page-lifecycle-bar";
import type { GoingLive, Moderation, Transition } from "./page-state";

beforeAll(() => {
  globalThis.ResizeObserver ??= class {
    observe() {}
    unobserve() {}
    disconnect() {}
  } as unknown as typeof ResizeObserver;
});

let root: HTMLElement;
beforeEach(() => {
  root = document.createElement("div");
  root.id = "aincient-chat-root";
  document.body.appendChild(root);
});
afterEach(() => {
  cleanup();
  root.remove();
});

const tr = (id: string, label: string, to: string, to_label: string, weight: number, to_weight: number, flags: Partial<Transition> = {}): Transition => ({
  id, label, to, to_label, weight, to_weight, to_published: false, to_default_revision: false, ...flags,
});

const SUBMIT = tr("submit_for_review", "Submit for review", "needs_review", "Needs review", 1, 1);
const PUBLISH = tr("publish", "Publish", "published", "Published", 4, 2, { to_published: true, to_default_revision: true });
const APPROVE = tr("approve", "Approve", "published", "Published", 2, 2, { to_published: true, to_default_revision: true });
const REJECT = tr("reject", "Take back to draft", "draft", "Draft", 3, 0);
const ARCHIVE = tr("archive", "Archive", "archived", "Archived", 5, 3, { to_default_revision: true });

const mod = (over: Partial<Moderation>): Moderation => ({
  state: "draft", stateLabel: "Draft", stateWeight: 0, statePublished: false,
  hasPendingDraft: false, canEdit: true, transitions: [], baseVid: 7, ...over,
});

const LIST: GoingLive = { first: false, changes: [{ label: "Page title", text: "New", by: ["Ben", "Your assistant"] }], others: ["Cleo"], shown: { vid: 7 } };

/** Say yes in the step every way forward goes through. */
const yes = async (verb: string) => {
  const dialog = await screen.findByRole("dialog", { name: `${verb}?` });
  const button = within(dialog).getByRole("button", { name: verb }) as HTMLButtonElement;
  await vi.waitFor(() => expect(button.disabled).toBe(false));
  await act(async () => void fireEvent.click(button));
};

const renderBar = (over: Partial<PageLifecycleBarProps>) => {
  const props: PageLifecycleBarProps = {
    moderation: mod({}),
    doc: "page:5",
    dirty: false,
    busy: false,
    canWrite: true,
    onDiscard: vi.fn(),
    onSaveDraft: vi.fn(),
    compare: vi.fn(async () => LIST),
    onPublish: vi.fn(async () => {}),
    onTransition: vi.fn(async () => {}),
    ...over,
  };
  const { rerender } = render(<PageLifecycleBar {...props} />, { container: root });
  return Object.assign(props, { show: (next: Partial<PageLifecycleBarProps>) => rerender(<PageLifecycleBar {...props} {...next} />) });
};

it("names the front page before it is taken offline", () => {
  renderBar({ moderation: mod({ state: "published", statePublished: true, frontPage: true, transitions: [ARCHIVE] }) });
  fireEvent.keyDown(screen.getByRole("button", { name: /Move to/ }), { key: "Enter" });
  fireEvent.click(screen.getByRole("menuitem", { name: /Archive/ }));
  expect(screen.getByRole("dialog").textContent).toContain("This is your front page.");
});

describe("PageLifecycleBar", () => {
  it("shows the state, Save draft and Publish on a dirty draft — and Discard only while dirty", async () => {
    const props = renderBar({ moderation: mod({ transitions: [SUBMIT, PUBLISH] }), dirty: true });
    const bar = screen.getByTestId("page-lifecycle");
    expect(within(bar).getByText("Draft")).toBeTruthy();
    expect(within(bar).getByText(/unsaved changes/)).toBeTruthy();
    fireEvent.click(screen.getByRole("button", { name: "Discard" }));
    expect(props.onDiscard).toHaveBeenCalledOnce();
    fireEvent.click(screen.getByRole("button", { name: "Publish" }));
    expect(props.onPublish).not.toHaveBeenCalled();
    await yes("Publish");
    expect(props.onPublish).toHaveBeenCalledExactlyOnceWith({ vid: 7 });
    expect(screen.getByRole("button", { name: "More workflow actions" })).toBeTruthy();
  });

  it("offers the earlier versions, also where nothing else is left to do", () => {
    renderBar({ moderation: mod({ transitions: [] }), onEarlier: vi.fn() });
    expect(screen.getByRole("button", { name: /More/ })).toBeTruthy();
    cleanup();
    renderBar({ moderation: mod({ transitions: [] }), onEarlier: vi.fn(), isNew: true });
    expect(screen.queryByRole("button", { name: /More/ })).toBeNull();
  });

  it("keeps every control in place but off while somebody else's pen is tied", () => {
    renderBar({ moderation: mod({ transitions: [SUBMIT, PUBLISH, APPROVE] }), dirty: true, paused: true });
    const buttons = screen.getAllByRole("button") as HTMLButtonElement[];
    expect(buttons.map((b) => b.getAttribute("aria-label") ?? b.textContent)).toEqual(["Discard", "Save draft", "Approve & publish", "More workflow actions"]);
    // The menu opens: "View locked drafts" only reads. Its steps are off.
    expect(buttons.map((b) => b.disabled)).toEqual([true, true, true, false]);
  });

  it("never offers Publish to an editor who can't go live from review (the Checks bug)", () => {
    renderBar({
      moderation: mod({ state: "needs_review", stateLabel: "Needs review", stateWeight: 1, transitions: [SUBMIT] }),
    });
    expect(screen.queryByRole("button", { name: "Publish" })).toBeNull();
    expect(screen.queryByRole("button", { name: /Approve/ })).toBeNull();
    expect(screen.getByText("Needs review")).toBeTruthy();
  });

  it("calls a reviewer's Approve as a transition, labelled as going live", async () => {
    const props = renderBar({
      moderation: mod({ state: "needs_review", stateLabel: "Needs review", stateWeight: 1, canEdit: false, transitions: [APPROVE] }),
      canWrite: false,
    });
    expect(screen.queryByRole("button", { name: "Save draft" })).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "Approve & publish" }));
    await yes("Approve & publish");
    expect(props.compare).toHaveBeenCalledWith({ saved: true });
    expect(props.onTransition).toHaveBeenCalledWith(APPROVE, { saveFirst: false, shown: { vid: 7 } });
  });

  it("calls a live page Live, and offers Archive behind a menu with a confirm", () => {
    const props = renderBar({
      moderation: mod({ state: "published", stateLabel: "Published", stateWeight: 2, statePublished: true, transitions: [ARCHIVE] }),
    });
    expect(screen.getByText("Live")).toBeTruthy();
    expect(screen.queryByRole("button", { name: "Publish" })).toBeNull();
    // jsdom has no PointerEvent: open the menu the keyboard way.
    fireEvent.keyDown(screen.getByRole("button", { name: /Move to/ }), { key: "Enter" });
    const item = screen.getByRole("menuitem", { name: /Archive/ });
    expect(item.classList.contains("ain-menu__item--danger")).toBe(true);
    fireEvent.click(item);
    // Not yet: a take-offline transition confirms first.
    expect(props.onTransition).not.toHaveBeenCalled();
    const dialog = screen.getByRole("dialog", { name: "Archive this page?" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Archive" }));
    expect(props.onTransition).toHaveBeenCalledWith(ARCHIVE, { saveFirst: false });
  });

  it("carries unsaved edits into Submit for review from Draft", async () => {
    const props = renderBar({ moderation: mod({ transitions: [SUBMIT] }), dirty: true });
    fireEvent.click(screen.getByRole("button", { name: "Submit for review" }));
    await yes("Submit for review");
    expect(props.compare).toHaveBeenCalledWith({ saved: false });
    expect(props.onTransition).toHaveBeenCalledWith(SUBMIT, { saveFirst: true, shown: { vid: 7 } });
  });

  it("never saves first from review — a save would move the page back to Draft", async () => {
    const props = renderBar({
      moderation: mod({ state: "needs_review", stateLabel: "Needs review", stateWeight: 1, transitions: [APPROVE, REJECT] }),
      dirty: true,
    });
    fireEvent.click(screen.getByRole("button", { name: "Approve & publish" }));
    await yes("Approve & publish");
    expect(props.onTransition).toHaveBeenCalledWith(APPROVE, { saveFirst: false, shown: { vid: 7 } });
  });

  it("shows what goes live and who changed it, and does nothing on Not yet", async () => {
    const props = renderBar({ moderation: mod({ transitions: [PUBLISH] }) });
    fireEvent.click(screen.getByRole("button", { name: "Publish" }));
    const dialog = screen.getByRole("dialog", { name: "Publish?" });
    // Nobody says yes to a list that is not there yet.
    expect((within(dialog).getByRole("button", { name: "Publish" }) as HTMLButtonElement).disabled).toBe(true);
    await within(dialog).findByText("Page title");
    expect(within(dialog).getByText("Ben, Your assistant")).toBeTruthy();
    expect(within(dialog).getByText("Also took part: Cleo")).toBeTruthy();
    fireEvent.click(within(dialog).getByRole("button", { name: "Not yet" }));
    expect(props.onPublish).not.toHaveBeenCalled();
  });

  it("closes the question when another document is opened", async () => {
    const props = renderBar({ moderation: mod({ transitions: [PUBLISH] }), dirty: true });
    fireEvent.click(screen.getByRole("button", { name: "Publish" }));
    await screen.findByText("New");
    props.show({ doc: "block:6" });
    expect(screen.queryByRole("dialog")).toBeNull();
    props.show({});
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(props.onPublish).not.toHaveBeenCalled();
  });

  it("says what goes away", async () => {
    renderBar({
      moderation: mod({ transitions: [PUBLISH] }),
      dirty: true,
      compare: vi.fn(async () => ({ ...LIST, changes: [{ label: "Text", text: "", gone: "Three.\n\nFour.", by: [] }] })),
    });
    fireEvent.click(screen.getByRole("button", { name: "Publish" }));
    expect(await screen.findByText(/Three\./)).toBeTruthy();
    expect(screen.getByText("Removed:")).toBeTruthy();
  });

  it("asks again with the new list when something changed meanwhile", async () => {
    const onPublish = vi.fn(async (): Promise<Outcome> => "changed");
    const props = renderBar({ moderation: mod({ transitions: [PUBLISH] }), onPublish });
    fireEvent.click(screen.getByRole("button", { name: "Publish" }));
    await yes("Publish");
    expect(await screen.findByText(/changed while you looked/)).toBeTruthy();
    expect(props.compare).toHaveBeenCalledTimes(2);
    onPublish.mockResolvedValue(undefined);
    await yes("Publish");
    expect(onPublish).toHaveBeenCalledTimes(2);
    await vi.waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
  });

  it("asks nothing when the list could not be read; the studio says why", async () => {
    const props = renderBar({ moderation: mod({ transitions: [PUBLISH] }), compare: vi.fn(async () => null) });
    fireEvent.click(screen.getByRole("button", { name: "Publish" }));
    await vi.waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(props.onPublish).not.toHaveBeenCalled();
  });
});
