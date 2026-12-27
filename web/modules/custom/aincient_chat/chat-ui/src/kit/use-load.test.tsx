// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import { ask } from "../ask";
import { FailedState } from "./failed-state";
import { useLoad } from "./use-load";

let answers: (() => Response | Promise<Response>)[];
function List({ q }: { q: string }) {
  const { missing, loading } = useLoad(() => ask<{ items: string[] }>(`/list?q=${q}`), (data) => got.push(data.items.join()), [q]);
  return missing ? <FailedState {...missing}>The list could not be loaded.</FailedState> : <p>{loading ? "Loading" : got[got.length - 1] || "Nothing here yet"}</p>;
}
let got: string[];
const start = (...given: typeof answers) => {
  got = [];
  answers = given;
  vi.stubGlobal("fetch", vi.fn(async () => answers.shift()!()));
};
const items = (...names: string[]) => () => new Response(JSON.stringify({ items: names }));
const down = () => new Response("", { status: 503 });
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

it("a failure is not called empty, and Try again gets it", async () => {
  start(down, items("A"));
  render(<List q="" />);
  await screen.findByText(/could not be loaded\. /);
  expect(screen.queryByText("Nothing here yet")).toBeNull();
  fireEvent.click(screen.getByRole("button", { name: "Try again" }));
  expect(screen.getByRole("alert").textContent).toContain("Trying again…");
  await screen.findByText("A");
});

it("back online it gets it by itself, once", async () => {
  start(down, items("A"));
  render(<List q="" />);
  await screen.findByRole("button");
  act(() => void window.dispatchEvent(new Event("online")));
  await screen.findByText("A");
  act(() => void window.dispatchEvent(new Event("online")));
  expect(fetch).toHaveBeenCalledTimes(2);
});

it("refused: there is nothing to try again", async () => {
  start(() => new Response(JSON.stringify({ error: "You may not see this." }), { status: 403 }));
  render(<List q="" />);
  expect((await screen.findByRole("alert")).textContent).toContain("You may not see this.");
  expect(screen.queryByRole("button")).toBeNull();
});

it("a late answer to the question before does not count", async () => {
  let late = (_: Response): void => undefined;
  start(() => new Promise<Response>((r) => (late = r)), items("B"));
  const { rerender } = render(<List q="a" />);
  await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(1));
  rerender(<List q="b" />);
  await screen.findByText("B");
  await act(async () => late(items("A")()));
  expect(got).toEqual(["B"]);
});
