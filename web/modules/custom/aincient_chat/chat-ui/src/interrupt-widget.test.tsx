// @vitest-environment jsdom
import { afterEach, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render } from "@testing-library/react";
import { answerWent, takeStagedInterruptAnswer } from "./interrupt-state";
import { ChoiceWidget } from "./interrupt-widget";

const said = vi.hoisted(() => [] as any[]);
vi.mock("./aui", async (original) => ({ ...(await original<object>()), useConsoleThread: () => ({ append: (m: unknown) => void said.push(m) }) }));
afterEach(cleanup);

it("a question answered elsewhere loses its buttons while it is on screen", () => {
  const args = { uuid: "u1", prompt: "Publish?", schema: { type: "boolean" }, threadId: "thr_x" } as never as Parameters<typeof ChoiceWidget>[0];
  const { container, rerender } = render(<ChoiceWidget {...args} />);
  expect(container.querySelectorAll("button").length).toBeGreaterThan(0);
  rerender(<ChoiceWidget {...args} status="resolved" resolved answer={true} />);
  expect(container.querySelectorAll("button")).toHaveLength(0);
  expect(container.querySelector(".ain-hitl")?.getAttribute("data-state")).toBe("answered");
});

it("says Approved only when the server has it, and opens again when it did not get there", () => {
  const args = { uuid: "u2", prompt: "Publish?", schema: { type: "boolean" }, threadId: "thr_y" } as never as Parameters<typeof ChoiceWidget>[0];
  const { container, getAllByRole } = render(<ChoiceWidget {...args} />);
  const badge = () => container.querySelector(".ain-hitl__badge")?.textContent;
  fireEvent.click(getAllByRole("button")[0]);
  const staged = takeStagedInterruptAnswer("thr_y")!;
  expect([badge(), container.querySelectorAll("button").length]).toEqual(["Sending…", 0]);
  expect(said[said.length - 1].metadata.custom.turn).toBe(staged.number);
  act(() => answerWent("u2", { why: "unsent" }));
  expect(container.querySelector("[role=alert]")?.textContent).toBe("Not sent. Your answer did not reach the server.");
  fireEvent.click(getAllByRole("button")[0]);
  expect(takeStagedInterruptAnswer("thr_y")!.number).not.toBe(staged.number);
  act(() => answerWent("u2", "accepted"));
  expect(badge()).not.toBe("Sending…");
  expect(container.querySelector("[role=alert]")).toBeNull();
});
