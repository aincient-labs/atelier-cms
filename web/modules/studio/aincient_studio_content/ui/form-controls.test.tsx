// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import { Field } from "@console/kit";
import { SwatchButtons, fitsButtons } from "./choice-control";
import { RowThumb } from "./row-thumb";
import { rowTitle } from "./row-fields";
import { TextControl } from "./text-control";

afterEach(cleanup);

it("only two to four short choices become buttons", () => {
  const of = (...labels: string[]) => labels.map((label) => ({ value: label, label }));
  expect(fitsButtons(of("Newest first", "Oldest first"))).toBe(true);
  expect(fitsButtons(of("1", "2", "3", "4"))).toBe(true);
  expect(fitsButtons(of("Only"))).toBe(false);
  expect(fitsButtons(of("1", "2", "3", "4", "5"))).toBe(false);
  expect(fitsButtons(of("Image on the right", "Image on the left", "Text only"))).toBe(false);
});

it("a swatch says its name, shows its colour and picks its value", () => {
  const onChange = vi.fn();
  render(<SwatchButtons label="Background" value="default" onChange={onChange} choices={[{ value: "default", label: "Plain", color: "#ffffff" }, { value: "brand", label: "Brand colour", color: "#aa0000" }]} />);
  expect(screen.getByRole("button", { name: "Plain" }).getAttribute("aria-pressed")).toBe("true");
  fireEvent.click(screen.getByRole("button", { name: "Brand colour" }));
  expect(onChange).toHaveBeenCalledWith("brand");
});

it("a symbol is picked from the grid, which then closes", () => {
  const onChange = vi.fn();
  render(<Field label="Icon"><TextControl control="icon" value="" onChange={onChange} /></Field>);
  expect(screen.getByLabelText("Icon").tagName).toBe("INPUT");
  fireEvent.click(screen.getByRole("button", { name: "Choose" }));
  fireEvent.click(screen.getByRole("button", { name: "Lightning" }));
  expect(onChange).toHaveBeenCalledWith("⚡");
  expect(screen.queryByRole("group", { name: "Symbols" })).toBeNull();
});

it("Bold marks the selection, from the button and the keyboard", () => {
  const onChange = vi.fn();
  render(<Field label="Text"><TextControl control="multiline" value="a big boat" onChange={onChange} /></Field>);
  const box = screen.getByLabelText("Text") as HTMLTextAreaElement;
  box.setSelectionRange(2, 5);
  fireEvent.click(screen.getByRole("button", { name: "Bold" }));
  expect(onChange).toHaveBeenLastCalledWith("a **big** boat");
  box.setSelectionRange(2, 5);
  fireEvent.keyDown(box, { key: "i", metaKey: true });
  expect(onChange).toHaveBeenLastCalledWith("a *big* boat");
});

it("a list of lines has no format buttons", () => {
  render(<Field label="Included"><TextControl control="multiline" plain value="Tea" onChange={vi.fn()} /></Field>);
  expect(screen.queryByRole("button", { name: "Bold" })).toBeNull();
});

it("a folded row is called by its first words", () => {
  const skip = new Set(["icon", "image"]);
  expect(rowTitle({ icon: "◆", title: "", body: "**Small** [groups](/x)\nonly" }, ["icon", "title", "body"], skip, "Feature", 0)).toBe("Small groups only");
  expect(rowTitle({ icon: "◆" }, ["icon", "title"], skip, "Feature", 1)).toBe("Feature 2");
});

it("the format buttons take one Tab stop, the arrows go between them", () => {
  render(<Field label="Text"><TextControl control="multiline" value="" onChange={vi.fn()} /></Field>);
  const [bold, italic, link] = ["Bold", "Italic", "Link"].map((name) => screen.getByRole("button", { name }));
  expect([bold, italic, link].map((b) => b.tabIndex)).toEqual([0, -1, -1]);
  bold.focus();
  fireEvent.keyDown(bold, { key: "ArrowRight" });
  expect(document.activeElement).toBe(italic);
  fireEvent.keyDown(italic, { key: "ArrowLeft" });
  fireEvent.keyDown(bold, { key: "ArrowLeft" });
  expect(document.activeElement).toBe(link);
});

it("a row shows its picture, and none when it cannot be found", async () => {
  vi.stubGlobal("fetch", vi.fn(async (url: string) => new Response(JSON.stringify({ item: url.includes("7") ? { thumb: "/t7.webp" } : null }))));
  const { container } = render(<><RowThumb token="media:7" /><RowThumb token="media:8" /><RowThumb token="" /></>);
  await waitFor(() => expect(container.querySelector("img")?.getAttribute("src")).toBe("/t7.webp"));
  expect(container.querySelectorAll("img")).toHaveLength(1);
  expect(fetch).toHaveBeenCalledTimes(2);
  vi.unstubAllGlobals();
});
