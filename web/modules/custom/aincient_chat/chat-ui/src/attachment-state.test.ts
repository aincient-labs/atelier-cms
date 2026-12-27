// @vitest-environment jsdom
import { beforeEach, expect, it, vi } from "vitest";
import { attachFile, canRetry, getAttachments, onFile, removeAttachment, returnAttachments, subscribeAttachments, takeAttachments, upload } from "./attachment-state";
import type { Reply } from "./request";

const said = vi.hoisted(() => ({ next: (): Promise<unknown> => Promise.resolve() }));
vi.mock("./request", () => ({ request: () => said.next() }));

const arrived = (ref: string): Reply<unknown> => ({ kind: "ok", status: 200, data: { item: { ref, filename: `${ref}.png`, kind: "image", thumb: "/t.png" } } });
const refused: Reply<unknown> = { kind: "refused", status: 413, reason: "Up to 20 MB.", data: null, retryAfter: null, signedOut: false };
const file = (name = "a.png") => new File(["x"], name, { type: "image/png" });
const names = (conversation: string) => getAttachments(conversation).map((a) => `${a.filename}:${a.state}`);

beforeEach(() => {
  for (const c of ["a", "b"]) takeAttachments(c);
});

it("is there from the moment it is picked, and belongs to its conversation only", async () => {
  let answer!: (r: unknown) => void;
  said.next = () => new Promise((r) => (answer = r));
  const done = attachFile("a", file());
  expect(names("a")).toEqual(["a.png:uploading"]);
  expect([getAttachments("b"), getAttachments(undefined)]).toEqual([[], []]);
  answer(arrived("context:1"));
  expect(await done).toBe("");
  expect(getAttachments("a")).toMatchObject([{ state: "ready", ref: "context:1", thumb: "/t.png" }]);
  expect(getAttachments("b")).toEqual([]);
});

it("one that is refused leaves the box, and the reason is given", async () => {
  said.next = async () => refused;
  expect(await attachFile("a", file())).toBe("Up to 20 MB.");
  expect(getAttachments("a")).toEqual([]);
});

it("one that was sent along before it arrived reports there, and can be tried again", async () => {
  let answer!: (r: unknown) => void;
  said.next = () => new Promise((r) => (answer = r));
  const told: string[] = [];
  const off = onFile((f) => told.push(f.state));
  const done = attachFile("a", file());
  const [taken] = takeAttachments("a");
  expect(getAttachments("a")).toEqual([]);
  answer(refused);
  await done;
  expect([told, getAttachments("a"), canRetry(taken.id)]).toEqual([["failed"], [], true]);
  said.next = async () => arrived("context:2");
  expect(await upload(taken.id)).toBe("");
  expect([told, canRetry(taken.id)]).toEqual([["failed", "ready"], false]);
  off();
});

it("can be removed, or come back from a message", async () => {
  said.next = async () => arrived("context:1");
  await attachFile("a", file());
  const changed = vi.fn();
  const off = subscribeAttachments(changed);
  const taken = takeAttachments("a");
  returnAttachments("a", taken);
  expect(getAttachments("a")).toEqual(taken);
  removeAttachment("a", taken[0].id);
  expect(getAttachments("a")).toEqual([]);
  expect(changed).toHaveBeenCalledTimes(3);
  off();
});
