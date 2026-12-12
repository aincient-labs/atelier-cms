// @vitest-environment jsdom
/**
 * The Redirects chat card (DECISIONS 0560, room:D-05), rendered.
 *
 * The contract with the owner: the card shows every proposed change in full
 * and sends NOTHING until Apply; Apply saves the applicable rows in order
 * through the room's own routes, skips rows the server already refused, keeps
 * going past a failed row, tells the open room to re-read, and is remembered
 * so the same Apply is not offered twice.
 */

import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { RedirectsDraftCard, type DraftChange } from "./redirects-draft-tool";
import { subscribeRedirectsChanged } from "./redirects-events";

let calls: { path: string; method: string; body: unknown }[];
let failPath: string | null;

beforeEach(() => {
  calls = [];
  failPath = null;
  window.localStorage.clear();
  vi.stubGlobal(
    "fetch",
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const path = String(input).replace(/^.*?\/atelier/, "");
      const method = init?.method ?? "GET";
      calls.push({ path, method, body: init?.body ? JSON.parse(String(init.body)) : undefined });
      const failed = path === failPath;
      return {
        ok: !failed,
        status: failed ? 422 : 200,
        json: async () => (failed ? { error: "/x already redirects. Edit that redirect instead." } : {}),
      } as unknown as Response;
    }),
  );
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

const changes: DraftChange[] = [
  { action: "add", from: "/blog/2024/launch", page: 12, page_title: "News", status: 301 },
  { action: "add", from: "/self", to: "/self", status: 301, error: "An address cannot redirect to itself." },
  { action: "edit", id: 5, from: "/old", to: "/new", status: 302, was: { from: "/old", to: "/archive", status: 301 } },
  { action: "delete", id: 7, from: "/gone", to: "/archive", status: 301 },
];

describe("RedirectsDraftCard", () => {
  it("shows every change in full and sends nothing before Apply", () => {
    render(<RedirectsDraftCard payload={{ changes }} toolCallId="t1" />);
    expect(screen.getByText(/Proposed · 3 changes · nothing changes until you apply/)).toBeTruthy();
    expect(screen.getByText("/blog/2024/launch")).toBeTruthy();
    expect(screen.getByText("News")).toBeTruthy();
    expect(screen.getByText(/Can’t apply: An address cannot redirect to itself/)).toBeTruthy();
    expect(screen.getByText("/archive", { selector: ".ain-redirects-draft__was code" })).toBeTruthy();
    expect(screen.getByText("Remove")).toBeTruthy();
    expect(calls).toEqual([]);
  });

  it("applies the applicable rows in order through the room's routes, then tells the room", async () => {
    const changed = vi.fn();
    const unsub = subscribeRedirectsChanged(changed);
    render(<RedirectsDraftCard payload={{ changes }} toolCallId="t2" />);
    fireEvent.click(screen.getByRole("button", { name: "Apply 3 changes" }));
    await screen.findByText("Applied 3 of 3 changes");
    expect(calls).toEqual([
      { path: "/redirects", method: "POST", body: { from: "/blog/2024/launch", status: 301, page: 12 } },
      { path: "/redirects/5", method: "POST", body: { from: "/old", status: 302, to: "/new" } },
      { path: "/redirects/7", method: "DELETE", body: undefined },
    ]);
    expect(changed).toHaveBeenCalledTimes(1);
    unsub();
  });

  it("keeps going past a failed row and says why", async () => {
    failPath = "/redirects/5";
    render(<RedirectsDraftCard payload={{ changes }} toolCallId="t3" />);
    fireEvent.click(screen.getByRole("button", { name: "Apply 3 changes" }));
    await screen.findByText("Applied 2 of 3 changes");
    expect(screen.getByText(/Can’t apply: \/x already redirects/)).toBeTruthy();
    expect(calls.map((c) => c.path)).toEqual(["/redirects", "/redirects/5", "/redirects/7"]);
  });

  it("remembers it was applied, and Dismiss changes nothing", async () => {
    const first = render(<RedirectsDraftCard payload={{ changes }} toolCallId="t4" />);
    fireEvent.click(screen.getByRole("button", { name: "Apply 3 changes" }));
    await screen.findByText("Applied 3 of 3 changes");
    first.unmount();
    calls = [];
    render(<RedirectsDraftCard payload={{ changes }} toolCallId="t4" />);
    expect(screen.getByText("Applied 3 of 3 changes")).toBeTruthy();
    expect(screen.queryByRole("button", { name: /Apply/ })).toBeNull();
    cleanup();

    render(<RedirectsDraftCard payload={{ changes }} toolCallId="t5" />);
    fireEvent.click(screen.getByRole("button", { name: "Dismiss" }));
    await waitFor(() => expect(screen.getByText("Dismissed — nothing changed")).toBeTruthy());
    expect(calls).toEqual([]);
  });
});
