// @vitest-environment jsdom
import { expect, it, vi } from "vitest";

const where = vi.hoisted(() => ({ now: "sent", number: "n1" }));
vi.mock("@console/sdk", async (original) => ({ ...(await original<object>()), whereIs: () => where.now, numberNow: () => where.number }));
const { finishedReply } = await import("./checks-studio");

const said = (turn: string, id: string) => [{ id: `q-${id}`, role: "user", metadata: { custom: { turn } } }, { id, role: "assistant", status: { type: "complete" } }];

it("a fix that came back is not answered by its empty bubble, and is followed under its new number", () => {
  expect(finishedReply(said("n1", "a"), "n1")).toBe("a");
  where.now = "waiting";
  expect(finishedReply(said("n1", "a"), "n1")).toBeNull();
  Object.assign(where, { now: "sent", number: "n2" });
  expect(finishedReply([...said("n0", "x"), ...said("n2", "b")], "n1")).toBe("b");
});
