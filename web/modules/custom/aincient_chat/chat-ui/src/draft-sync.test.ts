import { resetCsrf } from "./csrf";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { DRAFTS_PROTOCOL, draftChannel, draftRequest, type DraftResponse } from "./draft-channel";
import { DraftSync, wish, type DraftRefusal, type DraftState, type DraftWhoAnswer } from "./draft-sync";
import { UPDATED } from "./draft-words";
import type { Offer } from "./draft-ops";
import { pageOps } from "./page-ops";
import { LIMITS } from "./request";
import { faultyServer, type FaultRule, type FaultyServer } from "./testing/faulty-server";
import { NotYetError, within } from "./wait";
import type { PageSchema } from "./page-state";

const TARGET = { kind: "page", name: "7", variant: "en" };
/** Who is there, as far as writing goes: `refusal` is why I may not. */
const whoIs = (refusal = "", tied: DraftWhoAnswer["tied"] = null): DraftWhoAnswer => ({ refusal: refusal ? { code: "watching", reason: refusal } : null, tied, actors: [] });
const page = (): PageSchema => ({
  type: "landing",
  title: "Home",
  sections: [
    { id: "aaaa", component: "hero", props: { heading: "Hi" } },
    { id: "bbbb", component: "cta", props: { heading: "Go" } },
  ],
});
const heading = (schema: PageSchema, id: string, value: string): PageSchema => ({
  ...schema,
  sections: schema.sections!.map((s) => (s.id === id ? { ...s, props: { ...s.props, heading: value } } : s)),
});
const AAAA = "sections/@aaaa/props/heading";
const ok = (body: Record<string, any>, status = 200): DraftResponse => ({ status, body, retryAfter: null });
const no = (status: number, error: string, code?: string, retryAfter: number | null = null): DraftResponse => ({ status, body: { error, ...(code ? { code } : {}) }, retryAfter });

/** The server, as far as the client can tell: one draft, versions, answers by
 *  number. `script` answers a push instead of it, one entry per push. */
function server(doc = page()) {
  const s = {
    doc,
    draft: 1,
    version: 1,
    format: "page/1",
    pushes: [] as any[],
    channels: 0,
    calls: [] as string[],
    script: [] as ((batch: any) => DraftResponse | Promise<DraftResponse> | null)[],
    answers: new Map<string, any>(),
    who: undefined as DraftWhoAnswer | undefined,
    /** Who wrote since the version the tab named. */
    by: undefined as object[] | undefined,
    apply(batch: any): DraftResponse {
      const key = `${batch.channel}:${batch.seq}`;
      if (s.answers.has(key)) return ok(s.answers.get(key));
      const moved = batch.base_version !== undefined && batch.base_version !== s.version;
      for (const op of batch.changes ?? []) {
        if (op.op === "set_meta" && op.title) s.doc = { ...s.doc, title: op.title };
        if (op.op === "update_section") s.doc = { ...s.doc, sections: s.doc.sections!.map((x) => (x.id === op.id ? { ...x, props: { ...x.props, ...op.props } } : x)) };
      }
      if (batch.changes) s.version++;
      const answer = { seq: batch.seq, kind: batch.kind ?? "edit", state: "done", version: s.version, refetch: moved, locked: false, changes: (batch.changes ?? [1]).map(() => ({ result: "done" })) };
      s.answers.set(key, answer);
      return ok(answer);
    },
    request: vi.fn(async (_method: string, path: string, body?: any): Promise<DraftResponse> => {
      s.calls.push(path.split("?")[0]);
      if (path === "/channel") return ok({ channel: `ch${++s.channels}`, kind: "person" }, 201);
      if (path === "/open") return ok({ target: TARGET, draft: s.draft, version: s.version, format: s.format, document: structuredClone(s.doc), who: s.who, by: s.by });
      if (path === "/look") return ok({ page: "", draft: body.draft, version: s.version, locked: body.draft === s.draft ? null : { code: "locked", reason: "Locked by Ana, 1 Jan: test" }, who: s.who });
      if (path === "/pen") return ok({ who: (s.who = whoIs()) });
      if (path === "/push") {
        s.pushes.push(structuredClone(body));
        return (await s.script.shift()?.(body)) ?? s.apply(body);
      }
      const q = new URLSearchParams(path.split("?")[1]);
      return ok({ channel: q.get("channel"), answers: [...s.answers].filter(([k, a]) => k.startsWith(`${q.get("channel")}:`) && a.seq > Number(q.get("after"))).map(([, a]) => a) });
    }),
  };
  return s;
}

async function editor(s: ReturnType<typeof server>) {
  const seen: { page: PageSchema | null; states: DraftState[]; refused: DraftRefusal[]; offers: readonly Offer[]; slept: number[] } = { page: null, states: [], refused: [], offers: [], slept: [] };
  const channel = draftChannel(s.request as any, { storage: null, bus: () => null });
  const sync = new DraftSync<PageSchema>(TARGET, {
    ops: pageOps, request: s.request as any,
    channel,
    delay: 0,
    sleep: async (ms) => void seen.slept.push(ms),
    onPage: (p) => (seen.page = p),
    onState: (x) => seen.states.push(x),
    onRefused: (r) => seen.refused.push(r),
    onOffers: (o) => (seen.offers = o),
  });
  await sync.open();
  const type = (id: string, value: string): void => {
    seen.page = heading(seen.page!, id, value);
    sync.edit(seen.page);
  };
  return { sync, seen, type };
}

