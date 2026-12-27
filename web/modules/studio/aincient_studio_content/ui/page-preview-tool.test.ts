// @vitest-environment jsdom
import { afterEach, beforeEach, expect, it, vi } from "vitest";
/** An edit of the agent that answers late never lands in the page opened since. */
const schema = (title: string) => ({ type: "landing", title, sections: [] });
let sdk: typeof import("@console/sdk");
let tool: typeof import("./page-preview-tool");
let answer: () => void;
let applies: number;
beforeEach(async () => {
  applies = 0;
  vi.stubGlobal("fetch", vi.fn(async (url: string) => {
    const json = (v: unknown) => new Response(JSON.stringify(v), { status: 200 });
    if (String(url).includes("/page/apply")) {
      applies++;
      await new Promise<void>((r) => (answer = r));
      return json({ schema: schema("By the agent"), rejected: [] });
    }
    return json({ node_id: 5, schema: schema("Page five"), base_vid: 1, can_edit: false });
  }));
  // A new page: no node.
  vi.resetModules();
  sdk = await import("@console/sdk");
  tool = await import("./page-preview-tool");
});
afterEach(() => vi.unstubAllGlobals());
const ops = [{ op: "set_meta", title: "By the agent" }];

it("refuses it when another page was opened while it ran", async () => {
  const edit = tool.applyOps(ops, sdk.watchOpenDoc());
  await vi.waitFor(() => expect(applies).toBe(1));
  await sdk.loadPageIntoStudio("5", null);
  answer();
  expect((await edit).rejections[0].reason).toContain("The page was left");
  expect([sdk.getPageNode(), sdk.getPageDraft()!.title]).toEqual(["5", "Page five"]);
});

it("refuses it when another page was opened before its turn", async () => {
  const here = sdk.watchOpenDoc();
  await sdk.loadPageIntoStudio("5", null);
  expect((await tool.applyOps(ops, here)).rejections).toHaveLength(1);
  expect([applies, sdk.getPageDraft()!.title]).toEqual([0, "Page five"]);
});

it("refuses it when another new page was started before its turn", async () => {
  const here = sdk.watchOpenDoc();
  await sdk.loadPageIntoStudio("5", null);
  sdk.setPageNode(null);
  expect((await tool.applyOps(ops, here)).rejections).toHaveLength(1);
  expect(applies).toBe(0);
});

it("follows a new page through its first save", async () => {
  const edit = tool.applyOps(ops, sdk.watchOpenDoc());
  await vi.waitFor(() => expect(applies).toBe(1));
  sdk.setPageNode("9");
  answer();
  // Done again on the saved page.
  await vi.waitFor(() => expect(applies).toBe(2));
  answer();
  await edit;
  expect(sdk.getPageDraft()!.title).toBe("By the agent");
});

/** What the person types while the agent's edit is on its way (B8). */
const page = (title: string, heading: string, text = "Text") => ({ type: "landing", title, sections: [{ id: "aaaa", component: "hero", props: { heading, text } }] });
const during = async (typed: ReturnType<typeof page>, agent: ReturnType<typeof page> | object, node: string | null, before: object = page("Page", "Hi"), base?: object) => {
  sdk.setPageNode(node);
  sdk.setPageDraft(before as never);
  vi.stubGlobal("fetch", vi.fn(async () => {
    await new Promise<void>((r) => (answer = r));
    return new Response(JSON.stringify({ schema: agent, rejected: [], ...(base ? { base } : {}) }), { status: 200 });
  }));
  answer = undefined!;
  const edit = tool.applyOps(ops, sdk.watchOpenDoc());
  await vi.waitFor(() => expect(answer).toBeTruthy());
  sdk.setPageDraft(typed);
  answer();
  return edit;
};

it.each([["a page never saved", null], ["a saved page", "5"]])("keeps what was typed meanwhile on %s", async (_, node) => {
  const edit = await during(page("Page", "Typed"), page("By the agent", "Hi"), node);
  expect(sdk.getPageDraft()).toEqual(page("By the agent", "Typed"));
  expect(sdk.getDraftRefusals()).toEqual([]);
  // The card counts the agent's changes, not the person's.
  expect(edit.changes.map((c) => c.path)).toEqual(["title"]);
  expect([sdk.getPageOrigins().get("title"), sdk.getPageOrigins().get("sections.aaaa.props.heading")]).toEqual(["agent", "user"]);
});

it("keeps a section added and one removed meanwhile", async () => {
  const added = { ...page("Page", "Hi"), sections: [{ id: "bbbb", component: "cta", props: { heading: "New" } }] };
  await during(added as never, page("By the agent", "Hi"), null);
  expect(sdk.getPageDraft()).toEqual({ ...added, title: "By the agent" });
});

it("says so when both changed the same text, with the words", async () => {
  await during(page("Page", "Typed"), page("Page", "Agent's"), null);
  expect(sdk.getPageDraft()).toEqual(page("Page", "Agent's"));
  expect(sdk.getDraftRefusals()).toMatchObject([{ text: ["Typed"] }]);
});

it("says so when the agent removed the section that was typed in", async () => {
  await during(page("Page", "Typed"), { type: "landing", title: "Page", sections: [] }, null);
  expect(sdk.getPageDraft()!.sections).toEqual([]);
  expect(sdk.getDraftRefusals()).toMatchObject([{ text: ["Typed"] }]);
});

it("names the page of the lost words once it is left", async () => {
  await during(page("Page", "Typed"), page("Page", "Agent's"), null);
  vi.stubGlobal("fetch", vi.fn(async () => new Response(JSON.stringify({ node_id: 5, schema: schema("Page five"), base_vid: 1, can_edit: false }), { status: 200 })));
  await sdk.loadPageIntoStudio("5", null);
  expect(sdk.getDraftRefusals()).toMatchObject([{ text: ["Typed"], page: "Page" }]);
});

it("does not take what the server tidied for the agent's edit", async () => {
  const cols = (title: string, columns: unknown) => ({ type: "landing", title, sections: [{ id: "aaaa", component: "features", props: { columns } }] });
  const edit = await during(cols("Page", "2") as never, cols("By the agent", 3), null, cols("Page", "3"), cols("Page", 3));
  expect(sdk.getPageDraft()).toEqual(cols("By the agent", "2"));
  expect(sdk.getDraftRefusals()).toEqual([]);
  expect(edit.changes.map((c) => c.path)).toEqual(["title"]);
});
