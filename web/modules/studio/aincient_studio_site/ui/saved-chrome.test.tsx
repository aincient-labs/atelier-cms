// @vitest-environment jsdom
/**
 * Navigation and Settings share one unsaved draft per tab, and other people
 * publish meanwhile: nobody's published change is undone by a draft that never
 * knew of it, and no studio throws away what another one has not published.
 */
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";

vi.mock("@console/sdk", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@console/sdk")>()),
  useConsoleChat: () => ({ activeThread: () => ({ remoteId: null }) }),
  offerWrapup: () => {},
  reloadChromePreview: () => {},
}));

import { cloneChromeDraft, getChromeDraft, getSavedChrome, hasUnsavedChrome, publishChrome, resetChromeDraft, setChromeDraft, takeSavedChrome, takeSavedStructure, type ChromeManifest, type ChromeMenuLink, type StructureItem } from "@console/sdk";
import { GlobalsStudio } from "./globals-studio";
import { SettingsStudio } from "./settings-studio";

const link = (id: number, title: string): ChromeMenuLink => ({ id, title, url: `/${title}`, enabled: true, children: [] });
const page = (id: number, title: string, children: StructureItem[] = []): StructureItem => ({ page: id, title, published: true, languages: ["en"], segments: {}, segment: title, title_segment: title, address: `/${title}`, children });

/** The site: refuses a menu, a structure or a setting made from an older one, as ChromeController does. */
let site: ChromeManifest;
let next: number;
let bodies: Record<string, unknown>[];
let onSave: (() => void) | null;
let onPreview: (() => unknown) | null;
let onManifest: (() => Promise<unknown>) | null;
const version = (value: unknown) => JSON.stringify(value);
const state = () => cloneChromeDraft({ ...site, menu_versions: { main: version(site.menus.main), footer: version(site.menus.footer) }, structure: { ...site.structure!, version: version(site.structure!.tree) } });
const stored = (links: ChromeMenuLink[]): ChromeMenuLink[] => links.map((l) => ({ ...l, id: l.id ?? next++, children: stored(l.children ?? []) }));
function save(body: any): [number, unknown] {
  bodies.push(body);
  const now = state();
  const whole = { ...body.menus, ...(body.structure ? { structure: body.structure } : {}) };
  const current: Record<string, string> = { ...now.menu_versions, structure: now.structure.version };
  if (Object.keys(whole).some((key) => body.versions[key] !== current[key])) return [409, { ...now, error: "changed", code: "changed" }];
  for (const [now, sent, from] of [[site.identity.site, body.identity?.site, body.from.site], [site.chrome.header, body.chrome?.header, body.from.header], [site.chrome.footer, body.chrome?.footer, body.from.footer]] as Record<string, unknown>[][])
    for (const key of Object.keys(sent ?? {})) if (now[key] !== from[key] && now[key] !== sent[key]) return [409, { ...state(), error: "changed", code: "changed" }];
  for (const [menu, links] of Object.entries(body.menus ?? {})) site.menus[menu as "main"] = stored(links as ChromeMenuLink[]);
  Object.assign(site.identity.site, body.identity?.site);
  for (const section of ["header", "footer"] as const) Object.assign(site.chrome[section], body.chrome?.[section]);
  return [200, { ...state(), moved: [] }];
}

let actions: HTMLElement;
beforeEach(() => {
  next = 100;
  bodies = [];
  onSave = onPreview = onManifest = null;
  resetChromeDraft();
  site = {
    chrome: { header: { sticky: false }, footer: {} },
    registry: { header: [{ key: "sticky", label: "Stick to top", type: "bool", enum: null, default: false }], footer: [] },
    identity: { guidelines: { name: "", tagline: "", description: "", tone: "", imagery_style: "", imagery_avoid: "" }, footer_note: "", logo: "", favicon: "", site: { mail: "a@example.com", front: "", page_403: "", page_404: "" } },
    privacy: { fonts: [], banner_active: false },
    menus: { main: [link(1, "Home"), link(2, "About")], footer: [] },
    structure: { nested: true, langcode: "en", tree: [page(1, "Home"), page(2, "Services"), page(3, "About")] },
  };
  actions = document.createElement("div");
  actions.id = "ain-studio-actions";
  document.body.appendChild(actions);
  vi.stubGlobal("fetch", vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
    const path = String(input);
    if (path.endsWith("/chrome/save")) {
      const [status, answer] = save(JSON.parse(String(init!.body)));
      onSave?.();
      return new Response(JSON.stringify(answer), { status });
    }
    if (path.endsWith("/structure/preview")) return new Response(JSON.stringify(onPreview?.() ?? { moves: [], error: null }), { status: 200 });
    if (path.endsWith("/chrome/manifest")) await onManifest?.();
    return new Response(JSON.stringify(path.endsWith("/chrome/manifest") ? state() : {}), { status: 200 });
  }));
});
afterEach(() => {
  cleanup();
  actions.remove();
  vi.unstubAllGlobals();
});