describe("DraftSync", () => {
  it("drops an invisible character the server does not keep, and calls it nobody's change", async () => {
    const s = server();
    const { type, sync, seen } = await editor(s);
    type("aaaa", "from\0pdf");
    await sync.flush();
    expect(s.pushes[0].changes[0].props).toEqual({ heading: "frompdf" });
    expect(seen.refused).toEqual([]);
  });

  it("stops with the text to copy when the site was updated under it", async () => {
    const s = server();
    const { sync, seen, type } = await editor(s);
    // Refused at the door: the changes are in the old format.
    s.script.push(() => ({ status: 409, retryAfter: null, body: { error: "These changes are in an older format.", code: "format" } }));
    type("aaaa", "Typed before the update");
    expect(await sync.flush()).toBe(false);
    expect(sync.getState()).toMatchObject({ status: "stopped", code: "format" });
    expect(sync.getState().reason).toContain("Load the page again");
    expect(seen.refused).toEqual([{ reason: "Copy your last changes before you load the page again.", text: ["Typed before the update"] }]);
    expect(sync.pending()).toBe(true);
    // Nothing goes out any more, and it is told once.
    type("aaaa", "And after it");
    await sync.flush();
    expect(s.pushes).toHaveLength(1);
    expect(seen.refused).toHaveLength(1);
  });

  it("stops with the text to copy when the server speaks a newer protocol", async () => {
    const s = server();
    const { sync, seen, type } = await editor(s);
    s.script.push(() => no(409, "Reworded in a later version.", "protocol"));
    type("aaaa", "Typed before the update");
    expect(await sync.flush()).toBe(false);
    expect(sync.getState()).toMatchObject({ status: "stopped", code: "protocol", reason: UPDATED });
    expect(seen.refused).toEqual([{ reason: "Copy your last changes before you load the page again.", text: ["Typed before the update"] }]);
    // Any other request says it as well.
    s.request.mockResolvedValueOnce(no(409, "Reworded.", "protocol"));
    await sync.refresh();
    expect(seen.refused).toHaveLength(1);
  });

  it.each([["/look", (sync: DraftSync<PageSchema>) => sync.refresh()], ["/pen", (sync: DraftSync<PageSchema>) => sync.pen("tie", "me").catch(() => undefined)]])("stops when %s is what tells it of a newer protocol", async (path, ask) => {
    const s = server();
    const { sync } = await editor(s);
    const real = s.request.getMockImplementation()!;
    s.request.mockImplementation(async (m: string, p: string, body?: any) => (p === path ? no(409, "Reworded.", "protocol") : real(m, p, body)));
    await ask(sync);
    expect(sync.getState()).toMatchObject({ status: "stopped", code: "protocol", reason: UPDATED });
  });

  it("stops when it cannot open a channel for its protocol", async () => {
    const s = server();
    const { sync, type } = await editor(s);
    const real = s.request.getMockImplementation()!;
    s.request.mockImplementation(async (m: string, p: string, body?: any) => (p === "/channel" ? no(409, "Reworded.", "protocol") : real(m, p, body)));
    type("aaaa", "Typed");
    expect(await sync.flush()).toBe(false);
    expect(sync.getState()).toMatchObject({ status: "stopped", code: "protocol", reason: UPDATED });
    expect(sync.pending()).toBe(true);
  });

  it("names its protocol in every request", async () => {
    const seen: [string, string | null][] = [];
    vi.stubGlobal("window", { location: new URL("https://example.com/atelier") });
    vi.stubGlobal("fetch", async (url: string, init?: RequestInit) => {
      if (String(url).includes("session/token")) return new Response("token");
      seen.push([init!.method!, new Headers(init!.headers).get("X-Atelier-Drafts")]);
      return new Response("{}");
    });
    const request = draftRequest();
    await request("GET", "/status?channel=x&after=0");
    await request("POST", "/look", {});
    expect(seen).toEqual([["GET", DRAFTS_PROTOCOL], ["POST", DRAFTS_PROTOCOL]]);
    vi.unstubAllGlobals();
  });

  it("opens no page in a format it does not know, not even its first", async () => {
    const s = server();
    s.format = "page/2";
    const refused: DraftRefusal[] = [];
    const sync = new DraftSync<PageSchema>(TARGET, { ops: pageOps, request: s.request as any, channel: draftChannel(s.request as any, { storage: null, bus: () => null }), delay: 0, onPage: () => undefined, onRefused: (r) => refused.push(r) });
    const opened = sync.open(page());
    sync.edit(heading(page(), "aaaa", "Early"));
    await expect(opened).rejects.toThrow("Atelier was updated");
    expect(sync.getState()).toMatchObject({ status: "stopped", code: "format" });
    expect(refused).toEqual([{ reason: "Copy your last changes before you load the page again.", text: ["Early"] }]);
    expect(s.pushes).toEqual([]);
  });

  it("says nothing more once it was closed while opening", async () => {
    const s = server();
    s.format = "page/2";
    const refused: DraftRefusal[] = [];
    const sync = new DraftSync<PageSchema>(TARGET, { ops: pageOps, request: s.request as any, channel: draftChannel(s.request as any, { storage: null, bus: () => null }), delay: 0, onPage: () => undefined, onRefused: (r) => refused.push(r) });
    const opened = sync.open(page());
    sync.edit(heading(page(), "aaaa", "Early"));
    sync.close();
    await opened.catch(() => undefined);
    expect(refused).toEqual([]);
  });

  it("does not call a discard that was stopped typed text", async () => {
    const s = server();
    const { sync, seen, type } = await editor(s);
    type("aaaa", "Typed");
    await sync.flush();
    s.script.push(() => ({ status: 409, retryAfter: null, body: { error: "Older format.", code: "format" } }));
    sync.discard(page());
    await sync.flush();
    expect(seen.refused).toEqual([{ reason: "Nothing was discarded.", text: [] }]);
  });

  it("does not go on with a page read in another format", async () => {
    const s = server();
    const { sync, seen, type } = await editor(s);
    // It waited while the site was updated, and was refused then.
    s.script.push((batch) => {
      s.format = "page/2";
      s.version = 2;
      return ok({ seq: batch.seq, kind: "edit", state: "done", version: 2, refetch: true, locked: false, changes: [{ result: "rejected", code: "format", reason: "In an older format." }] });
    });
    type("aaaa", "Waiting");
    await sync.flush();
    expect(sync.getState()).toMatchObject({ status: "stopped", code: "format" });
    expect(seen.refused.map((r) => r.text)).toEqual([["Waiting"]]);
    expect(heading(seen.page!, "aaaa", "Waiting")).toEqual(seen.page);
  });

  it("sends only what changed, and says saved when it is", async () => {
    const s = server();
    const { sync, type } = await editor(s);
    type("aaaa", "Hello");
    expect(sync.getState().status).toBe("saving");
    expect(await sync.flush()).toBe(true);
    expect(s.pushes).toEqual([{ target: TARGET, channel: "ch1", seq: 1, draft: 1, format: "page/1", base_version: 1, changes: [{ op: "update_section", id: "aaaa", props: { heading: "Hello" } }] }]);
    expect(sync.getState()).toMatchObject({ status: "saved", version: 2 });
  });

  it("one batch on its way at a time: typing meanwhile goes in the next", async () => {
    const s = server();
    const { sync, type } = await editor(s);
    let answer!: () => void;
    s.script.push((batch) => new Promise((r) => (answer = () => r(s.apply(batch)))));
    type("aaaa", "A");
    const flushed = sync.flush();
    await vi.waitFor(() => expect(s.pushes).toHaveLength(1));
    type("aaaa", "AB");
    type("bbbb", "C");
    await Promise.resolve();
    expect(s.pushes).toHaveLength(1);
    answer();
    await flushed;
    expect(s.pushes).toHaveLength(2);
    expect(s.pushes[1]).toMatchObject({ seq: 2, base_version: 2, changes: [{ id: "aaaa" }, { id: "bbbb" }] });
    expect(s.doc).toEqual(heading(heading(page(), "aaaa", "AB"), "bbbb", "C"));
  });

  it("shows another person's change, and keeps what I typed since", async () => {
    const s = server();
    const { sync, seen, type } = await editor(s);
    s.doc = heading(s.doc, "bbbb", "Ben");
    s.version = 2;
    s.script.push((batch) => {
      type("aaaa", "Anna!");
      return s.apply(batch);
    });
    type("aaaa", "Anna");
    await sync.flush();
    const both = heading(heading(page(), "aaaa", "Anna!"), "bbbb", "Ben");
    expect(seen.page).toEqual(both);
    expect(s.doc).toEqual(both);
    expect(seen.refused).toEqual([]);
  });

  it("keeps an edit that clashes here, offers theirs, and sends the newer typing", async () => {
    const s = server();
    const { sync, seen, type } = await editor(s);
    s.script.push((batch) => {
      s.doc = heading(s.doc, "aaaa", "Ben");
      s.version = 2;
      type("bbbb", "Later");
      return ok({ seq: batch.seq, kind: "edit", state: "done", version: 2, refetch: true, locked: false, changes: [{ result: "rejected", code: "conflict", reason: "Ben changed this in v2." }] });
    });
    type("aaaa", "Anna");
    await sync.flush();
    expect(seen.refused).toEqual([]);
    expect(seen.offers).toMatchObject([{ path: AAAA, theirs: "Ben" }]);
    expect(seen.page).toEqual(heading(heading(page(), "aaaa", "Anna"), "bbbb", "Later"));
    expect(s.doc).toEqual(heading(heading(page(), "aaaa", "Ben"), "bbbb", "Later"));
  });

  it("does not type over somebody: going on in a field they changed", async () => {
    const s = server();
    const { sync, seen, type } = await editor(s);
    s.script.push((batch) => {
      s.doc = heading(s.doc, "aaaa", "Ben");
      s.version = 2;
      type("aaaa", "Anna is typing");
      return ok({ seq: batch.seq, kind: "edit", state: "done", version: 2, refetch: true, locked: false, changes: [{ result: "rejected", code: "conflict", reason: "Ben changed this in v2." }] });
    });
    type("aaaa", "Anna is");
    await sync.flush();
    expect(s.doc.sections![0].props.heading).toBe("Ben");
    expect(sync.getState()).toMatchObject({ status: "refused", code: "choose" });
    expect([sync.pending(), sync.unsentText()]).toEqual([true, ["Anna is typing"]]);
    // Typing goes on, and stays here until the choice.
    type("aaaa", "Anna is typing on");
    expect(await sync.flush()).toBe(false);
    expect(s.doc.sections![0].props.heading).toBe("Ben");
    expect(seen.page).toEqual(heading(page(), "aaaa", "Anna is typing on"));
    expect(seen.refused).toEqual([]);
    // Ben goes on too: his last text is the one that is offered.
    s.doc = heading(s.doc, "aaaa", "Ben again");
    s.version++;
    await sync.refresh();
    expect(seen.offers).toMatchObject([{ path: AAAA, theirs: "Ben again" }]);
    sync.choose(seen.offers[0], true);
    expect(await sync.flush()).toBe(true);
    expect(s.doc).toEqual(heading(page(), "aaaa", "Anna is typing on"));
    expect([seen.offers, sync.getState().status]).toEqual([[], "saved"]);
  });

  it("does not type over somebody in the next field either", async () => {
    const s = server();
    const { sync, seen, type } = await editor(s);
    s.script.push((batch) => {
      s.doc = heading(s.doc, "bbbb", "Ben");
      s.version = 2;
      type("bbbb", "Anna too");
      return s.apply(batch);
    });
    type("aaaa", "Anna");
    await sync.flush();
    expect(s.doc).toEqual(heading(heading(page(), "aaaa", "Anna"), "bbbb", "Ben"));
    expect([seen.refused, seen.offers]).toMatchObject([[], [{ path: "sections/@bbbb/props/heading", theirs: "Ben" }]]);
    sync.choose(seen.offers[0], false);
    expect(await sync.flush()).toBe(true);
    expect([seen.page, s.pushes.length]).toEqual([s.doc, 1]);
  });

  it("holds back only the paragraph we both changed", async () => {
    const s = server();
    const { sync, seen } = await editor(s);
    const text = (...paragraphs: string[]): string => paragraphs.join("\n\n");
    const write = (...paragraphs: string[]) => heading(page(), "aaaa", text(...paragraphs));
    sync.edit(write("One", "Two", "Three"));
    await sync.flush();
    s.doc = write("One, Ben", "Two", "Three", "Four, Ben");
    s.version++;
    // Seen while two paragraphs are being typed.
    s.script.push((batch) => (batch.base_version === s.version ? s.apply(batch) : ok({ seq: batch.seq, kind: "edit", state: "done", version: s.version, refetch: true, locked: false, changes: [{ result: "rejected", code: "conflict", reason: "Ben changed this." }] })));
    sync.edit(write("One, Anna", "Two", "Three, Anna"));
    expect(await sync.flush()).toBe(false);
    expect(s.doc).toEqual(write("One, Ben", "Two", "Three, Anna", "Four, Ben"));
    expect(seen.page).toEqual(write("One, Anna", "Two", "Three, Anna", "Four, Ben"));
    expect([seen.offers, sync.unsentText()]).toMatchObject([[{ path: AAAA, theirs: "One, Ben" }], ["One, Anna"]]);
    // The same text by now: nothing left to choose.
    sync.edit(write("One, Ben", "Two", "Three, Anna", "Four, Ben"));
    expect([seen.offers, sync.pending()]).toEqual([[], false]);
  });

  it("does not put somebody's paragraph back that came in with mine", async () => {
    const s = server();
    const { sync, seen } = await editor(s);
    const write = (...paragraphs: string[]) => heading(page(), "aaaa", paragraphs.join("\n\n"));
    sync.edit(write("One", "Two", "Three"));
    await sync.flush();
    // The server puts Ben's paragraph and Anna's into one version (and tidies
    // hers) while she goes on typing.
    s.script.push((batch) => {
      s.doc = write("One, Ben", "Two, Anna", "Three");
      s.version++;
      sync.edit(write("One", "Two , Anna goes on", "Three"));
      return ok({ seq: batch.seq, kind: "edit", state: "done", version: s.version, stored: s.version, refetch: true, locked: false, changes: [{ result: "done" }] });
    });
    sync.edit(write("One", "Two , Anna", "Three"));
    expect(await sync.flush()).toBe(true);
    expect([seen.page, seen.offers, seen.refused]).toEqual([write("One, Ben", "Two , Anna goes on", "Three"), [], []]);
    expect(s.doc).toEqual(seen.page);
  });

  it("offers a paragraph that came in with mine and that I changed since", async () => {
    const s = server();
    const { sync, seen } = await editor(s);
    const write = (...paragraphs: string[]) => heading(page(), "aaaa", paragraphs.join("\n\n"));
    sync.edit(write("One", "Two", "Three"));
    await sync.flush();
    s.script.push((batch) => {
      s.doc = write("One, Ben", "Two, Anna", "Three");
      s.version++;
      sync.edit(write("One, Anna", "Two, Anna", "Three"));
      return ok({ seq: batch.seq, kind: "edit", state: "done", version: s.version, stored: s.version, refetch: true, locked: false, changes: [{ result: "done" }] });
    });
    sync.edit(write("One", "Two, Anna", "Three"));
    expect(await sync.flush()).toBe(false);
    expect(seen.offers.map((o) => o.theirs)).toEqual(["One, Ben"]);
    expect(s.doc).toEqual(write("One, Ben", "Two, Anna", "Three"));
  });

  /** Ben writes while Anna does; she sees his text when hers is refused. */
  async function bothWrite(old: string[], bens: string[], annas: string[]) {
    const s = server();
    const seen = await editor(s);
    const write = (...paragraphs: string[]) => heading(page(), "aaaa", paragraphs.join("\n\n"));
    seen.sync.edit(write(...old));
    await seen.sync.flush();
    s.doc = write(...bens);
    s.version++;
    s.script.push((batch) => ok({ seq: batch.seq, kind: "edit", state: "done", version: s.version, refetch: true, locked: false, changes: [{ result: "rejected", code: "conflict", reason: "Ben changed this." }] }));
    seen.sync.edit(write(...annas));
    await seen.sync.flush();
    return { s, write, ...seen };
  }

  it.each([
    ["the only paragraph", ["We build bridges."], ["We build steel bridges."], ["We build stone bridges.", "Call us today."]],
    ["the last one", ["Hello.", "We build bridges."], ["Hello.", "We build steel bridges."], ["Hello.", "We build stone bridges.", "Call us today."]],
    ["one with my new one above", ["Hello.", "We build bridges.", "Bye."], ["Hello.", "We build steel bridges.", "Bye."], ["Hello.", "Call us today.", "We build stone bridges.", "Bye."]],
    ["one they wrote afresh", ["Hello.", "We build bridges.", "Bye."], ["Hello.", "Tunnels, too!", "Bye."], ["Hello.", "Call us today.", "We build stone bridges.", "Bye."]],
  ])("shares a new paragraph beside the one we both changed: %s", async (_, old, bens, annas) => {
    const { s, sync, seen, write } = await bothWrite(old, bens, annas);
    const theirs = bens[old.indexOf("We build bridges.")];
    const shared = annas.map((p) => (p === "We build stone bridges." ? theirs : p));
    expect(seen.offers).toMatchObject([{ path: AAAA, theirs }]);
    expect(seen.page).toEqual(write(...annas));
    expect(s.doc).toEqual(write(...shared));
    expect(sync.unsentText()).toEqual(["We build stone bridges."]);
    // Ben goes on in it, twice.
    for (const more of [`${theirs} Ben`, `Ben: ${theirs}`]) {
      s.doc = write(...shared.map((p) => (p === theirs || p === `${theirs} Ben` ? more : p)));
      shared[shared.findIndex((p) => p === theirs || p === `${theirs} Ben`)] = more;
      s.version++;
      await sync.refresh();
      expect(seen.offers).toMatchObject([{ path: AAAA, theirs: more }]);
      expect(seen.page).toEqual(write(...annas));
      expect(await sync.flush()).toBe(false);
      expect(s.doc).toEqual(write(...shared));
    }
    sync.choose(seen.offers[0], false);
    expect(await sync.flush()).toBe(true);
    expect([seen.page, s.doc]).toEqual([write(...shared), write(...shared)]);
  });

  it("shares a paragraph typed after theirs was offered", async () => {
    const { s, sync, write } = await bothWrite(["We build bridges."], ["We build steel bridges."], ["We build stone bridges."]);
    sync.edit(write("Call us today.", "We build stone bridges.", "Or tomorrow."));
    expect(await sync.flush()).toBe(false);
    expect(s.doc).toEqual(write("Call us today.", "We build steel bridges.", "Or tomorrow."));
  });

  it("a text we both started is one choice", async () => {
    const { s, sync, seen, write } = await bothWrite([""], ["Ben starts."], ["Anna starts.", "And goes on."]);
    expect(seen.offers).toMatchObject([{ path: AAAA, theirs: "Ben starts." }]);
    expect(s.doc).toEqual(write("Ben starts."));
    sync.choose(seen.offers[0], true);
    expect(await sync.flush()).toBe(true);
    expect(s.doc).toEqual(write("Anna starts.", "And goes on."));
  });

  it.each([
    ["below", ["Ben starts.", "Ben second."]],
    ["above", ["Ben second.", "Ben starts."]],
  ])("it stays one choice when they go on in it before I chose: %s", async (_, more) => {
    const { s, sync, seen, write } = await bothWrite([""], ["Ben starts."], ["Anna starts.", "And goes on."]);
    s.doc = write(...more);
    s.version++;
    await sync.refresh();
    await sync.flush();
    expect(seen.offers).toMatchObject([{ path: AAAA, theirs: more.join("\n\n") }]);
    expect([s.doc, seen.page]).toEqual([write(...more), write("Anna starts.", "And goes on.")]);
    // They took it out again: nothing is left to choose about.
    s.doc = write("");
    s.version++;
    await sync.refresh();
    expect(await sync.flush()).toBe(true);
    expect([seen.offers, s.doc]).toEqual([[], write("Anna starts.", "And goes on.")]);
  });

  it.each([["", 1], ["One.\n\nTwo.", 2]])("never puts out what somebody else wrote unasked (start: %j)", async (start, seed) => {
    let x = seed;
    const upTo = (n: number): number => (x = (x * 48271) % 2147483647) % n;
    for (let round = 0; round < 150; round++) {
      const s = server(heading(page(), "aaaa", start));
      const { sync, seen } = await editor(s);
      const text = (doc: PageSchema): string => String(doc.sections![0].props!.heading);
      const add = (was: string, word: string): string => {
        const parts = was === "" ? [] : was.split("\n\n");
        const at = upTo(parts.length + 1);
        if (upTo(3) > 0 && at < parts.length) parts[at] += ` ${word}`;
        else parts.splice(at, 0, word);
        return parts.join("\n\n");
      };
      const bens: string[] = [];
      const conflict = (batch: any) => (batch.base_version === s.version ? null : ok({ seq: batch.seq, kind: "edit", state: "done", version: s.version, refetch: true, locked: false, changes: batch.changes.map(() => ({ result: "rejected", code: "conflict", reason: "Ben changed this." })) }));
      for (let i = 0; i < 8; i++) {
        if (upTo(2)) {
          bens.push(`Ben${i}`);
          s.doc = heading(s.doc, "aaaa", add(text(s.doc), `Ben${i}`));
          s.version++;
        } else sync.edit(heading(seen.page!, "aaaa", add(text(seen.page!), `Anna${i}`)));
        s.script.splice(0, Infinity, ...Array.from({ length: 6 }, () => conflict));
        if (upTo(3)) await sync.refresh();
        await sync.flush();
        expect(bens.filter((w) => !text(s.doc).includes(w)), `round ${round}: ${text(s.doc)}`).toEqual([]);
      }
    }
  });

  it("a discard takes the texts to choose with it", async () => {
    const s = server();
    const { sync, seen, type } = await editor(s);
    s.script.push((batch) => {
      s.doc = heading(s.doc, "bbbb", "Ben");
      s.version = 2;
      type("bbbb", "Anna too");
      return s.apply(batch);
    });
    type("aaaa", "Anna");
    await sync.flush();
    expect(seen.offers).toHaveLength(1);
    sync.discard(page());
    expect(await sync.flush()).toBe(true);
    expect([seen.offers, s.doc]).toEqual([[], page()]);
  });

  it("goes on typing in a field the server tidied up", async () => {
    const s = server();
    const { sync, seen, type } = await editor(s);
    s.script.push((batch) => {
      s.doc = heading(s.doc, "aaaa", "Tidy");
      s.version = 2;
      type("aaaa", "<x>Tidy and more");
      return ok({ seq: batch.seq, kind: "edit", state: "done", version: 2, refetch: true, locked: false, changes: [{ result: "done" }] });
    });
    type("aaaa", "<x>Tidy");
    await sync.flush();
    expect(s.doc.sections![0].props.heading).toBe("<x>Tidy and more");
    expect(seen.refused).toEqual([]);
  });

  it("sends the very same batch again after a dropped connection, once applied", async () => {
    const s = server();
    const { sync, seen, type } = await editor(s);
    s.script.push(
      (batch) => {
        s.apply(batch);
        throw new TypeError("Failed to fetch");
      },
      () => no(503, "A batch of this channel is being received right now.", undefined, 1),
      () => no(429, "Too many batches", undefined, 60),
    );
    type("aaaa", "Once");
    expect(await sync.flush()).toBe(true);
    expect(s.pushes).toHaveLength(4);
    expect(new Set(s.pushes.map((p) => JSON.stringify(p))).size).toBe(1);
    expect(s.version).toBe(2);
    expect(seen.slept).toEqual([500, 1000, 60000]);
    expect(seen.states.map((x) => x.status)).toContain("retrying");
  });

  it("asks for the answer when the page was busy", async () => {
    const s = server();
    const { sync, type } = await editor(s);
    s.script.push((batch) => {
      s.apply(batch);
      return ok({ seq: 1, state: "queued" }, 202);
    });
    type("aaaa", "Busy");
    expect(await sync.flush()).toBe(true);
    expect(s.calls.filter((c) => c === "/status")).toHaveLength(1);
    expect(s.pushes).toHaveLength(1);
  });

  it("takes a new channel when another tab uses this one", async () => {
    const s = server();
    const { sync, type } = await editor(s);
    s.script.push(() => no(409, "This channel is in use elsewhere", "channel"));
    type("aaaa", "Mine");
    expect(await sync.flush()).toBe(true);
    expect(s.pushes.map((p) => [p.channel, p.seq])).toEqual([["ch1", 1], ["ch2", 1]]);
  });

  it("gets a batch left over from before a reload answered first", async () => {
    const s = server();
    const { sync, type } = await editor(s);
    s.script.push(() => no(409, "Batch 4 is still waiting.", "waiting"));
    type("aaaa", "Mine");
    expect(await sync.flush()).toBe(true);
    expect(s.calls.slice(-3)).toEqual(["/push", "/status", "/push"]);
  });

  it("stops when the draft is locked, keeps the typing, and does not open a new draft unasked", async () => {
    for (const answer of [
      () => no(409, "Locked by Ben, 1 Jan.", "locked"),
      (b: any) => ok({ seq: b.seq, kind: "edit", state: "done", version: 1, refetch: true, locked: true, changes: [{ result: "rejected", reason: "Locked by Ben, 1 Jan." }] }),
    ]) {
      const s = server();
      const { sync, seen, type } = await editor(s);
      s.script.push(answer);
      type("aaaa", "Mine");
      expect(await sync.flush()).toBe(false);
      expect(sync.getState()).toMatchObject({ status: "stopped", code: "locked", reason: "Locked by Ben, 1 Jan." });
      type("aaaa", "Mine too");
      expect(await sync.flush()).toBe(false);
      expect(s.pushes).toHaveLength(1);
      expect(s.calls.filter((c) => c === "/open")).toHaveLength(1);
      // Opened again on purpose: the typing comes along.
      s.draft = 2;
      s.doc = heading(page(), "bbbb", "New draft");
      await sync.open();
      expect(await sync.flush()).toBe(true);
      expect(s.pushes[1].draft).toBe(2);
      expect(seen.page).toEqual(heading(heading(page(), "aaaa", "Mine too"), "bbbb", "New draft"));
    }
  });

  it("keeps a refused edit on the page, and tries again after the next one", async () => {
    const s = server();
    const { sync, seen, type } = await editor(s);
    s.script.push(() => no(400, "Change 0 is too big: at most 64 KB."));
    type("aaaa", "Long");
    expect(await sync.flush()).toBe(false);
    expect(sync.getState()).toMatchObject({ status: "refused", reason: "Change 0 is too big: at most 64 KB." });
    expect(seen.page).toEqual(heading(page(), "aaaa", "Long"));
    type("aaaa", "Short");
    expect(await sync.flush()).toBe(true);
    expect(s.doc).toEqual(heading(page(), "aaaa", "Short"));
  });

  it("holds back only the edit that clashes, and sends the others", async () => {
    const s = server();
    const { sync, seen } = await editor(s);
    s.script.push((batch) => {
      s.doc = heading(s.doc, "aaaa", "Ben");
      s.version = 2;
      return ok({ seq: batch.seq, kind: "edit", state: "done", version: 2, refetch: true, locked: false, changes: [{ result: "rejected", code: "with_others", reason: "Another change in this batch was refused, so none of it was saved." }, { result: "rejected", code: "conflict", reason: "Ben changed this." }, { result: "rejected", code: "with_others", reason: "Another change in this batch was refused, so none of it was saved." }] });
    });
    sync.edit({ ...heading(heading(page(), "aaaa", "Anna"), "bbbb", "Anna too"), title: "Anna's" });
    expect(await sync.flush()).toBe(false);
    expect([seen.refused, seen.offers]).toMatchObject([[], [{ path: AAAA, theirs: "Ben" }]]);
    const both = { ...heading(heading(page(), "aaaa", "Ben"), "bbbb", "Anna too"), title: "Anna's" };
    expect(s.doc).toEqual(both);
    expect(seen.page).toEqual(heading(both, "aaaa", "Anna"));
    expect(s.pushes).toHaveLength(2);
  });

  it("a change that is too big holds nothing else up", async () => {
    const s = server();
    const { sync, seen, type } = await editor(s);
    const big = "x".repeat(50);
    const limit = (batch: any) => (batch.changes?.some((c: any) => c.props?.heading === big) ? no(400, "Too big.", "too_big") : null);
    for (let i = 0; i < 6; i++) s.script.push(limit);
    type("aaaa", big);
    type("bbbb", "Fine");
    expect(await sync.flush()).toBe(false);
    expect(s.doc).toEqual(heading(page(), "bbbb", "Fine"));
    expect(sync.getState()).toMatchObject({ status: "refused", reason: "Too big." });
    type("bbbb", "Finer");
    await sync.flush();
    expect(s.doc).toEqual(heading(page(), "bbbb", "Finer"));
    expect(seen.page).toEqual(heading(heading(page(), "bbbb", "Finer"), "aaaa", big));
    expect(await sync.act("record")).toBeNull();
    type("aaaa", "Short");
    expect(await sync.flush()).toBe(true);
    expect(sync.getState().status).toBe("saved");
  });

  it("what is typed while the draft opens is pending, and a flush waits for it", async () => {
    const s = server();
    let open!: () => void;
    const channel = draftChannel(s.request as any, { storage: null, bus: () => null });
    const sync = new DraftSync<PageSchema>(TARGET, { ops: pageOps, request: s.request as any, channel, delay: 0, onPage: () => undefined });
    s.request.mockImplementationOnce(() => new Promise((r) => (open = () => r(ok({ target: TARGET, draft: 1, version: 1, format: "page/1", document: page() })))));
    void sync.open(page());
    sync.edit(heading(page(), "aaaa", "Early"));
    expect(sync.pending()).toBe(true);
    expect(sync.getState().status).toBe("saving");
    const agent = sync.agent([{ op: "set_meta", title: "By the agent" }], draftChannel(s.request as any, { who: "chat", storage: null, bus: () => null }));
    open();
    expect(await sync.flush()).toBe(true);
    expect((await agent).after.title).toBe("By the agent");
    expect(s.doc).toEqual({ ...heading(page(), "aaaa", "Early"), title: "By the agent" });
  });

  it("does not go on saying it retries once an answer came", async () => {
    const s = server();
    const { sync } = await editor(s);
    s.version = 2;
    const real = s.request.getMockImplementation()!;
    let fails = 2;
    s.request.mockImplementation(async (m: string, path: string, body?: any) => (path === "/open" && fails-- > 0 ? no(503, "Busy") : real(m, path, body)));
    await sync.refresh();
    expect(sync.getState()).toMatchObject({ status: "saved", version: 2 });
  });

  it("reads the draft again when the page moved on under an idle one", async () => {
    const s = server();
    const { sync } = await editor(s);
    s.request.mockResolvedValueOnce(ok({ page: "vid:2", draft: 1, version: 1, outdated: true, locked: null }));
    await sync.refresh();
    expect(s.calls.filter((c) => c === "/open")).toHaveLength(2);
  });

  it("opens the page again when its version is no longer kept", async () => {
    const s = server();
    const { sync, type } = await editor(s);
    s.version = 90;
    s.script.push(() => no(409, "Version 1 is no longer kept.", "reopen"));
    type("aaaa", "Mine");
    expect(await sync.flush()).toBe(true);
    expect(s.pushes.map((p) => p.base_version)).toEqual([1, 90]);
  });

  it("records only after everything typed is in the draft", async () => {
    const s = server();
    const { sync, type } = await editor(s);
    type("aaaa", "Mine");
    expect((await sync.act("record"))?.changes).toEqual([{ result: "done" }]);
    expect(s.pushes.map((p) => p.kind ?? "edit")).toEqual(["edit", "record"]);
    s.script.push(() => no(400, "Too big"));
    type("aaaa", "Bad");
    expect(await sync.act("record")).toBeNull();
    expect(s.pushes).toHaveLength(3);
  });

  it("shows what somebody typed just before my Record, so I do not type over it", async () => {
    const s = server();
    const { sync, seen } = await editor(s);
    s.doc = heading(s.doc, "aaaa", "Ben");
    s.version = 2;
    s.script.push((batch) => ok({ seq: batch.seq, kind: "record", state: "done", version: 2, refetch: false, locked: false, changes: [{ result: "done" }] }));
    await sync.act("record");
    expect(seen.page).toEqual(s.doc);
  });

  it("reads the page before the rest of a batch when somebody else was in it", async () => {
    const s = server();
    const { sync, seen } = await editor(s);
    s.doc = heading(s.doc, "bbbb", "Ben");
    s.version = 2;
    s.script.push(() => no(400, "Change 0 is too big.", "too_big"));
    sync.edit(heading(heading(page(), "aaaa", "Anna"), "bbbb", "Anna too"));
    await sync.flush();
    expect(s.doc).toEqual(heading(heading(page(), "aaaa", "Anna"), "bbbb", "Ben"));
    expect(seen.offers.map((o) => o.theirs)).toEqual(["Ben"]);
  });

  it("an answer read late does not make somebody else's edit mine", async () => {
    const s = server();
    const { sync, seen } = await editor(s);
    // Stored, then Ben changes the same field, then I hear about mine.
    s.script.push((batch) => {
      s.doc = heading(s.doc, "aaaa", "Ben");
      s.version = 3;
      sync.edit(heading(page(), "aaaa", "Anna!"));
      return ok({ seq: batch.seq, kind: "edit", state: "done", version: 3, stored: 2, refetch: true, locked: false, changes: [{ result: "done" }] });
    });
    sync.edit(heading(page(), "aaaa", "Anna"));
    await sync.flush();
    expect(s.doc).toEqual(heading(page(), "aaaa", "Ben"));
    expect(seen.offers.map((o) => o.theirs)).toEqual(["Ben"]);
  });

  it("shows a saved page the way the server tidied it, unless more was typed", async () => {
    const s = server();
    const { sync, seen } = await editor(s);
    sync.edit(heading(page(), "aaaa", "Hi "));
    await sync.flush();
    sync.saved(heading(page(), "aaaa", "Else"));
    expect(seen.page).not.toEqual(heading(page(), "aaaa", "Else"));
    sync.saved(page());
    expect(seen.page).toEqual(page());
  });

  it("start new opens the new draft", async () => {
    const s = server();
    const { sync } = await editor(s);
    s.script.push((b) => {
      s.draft = 2;
      s.version = 1;
      return ok({ seq: b.seq, kind: "start_new", state: "done", version: 1, refetch: true, locked: true, changes: [{ result: "done" }] });
    });
    await sync.act("start_new");
    expect(sync.getState()).toMatchObject({ status: "saved", draft: 2 });
  });

  it("sends a big change as several batches", async () => {
    const s = server({ ...page(), sections: Array.from({ length: 150 }, (_, i) => ({ id: `s${1000 + i}`, component: "hero", props: { heading: "x" } })) });
    const { sync, seen } = await editor(s);
    sync.edit({ ...seen.page!, sections: seen.page!.sections!.map((x) => ({ ...x, props: { heading: "y" } })) });
    expect(await sync.flush()).toBe(true);
    expect(s.pushes.map((p) => [p.base_version, p.changes.length])).toEqual([[1, 100], [2, 50]]);
    expect(s.doc.sections!.every((x) => x.props.heading === "y")).toBe(true);
  });

  it("refresh looks for others' changes, but not over my typing", async () => {
    const s = server();
    const { sync, seen, type } = await editor(s);
    s.doc = heading(s.doc, "bbbb", "Ben");
    s.version = 2;
    await sync.refresh();
    expect(seen.page).toEqual(heading(page(), "bbbb", "Ben"));
    type("aaaa", "Mine");
    await sync.refresh();
    expect(s.calls.filter((c) => c === "/open")).toHaveLength(2);
    await sync.flush();
  });
});

