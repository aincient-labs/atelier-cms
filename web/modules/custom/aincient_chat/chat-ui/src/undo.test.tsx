// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { AssistantRuntimeProvider } from "@assistant-ui/react";
import { ThreadListItemPrimitive, ThreadListPrimitive } from "@assistant-ui/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { useThreadListEntryHandle } from "./aui";
import { ConsoleNotice, tell } from "./console-notice";
import { useAincientRuntime } from "./runtime";
import { UNDO_MS, UndoNotice } from "./undo";

vi.hoisted(() => {
  (globalThis as { drupalSettings?: unknown }).drupalSettings = { aincientChat: { mock: false } };
});

let calls: Array<{ method: string; path: string; keepalive: boolean; body: unknown }>;
let refuse: false | 503 | 410 = false;

function Row() {
  const item = useThreadListEntryHandle();
  return (
    <ThreadListItemPrimitive.Root>
      <ThreadListItemPrimitive.Title />
      <button onClick={() => item.delete()}>Delete {item.getState().title}</button>
    </ThreadListItemPrimitive.Root>
  );
}
function Console() {
  return (
    <AssistantRuntimeProvider runtime={useAincientRuntime()}>
      <ThreadListPrimitive.Items>{() => <Row />}</ThreadListPrimitive.Items>
      <ConsoleNotice />
      <UndoNotice />
    </AssistantRuntimeProvider>
  );
}
const settle = (ms = 0) => act(() => vi.advanceTimersByTimeAsync(ms));
const press = async (name: string) => {
  fireEvent.click(screen.getByRole("button", { name }));
  await settle();
};
const noted = () => calls.filter((c) => c.path.endsWith("/deleted")).map((c) => `${c.path.split("/").slice(-2)[0]} ${JSON.parse(String(c.body)).deleted}`);
const deleted = () => calls.filter((c) => c.method === "DELETE").map((c) => c.path.split("/").pop()?.split("?")[0]);

beforeEach(async () => {
  vi.useFakeTimers();
  calls = [];
  refuse = false;
  vi.stubGlobal("fetch", vi.fn(async (url: string, init: RequestInit = {}) => {
    const path = String(url);
    if (path.includes("token")) return new Response("t");
    calls.push({ method: init.method ?? "GET", path, keepalive: init.keepalive === true, body: init.body });
    if (path.endsWith("/threads")) {
      return Response.json({ threads: ["a", "b"].map((n) => ({ remoteId: `thr_${n}`, title: n.toUpperCase(), status: "regular", lastActivity: 1 })) });
    }
    return refuse ? (refuse === 410 ? Response.json({ error: "Gone." }, { status: 410 }) : new Response("", { status: 503 })) : Response.json({});
  }));
  render(<Console />);
  await settle(100);
});
afterEach(async () => {
  await settle(UNDO_MS);
  cleanup();
  tell("");
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

it("a deleted conversation leaves the list at once, and the server only after the time to undo", async () => {
  await press("Delete A");
  expect(screen.queryByText("Delete A")).toBeNull();
  expect(screen.getByRole("status").textContent).toContain("Conversation deleted.");
  // The server knows from the first moment: a page that closes loses nothing.
  expect(noted()).toEqual(["thr_a true"]);
  await settle(UNDO_MS - 100);
  expect(deleted()).toEqual([]);
  await settle(100);
  expect(deleted()).toEqual(["thr_a"]);
  expect(screen.getByRole("status").textContent).toBe("");
  expect(screen.queryByText("Delete A")).toBeNull();
});

it("Undo brings it back; nothing is deleted, and nothing is said to have failed", async () => {
  await press("Delete A");
  await press("Undo");
  expect(screen.getByText("Delete A")).toBeTruthy();
  await settle(UNDO_MS * 2);
  expect(deleted()).toEqual([]);
  expect(noted()).toEqual(["thr_a true", "thr_a false"]);
  expect(screen.getByRole("alert").textContent).toBe("");
  // And it can still be deleted.
  await press("Delete A");
  await settle(UNDO_MS);
  expect(deleted()).toEqual(["thr_a"]);
});

it("the next one settles the one before; Undo is for the last", async () => {
  await press("Delete A");
  await press("Delete B");
  expect(deleted()).toEqual(["thr_a"]);
  await press("Undo");
  await settle(UNDO_MS);
  expect(deleted()).toEqual(["thr_a"]);
  expect(screen.queryByText("Delete A")).toBeNull();
  expect(screen.getByText("Delete B")).toBeTruthy();
});

it("closing the tab or the line does not wait", async () => {
  await press("Delete A");
  await act(async () => void window.dispatchEvent(new Event("pagehide")));
  await settle();
  expect(calls[calls.length - 1]).toMatchObject({ method: "DELETE", keepalive: true });
  await press("Delete B");
  await press("Close");
  expect(deleted()).toEqual(["thr_a", "thr_b"]);
});

it("the time stands still while somebody is at the line", async () => {
  await press("Delete A");
  await settle(UNDO_MS - 100);
  fireEvent.focus(screen.getByRole("button", { name: "Undo" }));
  await settle(UNDO_MS * 3);
  expect(deleted()).toEqual([]);
  // The mouse passing by does not start it under the button in focus.
  fireEvent.pointerEnter(screen.getByText("Conversation deleted."));
  fireEvent.pointerLeave(screen.getByText("Conversation deleted.").parentElement!);
  await settle(UNDO_MS * 3);
  expect(deleted()).toEqual([]);
  fireEvent.blur(screen.getByRole("button", { name: "Undo" }));
  await settle(UNDO_MS);
  expect(deleted()).toEqual(["thr_a"]);
});

it("one the server was not told about is in the list again, and that is said", async () => {
  refuse = 503;
  await press("Delete A");
  expect(screen.queryByText("Conversation deleted.")).toBeNull();
  await settle(20_000);
  expect(screen.getByRole("alert").textContent).toContain("could not be deleted");
  expect(screen.getByText("Delete A")).toBeTruthy();
  expect(deleted()).toEqual([]);
});

it("Undo over a bad line is asked again, and says when it did not arrive", async () => {
  await press("Delete A");
  refuse = 503;
  await press("Undo");
  await settle(3_000);
  refuse = false;
  await settle(3_000);
  expect(screen.getByText("Delete A")).toBeTruthy();
  expect(screen.getByRole("alert").textContent).toBe("");
  await press("Delete A");
  refuse = 503;
  await press("Undo");
  await settle(20_000);
  expect(screen.getByRole("alert").textContent).toContain("Undo did not reach the server yet.");
  // It goes on: the row is there, so the server has to know.
  const before = noted().length;
  refuse = false;
  await settle(3_000);
  expect(noted().slice(before)).toEqual(["thr_a false"]);
  const numbers = new Set(calls.filter((c) => c.path.endsWith("/deleted")).map((c) => JSON.parse(String(c.body)).number));
  expect(numbers.size).toBe(2);
});

it("Undo that comes too late does not bring back a row without a conversation", async () => {
  await press("Delete A");
  refuse = 410;
  await press("Undo");
  expect(screen.queryByText("Delete A")).toBeNull();
  expect(screen.getByRole("alert").textContent).toContain("Undo came too late");
});

it("a delete that does not arrive is the server's to finish; the row stays gone", async () => {
  await press("Delete A");
  refuse = 503;
  await settle(UNDO_MS + 1_000);
  expect(screen.queryByText("Delete A")).toBeNull();
  expect(screen.getByRole("alert").textContent).toBe("");
});