const open = async (studio: "navigation" | "settings") => {
  cleanup();
  const asked = vi.mocked(fetch).mock.calls.length;
  render(studio === "settings" ? <SettingsStudio onClose={() => {}} /> : <GlobalsStudio onClose={() => {}} />);
  await waitFor(() => expect(vi.mocked(fetch).mock.calls.length).toBeGreaterThan(asked));
  await (studio === "settings" ? screen.findByLabelText("Site email") : screen.findByRole("tab", { name: "Header and footer" }));
  await act(async () => {});
};
const press = async (name: string) => {
  await act(async () => void fireEvent.click(within(actions).getByRole("button", { name })));
};
const edit = (change: (draft: NonNullable<ReturnType<typeof getChromeDraft>>) => void) =>
  act(() => {
    const draft = cloneChromeDraft(getChromeDraft()!);
    change(draft);
    setChromeDraft(draft);
  });
const titles = (links = site.menus.main) => links.map((l) => l.title);
const type = (value: string) => fireEvent.change(screen.getByLabelText("Site email"), { target: { value } });

it("a link added by somebody else survives a draft from before it", async () => {
  await open("navigation");
  edit((d) => void (d.chrome.header.sticky = true));
  site.menus.main.push(link(9, "Theirs"));
  await open("navigation");
  expect(titles(getChromeDraft()!.menus.main)).toEqual(["Home", "About", "Theirs"]);
  await press("Publish");
  expect(bodies[0]).toMatchObject({ chrome: { header: { sticky: true }, footer: {} }, identity: { site: {} } });
  expect("menus" in bodies[0]).toBe(false);
  expect(titles()).toEqual(["Home", "About", "Theirs"]);
});

it("a menu changed while Navigation was open is not replaced: look again, then publish", async () => {
  await open("navigation");
  edit((d) => void d.menus.main.push({ title: "Mine", url: "/mine", enabled: true }));
  site.menus.main.push(link(9, "Theirs"));
  await press("Publish");
  expect(titles()).toEqual(["Home", "About", "Theirs"]);
  expect(screen.getByText(/somebody else published a change meanwhile/)).toBeTruthy();
  expect(titles(getChromeDraft()!.menus.main)).toEqual(["Home", "About", "Mine", "Theirs"]);
  await press("Publish");
  expect(titles()).toEqual(["Home", "About", "Mine", "Theirs"]);
  expect(screen.getByText("Published to the live site.")).toBeTruthy();
  expect((within(actions).getByRole("button", { name: "Publish" }) as HTMLButtonElement).disabled).toBe(true);
});

it("the same setting changed by both: told, with mine in place", async () => {
  await open("navigation");
  edit((d) => void (d.identity.site.front = "entity:node:1"));
  site.identity.site.front = "entity:node:2";
  await open("navigation");
  expect(screen.getByText(/Also changed by somebody else: “front page”. Yours is shown/)).toBeTruthy();
  expect(getChromeDraft()!.identity.site.front).toBe("entity:node:1");
});

it("publishing or discarding in one studio keeps what the other one has not published", async () => {
  await open("settings");
  type("b@example.com");
  await open("navigation");
  edit((d) => void d.menus.main.pop());
  await press("Discard");
  expect(titles(getChromeDraft()!.menus.main)).toEqual(["Home", "About"]);
  edit((d) => void d.menus.main.pop());
  await press("Publish");
  expect([titles(), site.identity.site.mail]).toEqual([["Home"], "a@example.com"]);

  edit((d) => void (d.chrome.header.sticky = true));
  await open("settings");
  expect((screen.getByLabelText("Site email") as HTMLInputElement).value).toBe("b@example.com");
  await press("Discard");
  expect((screen.getByLabelText("Site email") as HTMLInputElement).value).toBe("a@example.com");
  type("c@example.com");
  await press("Publish");
  expect([site.identity.site.mail, site.chrome.header.sticky]).toEqual(["c@example.com", false]);
  expect(getChromeDraft()!.chrome.header.sticky).toBe(true);
});