describe("words somebody else replaced", () => {
  const LONG = "First.\n\nSecond.";
  const start = (): PageSchema => heading(page(), "aaaa", LONG);
  const ben = [{ name: "Ben", you: false, agent: false }];
  /** Somebody else's edit, already in the draft. */
  const theirs = (s: ReturnType<typeof server>, value: string, by: object[] = ben): void => {
    s.doc = heading(s.doc, "aaaa", value);
    s.version++;
    s.by = by;
  };

  it("are told to their writer, who has nothing unsent, with who did it", async () => {
    const s = server(start());
    const { sync, seen, type } = await editor(s);
    type("aaaa", `${LONG} I wrote this for twenty minutes.`);
    await sync.flush();
    // One click on "back to saved" in Ben's tab.
    theirs(s, LONG);
    await sync.refresh();
    expect(seen.page!.sections![0].props!.heading).toBe(LONG);
    expect(seen.refused).toEqual([{ reason: "Ben replaced text you wrote, so it is no longer in the draft.", lead: "Your text:", text: ["Second. I wrote this for twenty minutes."] }]);
    // Once.
    theirs(s, "First.");
    await sync.refresh();
    expect(seen.refused).toHaveLength(1);
  });

  it("are told when typed bit by bit, and when the section goes", async () => {
    const s = server(start());
    const { sync, seen, type } = await editor(s);
    for (const more of [" Fresh br", " Fresh bread", " Fresh bread daily."]) {
      type("aaaa", LONG + more);
      await sync.flush();
    }
    s.doc = { ...s.doc, sections: s.doc.sections!.slice(1) };
    s.version++;
    s.by = ben;
    await sync.refresh();
    expect(seen.refused.map((r) => r.text)).toEqual([["Second. Fresh bread daily."]]);
  });

  it("are not told when a word was corrected, the text moved, or somebody took out their own", async () => {
    const s = server(start());
    const { sync, seen, type } = await editor(s);
    type("aaaa", `${LONG} Our bread is baked evry morning.`);
    await sync.flush();
    theirs(s, "First.\n\nSecond. Our bread is baked every morning.\n\nBen's own.");
    await sync.refresh();
    theirs(s, "Second. Our bread is baked every morning.\n\nFirst.");
    await sync.refresh();
    expect(seen.refused).toEqual([]);
  });

  it("are not told when the person took them out, or discarded", async () => {
    const s = server(start());
    const { sync, seen, type } = await editor(s);
    type("aaaa", `${LONG} Mine for now.`);
    await sync.flush();
    type("aaaa", LONG);
    await sync.flush();
    theirs(s, "First.");
    await sync.refresh();
    type("aaaa", "First. Again mine.");
    await sync.flush();
    sync.discard(start());
    await sync.flush();
    theirs(s, "Third.");
    await sync.refresh();
    expect(seen.refused).toEqual([]);
  });

  it("a choice somebody changed is no lost text", async () => {
    const s = server(start());
    const { sync, seen, type } = await editor(s);
    type("aaaa", "inverted");
    await sync.flush();
    theirs(s, "muted");
    await sync.refresh();
    expect(seen.refused).toEqual([]);
  });

  it("the person's assistant replaced them on their own word; another tab is named", async () => {
    const s = server(start());
    const { sync, seen, type } = await editor(s);
    type("aaaa", `${LONG} Mine, for the assistant.`);
    await sync.flush();
    theirs(s, LONG, [{ name: "Your assistant", you: true, agent: true }]);
    await sync.refresh();
    expect(seen.refused).toEqual([]);
    type("aaaa", `${LONG} Mine once more, here.`);
    await sync.flush();
    theirs(s, LONG, [{ name: "You", you: true, agent: false }]);
    await sync.refresh();
    expect(seen.refused.map((r) => r.reason)).toEqual(["You replaced this text in another tab, so it is no longer in the draft."]);
  });

  it("asks the server who wrote since this tab last looked", async () => {
    const s = server(start());
    const { sync, type } = await editor(s);
    type("aaaa", `${LONG} Mine.`);
    await sync.flush();
    theirs(s, LONG);
    await sync.refresh();
    expect(s.request.mock.calls.filter(([, path]) => path === "/open").pop()![2]).toMatchObject({ since: { draft: 1, version: 2 } });
  });

  it("an offered text names whose it is", async () => {
    const s = server(start());
    const { sync, seen, type } = await editor(s);
    theirs(s, "Ben's first.\n\nSecond.");
    type("aaaa", "My first.\n\nSecond.");
    s.script.push((b) => ok({ seq: b.seq, kind: "edit", state: "done", version: s.version, refetch: false, locked: false, changes: [{ result: "rejected", code: "conflict", reason: "Clash." }] }));
    await sync.flush();
    expect(seen.offers).toMatchObject([{ theirs: "Ben's first.", by: "Ben" }]);
  });

  it("knows whether putting a field back takes only the person's own work", async () => {
    const s = server(start());
    const { sync, seen, type } = await editor(s);
    type("aaaa", `${LONG} Mine.`);
    await sync.flush();
    expect(sync.onlyMine(start())).toBe(true);
    theirs(s, `Ben. ${LONG} Mine.`);
    await sync.refresh();
    expect(sync.onlyMine(start())).toBe(false);
    // Typed over it since: still his words in it.
    type("aaaa", `Ben. ${LONG} Mine, more.`);
    await sync.flush();
    expect(sync.onlyMine(start())).toBe(false);
    expect(sync.onlyMine(seen.page!)).toBe(true);
    // Back to the saved text, and on from there: his words are out of it.
    type("aaaa", LONG);
    await sync.flush();
    type("aaaa", `${LONG} Mine again.`);
    await sync.flush();
    expect(sync.onlyMine(start())).toBe(true);
  });
});

