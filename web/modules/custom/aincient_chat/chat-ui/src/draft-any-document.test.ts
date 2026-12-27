import { expect, it, vi } from "vitest";
import { draftChannel } from "./draft-channel";
import { documentOps, type DraftOp } from "./draft-ops";
import { DraftSync, type DraftRefusal } from "./draft-sync";

/**
 * The browser half of shared drafts on a document that is no page (h-4c M3): a
 * note with a title and a text, as `NoteDraft` in the server's tests.
 */
type Note = { title: string; text: string };

const noteOps = documentOps<Note>({
  format: "note/1",
  noun: "note",
  opsBetween: (before, after) => (["title", "text"] as const).filter((f) => before[f] !== after[f]).map((field) => ({ op: "set", field, value: after[field] })),
  applyOps: (note, ops) => ops.reduce((n, op) => ({ ...n, [op.field as string]: op.value }), note),
  isLongText: (path) => path === "text",
});

it("carries typing over somebody else's change, by paragraph in a long text", () => {
  const sent = { title: "Shopping", text: "Milk\n\nBread" };
  const both = noteOps.rebase(sent, { title: "Shopping", text: "Oat milk\n\nBread" }, { title: "Food", text: "Milk\n\nRye bread" });
  expect(both.schema).toEqual({ title: "Food", text: "Oat milk\n\nRye bread" });
  expect(both.clashes).toEqual([]);
  expect(noteOps.rebase(sent, { ...sent, title: "Errands" }, { ...sent, title: "Food" }).clashes).toEqual(["title"]);
});

it("sends its own changes in its own format, and calls it what it is", async () => {
  let note: Note = { title: "Shopping", text: "Milk" };
  let version = 1;
  const pushed: { format: string; changes: DraftOp[] }[] = [];
  const request = vi.fn(async (_method: string, path: string, body?: any) => {
    const ok = (b: unknown) => ({ status: 200, retryAfter: null, body: b });
    if (path === "/channel") return { status: 201, retryAfter: null, body: { channel: "11111111-1111-4111-8111-111111111111" } };
    if (path === "/open") return ok({ draft: 1, version, document: note, format: "note/1", page: "r1" });
    pushed.push(body);
    // Somebody else was faster with the title.
    note = { ...note, title: "Food" };
    version++;
    return ok({ kind: "ops", state: "done", seq: body.seq, version, refetch: true, locked: false, changes: [{ result: "rejected", code: "rule", reason: "No." }] });
  });
  const refused: DraftRefusal[] = [];
  const sync = new DraftSync<Note>({ kind: "note", name: "shopping", variant: "" }, {
    request: request as never,
    channel: draftChannel(request as never, { storage: null, bus: () => null }),
    ops: noteOps,
    delay: 0,
    gap: 0,
    onPage: () => undefined,
    onRefused: (r) => refused.push(r),
  });
  await sync.open();
  sync.edit({ title: "Errands", text: "Milk" }, true);
  await vi.waitFor(() => expect(refused).toHaveLength(1));
  expect(pushed[0]).toMatchObject({ format: "note/1", changes: [{ op: "set", field: "title", value: "Errands" }] });
  expect(sync.stored()).toEqual({ title: "Food", text: "Milk" });
  sync.close();
});
