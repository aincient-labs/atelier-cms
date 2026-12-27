// @vitest-environment jsdom
import { expect, it, vi } from "vitest";

it("a conversation is tied to what was open when the message was sent", async () => {
  vi.stubGlobal("aincientChat", { defaultStudio: "content", studios: { content: { default: "a", agents: [{ id: "a", label: "Pages" }] } } });
  let answer!: () => void;
  const answered = new Promise<void>((r) => (answer = r));
  const sent: any[] = [];
  vi.stubGlobal("fetch", vi.fn(async (url: string, init?: RequestInit) => {
    if (url.endsWith("/chat")) {
      sent.push(JSON.parse(String(init!.body)));
      await answered;
      return new Response("event: done\ndata: {}\n\n", { status: 200 });
    }
    const id = /\/(\d+)\/schema/.exec(url)?.[1];
    return new Response(JSON.stringify({ node_id: id, schema: { type: "landing", title: `Doc ${id}`, sections: [] }, base_vid: 1, can_edit: false }), { status: 200 });
  }));
  const { makeHttpAdapter } = await import("./adapter");
  const store = await import("./page-state");
  const { threadWorkingNode } = await import("./thread-working-node");
  await store.loadBlockIntoStudio("12");
  const turn = makeHttpAdapter(async () => "thr_x").run({ messages: [{ role: "user", content: [{ type: "text", text: "Hi" }] }], abortSignal: new AbortController().signal } as never) as AsyncGenerator;
  const done = (async () => { for await (const _ of turn); })().catch(() => undefined);
  await vi.waitFor(() => expect(sent).toHaveLength(1));
  await store.loadPageIntoStudio("5", null);
  answer();
  await done;
  expect(sent[0].working_node).toEqual({ nid: "12", doc: "block" });
  expect(threadWorkingNode("thr_x")).toMatchObject({ nid: 12, doc: "block", title: "Doc 12" });
});
