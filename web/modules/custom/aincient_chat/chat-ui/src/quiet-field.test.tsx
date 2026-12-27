// @vitest-environment jsdom
import { act, cleanup, render, screen } from "@testing-library/react";
import { useSyncExternalStore } from "react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { caretIn } from "./draft-text";
import { composed, keepingCaret } from "./quiet-field";

const text = (...paragraphs: string[]): string => paragraphs.join("\n\n");
/** `|` marks the caret. */
const moved = (old: string, next: string): string => {
  const caret = old.indexOf("|");
  const { at } = caretIn(old.replace("|", ""), next, caret);
  return `${next.slice(0, at)}|${next.slice(at)}`;
};

describe("caretIn", () => {
  it.each([
    ["changed above", text("One", "Tw|o"), text("One, longer", "Two"), text("One, longer", "Tw|o")],
    ["added above", text("One", "Two|"), text("Zero", "One", "Two"), text("Zero", "One", "Two|")],
    ["removed above", text("One", "|Two"), text("Two"), text("|Two")],
    ["changed above and below", text("One", "T|wo", "Three"), text("1", "Two", "3"), text("1", "T|wo", "3")],
    ["below only", text("One|", "Two"), text("One", "2"), text("One|", "2")],
    ["on a new empty line", `${text("One", "Two")}\n\n|`, `${text("1", "Two")}\n\n`, `${text("1", "Two")}\n\n|`],
    ["on a new empty line, one added there", `${text("One", "Two")}\n\n|`, `${text("One", "Two", "Ben's")}\n\n`, `${text("One", "Two", "Ben's")}\n\n|`],
    ["on an empty line between two, one added there", "One\n\n|\n\nTwo", "One\n\nBen's\n\n\n\nTwo", "One\n\nBen's\n\n|\n\nTwo"],
    ["on an empty line, the next one removed", "One\n\n|\n\nTwo\n\nThree", "One\n\n\n\nThree", "One\n\n|\n\nThree"],
    ["on a new line of its paragraph, one added below", "One\n|", "One\n\nBen's\n", "One|\n\nBen's\n"],
    ["on a new line of its paragraph, changed above", `${text("One", "Two")}\n|`, `${text("1st", "Two")}\n`, `${text("1st", "Two")}\n|`],
    ["paragraphs that read the same", text("a", "b", "|b"), text("A", "b", "b"), text("A", "b", "|b")],
    ["its own paragraph, behind the caret", text("One|", "x"), text("One more", "x"), text("One| more", "x")],
    ["its own paragraph, before the caret", text("One tw|o"), text("1 two"), text("1 tw|o")],
  ])("%s", (_, old, next, expected) => expect(moved(old, next)).toBe(expected));

  it("says whether the paragraph around it is still there", () => {
    expect(caretIn(text("One", "Two"), text("1", "Two"), 7).same).toBe(true);
    expect(caretIn(text("One", "Two"), text("One", "2"), 7).same).toBe(false);
  });
});

describe("a field somebody types in", () => {
  let value = text("One", "Two");
  const subscribers = new Set<() => void>();
  const set = (next: string): void => {
    value = next;
    subscribers.forEach((cb) => cb());
  };
  function Page() {
    const now = useSyncExternalStore((cb) => (subscribers.add(cb), () => void subscribers.delete(cb)), () => value);
    return <textarea aria-label="Text" value={now} onChange={(e) => set(e.target.value)} />;
  }
  afterEach(() => {
    cleanup();
    value = text("One", "Two");
  });

  it("keeps the caret, the selection and the scroll position", async () => {
    render(<Page />);
    const box = screen.getByLabelText<HTMLTextAreaElement>("Text");
    box.focus();
    box.setSelectionRange(5, 7);
    box.scrollTop = 30;
    await act(async () => keepingCaret(() => set(text("One and more", "Two"))));
    expect(box.value).toBe(text("One and more", "Two"));
    expect(box.value.slice(box.selectionStart, box.selectionEnd)).toBe("Tw");
    expect([document.activeElement, box.scrollTop]).toEqual([box, 30]);
  });

  it("leaves the caret alone once somebody typed on", async () => {
    render(<Page />);
    const box = screen.getByLabelText<HTMLTextAreaElement>("Text");
    box.focus();
    box.setSelectionRange(8, 8);
    // Somebody changed another field; the next key comes before the next frame.
    await act(async () => keepingCaret(() => undefined));
    await act(async () => {
      box.setRangeText("!", 8, 8, "end");
      box.dispatchEvent(new Event("input", { bubbles: true }));
    });
    await act(async () => void (await new Promise((r) => requestAnimationFrame(r))));
    expect([box.value, box.selectionStart]).toEqual([`${text("One", "Two")}!`, 9]);
  });

  it("waits until a character is composed", async () => {
    render(<Page />);
    const box = screen.getByLabelText("Text");
    box.focus();
    const seen = vi.fn();
    await composed();
    box.dispatchEvent(new CompositionEvent("compositionstart", { bubbles: true }));
    void composed().then(seen);
    await new Promise((r) => setTimeout(r, 20));
    expect(seen).not.toHaveBeenCalled();
    box.dispatchEvent(new CompositionEvent("compositionend", { bubbles: true }));
    await new Promise((r) => setTimeout(r, 5));
    expect(seen).toHaveBeenCalled();
    // The field went away in the middle: nobody waits for ever.
    box.dispatchEvent(new CompositionEvent("compositionstart", { bubbles: true }));
    cleanup();
    await composed();
  });
});
