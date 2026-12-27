// @vitest-environment jsdom
import { afterEach, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { StrictMode, useEffect } from "react";

const notTaken = vi.hoisted(() => vi.fn());
vi.mock("@console/sdk", () => ({ brandNotTaken: notTaken }));
import { RawValue } from "./raw-value";

afterEach(() => {
  cleanup();
  notTaken.mockClear();
});

const happened: string[] = [];
function Rail({ value }: { value: string }) {
  useEffect(() => () => void happened.push("closed"), []);
  return <RawValue value={value} shown={value.startsWith("var") ? "" : value} placeholder="" onDone={(text) => happened.push(text)} />;
}
const field = () => screen.getByRole("textbox") as HTMLInputElement;
const type = (value: string) => fireEvent.change(field(), { target: { value } });
const open = (value: string) => {
  const shown = render(<StrictMode><Rail value={value} /></StrictMode>);
  happened.length = 0;
  return shown;
};

it("counts when the field is left, once", () => {
  open("A");
  type("B");
  expect(happened).toEqual([]);
  fireEvent.keyDown(field(), { key: "Enter" });
  fireEvent.blur(field());
  expect(happened).toEqual(["B"]);
});

it("counts before the studio leaves the draft", () => {
  const { unmount } = open("A");
  type("B");
  unmount();
  expect(happened.slice(0, 2)).toEqual(["B", "closed"]);
});

it("leaves somebody else's value alone, and says so when mine is lost", () => {
  const { rerender } = open("A");
  type("B");
  type("A");
  rerender(<StrictMode><Rail value="theirs" /></StrictMode>);
  fireEvent.blur(field());
  expect([happened, notTaken.mock.calls, field().value]).toEqual([[], [], "theirs"]);
  type("mine");
  rerender(<StrictMode><Rail value="theirs again" /></StrictMode>);
  fireEvent.blur(field());
  expect([happened, notTaken.mock.calls[0][1], field().value]).toEqual([[], "mine", "theirs again"]);
});

it("sees a change from one reference to another", () => {
  const { rerender } = open("var(--blue)");
  expect(field().value).toBe("");
  type("mine");
  rerender(<StrictMode><Rail value="var(--red)" /></StrictMode>);
  fireEvent.blur(field());
  expect([happened, notTaken.mock.calls[0][1]]).toEqual([[], "mine"]);
  type("B");
  fireEvent.blur(field());
  expect(happened).toEqual(["B"]);
});