describe("a server that fails", () => {
  it.each([500, 502, 504, 429])("is said in the words used without a connection (%i)", async (status) => {
    const s = server();
    const { sync, seen, type } = await editor(s);
    for (let i = 0; i < 3; i++) s.script.push(() => ({ status, body: null, retryAfter: null }));
    type("aaaa", "Mine");
    await sync.flush();
    expect([...new Set(seen.states.filter((x) => x.status === "retrying").map((x) => x.reason))]).toEqual([""]);
    expect(sync.getState().status).toBe("saved");
  });
});

describe("draftChannel", () => {
  /** Two tabs on one bus. */
  const wire = () => {
    const all = new Set<{ fns: Set<any> }>();
    return () => {
      const me = { fns: new Set<any>() };
      all.add(me);
      return {
        addEventListener: (_: string, f: any) => me.fns.add(f),
        removeEventListener: (_: string, f: any) => me.fns.delete(f),
        postMessage: (data: any) => all.forEach((o) => o !== me && [...o.fns].forEach((f) => f({ data }))),
      } as unknown as BroadcastChannel;
    };
  };
  const store = (from: Record<string, string> = {}) => {
    const m = new Map(Object.entries(from));
    return { getItem: (k: string) => m.get(k) ?? null, setItem: (k: string, v: string) => void m.set(k, v), removeItem: (k: string) => void m.delete(k), dump: () => Object.fromEntries(m) };
  };

  it("goes on numbering after a reload; a duplicated tab gets its own", async () => {
    const s = server();
    const bus = wire();
    const mine = store();
    const first = draftChannel(s.request as any, { storage: mine, bus, wait: 5 });
    expect(await first.id()).toBe("ch1");
    expect([first.next(), first.next()]).toEqual([1, 2]);

    const copy = draftChannel(s.request as any, { storage: store(mine.dump()), bus, wait: 5 });
    expect(await copy.id()).toBe("ch2");
    expect(copy.next()).toBe(1);

    const reloaded = draftChannel(s.request as any, { storage: mine, bus: wire(), wait: 5 });
    expect(await reloaded.id()).toBe("ch1");
    expect(reloaded.next()).toBe(3);
  });

  it("opens one channel for two callers at once", async () => {
    const s = server();
    const channel = draftChannel(s.request as any, { storage: null, bus: () => null });
    expect(await Promise.all([channel.id(), channel.id()])).toEqual(["ch1", "ch1"]);
  });
});

