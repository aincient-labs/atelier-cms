// @vitest-environment jsdom
/** The section's ⋯ menu is the only way to move, insert, duplicate or remove: it must work without a mouse. */
import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { useState } from "react";
import { afterEach, expect, it, vi } from "vitest";
import { RowMenu } from "./page-studio";

afterEach(cleanup);

it("opens, moves and picks with the keyboard, and gives the focus back", async () => {
  const onDown = vi.fn();
  render(<RowMenu label="Section actions" items={[{ label: "Move up", disabled: true, onPick: vi.fn() }, { label: "Move down", onPick: onDown }, { label: "Remove section", danger: true, onPick: vi.fn() }]} />);
  const more = screen.getByRole("button", { name: "Section actions" });
  more.focus();
  fireEvent.keyDown(more, { key: "Enter" });
  const down = await screen.findByRole("menuitem", { name: "Move down" });
  await vi.waitFor(() => expect(document.activeElement).toBe(down));
  fireEvent.keyDown(down, { key: "Escape" });
  await vi.waitFor(() => expect(document.activeElement).toBe(more));
  fireEvent.keyDown(more, { key: "Enter" });
  fireEvent.keyDown(await screen.findByRole("menuitem", { name: "Move down" }), { key: "Enter" });
  expect(onDown).toHaveBeenCalledOnce();
});

it("leaves the focus to what the item opened", async () => {
  function Card() {
    const [picking, setPicking] = useState(false);
    return (
      <>
        <RowMenu label="Section actions" items={[{ label: "Insert section above", opens: true, onPick: () => setPicking(true) }]} />
        {picking && <input aria-label="Search" autoFocus />}
      </>
    );
  }
  render(<Card />);
  fireEvent.keyDown(screen.getByRole("button", { name: "Section actions" }), { key: "Enter" });
  fireEvent.keyDown(await screen.findByRole("menuitem"), { key: "Enter" });
  await vi.waitFor(() => expect(screen.queryByRole("menuitem")).toBeNull());
  await new Promise((done) => setTimeout(done, 50));
  expect(document.activeElement).toBe(screen.getByLabelText("Search"));
});

it("opened again while it closes, only the last choice counts", async () => {
  // jsdom has no animations; Radix waits for the end of one it reads from the style.
  const real = window.getComputedStyle.bind(window);
  const style = vi.spyOn(window, "getComputedStyle").mockImplementation((el, pseudo) => {
    const now = real(el, pseudo);
    return new Proxy(now, { 
      get: (of, key) => {
        if (key === "animationName") return `menu-${(el as HTMLElement).dataset.state}`;
        const value = Reflect.get(of, key, of);
        return typeof value === "function" ? value.bind(of) : value;
      },
    });
  });
  const insert = vi.fn();
  const move = vi.fn();
  render(<RowMenu label="Section actions" items={[{ label: "Insert section above", opens: true, onPick: insert }, { label: "Move up", onPick: move }]} />);
  const more = screen.getByRole("button", { name: "Section actions" });
  const done = () => {
    const end = new Event("animationend", { bubbles: true });
    Object.assign(end, { animationName: "menu-closed" });
    fireEvent(screen.getByRole("menu"), end);
  };
  fireEvent.keyDown(more, { key: "Enter" });
  fireEvent.keyDown(await screen.findByRole("menuitem", { name: "Insert section above" }), { key: "Enter" });
  expect(insert).not.toHaveBeenCalled();
  fireEvent.keyDown(more, { key: "Enter" });
  fireEvent.keyDown(screen.getByRole("menuitem", { name: "Move up" }), { key: "Enter" });
  done();
  await vi.waitFor(() => expect(screen.queryByRole("menu")).toBeNull());
  await new Promise((after) => setTimeout(after, 50));
  expect([insert.mock.calls.length, move.mock.calls.length]).toEqual([0, 1]);
  style.mockRestore();
});

it("the button is never hidden in a way that Tab skips", () => {
  const css = readFileSync(resolve(process.cwd(), "../../../studio/aincient_studio_content/ui/styles.css"), "utf8");
  const rules = [...css.matchAll(/([^{}]*ain-content-section__more[^{}]*)\{([^}]*)\}/g)].filter((m) => !m[1].trim().endsWith("svg")).map((m) => m[2]).join(" ");
  expect(rules).not.toMatch(/visibility:\s*hidden|display:\s*none/);
});
