// @vitest-environment jsdom
import { act, cleanup, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { resetCsrf } from "./csrf";
import { request } from "./request";
import { SignedOutNotice } from "./signed-out";

let status: string;
beforeEach(() => {
  status = "0";
  resetCsrf();
  (window as unknown as { aincientChat: unknown }).aincientChat = { loginStatusUrl: "/user/login_status?_format=json", loginUrl: "/user/login" };
  vi.stubGlobal("fetch", vi.fn(async (url: string) => (String(url).startsWith("/user/login_status") ? new Response(status) : new Response("<html>", { status: 403 }))));
});
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
  delete (window as unknown as { aincientChat?: unknown }).aincientChat;
});

it("is there from the first refusal until somebody has signed in again", async () => {
  render(<SignedOutNotice />);
  expect(screen.queryByRole("alert")).toBeNull();
  await act(async () => void (await request("/atelier/pages")));
  expect(screen.getByRole("alert").textContent).toContain("You are signed out");
  expect(screen.getByRole("link").getAttribute("href")).toBe("/user/login");
  // Back in the tab without having signed in, or without an answer: it stays.
  for (const said of ["0", ""]) {
    status = said;
    await act(async () => void window.dispatchEvent(new Event("focus")));
    expect(screen.queryByRole("alert")).not.toBeNull();
  }
  status = "1";
  await act(async () => void window.dispatchEvent(new Event("focus")));
  await waitFor(() => expect(screen.queryByRole("alert")).toBeNull());
});

it("a refusal while signed in is only that", async () => {
  status = "1";
  render(<SignedOutNotice />);
  await act(async () => void (await request("/atelier/pages")));
  expect(screen.queryByRole("alert")).toBeNull();
});
