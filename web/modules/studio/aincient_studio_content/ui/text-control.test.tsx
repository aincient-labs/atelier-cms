// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { useState } from "react";
import { afterEach, expect, it, vi } from "vitest";
import { Field } from "@console/kit";
import { TextControl } from "./text-control";

afterEach(cleanup);

const show = (control: string | undefined, onChange = vi.fn()) => {
  render(
    <Field label="Sub-heading" hint="Help">
      <TextControl control={control} value="Hello" onChange={onChange} />
    </Field>,
  );
  return { box: screen.getByLabelText("Sub-heading"), onChange };
};

it.each([
  ["line", "INPUT", "true"],
  [undefined, "INPUT", "true"],
  ["raw", "INPUT", "false"],
  ["multiline", "TEXTAREA", "true"],
  ["markdown", "TEXTAREA", "false"],
])("%s is a named %s with spell check %s", (control, tag, spell) => {
  const { box } = show(control);
  expect(box.tagName).toBe(tag);
  expect(box.getAttribute("spellcheck")).toBe(spell);
  expect(document.getElementById(box.getAttribute("aria-describedby")!)?.textContent).toBe("Help");
});

it("a new line typed in a growing box is kept", () => {
  const { box, onChange } = show("multiline");
  fireEvent.change(box, { target: { value: "One\nTwo" } });
  expect(onChange).toHaveBeenCalledWith("One\nTwo");
});

/** The box on a value that changes, and a user who types key by key. */
function number(props: { min?: number; max?: number; decimal?: boolean }, start: unknown = "") {
  const kept: unknown[] = [];
  function Host() {
    const [value, setValue] = useState<unknown>(start);
    return (
      <Field label="Seats">
        <TextControl control="number" value={value} onChange={(v) => (kept.push(v), setValue(v))} {...props} />
      </Field>
    );
  }
  render(<Host />);
  const box = screen.getByLabelText("Seats") as HTMLInputElement;
  const type = (text: string) => {
    for (let i = 1; i <= text.length; i++) fireEvent.change(box, { target: { value: text.slice(0, i) } });
  };
  return { box, type, kept, leave: () => fireEvent.blur(box), says: () => screen.getByRole("status").textContent };
}

it.each([
  [{ min: 10, max: 200 }, "150", 150],
  [{ min: 1900, max: 2100 }, "1987", 1987],
  [{ min: 0.5, max: 9, decimal: true }, "0.75", 0.75],
  [{ max: 9, decimal: true }, "1.05", 1.05],
])("a number box with %o keeps %s as typed", (limits, text, value) => {
  const { box, type, kept, leave, says } = number(limits);
  type(text);
  expect(box.value).toBe(text);
  leave();
  expect(kept[kept.length - 1]).toBe(value);
  expect(says()).toBe("");
});

it.each([
  [{ min: 10, max: 200 }, "250", 200, "At most 200, so it is 200 now."],
  [{ min: 10, max: 200 }, "5", 10, "At least 10, so it is 10 now."],
  [{}, "4.7", 4, "A whole number, so it is 4 now."],
])("a number box with %o limits %s when it is left, and says so", (limits, text, value, note) => {
  const { box, type, kept, leave, says } = number(limits);
  type(text);
  expect(box.value).toBe(text);
  leave();
  expect(kept[kept.length - 1]).toBe(value);
  expect(box.value).toBe(String(value));
  expect(says()).toBe(note);
});

it("a number box can be emptied, and names a stored value that is no number", () => {
  const { box, kept, says } = number({ min: 1 }, "about 20");
  expect(says()).toBe("“about 20” is not a number, so the page leaves it out.");
  fireEvent.change(box, { target: { value: "3" } });
  fireEvent.change(box, { target: { value: "" } });
  expect(kept).toEqual([3, ""]);
});
