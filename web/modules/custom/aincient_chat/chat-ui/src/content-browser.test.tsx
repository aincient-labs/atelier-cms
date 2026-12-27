// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import { ContentBrowser } from "./content-browser";

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

it("a list that could not be loaded is not an empty one", async () => {
  let up = false;
  vi.stubGlobal("fetch", vi.fn(async () => (up ? new Response(JSON.stringify({ pages: [], total: 0 })) : new Response("", { status: 503 }))));
  render(<ContentBrowser verb="Open" onPick={() => undefined} />);
  await screen.findByText(/The pages could not be loaded/);
  expect(screen.queryByText(/Nothing here yet/)).toBeNull();
  up = true;
  fireEvent.click(screen.getByRole("button", { name: "Try again" }));
  await screen.findByText(/Nothing here yet/);
});