describe("draftRequest", () => {
  it("fetches the session token once, and again when Drupal no longer takes it", async () => {
    resetCsrf();
    vi.stubGlobal("window", { location: new URL("http://site.test/atelier"), aincientChat: { apiBase: "/atelier", csrfTokenUrl: "/session/token" } });
    let token = 0;
    const sent: string[] = [];
    const fetcher = vi.fn(async (url: string, init: any) => {
      if (String(url).endsWith("/session/token")) return new Response(`t${++token}`);
      sent.push(new Headers(init.headers).get("X-CSRF-Token") ?? "");
      return sent[sent.length - 1] === "t1" && sent.length > 1 ? new Response("<html>", { status: 403 }) : Response.json({ ok: 1 });
    });
    vi.stubGlobal("fetch", fetcher);
    const request = draftRequest();
    await request("POST", "/open", {});
    expect((await request("POST", "/open", {})).status).toBe(200);
    expect(sent).toEqual(["t1", "t1", "t2"]);
    vi.unstubAllGlobals();
  });
});

describe("looking for other people's edits", () => {
  it("shows them, and leaves the page alone when there are none", async () => {
    const s = server();
    const { sync, seen } = await editor(s);
    const before = seen.page;
    await sync.refresh();
    expect(seen.page).toBe(before);
    s.doc = { ...s.doc, title: "Theirs" };
    s.version++;
    await sync.refresh();
    expect(seen.page!.title).toBe("Theirs");
  });

  it("does not move the person to a draft somebody started", async () => {
    const s = server();
    const { sync, seen } = await editor(s);
    s.draft = 2;
    s.doc = { ...s.doc, title: "The new draft" };
    await sync.refresh();
    expect(sync.getState()).toMatchObject({ status: "stopped", code: "locked", draft: 1, reason: "Locked by Ana, 1 Jan: test" });
    expect(s.calls.filter((c) => c === "/open")).toHaveLength(1);
    expect(seen.page!.title).toBe("Home");
    await sync.open();
    expect(sync.getState()).toMatchObject({ status: "saved", draft: 2 });
    expect(seen.page!.title).toBe("The new draft");
  });
});

it("says why a draft could not be opened", async () => {
  const s = server();
  s.request.mockResolvedValueOnce(no(403, "Not yours."));
  const sync = new DraftSync<PageSchema>(TARGET, { ops: pageOps, request: s.request as any, channel: draftChannel(s.request as any, { storage: null, bus: () => null }), onPage: () => undefined });
  await expect(sync.open()).rejects.toThrow("Not yours.");
  expect(sync.getState()).toMatchObject({ status: "stopped", reason: "Not yours." });
});

