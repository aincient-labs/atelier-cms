// @vitest-environment jsdom
import { afterEach, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { ConvoPeek, peekWords } from "./convo-peek";

const now = vi.hoisted(() => ({ running: false, messages: [] as unknown[], id: "thr_a", open: false, toggled: 0 }));
vi.mock("./aui", () => ({ useThreadState: (pick: (t: unknown) => unknown) => pick({ isRunning: now.running, messages: now.messages }) }));
vi.mock("./thread-seal-hooks", () => ({ useThreadRemoteId: () => now.id }));
vi.mock("./kit/studio-ui", () => ({ useStudioUI: () => ({ convoOpen: now.open, toggleConvo: () => void now.toggled++ }) }));
afterEach(cleanup);

const answer = (text: string) => ({ id: text, role: "assistant", content: [{ type: "text", text }] });

it("A1-15: an answer that came while the conversation was closed is one line, and opens it", () => {
  now.messages = [answer("Old one")];
  const { rerender } = render(<ConvoPeek />);
  expect(screen.queryByRole("button")).toBeNull();
  now.running = true;
  rerender(<ConvoPeek />);
  now.running = false;
  now.messages = [answer("**Done.** The [headline](x) is shorter.")];
  rerender(<ConvoPeek />);
  expect(screen.getByRole("button").textContent).toBe("Done. The headline is shorter.");
  fireEvent.click(screen.getByRole("button"));
  expect(now.toggled).toBe(1);
  now.open = true;
  rerender(<ConvoPeek />);
  now.open = false;
  rerender(<ConvoPeek />);
  expect(screen.queryByRole("button")).toBeNull();
});

it("another conversation's old answer is no news", () => {
  now.running = true;
  const { rerender } = render(<ConvoPeek />);
  Object.assign(now, { running: false, id: "thr_b" });
  rerender(<ConvoPeek />);
  expect(screen.queryByRole("button")).toBeNull();
});

it("a question says that it is one", () => {
  const card = (args: object) => ({ role: "assistant", content: [{ type: "tool-call", toolCallId: "c", toolName: "flowdrop_choice", args }] }) as never;
  expect(peekWords(card({ status: "pending" }))).toBe("The assistant asks you something.");
  expect(peekWords(card({ status: "resolved" }))).toBe("The answer is there.");
  expect(peekWords({ role: "user", content: "Hello" })).toBe("");
});

it("the answer to a card is the same one after loading, where the card has no number", () => {
  const asked = (turn: string) => ({ role: "user", content: [], metadata: { custom: { turn } } });
  const card = (more: object) => ({ role: "user", content: [], metadata: { custom: { hitlAction: { verb: "chose", by: "" }, ...more } } });
  Object.assign(now, { running: false, id: "thr_c", open: false, messages: [asked("1"), card({ turn: "2" }), answer("Yesterday")] });
  const { rerender } = render(<ConvoPeek />);
  now.running = true;
  rerender(<ConvoPeek />);
  Object.assign(now, { running: false, messages: [asked("1"), card({}), answer("Yesterday")] });
  rerender(<ConvoPeek />);
  expect(screen.queryByRole("button")).toBeNull();
});

it("a second question in the same turn is news", () => {
  const ask = (id: string) => ({ id, role: "assistant", content: [{ type: "tool-call", toolCallId: id, toolName: "flowdrop_choice", args: { status: "pending" } }] });
  const asked = { role: "user", content: [], metadata: { custom: { turn: "1" } } };
  const card = { role: "user", content: [], metadata: { custom: { hitlAction: { verb: "chose", by: "" }, turn: "2" } } };
  Object.assign(now, { running: false, id: "thr_d", open: false, messages: [asked, ask("a")] });
  const { rerender } = render(<ConvoPeek />);
  now.running = true;
  rerender(<ConvoPeek />);
  Object.assign(now, { running: false, messages: [asked, ask("a"), card, ask("b")] });
  rerender(<ConvoPeek />);
  expect(screen.getByRole("button").textContent).toBe("The assistant asks you something.");
});

it("a message that came back leaves the last answer an old one", () => {
  Object.assign(now, { running: false, id: "thr_a", open: false, messages: [answer("Yesterday")] });
  const { rerender } = render(<ConvoPeek />);
  now.running = true;
  now.messages = [answer("Yesterday"), { id: "m", role: "user", content: [] }, { id: "e", role: "assistant", content: [] }];
  rerender(<ConvoPeek />);
  now.running = false;
  rerender(<ConvoPeek />);
  now.messages = [answer("Yesterday")];
  rerender(<ConvoPeek />);
  expect(screen.queryByRole("button")).toBeNull();
  // "Busy" loads the conversation again: the same answer under another id.
  now.messages = [{ ...answer("Yesterday"), id: "other" }];
  rerender(<ConvoPeek />);
  expect(screen.queryByRole("button")).toBeNull();
});
