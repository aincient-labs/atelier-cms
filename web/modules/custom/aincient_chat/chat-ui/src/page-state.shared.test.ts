// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

/**
 * page-state on a shared draft (docs/shared-drafts.md): edits go out by
 * themselves, and "saved" means "in a version".
 * The server is a small stand-in.
 */
vi.mock("./flow", () => ({ ensureStudio: vi.fn(), activeStudioKey: () => "content" }));
vi.mock("./console-config", () => ({ apiUrl: (path: string) => `/atelier${path}`, csrfTokenUrl: () => "/session/token", loginStatusUrl: () => "" }));

type Store = typeof import("./page-state");
let store: Store;
const looking: ReturnType<typeof setInterval>[] = [];
/** A path answers only when its promise is done. */
let hold: Record<string, Promise<unknown>>;
let calls: { path: string; body: any }[];
/** What the site has: the saved page, its version id, and the shared draft. */
let site: { clash?: string; list?: { body: any; status: number }; after?: () => void; page: any; vid: number; canEdit: boolean; draft: number; doc: any; version: number; reject: string; rejectCode: string; push?: any; open: ((n: number) => { status: number; body: any } | null) | null; opens: number; dropped: any[]; borrowed?: any[]; progress: any; who?: any; closed?: { error: string; code: string }; state?: string };

const saved = () => ({ type: "landing", title: "Home", sections: [{ id: "aaaa", component: "hero", props: { heading: "Hi" } }] });

async function respond(url: string, init?: RequestInit): Promise<Response> {
  const path = url.replace("/atelier", "").split("?")[0];
  const body = init?.body ? JSON.parse(String(init.body)) : null;
  calls.push({ path, body });
  await hold[path];
  const json = (value: unknown, status = 200): Response => new Response(JSON.stringify(value), { status });
  if (path === "/session/token") return new Response("t");
  if (path.endsWith("/schema")) return json({ node_id: Number(path.split("/")[2]), schema: structuredClone(site.page), base_vid: site.vid, can_edit: site.canEdit, ...(site.state ? { moderation_state: site.state } : {}) });
  if (site.closed && /^\/drafts\/(look|push|open)$/.test(path)) return json(site.closed, 409);
  if (path === "/drafts/channel") return json({ channel: "ch", kind: "person" }, 201);
  if (path === "/drafts/translate") return json({ created: true }, 201);
  if (path === "/drafts/look") return json({ page: `vid:${site.vid}`, draft: body.draft, version: site.version, locked: null, who: site.who });
  if (path === "/drafts/progress" && site.progress === "down") return json({ error: "x" }, 503);
  if (path === "/drafts/progress") return json(site.progress ?? { active: null, locked: 0, ask: false, may_start_new: true, owners: [] });
  if (path === "/drafts/locked") return json({ drafts: site.draft > 1 ? [{ draft: 1, reason: "Locked" }] : [] });
  if (path === "/drafts/open") {
    const special = site.open?.(++site.opens);
    if (special) return json(special.body, special.status);
    return json({ page: `vid:${site.vid}`, draft: site.draft, version: site.version, format: "page/1", document: structuredClone(site.doc), who: site.who });
  }
  if (path === "/drafts/status") return json({ answers: [] });
  if (path === "/drafts/pen") return json({ who: (site.who = { tied: null, refusal: null, actors: [], did: body.do }) });
  if (path === "/drafts/push" && body.draft !== site.draft) return json({ error: "Locked by Ana.", code: "locked" }, 409);
  if (path === "/drafts/push" && site.push) return json(site.push, 409);
  if (path === "/drafts/push" && site.clash && body.changes) {
    // Somebody else changed the title since: theirs stays.
    [site.doc.title, site.clash] = [site.clash, undefined];
    return json({ kind: "edit", seq: body.seq, state: "done", version: ++site.version, refetch: true, locked: false, changes: body.changes.map(() => ({ result: "rejected", code: "conflict", reason: "Ben changed this." })) });
  }
  if (path === "/drafts/push") {
    const change = site.reject && body.kind ? { result: "rejected", code: site.rejectCode, reason: site.reject } : { result: "done" };
    if (body.kind === "record" && !site.reject) {
      site.page = structuredClone(site.doc);
      site.vid++;
    }
    const written = body.kind === "record" && !site.reject ? `vid:${site.vid}:hash` : null;
    // What somebody else does right after this batch.
    if (written) site.after?.();
    if (body.kind === "start_new" && !site.reject) site = { ...site, progress: null };
    if (body.kind === "start_new") site = { ...site, draft: site.draft + 1, version: 1, doc: structuredClone(site.page) };
    for (const op of body.changes ?? []) {
      if (op.op === "set_meta") site.doc.title = op.title;
      site.version++;
    }
    return json({ kind: body.kind ?? "edit", seq: body.seq, state: "done", version: site.version, refetch: body.kind === "update", locked: false, changes: [change], ...(body.kind === "record" ? { page: written } : {}), ...(body.kind && site.borrowed ? { borrowed: site.borrowed } : {}), ...(body.kind === "update" ? { dropped: site.dropped } : {}) });
  }
  if (path === "/page/publish" && body.base_vid !== site.vid) return json({ error: "stale", current_vid: site.vid }, 409);
  if (path === "/page/publish") return json({ node_id: 5, base_vid: ++site.vid, url: "/home" });
  if (path === "/page/going-live") return site.list ? json(site.list.body, site.list.status) : json({ first: false, changes: [{ label: "Page title", text: site.doc.title, by: ["You"] }], others: [], shown: { draft: site.draft, version: site.version, page: `vid:${site.vid}` } });
  if (path === "/block/save") return json({ node_id: 5, base_vid: 11 });
  if (path === "/block/going-live") return json({ first: false, changes: [], others: [], shown: { vid: site.vid } });
  if (path === "/block/publish") return json({ node_id: 5, base_vid: 12 });
  if (path === "/page/reject") return json({ node_id: 5, base_vid: ++site.vid, can_edit: (site.canEdit = true) });
  if (path === "/page/save") return json({ node_id: 9, base_vid: 1 });
  return json({ error: `no ${path}` }, 500);
}