describe("the chat agent's edits", () => {
  const rename = (title: string) => ({ op: "set_meta", title });
  const agentLine = (s: ReturnType<typeof server>) => draftChannel(s.request as any, { who: "chat", storage: null, bus: () => null });

  it("go in as a machine's, after what the person typed, on the page as it is by then", async () => {
    const s = server();
    const { sync, seen, type } = await editor(s);
    type("aaaa", "Mine");
    s.doc = heading(s.doc, "bbbb", "Theirs");
    s.version++;
    const edit = await sync.agent([rename("By the agent")], agentLine(s));
    expect(s.pushes.map((b) => [b.channel, b.seq])).toEqual([["ch1", 1], ["ch2", 1]]);
    expect(s.request.mock.calls.filter(([, path]) => path === "/channel").map(([, , body]) => body.kind)).toEqual(["person", "machine"]);
    expect(edit).toMatchObject({ refused: [], stopped: "", before: { title: "Home" }, after: { title: "By the agent" } });
    expect(edit.before.sections!.map((x) => x.props!.heading)).toEqual(["Mine", "Theirs"]);
    expect(seen.page).toEqual(edit.after);
  });

  it("leave out and report the ones refused", async () => {
    const s = server();
    const { sync } = await editor(s);
    const reject = (batch: any): DraftResponse => ok({ kind: "edit", seq: batch.seq, state: "done", version: s.version, refetch: true, locked: false, changes: [{ result: "rejected", reason: "No such section." }, { result: "rejected", code: "with_others", reason: "Another change in this batch was refused, so none of it was saved." }] });
    s.script.push(reject);
    const bad = { op: "remove_section", id: "zzzz" };
    const edit = await sync.agent([bad, rename("New")], agentLine(s));
    expect(edit.refused).toEqual([{ op: bad, reason: "No such section." }]);
    expect(edit.after.title).toBe("New");
    expect(sync.getState().status).toBe("saved");
  });

  it("try again on the page of somebody who was faster", async () => {
    const s = server();
    const { sync } = await editor(s);
    s.script.push((batch) => {
      s.doc = { ...s.doc, title: "Faster" };
      s.version++;
      return ok({ kind: "edit", seq: batch.seq, state: "done", version: s.version, refetch: true, locked: false, changes: [{ result: "rejected", reason: "Conflicts with version 2." }] });
    });
    const edit = await sync.agent([rename("Agent")], agentLine(s));
    expect(edit).toMatchObject({ refused: [], before: { title: "Faster" }, after: { title: "Agent" } });
  });

  it("carry the code and facts of what was refused, for the card", async () => {
    const s = server();
    const { sync } = await editor(s);
    const pairs = [{ name: "Hero", count: 2 }];
    s.script.push((batch) => ok({ kind: "edit", seq: batch.seq, state: "done", version: 1, refetch: true, locked: false, changes: [{ result: "rejected", code: "switch_first", reason: "Ask first.", facts: { pairs } }] }));
    const edit = await sync.agent([{ op: "set_meta", title: "x" }], draftChannel(s.request as any, { who: "chat", storage: null, bus: () => null }));
    expect(edit.refused).toEqual([{ op: { op: "set_meta", title: "x" }, code: "switch_first", reason: "Ask first.", facts: { pairs } }]);
  });

  it("stop on a locked draft, with the reason", async () => {
    const s = server();
    const { sync } = await editor(s);
    s.script.push((batch) => ok({ kind: "edit", seq: batch.seq, state: "done", version: 1, refetch: true, locked: true, changes: [{ result: "rejected", reason: "Locked by Ana." }] }));
    const edit = await sync.agent([rename("Agent")], agentLine(s));
    expect(edit.stopped).toBe("Locked by Ana.");
    expect(sync.getState()).toMatchObject({ status: "stopped", code: "locked" });
    expect((await sync.agent([rename("Again")], agentLine(s))).stopped).toBe("Locked by Ana.");
    expect(s.pushes).toHaveLength(1);
  });

  it("do not blame the person for a batch the server cannot take", async () => {
    const s = server();
    const { sync } = await editor(s);
    s.script.push(() => no(400, "Too big."));
    const edit = await sync.agent([rename("Agent")], agentLine(s));
    expect(edit.refused[0].reason).toBe("Too big.");
    expect(sync.getState().status).toBe("saved");
  });
});

describe("the pace", () => {
  const paced = async (s: ReturnType<typeof server>) => {
    const sync = new DraftSync<PageSchema>(TARGET, { ops: pageOps, request: s.request as any, channel: draftChannel(s.request as any, { storage: null, bus: () => null }), onPage: () => undefined });
    await sync.open();
    return sync;
  };
  beforeEach(() => void vi.useFakeTimers());
  afterEach(() => void vi.useRealTimers());

  it("typing without a pause stays well under the server's limit", async () => {
    const s = server();
    const sync = await paced(s);
    for (let i = 0; i < 400; i++) {
      sync.edit(heading(page(), "aaaa", `typed ${i}`));
      await vi.advanceTimersByTimeAsync(150);
    }
    expect(s.pushes.length).toBeGreaterThan(20);
    expect(s.pushes.length).toBeLessThanOrEqual(41);
    await vi.advanceTimersByTimeAsync(2000);
    expect(s.doc.sections![0].props.heading).toBe("typed 399");
  });

  it("a finished change and leaving a field do not wait", async () => {
    const s = server();
    const sync = await paced(s);
    sync.edit(heading(page(), "aaaa", "chosen"), true);
    await vi.advanceTimersByTimeAsync(1);
    expect(s.pushes).toHaveLength(1);
    sync.edit(heading(page(), "aaaa", "typed"));
    await vi.advanceTimersByTimeAsync(50);
    expect(s.pushes).toHaveLength(1);
    sync.now();
    await vi.advanceTimersByTimeAsync(1);
    expect(s.pushes).toHaveLength(2);
  });

  it("even many finished changes stay under it", async () => {
    const s = server();
    const sync = await paced(s);
    for (let i = 0; i < 300; i++) {
      sync.edit(heading(page(), "aaaa", `choice ${i}`), true);
      await vi.advanceTimersByTimeAsync(200);
    }
    expect(s.pushes.length).toBeLessThan(60);
  });
});

