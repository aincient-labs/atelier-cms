// @vitest-environment jsdom
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { brandOps, type BrandDocument } from "./brand-ops";

/**
 * The brand's shared draft and the two stores the Identity studio works with
 * (0671). The server is a small stand-in.
 */
vi.mock("./console-config", () => ({ apiUrl: (path: string) => `/atelier${path}`, csrfTokenUrl: () => "/session/token" }));

const document_ = (over: Partial<BrandDocument> = {}): BrandDocument => ({
  tokens: { brand_primary: "", brand_accent: "#00aa00" },
  identity: { name: "Aurora", tagline: "", description: "", tone: "Warm", imagery_style: "", imagery_avoid: "", footer_note: "", logo: "", logo_dark: "", favicon: "" },
  layout: { header: { logo_size: "medium" }, footer: { logo_size: "small" } },
  ...over,
});
const TOKENS = [
  { name: "brand_primary", css_var: "brand-primary", default: "#111111" },
  { name: "brand_accent", css_var: "brand-accent", default: "#222222" },
];

let site: { live: BrandDocument; rev: number; doc: BrandDocument; draft: number; version: number; progress: any; notAsShown: boolean; fontsMissing?: string[] };
let calls: { path: string; body: any }[];
let brand: typeof import("./brand-shared");
let tokens: typeof import("./brand-state");
let chrome: typeof import("./globals-state");
const looking: ReturnType<typeof setInterval>[] = [];

async function respond(url: string, init?: RequestInit): Promise<Response> {
  const path = url.replace("/atelier", "");
  const body = init?.body ? JSON.parse(String(init.body)) : null;
  calls.push({ path, body });
  const json = (value: unknown, status = 200): Response => new Response(JSON.stringify(value), { status });
  if (path === "/session/token") return new Response("t");
  if (path === "/brand/manifest") return json({ tokens: TOKENS, saved: { document: site.live, page: `brand:${site.rev}` }, fonts_missing: site.fontsMissing });
  if (path === "/chrome/manifest") return json({ chrome: { header: { logo_size: "medium", sticky: true }, footer: { logo_size: "small" } }, identity: { guidelines: { name: "Aurora", tone: "Warm" }, site: { mail: "a@example.com" } }, menus: { main: [{ title: "Home", url: "/", enabled: true }], footer: [] } });
  if (path === "/brand/going-live") return json({ first: false, changes: [], others: [], advice: ["Text on primary"], shown: { draft: site.draft, version: site.version, page: `brand:${site.rev}` } });
  if (path === "/drafts/channel") return json({ channel: "ch", kind: "person" }, 201);
  if (path === "/drafts/progress") return json(site.progress);
  if (path === "/drafts/locked") return json({ drafts: [] });
  if (path === "/drafts/look") return json({ page: `brand:${site.rev}`, draft: site.draft, version: site.version, locked: null });
  if (path === "/drafts/open") return json({ page: `brand:${site.rev}`, draft: site.draft, version: site.version, format: "brand/1", document: site.doc });
  if (path === "/drafts/push") {
    let result: any = { result: "done" };
    if (body.kind === "record" && site.notAsShown) result = { result: "rejected", code: "not_as_shown", reason: "It changed." };
    else if (body.kind === "record") [site.live, site.rev] = [structuredClone(site.doc), site.rev + 1];
    else if (body.kind === "start_new") [site.doc, site.draft, site.version] = [structuredClone(site.live), site.draft + 1, 1];
    else {
      site.doc = brandOps.applyOps(site.doc, body.changes);
      site.version++;
    }
    return json({ kind: body.kind ?? "edit", seq: body.seq, state: "done", version: site.version, refetch: false, locked: false, changes: [result], ...(body.kind === "record" ? { page: `brand:${site.rev}` } : {}) });
  }
  return json({ error: `no ${path}` }, 500);
}