it("what is typed while a publish runs stays, and new links are not doubled", async () => {
  takeSavedChrome(state());
  edit((d) => void d.menus.main.push({ title: "New", url: "/new", enabled: true }));
  onSave = () => edit((d) => void d.menus.main.push({ title: "Later", url: "/later", enabled: true }));
  await act(async () => void (await publishChrome({ menus: { main: getChromeDraft()!.menus.main } }, getChromeDraft()!)));
  onSave = null;
  expect(getChromeDraft()!.menus.main.map((l) => [l.id, l.title])).toEqual([[1, "Home"], [2, "About"], [100, "New"], [undefined, "Later"]]);
  expect(titles(getSavedChrome()!.menus.main)).toEqual(["Home", "About", "New"]);
  await act(async () => void (await publishChrome({ menus: { main: getChromeDraft()!.menus.main } }, getChromeDraft()!)));
  expect(site.menus.main.map((l) => [l.id, l.title])).toEqual([[1, "Home"], [2, "About"], [100, "New"], [101, "Later"]]);
});

it("a page added on the server joins the tree I am moving", async () => {
  takeSavedChrome(state());
  edit((d) => void d.structure!.tree.reverse());
  site.structure!.tree.push(page(4, "New"));
  act(() => takeSavedStructure(state().structure));
  expect(getChromeDraft()!.structure!.tree.map((p) => p.page)).toEqual([3, 2, 1, 4]);
  expect(getSavedChrome()!.structure!.tree.map((p) => p.page)).toEqual([1, 2, 3, 4]);
});

it("publishes nothing that came into the draft while it was being checked", async () => {
  await open("navigation");
  edit((d) => {
    d.structure!.tree.reverse();
    d.menus.main[0].title = "Start";
  });
  site.menus.main.push(link(9, "Theirs"));
  onPreview = () => void takeSavedChrome(state());
  await press("Publish");
  expect([bodies, titles()]).toEqual([[], ["Home", "About", "Theirs"]]);
  expect(screen.getByText(/something changed while it was being checked/)).toBeTruthy();
  onPreview = null;
  await press("Publish");
  expect(titles()).toEqual(["Start", "About", "Theirs"]);
});

it("cannot publish before the saved navigation is read", async () => {
  await open("navigation");
  edit((d) => void (d.chrome.header.sticky = true));
  cleanup();
  let answer = () => {};
  onManifest = () => new Promise<void>((resolve) => (answer = resolve));
  render(<GlobalsStudio onClose={() => {}} />);
  const button = () => within(actions).getByRole("button", { name: "Publish" }) as HTMLButtonElement;
  expect(button().disabled).toBe(true);
  await act(async () => answer());
  await waitFor(() => expect(button().disabled).toBe(false));
});