describe("while somebody else's pen is tied", () => {
  const BEN = "Only Ben can write right now.";

  it("keeps what was typed, sends nothing, and sends it when the pen is loose", async () => {
    const s = server();
    const { sync, seen, type } = await editor(s);
    s.who = whoIs(BEN);
    s.script.push(() => no(409, BEN, "watching"));
    type("aaaa", "Mine");
    expect(await sync.flush()).toBe(false);
    expect(sync.getState()).toMatchObject({ status: "watching", reason: BEN });
    expect(sync.pending()).toBe(true);
    expect(await sync.flush()).toBe(false);
    expect(await sync.act("record")).toBeNull();
    expect(s.pushes).toHaveLength(1);
    // Ben changes something else; it shows, with mine still on the page.
    s.doc = heading(s.doc, "bbbb", "Ben");
    s.version = 2;
    await sync.refresh();
    expect(seen.page).toEqual(heading(heading(page(), "aaaa", "Mine"), "bbbb", "Ben"));
    expect(sync.getState().status).toBe("watching");
    s.who = whoIs();
    await sync.refresh();
    // By itself, at the usual pace.
    await vi.waitFor(() => expect(sync.getState().status).toBe("saved"), 4000);
    expect(s.doc).toEqual(heading(heading(page(), "aaaa", "Mine"), "bbbb", "Ben"));
    expect(seen.refused).toEqual([]);
  });

  it("text on the field the holder changed waits for the choice, and is not put over theirs", async () => {
    const s = server();
    const { sync, seen, type } = await editor(s);
    s.who = whoIs(BEN);
    s.script.push(() => no(409, BEN, "watching"));
    type("aaaa", "Mine");
    await sync.flush();
    s.doc = heading(s.doc, "aaaa", "Ben");
    s.version = 2;
    await sync.refresh();
    expect(s.doc).toEqual(heading(page(), "aaaa", "Ben"));
    expect([seen.offers.map((o) => o.theirs), sync.unsentText()]).toEqual([["Ben"], ["Mine"]]);
  });

  it("a discard that is refused is dropped, never sent later", async () => {
    const s = server();
    const { sync, seen, type } = await editor(s);
    type("aaaa", "Shared");
    await sync.flush();
    s.who = whoIs(BEN);
    s.script.push(() => {
      // Ben has written meanwhile: his words are not mine to be told.
      s.doc = heading(s.doc, "bbbb", "Bens words");
      s.version++;
      return no(409, BEN, "watching");
    });
    sync.discard(page());
    await sync.flush();
    expect(sync.pending()).toBe(false);
    expect(seen.page).toEqual(s.doc);
    expect(seen.refused).toEqual([{ reason: `${BEN} Nothing was discarded.`, text: [] }]);
    const before = s.doc;
    s.who = whoIs();
    await sync.refresh();
    await sync.flush();
    expect(s.doc).toEqual(before);
  });

  it("typing after a discard stays when the answer says it got in, and that the pen is tied", async () => {
    const s = server();
    const { sync, seen, type } = await editor(s);
    type("aaaa", "Shared");
    await sync.flush();
    s.script.push((batch) => {
      const answer = s.apply(batch);
      type("bbbb", "Mine");
      s.who = whoIs(BEN);
      return ok({ ...answer.body, who: s.who });
    });
    seen.page = page();
    sync.discard(page());
    await sync.flush();
    expect(s.doc).toEqual(page());
    expect(seen.refused).toEqual([]);
    expect(sync.getState().status).toBe("watching");
    expect(sync.unsent()).toMatchObject([{ id: "bbbb", props: { heading: "Mine" } }]);
  });

  it("a discard made while typing is on its way is dropped, the typing stays", async () => {
    const s = server();
    const { sync, seen, type } = await editor(s);
    s.script.push((batch) => {
      const answer = s.apply(batch);
      sync.discard(page());
      s.who = whoIs(BEN);
      return ok({ ...answer.body, who: s.who });
    });
    type("aaaa", "Mine");
    await sync.flush();
    expect(sync.pending()).toBe(false);
    expect(seen.page).toEqual(heading(page(), "aaaa", "Mine"));
    expect(seen.refused).toEqual([{ reason: `${BEN} Nothing was discarded.`, text: [] }]);
  });

  it("the rest of a discard that partly clashed is dropped too, not sent later", async () => {
    const s = server();
    const { sync, seen, type } = await editor(s);
    type("aaaa", "Shared");
    type("bbbb", "Shared");
    await sync.flush();
    s.script.push(
      (batch) => {
        s.doc = heading(s.doc, "bbbb", "Ben");
        s.version++;
        return ok({ seq: batch.seq, kind: "edit", state: "done", version: s.version, refetch: true, locked: false, changes: batch.changes.map((c: any) => ({ result: "rejected", ...(c.id === "bbbb" ? { code: "rule", reason: "Clash" } : { code: "with_others", reason: "Another change in this batch was refused." }) })) });
      },
      () => ((s.who = whoIs(BEN)), no(409, BEN, "watching")),
    );
    sync.discard(page());
    await sync.flush();
    expect(sync.pending()).toBe(false);
    expect(seen.page).toEqual(s.doc);
    expect(seen.refused[seen.refused.length - 1]).toEqual({ reason: `${BEN} Nothing was discarded.`, text: [] });
  });

  it("the rest of a discard is dropped when reading the page says the pen is tied", async () => {
    const s = server();
    const { sync, seen, type } = await editor(s);
    type("aaaa", "Shared");
    type("bbbb", "Shared");
    await sync.flush();
    s.script.push((batch) => {
      s.doc = heading(s.doc, "bbbb", "Ben");
      s.version++;
      s.who = whoIs(BEN);
      return ok({ seq: batch.seq, kind: "edit", state: "done", version: s.version, refetch: true, locked: false, changes: batch.changes.map((c: any) => ({ result: "rejected", ...(c.id === "bbbb" ? { code: "rule", reason: "Clash" } : { code: "with_others", reason: "Another change in this batch was refused." }) })) });
    });
    sync.discard(page());
    await sync.flush();
    expect(sync.pending()).toBe(false);
    expect(seen.page).toEqual(s.doc);
  });

  it("a discard with nothing to send is over at once", async () => {
    const s = server();
    const { sync, seen, type } = await editor(s);
    type("aaaa", "Typo");
    sync.discard(page());
    seen.page = page();
    s.script.push(() => ((s.who = whoIs(BEN)), no(409, BEN, "watching")));
    type("aaaa", "Mine");
    await sync.flush();
    expect(seen.refused).toEqual([]);
    expect(sync.unsent()).toMatchObject([{ id: "aaaa", props: { heading: "Mine" } }]);
  });

  it("typing on its way stays when it is refused and a discard was made meanwhile", async () => {
    const s = server();
    const { sync, seen, type } = await editor(s);
    s.script.push(() => {
      sync.discard(page());
      s.who = whoIs(BEN);
      return no(409, BEN, "watching");
    });
    type("aaaa", "Mine");
    await sync.flush();
    expect(seen.page).toEqual(heading(page(), "aaaa", "Mine"));
    expect(sync.unsent()).toMatchObject([{ id: "aaaa", props: { heading: "Mine" } }]);
    expect(seen.refused).toEqual([{ reason: `${BEN} Nothing was discarded.`, text: [] }]);
  });

  it("a discard that got in leaves later typing alone", async () => {
    const s = server();
    const { sync, seen, type } = await editor(s);
    type("aaaa", "Shared");
    await sync.flush();
    sync.discard(page());
    seen.page = page();
    await sync.flush();
    expect(s.doc).toEqual(page());
    s.who = whoIs(BEN);
    s.script.push(() => no(409, BEN, "watching"));
    type("bbbb", "Mine");
    await sync.flush();
    expect(sync.pending()).toBe(true);
    expect(seen.refused).toEqual([]);
  });

  it("refused under the lock is the same, and is no refused edit", async () => {
    const s = server();
    const { sync, seen, type } = await editor(s);
    s.script.push((batch) => {
      s.who = whoIs(BEN);
      return ok({ seq: batch.seq, kind: "edit", state: "done", version: 1, refetch: false, locked: false, who: s.who, changes: [{ result: "rejected", code: "watching", reason: BEN }] });
    });
    type("aaaa", "Mine");
    expect(await sync.flush()).toBe(false);
    expect(sync.getState().status).toBe("watching");
    expect(seen.refused).toEqual([]);
    expect(sync.pending()).toBe(true);
  });

  it("the part of a long batch that got in before is not sent again", async () => {
    const s = server();
    const { sync } = await editor(s);
    s.doc = { ...page(), sections: Array.from({ length: 110 }, (_, i) => ({ id: `s${i}`, component: "hero", props: { heading: "x" } })) };
    s.version = 2;
    await sync.refresh();
    s.script.push(() => null, () => ((s.who = whoIs(BEN)), no(409, BEN, "watching")));
    sync.edit({ ...s.doc, sections: s.doc.sections!.map((x) => ({ ...x, props: { heading: "y" } })) });
    await sync.flush();
    expect(s.pushes).toHaveLength(2);
    expect(sync.unsent()).toHaveLength(10);
  });

  it("the assistant may write while its person watches", async () => {
    const s = server();
    const { sync } = await editor(s);
    s.who = whoIs("Only your assistant can write right now.", { name: "Ana", agent: true, you: true, writing: true, left: 300 });
    await sync.refresh();
    expect(sync.getState().status).toBe("watching");
    const done = await sync.agent([{ op: "update_section", id: "aaaa", props: { heading: "Agent" } } as any], draftChannel(s.request as any, { storage: null, bus: () => null, who: "chat" }));
    expect(done.refused).toEqual([]);
    expect(s.doc).toEqual(heading(page(), "aaaa", "Agent"));
    expect(sync.getState().status).toBe("watching");
  });

  it("an assistant that only watches is told why; its person goes on", async () => {
    const s = server();
    const { sync, type } = await editor(s);
    s.script.push(() => no(409, "This assistant only watches this page right now.", "watching"));
    const done = await sync.agent([{ op: "update_section", id: "aaaa", props: { heading: "Agent" } } as any], draftChannel(s.request as any, { storage: null, bus: () => null, who: "chat" }));
    expect(done.refused).toEqual([{ op: expect.anything(), code: "watching", reason: "This assistant only watches this page right now." }]);
    expect(sync.getState().status).toBe("saved");
    type("bbbb", "Mine");
    expect(await sync.flush()).toBe(true);
  });

  it("tying sends what was typed first, and a refusal is told", async () => {
    const s = server();
    const { sync, type } = await editor(s);
    type("aaaa", "Mine");
    await sync.pen("tie", "me");
    expect(s.calls.slice(-2)).toEqual(["/push", "/pen"]);
    s.request.mockImplementationOnce(async () => ({ status: 409, body: { error: BEN, who: whoIs(BEN) }, retryAfter: null }));
    await expect(sync.pen("tie", "me")).rejects.toThrow(BEN);
    expect(sync.getState().status).toBe("watching");
  });
});

describe("the last words, when the tab is closed", () => {
  /** What still runs then: promises, no timers. */
  const lastBreath = async (): Promise<void> => {
    for (let i = 0; i < 50; i++) await Promise.resolve();
  };

  it("go out at once, not after the pause", async () => {
    const s = server();
    const { sync, type } = await editor(s);
    type("aaaa", "Last");
    await lastBreath();
    expect(s.pushes).toHaveLength(0);
    sync.leave();
    await lastBreath();
    expect(s.pushes.map((b) => b.changes)).toEqual([[{ op: "update_section", id: "aaaa", props: { heading: "Last" } }]]);
    await vi.waitFor(() => expect(sync.getState().status).toBe("saved"));
    sync.leave();
    await lastBreath();
    expect(s.pushes).toHaveLength(1);
  });

  it("do not wait for a look at what others did", async () => {
    const s = server();
    const { sync, type } = await editor(s);
    let answer!: () => void;
    const usual = s.request.getMockImplementation()!;
    s.request.mockImplementation(async (method, path, body) => {
      if (path === "/look") await new Promise<void>((r) => (answer = r));
      return usual(method, path, body);
    });
    const looked = sync.refresh();
    await lastBreath();
    type("aaaa", "Last");
    sync.leave();
    await lastBreath();
    expect(s.pushes.map((b) => b.changes)).toEqual([[{ op: "update_section", id: "aaaa", props: { heading: "Last" } }]]);
    // The person stayed after all: the late answer changes nothing.
    answer();
    await looked;
    await vi.waitFor(() => expect(sync.getState().status).toBe("saved"));
    expect(s.doc.sections![0].props.heading).toBe("Last");
    expect(s.pushes).toHaveLength(1);
  });

  it("never go out beside a batch on its way: its result is not known", async () => {
    const s = server();
    const { sync, type } = await editor(s);
    let answer!: () => void;
    s.script.push((batch) => new Promise((r) => (answer = () => r(s.apply(batch)))));
    type("aaaa", "A");
    sync.leave();
    await vi.waitFor(() => expect(s.pushes).toHaveLength(1));
    type("aaaa", "AB");
    sync.leave();
    await lastBreath();
    expect(s.pushes).toHaveLength(1);
    expect(sync.pending()).toBe(true);
    answer();
    // The person stayed after all: nothing is lost.
    await vi.waitFor(() => expect(s.doc.sections![0].props.heading).toBe("AB"), { timeout: 4000 });
  });

  it("the rest of them follows right after the answer, without the pause", async () => {
    const s = server();
    const channel = draftChannel(s.request as any, { storage: null, bus: () => null });
    let shown = page();
    const sync = new DraftSync<PageSchema>(TARGET, { ops: pageOps, request: s.request as any, channel, delay: 60_000, gap: 60_000, onPage: (p) => (shown = p) });
    await sync.open();
    let answer!: () => void;
    s.script.push((batch) => new Promise((r) => (answer = () => r(s.apply(batch)))));
    sync.edit((shown = heading(shown, "aaaa", "A")));
    sync.leave();
    await vi.waitFor(() => expect(s.pushes).toHaveLength(1));
    sync.edit((shown = heading(shown, "aaaa", "AB")));
    sync.leave();
    answer();
    await vi.waitFor(() => expect(s.doc.sections![0].props.heading).toBe("AB"));
    sync.close();
  });

  it("typed while the page was opening: they follow as soon as it is there", async () => {
    const s = server();
    const sync = new DraftSync<PageSchema>(TARGET, { ops: pageOps, request: s.request as any, channel: draftChannel(s.request as any, { storage: null, bus: () => null }), delay: 60_000, gap: 60_000, onPage: () => undefined });
    const opened = sync.open(page());
    sync.edit(heading(page(), "aaaa", "Early"));
    sync.leave();
    await opened;
    await vi.waitFor(() => expect(s.doc.sections![0].props.heading).toBe("Early"));
    sync.close();
  });

  it("with nothing left to say, later typing keeps its pace", async () => {
    const s = server();
    const { sync, type } = await editor(s);
    let answer!: () => void;
    s.script.push((batch) => new Promise((r) => (answer = () => r(s.apply(batch)))));
    type("aaaa", "A");
    sync.leave();
    await vi.waitFor(() => expect(s.pushes).toHaveLength(1));
    sync.leave();
    answer();
    await vi.waitFor(() => expect(sync.getState().status).toBe("saved"));
    type("aaaa", "AB");
    await new Promise((r) => setTimeout(r, 50));
    expect(s.pushes).toHaveLength(1);
    sync.close();
  });

  it("the browser finishes a push after the page is gone, unless it is too long", async () => {
    resetCsrf();
    vi.stubGlobal("window", { location: new URL("http://site.test/atelier"), aincientChat: { apiBase: "/atelier", csrfTokenUrl: "/session/token" } });
    const kept: [string, boolean][] = [];
    vi.stubGlobal("fetch", async (url: string, init: any) => {
      if (String(url).endsWith("/session/token")) return new Response("t");
      kept.push([String(url).split("/drafts")[1], init.keepalive === true]);
      return Response.json({});
    });
    const request = draftRequest();
    await request("POST", "/push", { a: "short" });
    await request("POST", "/push", { a: "ü".repeat(33_000) });
    await request("POST", "/look", {});
    expect(kept).toEqual([["/push", true], ["/push", false], ["/look", false]]);
    vi.unstubAllGlobals();
  });
});