beforeEach(async () => {
  vi.resetModules();
  calls = [];
  hold = {};
  site = { page: saved(), vid: 10, canEdit: true, draft: 1, doc: { ...saved(), title: "Home, in the draft" }, version: 1, reject: "", rejectCode: "update_first", open: null, opens: 0, dropped: [], progress: null };
  sessionStorage.clear();
  vi.stubGlobal("BroadcastChannel", undefined);
  vi.stubGlobal("fetch", vi.fn(respond));
  const every = globalThis.setInterval;
  vi.spyOn(globalThis, "setInterval").mockImplementation(((...args: Parameters<typeof every>) => {
    const id = every(...args);
    looking.push(id);
    return id;
  }) as typeof every);
  store = await import("./page-state");
});
afterEach(() => {
  // A page left open by one test would go on asking during the next.
  looking.splice(0).forEach((id) => clearInterval(id));
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

const pushes = () => calls.filter((c) => c.path === "/drafts/push").map((c) => c.body);
const type = (title: string) => store.setPageDraft({ ...store.getPageDraft()!, title });
const load = () => store.loadPageIntoStudio("5", null);

describe("while the server does not answer (0681)", () => {
  const never = new Promise<never>(() => {});
  const records = () => pushes().filter((b) => b.kind === "record");
  let waits: typeof import("./wait").WAITS;
  let normal: typeof waits;
  beforeEach(async () => {
    waits = (await import("./wait")).WAITS;
    normal = { ...waits };
    const { LIMITS } = await import("./request");
    // Longer than anybody waits here: what ends a wait is the wait itself.
    Object.assign(LIMITS, { read: 400, write: 400, quick: 400 });
    Object.assign(waits, { leave: 40, open: 60, words: 80, action: 80 });
    await load();
  });
  afterEach(() => void Object.assign(waits, normal));
  const back = (path: string) => delete hold[path];
  const quick = async <T,>(work: Promise<T>): Promise<T> => {
    const from = Date.now();
    try {
      return await work;
    } finally {
      expect(Date.now() - from).toBeLessThan(300);
    }
  };

  it("nobody waits for ever for what was typed, and what they asked for does not happen later", async () => {
    hold["/drafts/push"] = never;
    type("New");
    await quick(expect(store.draftForChat()).rejects.toThrow("not in the shared draft yet"));
    await quick(expect(store.goingLive()).rejects.toThrow("not in the shared draft yet"));
    await quick(expect(store.saveDraft(store.getPageDraft()!, "page", "5", null)).rejects.toThrow("not in the shared draft yet"));
    await quick(expect(store.publishDoc(store.getPageDraft()!, "page", "5", null)).rejects.toThrow("not in the shared draft yet"));
    await quick(expect(store.choosePen("tie")).rejects.toThrow("not in the shared draft yet"));
    await quick(expect(store.readVersion(3)).rejects.toThrow("not in the shared draft yet"));
    back("/drafts/push");
    await vi.waitFor(() => expect(site.doc.title).toBe("New"), { timeout: 4000 });
    await new Promise((r) => setTimeout(r, 100));
    expect(records()).toEqual([]);
    expect(calls.some((c) => c.path === "/page/publish" || c.path === "/drafts/pen")).toBe(false);
    // And now everything works.
    await store.saveDraft(store.getPageDraft()!, "page", "5", null);
    expect(store.getPageBaseline()!.title).toBe("New");
  });

  it("a save that is on its way is not called undone, and not done twice", async () => {
    hold["/drafts/push"] = hold["/drafts/status"] = never;
    const page = store.getPageDraft()!;
    await quick(expect(store.saveDraft(page, "page", "5", null)).rejects.toThrow("may still happen"));
    back("/drafts/push");
    back("/drafts/status");
    waits.action = 4000;
    await store.saveDraft(page, "page", "5", null);
    await vi.waitFor(() => expect(site.vid).toBe(11), { timeout: 4000 });
    // Nobody waits for the answer any more: the next look finds the saved version.
    await vi.waitFor(() => {
      window.dispatchEvent(new Event("focus"));
      expect(store.getModeration().baseVid).toBe(11);
    }, { timeout: 4000 });
    expect(new Set(records().map((b) => b.seq)).size).toBe(1);
  });

  it("another page opens, and the words still arrive", async () => {
    hold["/drafts/push"] = never;
    type("Last words");
    await quick(store.loadPageIntoStudio("6", null));
    expect(store.getPageNode()).toBe("6");
    back("/drafts/push");
    await vi.waitFor(() => expect(site.doc.title).toBe("Last words"), { timeout: 4000 });
  });

  it("a save on a page whose draft does not open says so", async () => {
    hold["/drafts/progress"] = never;
    const loading = store.loadPageIntoStudio("6", null);
    await vi.waitFor(() => expect(store.getPageNode()).toBe("6"));
    await quick(expect(store.saveDraft(store.getPageDraft()!, "page", "6", null)).rejects.toThrow("still being opened"));
    await quick(expect(store.draftForChat()).rejects.toThrow("still being opened"));
    delete hold["/drafts/progress"];
    await loading;
  });

  it("Start new on a silent server ends too, and does not happen later when it never arrived", async () => {
    hold["/drafts/push"] = never;
    await quick(expect(store.startNewPageDraft()).rejects.toThrow("may still happen"));
    back("/drafts/push");
    await vi.waitFor(() => expect(calls.some((c) => c.path === "/drafts/status")).toBe(true), { timeout: 4000 });
    await new Promise((r) => setTimeout(r, 700));
    expect(site.draft).toBe(1);
  });

  it("Start new that could not even leave says that nothing happened, and it never does", async () => {
    hold["/drafts/channel"] = never;
    await quick(expect(store.startNewPageDraft()).rejects.toThrow("Nothing was changed"));
    back("/drafts/channel");
    await new Promise((r) => setTimeout(r, 1500));
    expect(pushes()).toEqual([]);
  });

  it("a pen that left may be tied, whatever is typed meanwhile", async () => {
    hold["/drafts/pen"] = hold["/drafts/look"] = never;
    const tied = store.choosePen("tie");
    await vi.waitFor(() => expect(calls.some((c) => c.path === "/drafts/pen")).toBe(true));
    type("Typed meanwhile");
    await expect(tied).rejects.toThrow("may still happen");
  });

  it("the assistant's edit is not called applied while the draft does not open", async () => {
    hold["/drafts/progress"] = never;
    const loading = store.loadPageIntoStudio("6", null);
    await vi.waitFor(() => expect(store.getPageNode()).toBe("6"));
    const edit = await quick(store.applyAgentOps([{ op: "set_meta", title: "By the agent" }]));
    expect(edit).toMatchObject({ refused: [], stopped: expect.stringContaining("still being opened") });
    delete hold["/drafts/progress"];
    await loading;
    expect(pushes()).toEqual([]);
  });

  it("the assistant's edit waits no longer than any action", async () => {
    hold["/drafts/look"] = never;
    const edit = await quick(store.applyAgentOps([{ op: "set_meta", title: "By the agent" }]));
    expect(edit!.stopped).toContain("Nothing was changed");
    back("/drafts/look");
    await new Promise((r) => setTimeout(r, 700));
    expect(pushes()).toEqual([]);
  });
});

describe("opening a page", () => {
  it("shows the shared draft against the saved page", async () => {
    await load();
    expect(store.getPageDraft()!.title).toBe("Home, in the draft");
    expect(store.getPageBaseline()!.title).toBe("Home");
    expect(store.getSharedDraft()).toMatchObject({ status: "saved", draft: 1 });
  });

  it("joins nothing without edit access", async () => {
    site.canEdit = false;
    await load();
    expect(store.getSharedDraft()).toBeNull();
    expect(store.getPageDraft()!.title).toBe("Home");
  });

  it("keeps what was typed before the draft was there", async () => {
    site.doc = { ...saved(), sections: [{ id: "aaaa", component: "hero", props: { heading: "Theirs" } }] };
    site.open = () => {
      type("Mine");
      return null;
    };
    await load();
    expect(store.getPageDraft()).toMatchObject({ title: "Mine", sections: [{ props: { heading: "Theirs" } }] });
    site.open = null;
    await store.loadPageIntoStudio("5", null);
    expect(site.doc.title).toBe("Mine");
  });

  it("says so when the page is not in this language, and creates it on request", async () => {
    site.open = (n) => (n === 1 ? { status: 409, body: { error: "Not in German.", code: "unwritten" } } : null);
    await store.loadPageIntoStudio("5", "de");
    expect(store.getSharedDraft()).toMatchObject({ status: "stopped", code: "unwritten" });
    await store.createSharedTranslation();
    expect(calls.find((c) => c.path === "/drafts/translate")!.body.target).toEqual({ kind: "page", name: "5", variant: "de" });
    expect(store.getSharedDraft()).toMatchObject({ status: "saved" });
  });
});

describe("saving", () => {
  beforeEach(load);

  it("sends the edits first, then saves a version and compares with it", async () => {
    type("New");
    await store.saveDraft(store.getPageDraft()!, "page", "5", null);
    expect(pushes().map((b) => b.kind ?? "edit")).toEqual(["edit", "record"]);
    expect(calls.some((c) => c.path === "/page/save")).toBe(false);
    expect(store.getPageBaseline()!.title).toBe("New");
    expect(store.getModeration().baseVid).toBe(11);
  });

  it("publishes the version it just saved, without sending the page again", async () => {
    type("New");
    await store.publishDoc(store.getPageDraft()!, "page", "5", null);
    const publish = calls.find((c) => c.path === "/page/publish")!.body;
    expect(publish).toMatchObject({ node_id: "5", base_vid: 11 });
    expect(publish).not.toHaveProperty("schema");
    expect(store.getModeration().baseVid).toBe(12);
  });

  it("lists what goes live with everything typed, and saves only that", async () => {
    type("New");
    const list = await store.goingLive();
    expect(list.changes[0].text).toBe("New");
    expect(calls.find((c) => c.path === "/page/going-live")!.body).toEqual({ node_id: "5" });
    await store.publishDoc(store.getPageDraft()!, "page", "5", null, list.shown);
    expect(pushes().slice(-1)[0]).toMatchObject({ kind: "record", shown: { version: 2, page: "vid:10" } });
  });

  it("publishes nothing when it is not what was shown any more", async () => {
    const list = await store.goingLive();
    site.reject = "Changed.";
    site.rejectCode = "not_as_shown";
    await expect(store.publishDoc(store.getPageDraft()!, "page", "5", null, list.shown)).rejects.toMatchObject({ notAsShown: true });
    expect(calls.some((c) => c.path === "/page/publish")).toBe(false);
  });

  it("offers the way on when the draft does not fit with the saved page", async () => {
    site.list = { status: 409, body: { error: "Both changed it.", code: "update_first", facts: { path: "title" } } };
    await expect(store.goingLive()).rejects.toMatchObject({ name: "SharedRecordError", updateHelps: true });
  });

  it("moves the version that was saved for it, not the newest", async () => {
    type("New");
    site.after = () => void site.vid++;
    const saved = await store.saveDraft(store.getPageDraft()!, "page", "5", null);
    expect(saved.recorded_vid).toBe(11);
    await store.runTransition("submit_for_review", "page", "5", 11).catch(() => undefined);
    expect(calls.slice(-1)[0]).toMatchObject({ path: "/page/submit-review", body: { base_vid: 11 } });
  });

  it("never publishes what somebody else saved right after it", async () => {
    type("New");
    site.after = () => {
      site.page = { ...structuredClone(site.doc), title: "Ben's" };
      site.vid++;
    };
    await expect(store.publishDoc(store.getPageDraft()!, "page", "5", null)).rejects.toBeInstanceOf(store.RevisionConflictError);
    expect(calls.find((c) => c.path === "/page/publish")!.body.base_vid).toBe(11);
    // What is shown is up to date, so publishing again is a choice made on it.
    expect(store.getModeration().baseVid).toBe(12);
  });

  it("publishes nothing when the server does not say which version it saved", async () => {
    const answer = respond;
    vi.stubGlobal("fetch", async (url: string, init?: RequestInit) => {
      const res = await answer(url, init);
      if (!url.includes("/drafts/push")) return res;
      const { page: _page, ...rest } = await res.json();
      return new Response(JSON.stringify(rest), { status: res.status });
    });
    await expect(store.publishDoc(store.getPageDraft()!, "page", "5", null)).rejects.toThrow();
    expect(calls.some((c) => c.path === "/page/publish")).toBe(false);
  });

  it("publishes nothing when the version could not be saved", async () => {
    site.reject = "Both changed the title. Update from page first.";
    await expect(store.publishDoc(store.getPageDraft()!, "page", "5", null)).rejects.toMatchObject({ name: "SharedRecordError", updateHelps: true });
    expect(calls.some((c) => c.path === "/page/publish")).toBe(false);
    expect(store.getPageBaseline()!.title).toBe("Home");
  });

  it("compares with what somebody else saved", async () => {
    site.page = structuredClone(site.doc);
    site.vid = 20;
    window.dispatchEvent(new Event("focus"));
    await vi.waitFor(() => expect(store.getPageBaseline()!.title).toBe("Home, in the draft"));
    expect(store.getModeration().baseVid).toBe(20);
  });

  it("says how many of the draft's values the page replaced", async () => {
    site.dropped = [{ path: "title", value: "x" }];
    expect(await store.updateFromPage()).toBe(1);
    expect(store.getDraftRefusals()).toMatchObject([{ text: ["x"] }]);
  });
});

it("sends the agent's edits as the agent, and remembers which fields they were", async () => {
  await load();
  const edit = await store.applyAgentOps([{ op: "set_meta", title: "By the agent" }]);
  expect(edit).toMatchObject({ refused: [], stopped: "" });
  expect(calls.filter((c) => c.path === "/drafts/channel").map((c) => c.body)).toEqual([{ kind: "machine", type: "chat" }]);
  expect(store.getPageDraft()!.title).toBe("By the agent");
  expect(store.getPageOrigins().get("title")).toBe("agent");
  store.startNewPage();
  expect(await store.applyAgentOps([{ op: "set_meta", title: "x" }])).toBeNull();
});

it("names the draft a chat turn is about, with everything typed in it, and shows what the server wrote", async () => {
  await load();
  type("Typed just now");
  expect(await store.draftForChat()).toMatchObject({ draft: 1, draft_version: 2, page: { title: "Typed just now" } });
  expect(site.doc.title).toBe("Typed just now");
  site.doc.title = "By the agent";
  site.version++;
  await store.agentWrote(2, ["title"]);
  expect(store.getPageDraft()!.title).toBe("Typed just now");
  await store.agentWrote(1, ["title"]);
  expect(store.getPageDraft()!.title).toBe("By the agent");
  expect(store.getPageOrigins().get("title")).toBe("agent");
  store.startNewPage();
  expect(await store.draftForChat()).toBeNull();
});

it("names a draft that cannot be read, for the server to refuse", async () => {
  site.open = () => ({ status: 409, body: { error: "It cannot be read any more.", code: "unreadable", facts: { draft: 1 } } });
  await load().catch(() => undefined);
  expect(await store.draftForChat()).toEqual({ draft: 1, draft_version: 0 });
});

it("shows the agent the draft, not the text still to be chosen", async () => {
  await load();
  site.clash = "Ben's";
  type("Anna's");
  await vi.waitFor(() => expect(store.getOffers()).toHaveLength(1), { timeout: 4000 });
  expect(store.getPageDraft()!.title).toBe("Anna's");
  expect(await store.draftForChat()).toMatchObject({ draft_version: site.version, page: { title: "Ben's" } });
  expect(site.doc.title).toBe("Ben's");
});

it("the agent waits for a draft that is opening, instead of taking the saved page", async () => {
  let open!: () => void;
  hold["/drafts/open"] = new Promise<void>((r) => (open = r));
  const loading = load();
  await vi.waitFor(() => expect(calls.some((c) => c.path === "/drafts/open")).toBe(true));
  const edit = store.applyAgentOps([{ op: "set_meta", title: "By the agent" }]);
  open();
  await loading;
  expect((await edit)!.before.title).toBe("Home, in the draft");
  expect(store.getPageDraft()!.title).toBe("By the agent");
});

it("an agent's edit does not go into the page opened since", async () => {
  await load();
  const here = store.watchOpenDoc();
  await store.loadPageIntoStudio("6", null);
  const edit = await store.applyAgentOps([{ op: "set_meta", title: "For page 5" }], here);
  expect(edit!.refused).toHaveLength(1);
  expect(pushes()).toEqual([]);
});

it("sends a choice at once, typing in its own time or on leaving the field", async () => {
  await load();
  const field = document.body.appendChild(document.createElement("input"));
  const soon = () => new Promise((r) => setTimeout(r, 60));
  type("Chosen");
  await soon();
  expect(pushes()).toHaveLength(1);
  field.focus();
  type("Typed");
  await soon();
  expect(pushes()).toHaveLength(1);
  field.blur();
  await soon();
  expect(pushes()).toHaveLength(2);
  field.remove();
});

it("a draft that does not open holds nothing up", async () => {
  site.open = () => ({ status: 500, body: { error: "x" } });
  void load();
  await vi.waitFor(() => expect(site.opens).toBeGreaterThan(0));
  expect(store.isPageLoading()).toBe(false);
  type("Typed on it");
  store.startNewPage();
  expect(store.getDraftRefusals()).toMatchObject([{ text: ["Typed on it"], page: "Home" }]);
});

it("reports what was typed when the page is left at the question about its draft", async () => {
  site.progress = { ask: true, active: { draft: 1, unrecorded: true, people: [{ name: "Ana", agent: false, you: false, last: 1, live: true }] }, locked: 0, may_start_new: true, owners: [] };
  let go!: () => void;
  hold["/drafts/progress"] = new Promise<void>((r) => (go = r));
  void load();
  await vi.waitFor(() => expect(calls.some((c) => c.path === "/drafts/progress")).toBe(true));
  type("Typed early");
  go();
  await vi.waitFor(() => expect(store.getDraftGate()).not.toBeNull());
  store.startNewPage();
  expect(store.getDraftRefusals()).toMatchObject([{ text: ["Typed early"], page: "Home" }]);
});

it("a page that loads late does not replace what was opened after it", async () => {
  let go!: () => void;
  hold["/page/5/schema"] = new Promise<void>((r) => (go = r));
  const late = load();
  await vi.waitFor(() => expect(calls.some((c) => c.path === "/page/5/schema")).toBe(true));
  await store.loadPageIntoStudio("7", null);
  go();
  await late;
  expect(store.getPageNode()).toBe("7");
  const again = load();
  store.closeDocToListing();
  await again;
  expect(store.getPageNode()).toBeNull();
});

it("a late answer about a translation does not bring its page back", async () => {
  await load();
  let go!: () => void;
  hold["/page/5/diverge"] = new Promise<void>((r) => (go = r));
  const plain = globalThis.fetch;
  vi.stubGlobal("fetch", vi.fn(async (url: string, init?: RequestInit) => {
    const res = await plain(url, init);
    return url.includes("/diverge") ? new Response("{}", { status: 200 }) : res;
  }));
  const late = store.setTranslationMode("5", "de", "asymmetric");
  await store.loadPageIntoStudio("7", null);
  go();
  await late;
  expect(store.getPageNode()).toBe("7");
});

it("a layout change says which version of the page was seen", async () => {
  await load();
  await store.setTranslationMode("5", "de", "symmetric").catch(() => {});
  expect(calls.find((c) => c.path === "/page/5/converge")!.body).toEqual({ langcode: "de", base_vid: 10 });
});

it("going to a new conversation closes a saved page, but not over unsaved text no draft holds", async () => {
  site.canEdit = false;
  await load();
  type("Typed");
  store.closeSavedDoc();
  expect([store.getPageNode(), store.getPageDraft()!.title]).toEqual(["5", "Typed"]);
  await load();
  store.closeSavedDoc();
  expect(store.getPageNode()).toBeNull();
});

/* No shared draft holds what changes on the page being left while the next one loads. */
describe("a block: what changes while the next page loads", () => {
  const kind = "block";
  const open = () => store.loadBlockIntoStudio("5", null);
  const heading = (text: string) => {
    const page = structuredClone(store.getPageDraft()!);
    page.sections![0].props.heading = text;
    return page;
  };
  let go!: () => void;
  beforeEach(async () => {
    await open();
    hold["/page/7/schema"] = new Promise<void>((r) => (go = r));
  });
  const leave = async () => {
    const next = store.loadPageIntoStudio("7", null);
    return async () => {
      go();
      await next;
      expect(store.getPageNode()).toBe("7");
    };
  };

  it("is told on the next page, the assistant's too, but not what was discarded", async () => {
    type("Discarded");
    const arrive = await leave();
    type("Typed late");
    store.stageAgentEdit(store.getPageDraft()!, heading("By the assistant"));
    await arrive();
    expect(store.getDraftRefusals()).toMatchObject([{ text: ["Typed late", "By the assistant"], page: "Home" }]);
  });

  it("says so too when there are no words to show", async () => {
    const arrive = await leave();
    store.setPageDraft({ ...store.getPageDraft()!, sections: [] });
    await arrive();
    expect(store.getDraftRefusals()).toMatchObject([{ text: [], page: "Home" }]);
  });

  it("is silent about what is being saved, unless that fails", async () => {
    const answers: ((ok: boolean) => void)[] = [];
    const was = fetch;
    vi.stubGlobal("fetch", async (url: string, init?: RequestInit) => {
      if (!url.endsWith("/save")) return was(url, init);
      const ok = await new Promise<boolean>((r) => answers.push(r));
      return ok ? was(url, init) : new Response('{"error":"No."}', { status: 500 });
    });
    for (const ok of [true, false]) {
      const arrive = await leave();
      type("Typed and saved");
      const saved = store.saveDraft(store.getPageDraft()!, kind, "5", null).catch(() => null);
      await vi.waitFor(() => expect(answers).toHaveLength(1));
      await arrive();
      expect(store.getDraftRefusals()).toEqual([]);
      answers.pop()!(ok);
      await saved;
      expect(store.getDraftRefusals()).toMatchObject(ok ? [] : [{ text: ["Typed and saved"], page: "Home" }]);
      hold["/page/7/schema"] = new Promise<void>((r) => (go = r));
      await open();
    }
  });

  it("does not take a slow save for that of the page opened since", async () => {
    let answer!: () => void;
    const answered = new Promise<void>((r) => (answer = r));
    const was = fetch;
    vi.stubGlobal("fetch", async (url: string, init?: RequestInit) => {
      if (url.endsWith("/save")) await answered;
      return was(url, init);
    });
    type("Slowly saved");
    const saved = store.saveDraft(store.getPageDraft()!, kind, "5", null);
    await (await leave())();
    await store.loadBlockIntoStudio("5", null);
    expect(store.getDraftRefusals()).toEqual([]);
    answer();
    await saved;
  });

  it("is silent when nothing changed, or it was saved meanwhile", async () => {
    const arrive = await leave();
    type("Typed and saved");
    await store.saveDraft(store.getPageDraft()!, kind, "5", null);
    await arrive();
    expect(store.getDraftRefusals()).toEqual([]);
  });
});

describe("leaving a page", () => {
  beforeEach(load);

  it("sends what was typed last", async () => {
    type("Last words");
    store.closeDocToListing();
    await vi.waitFor(() => expect(site.doc.title).toBe("Last words"));
    expect(store.getSharedDraft()).toBeNull();
  });

  it("shows the last words at once when the same page is read again", async () => {
    const [read, arrive] = ["/page/5/schema", "/drafts/push"].map((path) => {
      let go!: () => void;
      hold[path] = new Promise<void>((r) => (go = r));
      return go;
    });
    calls = [];
    const again = load();
    await vi.waitFor(() => expect(calls.some((c) => c.path === "/page/5/schema")).toBe(true));
    type("Last words");
    read();
    await again;
    expect(store.getPageDraft()!.title).toBe("Home, in the draft");
    arrive();
    await vi.waitFor(() => expect(store.getPageDraft()!.title).toBe("Last words"));
  });

  it("tells a translator that the original changed, with its new text", async () => {
    site.borrowed = [{ path: "sections/@aaaa/props/heading", value: "Join us today" }];
    await store.saveDraft(store.getPageDraft()!, "page", "5", null);
    expect(store.getDraftRefusals()).toEqual([{ reason: expect.stringContaining("Your translation stays"), lead: "", text: ["Join us today"] }]);
  });

  it("has nothing to lose while edits are on their way", () => {
    type("Typed");
    expect(store.getSharedDraft()!.status).toBe("saving");
    expect(store.sharedEditsStuck()).toBe(false);
  });

  it("tells on the next page what did not get in, with its words", async () => {
    site.open = () => ({ status: 409, body: { error: "Locked by Ana.", code: "locked" } });
    const push = vi.fn();
    vi.stubGlobal("fetch", (url: string, init?: RequestInit) => (url.includes("/drafts/push") ? (push(), Promise.resolve(new Response(JSON.stringify({ error: "Locked by Ana.", code: "locked" }), { status: 409 }))) : respond(url, init)));
    type("Last words");
    store.closeDocToListing();
    await vi.waitFor(() => expect(store.getDraftRefusals()).toEqual([{ reason: "Locked by Ana.", text: ["Last words"], page: "Home" }]));
    expect(push).toHaveBeenCalled();
    store.dismissDraftRefusal(store.getDraftRefusals()[0]);
    expect(store.getDraftRefusals()).toEqual([]);
  });

  it("does not fold a late Publish into the page opened meanwhile", async () => {
    let publish!: () => void;
    hold["/page/publish"] = new Promise<void>((r) => (publish = r));
    const done = store.publishDoc(store.getPageDraft(), "page", "5", null);
    await vi.waitFor(() => expect(calls.some((c) => c.path === "/page/publish")).toBe(true));
    store.startNewPage();
    const state = store.getModeration();
    publish();
    await done;
    expect(store.getPageNode()).toBeNull();
    expect(store.getModeration()).toBe(state);
  });

  it("does not take a block for the page's draft", async () => {
    store.startNewBlock();
    type("A block");
    await new Promise((r) => setTimeout(r, 900));
    expect(pushes().flatMap((b) => b.changes ?? [])).not.toContainEqual(expect.objectContaining({ title: "A block" }));
  });
});

describe("a new page", () => {
  it("is created by the first save, then shared", async () => {
    store.startNewPage();
    type("Fresh");
    site.doc = { ...site.doc, title: "Fresh" };
    await store.saveDraft(store.getPageDraft()!, "page", null, null);
    expect(calls.find((c) => c.path === "/drafts/open")!.body.target.name).toBe("9");
    expect(store.getSharedDraft()).toMatchObject({ status: "saved" });
  });
});

describe("made, but its answer was lost", () => {
  /** A first save whose answer never came, although the page is there. */
  async function lostSave() {
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout", "Date"] });
    store.startNewPage();
    type("Fresh");
    const usual = vi.mocked(fetch).getMockImplementation()!;
    let back = false;
    let saves = 0;
    vi.mocked(fetch).mockImplementation(async (url, init) => {
      if (String(url).endsWith("/page/save")) saves++;
      if (String(url).endsWith("/page/save") || String(url).includes("/once/")) {
        if (!back) throw new TypeError("line");
        return new Response(JSON.stringify({ state: "done", answer: { node_id: 9 } }));
      }
      return usual(url, init);
    });
    const lost = expect(store.saveDraft(store.getPageDraft()!, "page", null, null)).rejects.toThrow("not done twice");
    await vi.advanceTimersByTimeAsync(200_000);
    await lost;
    vi.useRealTimers();
    back = true;
    site.doc = { ...site.doc, title: "Fresh" };
    saves = 0;
    return () => saves;
  }

  it("with one more word it is not made again", async () => {
    const saves = await lostSave();
    type("Fresh one");
    await store.saveDraft(store.getPageDraft()!, "page", null, null);
    expect([store.getPageNode(), site.page.title, saves()]).toEqual(["9", "Fresh one", 0]);
  });

  it("going live is asked about again: somebody else may work in it by now", async () => {
    await lostSave();
    site.doc = { ...site.doc, title: "Fresh, by Ben" };
    const before = site.vid;
    await expect(store.saveDraft(store.getPageDraft()!, "page", null, null, { document: store.getPageDraft()! })).rejects.toMatchObject({ notAsShown: true });
    expect([store.getPageNode(), site.vid]).toEqual(["9", before]);
  });

  it("left meanwhile: the words typed after it are told", async () => {
    await lostSave();
    type("Fresh one");
    const saving = store.saveDraft(store.getPageDraft()!, "page", null, null);
    store.startNewPage();
    await saving;
    expect(JSON.stringify(store.getDraftRefusals())).toContain("Fresh one");
  });
});

it("does not give a new page's node to the document opened while it was saved", async () => {
  let save!: () => void;
  hold["/page/save"] = new Promise<void>((r) => (save = r));
  store.startNewPage();
  type("First");
  const done = store.saveDraft(store.getPageDraft()!, "page", null, null);
  await vi.waitFor(() => expect(calls.some((c) => c.path === "/page/save")).toBe(true));
  store.startNewPage();
  type("Second");
  save();
  await done;
  expect(store.getPageNode()).toBeNull();
  expect(store.getPageDraft()!.title).toBe("Second");
  expect(store.getSharedDraft()).toBeNull();
});

it("a save while the draft is still opening goes into the draft", async () => {
  site.doc = saved();
  let go!: () => void;
  hold["/drafts/progress"] = new Promise<void>((r) => (go = r));
  const loading = load();
  await vi.waitFor(() => expect(calls.some((c) => c.path === "/drafts/progress")).toBe(true));
  type("Early");
  const saving = store.saveDraft(store.getPageDraft()!, "page", "5", null);
  go();
  await Promise.all([loading, saving]);
  expect(calls.some((c) => c.path === "/page/save")).toBe(false);
  expect(site.page.title).toBe("Early");
});

it("asks when the server could not say who is in the draft", async () => {
  site.progress = "down";
  await load();
  expect(store.getDraftGate()).toMatchObject({ unknown: true });
  expect(store.getSharedDraft()).toBeNull();
});

it("saves no page without a title", async () => {
  await load();
  type("");
  await expect(store.saveDraft(store.getPageDraft()!, "page", "5", null)).rejects.toThrow("needs a title");
  expect(pushes().some((b) => b.kind === "record")).toBe(false);
});

it("starts a new draft where the page's own cannot be read", async () => {
  site.open = () => (site.draft === 1 ? { status: 409, body: { error: "Could not be converted.", code: "unreadable", facts: { draft: 1 } } } : null);
  let answer!: () => void;
  hold["/drafts/open"] = new Promise<void>((r) => (answer = r));
  const loading = load();
  await vi.waitFor(() => expect(calls.some((c) => c.path === "/drafts/open")).toBe(true));
  type("Typed early");
  answer();
  await loading;
  expect(store.getSharedDraft()).toMatchObject({ status: "stopped", code: "unreadable", draft: 1 });
  await store.replaceUnreadableDraft();
  expect(store.getSharedDraft()).toMatchObject({ code: "", draft: 2 });
  await vi.waitFor(() => expect(pushes()).toMatchObject([{ kind: "start_new", draft: 1 }, { draft: 2, changes: [{ op: "set_meta", title: "Typed early" }] }]));
});

it("tells once what an update of Atelier kept out", async () => {
  await load();
  site.push = { error: "Older format.", code: "format" };
  type("Typed before the update");
  store.closeDocToListing();
  await vi.waitFor(() => expect(store.getDraftRefusals()).toHaveLength(1));
  await new Promise((r) => setTimeout(r, 50));
  expect(store.getDraftRefusals()).toMatchObject([{ page: "Home", text: ["Typed before the update"] }]);
});

describe("a document without a shared draft going live", () => {
  it("a block goes live as it was listed, from the version it was read in", async () => {
    await store.loadBlockIntoStudio("5", null);
    type("Block");
    // Ben saves it; the list was made with what is here.
    site.vid++;
    const list = await store.goingLive();
    expect(list.shown.vid).toBe(10);
    // The assistant goes on while the person reads the list.
    type("Block, and more");
    await expect(store.publishDoc(store.getPageDraft()!, "block", "5", null, list.shown)).rejects.toMatchObject({ notAsShown: true });
    await expect(store.saveDraft(store.getPageDraft()!, "block", "5", null, list.shown)).rejects.toMatchObject({ notAsShown: true });
    expect(calls.some((c) => c.path === "/block/publish" || c.path === "/block/save")).toBe(false);
    await store.publishDoc(store.getPageDraft()!, "block", "5", null, (await store.goingLive()).shown);
    expect(calls.find((c) => c.path === "/block/publish")!.body).toMatchObject({ base_vid: 10, schema: { title: "Block, and more" } });
  });

  it("lists what is on a page that was never saved", async () => {
    site.list = { status: 200, body: { first: true, changes: [{ label: "Page title", text: "New", by: [] }], others: [], shown: {} } };
    store.startNewPage();
    store.setPageDraft({ ...saved(), title: "New" });
    const list = await store.goingLive();
    expect(list.changes).toHaveLength(1);
    expect(calls.find((c) => c.path === "/page/going-live")!.body).toMatchObject({ schema: { title: "New" } });
    type("Newer");
    await expect(store.saveDraft(store.getPageDraft()!, "page", null, null, list.shown)).rejects.toMatchObject({ notAsShown: true });
  });
});

describe("a page taken back to draft", () => {
  it("joins the shared draft once it may be edited", async () => {
    site.canEdit = false;
    await load();
    expect(store.getSharedDraft()).toBeNull();
    await store.runTransition("reject", "page", "5");
    expect(store.getSharedDraft()).toMatchObject({ status: "saved", draft: 1 });
    type("Typed after it");
    await store.saveDraft(store.getPageDraft()!, "page", "5", null);
    expect(pushes().slice(-1)[0]).toMatchObject({ kind: "record" });
  });

  it("is done when the page cannot be read again after it", async () => {
    await load();
    site.push = { error: "You sent this page to review.", code: "needs_review" };
    type("Typed too late");
    await vi.waitFor(() => expect(store.getSharedDraft()).toMatchObject({ status: "stopped" }));
    const fetching = fetch;
    vi.stubGlobal("fetch", vi.fn((url: string, init?: RequestInit) => (/\/schema/.test(url) ? Promise.reject(new TypeError("offline")) : fetching(url, init))));
    await expect(store.runTransition("reject", "page", "5")).resolves.toBeTruthy();
    vi.stubGlobal("fetch", fetching);
  });

  it("shows the page as it is now, and goes on by itself once it can be edited again", async () => {
    await load();
    const back = () => window.dispatchEvent(new Event("focus"));
    [site.closed, site.state] = [{ error: "Ana sent this page to review.", code: "needs_review" }, "needs_review"];
    type("Typed too late");
    await vi.waitFor(() => expect(store.getSharedDraft()).toMatchObject({ status: "stopped", code: "needs_review" }));
    await vi.waitFor(() => expect(store.getModeration().state).toBe("needs_review"));
    expect(store.getPageDraft()!.title).toBe("Typed too late");
    // Another step while it waits.
    [site.closed, site.state] = [{ error: "Ana archived this page.", code: "archived" }, "archived"];
    back();
    await vi.waitFor(() => expect(store.getSharedDraft()).toMatchObject({ status: "stopped", code: "archived" }));
    await vi.waitFor(() => expect(store.getModeration().state).toBe("archived"));
    [site.closed, site.state] = [undefined, "draft"];
    back();
    await vi.waitFor(() => expect(store.getSharedDraft()).toMatchObject({ status: "saved" }), { timeout: 4000 });
    expect(store.getModeration().state).toBe("draft");
    expect(site.doc.title).toBe("Typed too late");
  });

  it("never goes on by itself in a locked draft", async () => {
    await load();
    [site.draft, site.version] = [2, 1];
    type("Mine");
    await vi.waitFor(() => expect(store.getSharedDraft()).toMatchObject({ status: "stopped", code: "locked" }));
    const opened = site.opens;
    window.dispatchEvent(new Event("focus"));
    await new Promise((r) => setTimeout(r, 50));
    expect(store.getSharedDraft()).toMatchObject({ status: "stopped", code: "locked" });
    expect(site.opens).toBe(opened);
  });

  it("goes on in the tab that was stopped by the review", async () => {
    await load();
    site.push = { error: "You sent this page to review.", code: "needs_review" };
    type("Typed too late");
    await vi.waitFor(() => expect(store.getSharedDraft()).toMatchObject({ status: "stopped" }));
    site.push = undefined;
    await store.runTransition("reject", "page", "5");
    await vi.waitFor(() => expect(store.getSharedDraft()).toMatchObject({ status: "saved" }), { timeout: 4000 });
    expect(site.doc.title).toBe("Typed too late");
  });
});

describe("a draft with other people's work in it", () => {
  const busy = () => ({ ask: true, active: { draft: site.draft, unrecorded: true, people: [{ name: "Ana", agent: false, you: false, last: 1, live: true }] }, locked: 0, may_start_new: true, owners: [] });
  beforeEach(async () => {
    site.progress = busy();
    await load();
  });

  it("is not joined before the person chose", async () => {
    expect(store.getDraftGate()!.active.people[0].name).toBe("Ana");
    expect(store.getSharedDraft()).toBeNull();
    expect(store.getPageDraft()!.title).toBe("Home");
    expect(calls.some((c) => c.path === "/drafts/open")).toBe(false);
    expect((await store.applyAgentOps([{ op: "set_meta", title: "x" }]))!.stopped).not.toBe("");
  });

  it("tells the assistant that nothing may be written before the choice", async () => {
    expect(await store.draftForChat()).toEqual({ draft_undecided: true });
    await store.passDraftGate({ startNew: false });
    expect(await store.draftForChat()).toMatchObject({ draft: 1 });
  });

  it("opens on request, and does not ask this tab again", async () => {
    await store.passDraftGate({ startNew: false });
    expect(store.getDraftGate()).toBeNull();
    expect(store.getPageDraft()!.title).toBe("Home, in the draft");
    await load();
    expect(store.getDraftGate()).toBeNull();
    expect(store.getSharedDraft()).toMatchObject({ status: "saved" });
  });

  it("compares with the version somebody saved while the person chose", async () => {
    site.page = { ...saved(), title: "Ana saved this" };
    site.doc = structuredClone(site.page);
    site.vid++;
    await store.passDraftGate({ startNew: false });
    expect(store.getPageBaseline()!.title).toBe("Ana saved this");
    expect(store.getPageDraft()!.title).toBe("Ana saved this");
  });

  it("is locked by Start new, which goes on from the saved page", async () => {
    await store.passDraftGate({ startNew: true, reason: "Redo" });
    expect(pushes()).toMatchObject([{ kind: "start_new", draft: 1, reason: "Redo" }]);
    expect(store.getSharedDraft()).toMatchObject({ status: "saved", draft: 2 });
    expect(store.getLockedDraftCount()).toBe(1);
    expect(store.getPageDraft()!.title).toBe("Home");
  });

  it("is locked by Start new even when it cannot be opened", async () => {
    site.open = () => (site.draft === 1 ? { status: 409, body: { error: "Could not be converted.", code: "unreadable", facts: { draft: 1 } } } : null);
    await store.passDraftGate({ startNew: true });
    expect(store.getSharedDraft()).toMatchObject({ status: "saved", draft: 2 });
  });

  it("is left alone when somebody else started a new one first", async () => {
    site.draft = 7;
    site.progress = null;
    await store.passDraftGate({ startNew: true });
    expect(pushes()).toMatchObject([{ kind: "start_new", draft: 1 }]);
    expect(store.getSharedDraft()).toMatchObject({ draft: 7 });
  });

  it("a save right after Start new waits for the new draft", async () => {
    const passing = store.passDraftGate({ startNew: true });
    await vi.waitFor(() => expect(store.getDraftGate()).toBeNull());
    await Promise.all([passing, store.saveDraft(store.getPageDraft()!, "page", "5", null)]);
    expect(calls.some((c) => c.path === "/page/save")).toBe(false);
  });

  it("asks about the new one when somebody is at work in that", async () => {
    site.draft = 7;
    site.progress = busy();
    await store.passDraftGate({ startNew: true });
    expect(store.getSharedDraft()).toBeNull();
    expect(store.getDraftGate()!.active.draft).toBe(7);
  });

  it("takes no save before the choice", async () => {
    await expect(store.saveDraft(store.getPageDraft()!, "page", "5", null)).rejects.toThrow("Choose first");
    expect(calls.some((c) => c.path === "/page/save")).toBe(false);
  });

  it("stays closed when Start new is refused", async () => {
    site.reject = "Starting a new draft needs a permission.";
    site.rejectCode = "not_granted";
    await expect(store.passDraftGate({ startNew: true })).rejects.toThrow("needs a permission");
    expect(store.getDraftGate()).not.toBeNull();
  });

  it("is forgotten on leaving", () => {
    store.closeDocToListing();
    expect(store.getDraftGate()).toBeNull();
  });
});

describe("who is writing (0658)", () => {
  const tied = (over: object = {}) => ({ name: "Ben", agent: false, you: false, writing: true, left: 300, ...over });
  const assistant = (watch: boolean) => ({ key: "1-machine", name: "Anna", you: true, agent: true, watch });

  it("is known from opening the page until it is left", async () => {
    expect(store.getWhoIsHere()).toBeNull();
    site.who = { tied: tied(), refusal: { code: "watching", reason: "Only Ben can write right now." }, actors: [assistant(false)] };
    await load();
    expect(store.getWhoIsHere()).toMatchObject({ tied: { name: "Ben" }, at: expect.any(Number) });
    expect(store.getSharedDraft()).toMatchObject({ status: "watching", reason: "Only Ben can write right now." });
    await store.choosePen("ask");
    expect(calls.find((c) => c.path === "/drafts/pen")!.body).toMatchObject({ draft: 1, do: "ask", who: "me" });
    store.closeDocToListing();
    expect(store.getWhoIsHere()).toBeNull();
  });

  it("asks again at the moment a tied pen comes loose", async () => {
    site.who = { tied: tied({ left: 0 }), refusal: { code: "watching", reason: "Only Ben can write right now." }, actors: [] };
    await load();
    site.who = { tied: null, refusal: null, actors: [] };
    await vi.waitFor(() => expect(store.getSharedDraft()!.status).toBe("saved"), 2000);
  });

  it("the chat knows whether the assistant can change the page", async () => {
    const says = async (who: object): Promise<string> => {
      site.who = { tied: null, refusal: null, actors: [assistant(false)], ...who };
      store.closeDocToListing();
      await load();
      return store.assistantRefusal();
    };
    expect(await says({})).toBe("");
    expect(await says({ tied: tied(), refusal: { code: "watching", reason: "Only Ben can write right now." } })).toBe("Only Ben can write right now.");
    expect(await says({ tied: tied({ you: true }) })).toBe("Only you can write right now.");
    expect(await says({ tied: tied({ you: true, agent: true }), refusal: { code: "watching", reason: "Only your assistant can write right now." } })).toBe("");
    expect(await says({ actors: [assistant(true)] })).toBe("Your assistant only watches this page right now.");
    expect(await says({ refusal: { code: "watching", reason: "You only watch this page right now." } })).toBe("");
  });
});

describe("how often an open page looks for others (0662)", () => {
  const someone = (over = {}) => ({ key: "2-person", name: "Anna", agent: false, you: false, here: true, writing: false, holds: false, watch: false, asks: false, lately: false, section: null, ...over });
  const me = someone({ key: "1-person", name: "Me", you: true });
  const looks = () => calls.filter((c) => c.path === "/drafts/look").length;
  const passed = async (seconds: number) => {
    const before = looks();
    await vi.advanceTimersByTimeAsync(seconds * 1000);
    return looks() - before;
  };
  /** One more or less, as the first may fall just before or after the start. */
  const about = (n: number) => ({ asymmetricMatch: (v: number) => Math.abs(v - n) <= 1 });
  beforeEach(() => void vi.useFakeTimers());
  afterEach(() => void vi.useRealTimers());

  it("alone every ten seconds, with somebody else here every three, and back", async () => {
    site.who = { tied: null, refusal: null, actors: [me, someone({ here: false, lately: true })] };
    await load();
    expect(await passed(30)).toEqual(about(3));
    site.who = { ...site.who, actors: [me, someone()] };
    await passed(10);
    expect(await passed(30)).toEqual(about(10));
    site.who = { ...site.who, actors: [me] };
    await passed(3);
    expect(await passed(30)).toEqual(about(3));
  });

  it("somebody already here when the page opens is followed at once", async () => {
    site.who = { tied: null, refusal: null, actors: [me, someone()] };
    await load();
    expect(await passed(4)).toBeGreaterThan(0);
  });

  it("an assistant at work counts, a hidden tab does not look", async () => {
    site.who = { tied: null, refusal: null, actors: [me, someone({ key: "1-machine", agent: true, you: true, here: false, writing: true })] };
    await load();
    await passed(10);
    expect(await passed(30)).toEqual(about(10));
    const hidden = vi.spyOn(document, "visibilityState", "get").mockReturnValue("hidden");
    expect(await passed(30)).toBe(0);
    hidden.mockRestore();
  });

  it("a look that hangs on one page does not stop the next page", async () => {
    site.who = { tied: null, refusal: null, actors: [me, someone()] };
    await load();
    let answer!: () => void;
    hold["/drafts/look"] = new Promise<void>((r) => (answer = r));
    await passed(4);
    const next = store.loadPageIntoStudio("6", null);
    // Leaving waits five seconds at most for what is under way.
    await vi.advanceTimersByTimeAsync(5100);
    await next;
    await passed(4);
    expect(calls.some((c) => c.path === "/drafts/look" && c.body.target.name === "6")).toBe(true);
    answer();
  });

  it("a slow answer is waited for, and the pause starts after it", async () => {
    site.who = { tied: null, refusal: null, actors: [me, someone()] };
    await load();
    await passed(10);
    let answer!: () => void;
    hold["/drafts/look"] = new Promise<void>((r) => (answer = r));
    await passed(4);
    // Not for ever: a look ends after 20 seconds.
    expect(await passed(14)).toBe(0);
    delete hold["/drafts/look"];
    answer();
    expect(await passed(2)).toBe(0);
    expect(await passed(2)).toBe(1);
  });
});
