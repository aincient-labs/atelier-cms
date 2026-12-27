// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import { consoleNav, getPageDraft, getPageNode, setAuditNode, setPageDraft } from "@console/sdk";
import { ChecksStudio } from "./checks-studio";

const chat = vi.hoisted(() => ({ subscribe: () => () => undefined, activeThread: () => ({ remoteId: "" }) }));
const thread = vi.hoisted(() => ({ getState: () => ({ messages: [] }), append: () => undefined }));
/** The shell: what the studio told it, and the ways out it was asked about. */
const shell = vi.hoisted(() => ({ dirty: false, asked: 0 }));
vi.mock("@console/sdk", async (original) => ({
  ...(await original<object>()),
  setPageDirty: (d: boolean) => void (shell.dirty = d),
  guardedLeave: () => void shell.asked++,
}));
vi.mock("@console/aui", async (original) => ({
  ...(await original<object>()),
  useConsoleChat: () => chat,
  useConsoleThread: () => thread,
  useThreadState: () => false,
}));

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

it("a fix that is not saved is asked about before Checks is left", async () => {
  vi.stubGlobal("ResizeObserver", class { observe() {} unobserve() {} disconnect() {} });
  vi.stubGlobal("matchMedia", () => ({ matches: false, addEventListener() {}, removeEventListener() {} }));
  vi.stubGlobal("fetch", vi.fn(async (url: string) => {
    const path = String(url);
    const json = (v: unknown) => new Response(JSON.stringify(v), { status: 200 });
    if (path.includes("/report")) return json({ title: "Six", groups: [], findings: [], checks: [], summary: { pass: 0, warn: 0, fail: 0 } });
    if (path.includes("/page/6/schema")) return json({ node_id: 6, schema: { type: "landing", title: "Six", sections: [] }, base_vid: 1, can_edit: true });
    if (path.includes("/page/8/schema")) return new Response("{}", { status: 500 });
    if (path.includes("lock")) return json({ acquired: true, token: "t" });
    return json({ items: [] });
  }));
  document.body.append(Object.assign(document.createElement("div"), { id: "ain-studio-actions" }));
  consoleNav.adoptRoom({ kind: "audit", nid: 6, langcode: null });
  const view = render(<ChecksStudio onClose={() => undefined} />);
  act(() => setAuditNode("6"));
  await waitFor(() => expect(getPageNode()).toBe("6"));
  expect(shell.dirty).toBe(false);

  act(() => setPageDraft({ ...getPageDraft()!, title: "Fixed" }));
  expect(shell.dirty).toBe(true);
  fireEvent.click(screen.getByRole("button", { name: "Back to page list" }));
  expect(shell.asked).toBe(1);
  expect([consoleNav.room().kind, getPageDraft()!.title]).toEqual(["audit", "Fixed"]);

  // Another page is picked and cannot be opened: the first was given up already.
  act(() => setAuditNode("8"));
  await screen.findByText(/The page could not be opened/);
  expect(shell.dirty).toBe(false);

  view.unmount();
  expect(shell.dirty).toBe(false);
});