describe("a line that goes wrong (0681)", () => {
  let line: FaultyServer;
  let s: ReturnType<typeof server>;
  const limits = LIMITS as Record<string, number>;
  const normal = { ...LIMITS };
  const numbers = (kind?: string) => [...new Set(s.pushes.filter((b) => b.kind === kind).map((b) => b.seq))];
  /** What came in at the door, also what the server never saw. */
  const sent = (path: string) => line.seen.filter((x) => x.path.endsWith(path));
  /** All is well, also on a busy machine: 80 ms is only for a line that is silent. */
  const heal = (): void => {
    line.heal();
    Object.assign(limits, normal);
  };
  const silence = (rule: Partial<FaultRule> = {}) => line.break({ fault: "silent", path: /\/push$/, ...rule });

  beforeEach(async () => {
    s = server();
    line = await faultyServer({
      answer: async ({ method, path, body }) => {
        if (path === "/session/token") return { body: "t" };
        if (path === "/status") return { body: "1" };
        const { status, body: said, retryAfter } = await s.request(method, path.split("/drafts")[1], body ? JSON.parse(body) : undefined);
        return { status, body: JSON.stringify(said), headers: retryAfter ? { "Retry-After": String(retryAfter) } : {} };
      },
    });
    vi.stubGlobal("window", { location: new URL(line.url), aincientChat: { apiBase: `${line.url}/atelier`, csrfTokenUrl: `${line.url}/session/token` } });
    Object.assign(limits, { read: 80, write: 80, quick: 80 });
    resetCsrf();
  });
  afterEach(async () => {
    Object.assign(limits, normal);
    vi.unstubAllGlobals();
    await line.close();
  });

  async function open() {
    const request = draftRequest();
    const channel = draftChannel(request, { storage: null, bus: () => null });
    let shown = page();
    const sync = new DraftSync<PageSchema>(TARGET, { ops: pageOps, request, channel, delay: 0, gap: 0, sleep: (ms) => new Promise((r) => setTimeout(r, ms / 50)), onPage: (p) => (shown = p) });
    await sync.open();
    return { sync, request, type: (value: string) => sync.edit((shown = heading(shown, "aaaa", value))) };
  }
  const stored = () => s.doc.sections![0].props.heading;

  it.each([["lost", 1], ["lost", 3], ["silent", 2], ["stall", 2], ["half", 1], [500, 2], [502, 2]] as const)("%s, %i times: it is stored once, under one number", async (fault, times) => {
    const { sync, type } = await open();
    line.break({ fault, times, path: /\/push$/ });
    type("Mine");
    expect(await sync.flush()).toBe(true);
    expect([stored(), s.version, numbers()]).toEqual(["Mine", 2, [1]]);
    expect(sent("/push")).toHaveLength(times + 1);
  });

  it("silent for good: whoever waits is let go, and it goes on by itself when the server is back", async () => {
    const { sync, type } = await open();
    silence();
    type("Mine");
    const from = Date.now();
    await expect(within(() => sync.flush(), 200)).rejects.toBeInstanceOf(NotYetError);
    expect(Date.now() - from).toBeLessThan(400);
    expect(sync.pending()).toBe(true);
    heal();
    await vi.waitFor(() => expect(sync.getState().status).toBe("saved"), { timeout: 4000 });
    expect([stored(), s.version]).toEqual(["Mine", 2]);
  });

  it("an action given up while it waits never runs", async () => {
    const { sync, type } = await open();
    silence();
    type("Mine");
    await expect(within((gone) => sync.act("record", {}, wish(gone)), 150)).rejects.toBeInstanceOf(NotYetError);
    await expect(within((gone) => sync.pen("tie", "me", wish(gone)), 50)).rejects.toBeInstanceOf(NotYetError);
    await expect(within((gone) => sync.agent([{ op: "set_meta", title: "By the agent" }], draftChannel(draftRequest(), { storage: null, bus: () => null, who: "chat" }), wish(gone)), 50)).rejects.toBeInstanceOf(NotYetError);
    heal();
    await sync.flush();
    await new Promise((r) => setTimeout(r, 100));
    expect(stored()).toBe("Mine");
    expect(numbers("record")).toEqual([]);
    expect(s.doc.title).toBe("Home");
    expect(sent("/pen")).toEqual([]);
    // The next one does.
    expect(await sync.act("record")).toMatchObject({ state: "done" });
  });

  it("one the server refused for now is given up too, and does not run later", async () => {
    const { sync } = await open();
    for (let i = 0; i < 20; i++) s.script.push(() => no(429, "Too often.", "rate"));
    await expect(within((gone) => sync.act("record", {}, wish(gone)), 100)).rejects.toBeInstanceOf(NotYetError);
    await new Promise((r) => setTimeout(r, 700));
    s.script.length = 0;
    await sync.flush();
    await new Promise((r) => setTimeout(r, 700));
    expect(s.answers.size).toBe(0);
  });

  it("one that is on its way is joined by the same again, and by nothing else", async () => {
    const { sync, type } = await open();
    silence({ path: /\/(push|status)$/ });
    const first = sync.act("record", { shown: 1 }, wish(AbortSignal.timeout(100)));
    await vi.waitFor(() => expect(sent("/push").length).toBeGreaterThan(0));
    await new Promise((r) => setTimeout(r, 120));
    await expect(sync.act("update")).rejects.toThrow("still under way");
    const again = sync.act("record", { shown: 1 });
    type("Typed since");
    heal();
    expect(await again).toBe(await first);
    expect(await sync.flush()).toBe(true);
    expect([numbers("record"), numbers("update"), stored()]).toEqual([[1], [], "Typed since"]);
    // Over: the next one is a new one.
    await sync.act("record", { shown: 1 });
    expect(numbers("record")).toHaveLength(2);
  });

  it("one that left, never arrived and was given up does not happen later: a brand would go live", async () => {
    const { sync, type } = await open();
    silence({ times: 1 });
    await expect(within((gone) => sync.act("record", {}, wish(gone)), 50)).rejects.toBeInstanceOf(NotYetError);
    type("Mine");
    expect(await sync.flush()).toBe(true);
    expect([numbers("record"), stored()]).toEqual([[], "Mine"]);
    // One that did arrive counts, although its answer was lost.
    line.break({ fault: "lost", path: /\/push$/ });
    silence({ path: /\/status$/ });
    await expect(within((gone) => sync.act("record", {}, wish(gone)), 50)).rejects.toBeInstanceOf(NotYetError);
    heal();
    await sync.flush();
    expect(numbers("record")).toHaveLength(1);
  });

  it("asks again after a minute at most, also when the server says an hour", async () => {
    const { sync, type } = await open();
    s.script.push(() => no(429, "Too many channels.", "rate", 3600));
    type("Mine");
    expect(await sync.flush()).toBe(true);
    // Time runs 50 times as fast here: an hour would take 72 seconds.
    expect(stored()).toBe("Mine");
  });

  it("a second press waits for itself, also when the first is given up", async () => {
    const { sync } = await open();
    for (let i = 0; i < 3; i++) s.script.push(() => no(429, "Too often.", "rate"));
    const first = within((gone) => sync.act("record", { shown: 1 }, wish(gone)), 60).catch((e) => e);
    const second = sync.act("record", { shown: 1 });
    expect(await first).toBeInstanceOf(NotYetError);
    expect(await second).toMatchObject({ state: "done" });
  });

  it("what was sent is still under way when another one was queued behind it", async () => {
    const { sync } = await open();
    silence({ path: /\/(push|status)$/ });
    const update = wish();
    const waits = within((gone) => ((update.gone = gone), sync.act("update", {}, update)), 100).catch((e) => e);
    const save = wish();
    void sync.act("record", {}, save).catch(() => undefined);
    expect(await waits).toBeInstanceOf(NotYetError);
    expect([update.way.sent, save.way.sent]).toEqual([true, false]);
    await expect(sync.act("version", {})).rejects.toThrow("still under way");
    heal();
  });

  it("a pen without an answer: who holds it says whether it was done", async () => {
    const { sync } = await open();
    const me = (): DraftWhoAnswer => ({ ...whoIs(), tied: { name: "You", agent: false, you: true, writing: false, left: 60 } });
    const usual = s.request.getMockImplementation()!;
    s.request.mockImplementation(async (m: string, p: string, body?: any) => (p === "/pen" ? ok({ who: (s.who = me()) }) : usual(m, p, body)));
    line.break({ fault: "lost", path: /\/pen$/, times: 1 });
    await sync.pen("tie", "me");
    // It never got there.
    silence({ path: /\/pen$/ });
    await expect(sync.pen("untie", "me")).rejects.toThrow("did not answer");
  });

  it("does not use up the hour's channels while the server is silent", async () => {
    const request = vi.fn(async () => {
      throw new Error("The server did not answer in time.");
    });
    let now = 0;
    vi.spyOn(Date, "now").mockImplementation(() => now);
    const channel = draftChannel(async () => ((now += 30_000), request()), { storage: null, bus: () => null });
    while (now < 3_600_000) now += 1000 * ((await channel.id().catch((e) => e.retryAfter as number | null)) as number | null ?? 1);
    expect(request.mock.calls.length).toBeLessThan(30);
    vi.restoreAllMocks();
  });
});

it("a page that was left drops its own channel, not the next page's", async () => {
  const s = server();
  const channel = draftChannel(s.request as any, { storage: null, bus: () => null });
  const old = await channel.id();
  channel.drop(old);
  const next = await channel.id();
  channel.drop(old);
  expect(await channel.id()).toBe(next);
});

it("what the server made of an anchor is not somebody else's change", async () => {
  const s = server();
  const { sync, seen } = await editor(s);
  const anchor = (value: string): PageSchema => ({ ...page(), sections: page().sections!.map((x) => (x.id === "aaaa" ? { ...x, props: { ...x.props, anchor: value } } : x)) });
  sync.edit(anchor("Über uns"));
  await sync.flush();
  sync.saved(anchor("uber-uns"));
  expect(seen.page).toEqual(anchor("uber-uns"));
  expect(seen.refused).toEqual([]);
});
