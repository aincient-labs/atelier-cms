// @vitest-environment jsdom
import { expect, it, vi } from "vitest";
import { pendingChoiceOf, syncPendingInterrupt } from "./thread-sync";

vi.mock("./aui", () => ({ MessageRepository: { fromArray: (messages: unknown[]) => messages } }));

/** A question answered in another tab: what is on screen stays as it is (a page
 *  edit shown again under another id would be applied again). */
it("settles the question and adds only what came after it", async () => {
  const edit = { type: "tool-call", toolCallId: "page_preview-7", toolName: "page_preview", args: {} };
  const live = [
    { role: "user", content: [{ type: "text", text: "Go" }] },
    { role: "assistant", content: [edit, { type: "tool-call", toolCallId: "q", toolName: "flowdrop_choice", args: { uuid: "u1", resolved: false } }] },
  ];
  vi.stubGlobal("fetch", vi.fn(async () => new Response(JSON.stringify({
    has_more: true,
    turns: [
      { id: 3, role: "assistant", text: "", widgets: [{ widget: "page_preview", payload: {} }] },
      { id: 4, role: "assistant", text: "", interrupt: { uuid: "u1", prompt: "?", schema: {}, status: "resolved", resolved: true, answer: "yes" } },
      { id: 5, role: "user", text: "yes" },
      { id: 6, role: "assistant", text: "", widgets: [{ widget: "page_preview", payload: {} }] },
    ],
  }), { status: 200 })));
  let shown: any[] = [];
  await syncPendingInterrupt({ getState: () => ({ isRunning: false, messages: live }), import: (m: any) => (shown = m) } as never, "thr_x");
  const cards = shown.flatMap((m) => m.content).filter((p: any) => p.toolName === "page_preview").map((p: any) => p.toolCallId);
  expect(cards).toEqual(["page_preview-7", "page_preview-6-0"]);
  expect(shown).toHaveLength(4);
  expect(shown[1].content[1]).toMatchObject({ toolCallId: "q", args: { resolved: true, answer: "yes" }, result: { selected: "yes" } });
});

it("a question that expired waits for nobody", () => {
  const ask = (args: object) => [{ role: "assistant", content: [{ type: "tool-call", toolName: "flowdrop_choice", args }] }];
  expect(pendingChoiceOf(ask({ resolved: false }))).toBeDefined();
  expect(pendingChoiceOf(ask({ resolved: false, status: "pending" }))).toBeDefined();
  expect(pendingChoiceOf(ask({ resolved: false, status: "expired" }))).toBeUndefined();
  expect(pendingChoiceOf(ask({ resolved: true }))).toBeUndefined();
});