beforeEach(async () => {
  vi.resetModules();
  calls = [];
  site = { live: document_(), rev: 1, doc: document_(), draft: 1, version: 1, progress: { active: null, locked: 0, ask: false, may_start_new: true, owners: [] }, notAsShown: false };
  sessionStorage.clear();
  vi.stubGlobal("BroadcastChannel", undefined);
  vi.stubGlobal("fetch", vi.fn(respond));
  const every = globalThis.setInterval;
  vi.spyOn(globalThis, "setInterval").mockImplementation(((...args: Parameters<typeof every>) => {
    const id = every(...args);
    looking.push(id);
    return id;
  }) as typeof every);
  brand = await import("./brand-shared");
  tokens = await import("./brand-state");
  chrome = await import("./globals-state");
});
afterEach(() => {
  brand.closeBrand();
  looking.splice(0).forEach((id) => clearInterval(id));
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

const ops = () => calls.filter((c) => c.path === "/drafts/push").flatMap((c) => c.body.changes ?? []);
const name = (value: string) => brand.changeBrand({ identity: { name: value } });

it("shows the draft in the stores and sends nothing for it", async () => {
  site.doc = document_({ tokens: { brand_primary: "#ff0000", brand_accent: "" }, identity: { ...document_().identity, name: "Borealis" }, layout: { header: { logo_size: "large" }, footer: { logo_size: "small" } } });
  await brand.openBrand();
  // An empty token is the shipped value, and differs from the saved one here.
  expect(tokens.getBrandOverrides()).toEqual({ "brand-primary": "#ff0000", "brand-accent": "#222222" });
  expect(chrome.getChromeDraft()).toMatchObject({ identity: { guidelines: { name: "Borealis", tone: "Warm" }, site: { mail: "a@example.com" } }, chrome: { header: { logo_size: "large", sticky: true } }, menus: { main: [{ title: "Home" }] } });
  await new Promise((r) => setTimeout(r, 50));
  expect(ops()).toEqual([]);
});

it("shares what is changed in either store, one value at a time", async () => {
  await brand.openBrand();
  tokens.setBrandOverride("brand-primary", "#ff0000");
  name("Borealis");
  await vi.waitFor(() => expect(site.doc.identity.name).toBe("Borealis"), { timeout: 5000 });
  expect(ops()).toEqual([{ op: "set_tokens", tokens: { brand_primary: "#ff0000" } }, { op: "set_identity", fields: { name: "Borealis" } }]);
  // Taking an override back is the saved value; an emptied field the shipped one.
  tokens.setBrandOverride("brand-primary", "");
  tokens.setBrandDraft({ tokens: { "brand-accent": "" }, fonts: null });
  await vi.waitFor(() => expect(site.doc.tokens).toEqual({ brand_primary: "", brand_accent: "" }), { timeout: 5000 });
});

it("keeps what the chat staged before the studio was open, and only that", async () => {
  const { seedChromeDraft } = await import("./chrome-shared");
  // Navigation's draft holds an older copy of the brand.
  chrome.setChromeDraft(seedChromeDraft({ chrome: { header: { logo_size: "medium" }, footer: {} }, identity: { guidelines: { name: "Old name" } }, menus: { main: [], footer: [] } } as never));
  brand.changeBrand({ identity: { tagline: "Light" }, layout: { header: { logo_size: "large", sticky: false } } });
  tokens.setBrandOverride("brand-primary", "#ff0000");
  await brand.openBrand();
  await vi.waitFor(() => expect(site.doc.identity.tagline).toBe("Light"), { timeout: 5000 });
  expect(site.doc).toMatchObject({ tokens: { brand_primary: "#ff0000" }, identity: { name: "Aurora" }, layout: { header: { logo_size: "large" } } });
  expect(site.doc.layout.header).not.toHaveProperty("sticky");
});

it("takes no whole copy of the chrome draft for an edit", async () => {
  site.doc = document_({ identity: { ...document_().identity, name: "Bens" } });
  await brand.openBrand();
  // Navigation's save is answered after the switch to Identity.
  const theirs = structuredClone(chrome.getChromeDraft()!);
  theirs.identity.guidelines.name = "Aurora";
  theirs.chrome.header = { logo_size: "small", sticky: false };
  chrome.setChromeDraft(theirs);
  expect(chrome.getChromeDraft()).toMatchObject({ identity: { guidelines: { name: "Bens" } }, chrome: { header: { logo_size: "medium", sticky: false } } });
  await new Promise((r) => setTimeout(r, 50));
  expect(ops()).toEqual([]);
});

it("uses what waited only once, and not what went into the draft at once", async () => {
  await brand.openBrand();
  name("Agent");
  await vi.waitFor(() => expect(site.doc.identity.name).toBe("Agent"), { timeout: 5000 });
  brand.closeBrand();
  site.doc = site.live = document_({ identity: { ...document_().identity, name: "Bens" } });
  site.version++;
  await brand.openBrand();
  expect(chrome.getChromeDraft()!.identity.guidelines.name).toBe("Bens");
  brand.closeBrand();
  name("Dropped");
  brand.dropBrandChanges();
  await brand.openBrand();
  expect(chrome.getChromeDraft()!.identity.guidelines.name).toBe("Bens");
});

it("says so when changes never reached the draft", async () => {
  brand.changeBrand({ identity: { tagline: "Light" } });
  tokens.setBrandOverride("brand-primary", "#ff0000");
  site.progress = { active: { draft: 1, unrecorded: true, people: [] }, locked: 0, ask: true, may_start_new: false, owners: [] };
  await brand.openBrand();
  brand.closeBrand();
  expect(brand.brandRoom.getDraftRefusals()).toMatchObject([{ text: ["#ff0000", "Light"], page: "the brand" }]);
  await brand.openBrand();
  brand.closeBrand();
  expect(brand.brandRoom.getDraftRefusals()).toHaveLength(1);
});

it("puts the stores back to the saved brand when the studio closes", async () => {
  await brand.openBrand();
  tokens.setBrandOverride("brand-primary", "#ff0000");
  name("Borealis");
  brand.closeBrand();
  expect(tokens.getBrandOverrides()).toEqual({});
  expect(chrome.getChromeDraft()!.identity.guidelines.name).toBe("Aurora");
  // It still arrives, and is not taken back by that.
  await vi.waitFor(() => expect(site.doc.identity.name).toBe("Borealis"), { timeout: 5000 });
  expect(site.doc.tokens.brand_primary).toBe("#ff0000");
});

it("publishes what was shown, and compares with that from then on", async () => {
  await brand.openBrand();
  name("Borealis");
  const list = await brand.brandGoingLive();
  expect(list).toMatchObject({ advice: ["Text on primary"], shown: { version: 2, page: "brand:1" } });
  site.fontsMissing = ["Google Fonts has no font called “Zzyzx”."];
  expect(await brand.publishBrand(list.shown)).toEqual(["Google Fonts has no font called “Zzyzx”."]);
  expect(calls.find((c) => c.body?.kind === "record")!.body).toMatchObject({ shown: { version: 2, page: "brand:1" } });
  expect(brand.getSavedBrand()!.saved.document.identity.name).toBe("Borealis");
  site.notAsShown = true;
  await expect(brand.publishBrand(list.shown)).rejects.toMatchObject({ notAsShown: true });
});

it("discards to the saved brand, or starts a new draft from it", async () => {
  await brand.openBrand();
  name("Borealis");
  await vi.waitFor(() => expect(site.doc.identity.name).toBe("Borealis"), { timeout: 5000 });
  brand.discardBrand();
  expect(chrome.getChromeDraft()!.identity.guidelines.name).toBe("Aurora");
  await vi.waitFor(() => expect(site.doc.identity.name).toBe("Aurora"), { timeout: 5000 });
  name("Zenith");
  await vi.waitFor(() => expect(site.doc.identity.name).toBe("Zenith"), { timeout: 5000 });
  await brand.startNewBrand("Redo");
  expect(site.draft).toBe(2);
  expect(chrome.getChromeDraft()!.identity.guidelines.name).toBe("Aurora");
});

it("says which draft a chat turn is about, and shows what was written there", async () => {
  expect(await brand.brandForChat()).toBeNull();
  await brand.openBrand();
  name("Borealis");
  // What was typed last is in it before the assistant writes.
  expect(await brand.brandForChat()).toEqual({ draft: 1, draft_version: 2 });
  tokens.addBrandGlimpse({ tokens: { "brand-primary": "#0000ff" }, fonts: null });
  expect(tokens.getBrandPaint().tokens).toEqual({ "brand-primary": "#0000ff" });
  expect(tokens.getBrandOverrides()).toEqual({});
  site.doc.tokens.brand_primary = "#ff0000";
  site.version++;
  await brand.brandAgentWrote(1);
  expect(tokens.getBrandPaint().tokens).toEqual({ "brand-primary": "#ff0000" });
  await new Promise((r) => setTimeout(r, 50));
  expect(ops()).toEqual([{ op: "set_identity", fields: { name: "Borealis" } }]);
});

it("asks before joining a draft with somebody else’s work", async () => {
  site.doc = document_({ identity: { ...document_().identity, name: "Theirs" } });
  site.progress = { active: { draft: 1, unrecorded: true, people: [{ name: "Ben", agent: false, you: false, last: 1, live: false }] }, locked: 0, ask: true, may_start_new: false, owners: ["Ana"] };
  await brand.openBrand();
  expect(brand.brandRoom.getDraftGate()).not.toBeNull();
  expect(chrome.getChromeDraft()!.identity.guidelines.name).toBe("Aurora");
  await expect(brand.brandGoingLive()).rejects.toThrow("Choose first");
  expect(await brand.brandForChat()).toEqual({ draft_undecided: true });
  await brand.brandRoom.passDraftGate({ startNew: false });
  expect(chrome.getChromeDraft()!.identity.guidelines.name).toBe("Theirs");
});