it("asks again about moved addresses when the draft changed under the question", async () => {
  await open("navigation");
  const move = (title: string) => ({ error: null, moves: [{ page: 3, langcode: "en", title, from: `/${title}`, to: `/x/${title}` }] });
  onPreview = () => move("first");
  edit((d) => void d.structure!.tree.reverse());
  await press("Publish");
  const dialog = await screen.findByRole("dialog");
  onPreview = () => move("second");
  edit((d) => void (d.structure!.tree[0].segments.en = "agent-changed"));
  await act(async () => void fireEvent.click(within(dialog).getByRole("button", { name: "Publish" })));
  expect(bodies).toEqual([]);
  expect(within(await screen.findByRole("dialog")).getByText("/x/second")).toBeTruthy();
  await act(async () => void fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Publish" })));
  expect(bodies).toHaveLength(1);
});

it("says so when a publish finds that my change elsewhere has nothing to sit on", async () => {
  await open("navigation");
  edit((d) => void (d.menus.main[1].title = "About us"));
  await open("settings");
  type("b@example.com");
  site.menus.main.pop();
  await press("Publish");
  expect(site.identity.site.mail).toBe("b@example.com");
  expect(screen.getByText(/your change to it is gone: “About”/)).toBeTruthy();
});

it("a setting somebody else changed meanwhile is shown with theirs, and published on the second click", async () => {
  await open("settings");
  type("ben@example.com");
  site.identity.site.mail = "anna@example.com";
  await press("Publish");
  expect(site.identity.site.mail).toBe("anna@example.com");
  expect(screen.getByText(/Also changed by somebody else: “site email” \(theirs: anna@example.com\)\. Yours is shown/)).toBeTruthy();
  await press("Publish");
  expect(site.identity.site.mail).toBe("ben@example.com");
  expect(screen.queryByText(/Also changed by somebody else/)).toBeNull();
});

it("a setting somebody else changed can be left as theirs", async () => {
  await open("settings");
  type("ben@example.com");
  site.identity.site.mail = "anna@example.com";
  await press("Publish");
  await press("Discard");
  expect(getChromeDraft()!.identity.site.mail).toBe("anna@example.com");
  expect(hasUnsavedChrome()).toBe(false);
});

it("shows a page of somebody else by its title when it has to be looked over", async () => {
  await open("navigation");
  edit((d) => void d.structure!.tree.reverse());
  site.structure!.tree.push(page(4, "Pricing"));
  await press("Publish");
  expect(screen.getAllByText("Pricing").length).toBeGreaterThan(0);
});

it("a read of the site during a publish does not double the new link", async () => {
  takeSavedChrome(state());
  edit((d) => void d.menus.main.push({ title: "New", url: "/new", enabled: true }));
  onSave = () => void takeSavedChrome(state());
  await act(async () => void (await publishChrome({ menus: { main: getChromeDraft()!.menus.main } }, getChromeDraft()!)));
  expect(getChromeDraft()!.menus.main.map((l) => l.id)).toEqual([1, 2, 100]);
});

it("tells it in the studio that is open when the answer comes", async () => {
  await open("navigation");
  edit((d) => void (d.menus.main[1].title = "About us"));
  await open("settings");
  type("b@example.com");
  site.menus.main.pop();
  let answer = () => {};
  const normal = vi.mocked(fetch).getMockImplementation()!;
  vi.mocked(fetch).mockImplementation(async (...args) => {
    const response = await normal(...args);
    if (String(args[0]).endsWith("/chrome/save")) await new Promise<void>((resolve) => (answer = resolve));
    return response;
  });
  await press("Publish");
  await open("navigation");
  expect(screen.queryByText(/your change to it is gone/)).toBeNull();
  await act(async () => answer());
  expect(screen.getByText(/your change to it is gone: “About”/)).toBeTruthy();
  edit((d) => void (d.chrome.header.sticky = true));
  await press("Discard");
  expect(screen.queryByText(/your change to it is gone/)).toBeNull();
});

it("opens filled when the draft was emptied during a publish that then fails", async () => {
  takeSavedChrome(state());
  onSave = () => resetChromeDraft();
  const sent = publishChrome({ identity: { site: { mail: "x@example.com" } } }, getChromeDraft()!);
  onSave = null;
  resetChromeDraft();
  takeSavedChrome(state());
  expect(getChromeDraft()).not.toBeNull();
  await sent;
});

it("knows whether Navigation or Settings hold something unsaved", async () => {
  expect(hasUnsavedChrome()).toBe(false);
  await open("settings");
  expect(hasUnsavedChrome()).toBe(false);
  type("b@example.com");
  expect(hasUnsavedChrome()).toBe(true);
  await press("Discard");
  expect(hasUnsavedChrome()).toBe(false);
  edit((d) => void d.menus.main.pop());
  expect(hasUnsavedChrome()).toBe(true);
  await act(async () => void (await publishChrome({ menus: { main: getChromeDraft()!.menus.main } }, getChromeDraft()!)));
  expect(hasUnsavedChrome()).toBe(false);
  // The brand is saved by Identity: its copy here is nobody's unsaved change.
  edit((d) => void (d.identity.guidelines.name = "New name"));
  expect(hasUnsavedChrome()).toBe(false);
});
