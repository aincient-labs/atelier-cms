// @vitest-environment jsdom
/**
 * The Navigation chat card and its apply logic (DECISIONS 0563 m6).
 *
 * The contract with the owner: the card lists every proposed menu and
 * special-page change and touches nothing until Apply; Apply opens the
 * Navigation room and puts the applicable rows into its draft (never live —
 * the room's Publish does that), skips rows the server refused, keeps going
 * past a row that no longer fits the draft, and is remembered.
 */

import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import type { ChromeDraft } from "@console/sdk";

const ensureStudio = vi.fn();
const adoptRoom = vi.fn();

vi.mock("@console/sdk", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@console/sdk")>()),
  ensureStudio: (...a: unknown[]) => ensureStudio(...a),
  consoleNav: { adoptRoom: (...a: unknown[]) => adoptRoom(...a) },
}));

import { getChromeDraft, resetChromeDraft, setChromeDraft } from "@console/sdk";
import { applyNavigationChanges, type NavigationChange } from "./navigation-draft";
import { NavigationDraftCard } from "./navigation-draft-tool";

function draft(): ChromeDraft {
  return {
    chrome: { header: {}, footer: {} },
    identity: {
      guidelines: { name: "", tagline: "", description: "", tone: "", imagery_style: "", imagery_avoid: "" },
      footer_note: "",
      logo: "",
      favicon: "",
      site: { mail: "", front: "entity:node:1", page_403: "", page_404: "" },
    },
    menus: {
      main: [
        { title: "Home", url: "/", enabled: true },
        { title: "Company", url: "/company", enabled: true, children: [{ title: "Team", url: "entity:node:9", enabled: true }] },
        { title: "Blog", url: "/blog", enabled: true },
      ],
      footer: [
        { title: "Imprint", url: "/imprint", enabled: true },
        { title: "Imprint", url: "/imprint-2", enabled: true },
      ],
    },
  } as unknown as ChromeDraft;
}

const titles = (links: { title: string }[]) => links.map((l) => l.title);

describe("applyNavigationChanges", () => {
  it("adds, nests, places, renames, removes and sets special pages", () => {
    const changes: NavigationChange[] = [
      { action: "add_link", menu: "main", title: "About", url: "entity:node:4", after: " home " },
      { action: "add_link", menu: "main", title: "Jobs", url: "https://example.com/jobs", under: "company" },
      { action: "rename_link", menu: "main", link: "BLOG", title: "News" },
      { action: "remove_link", menu: "main", link: "Team" },
      { action: "set_special", role: "page_404", page: 30 },
      { action: "set_special", role: "front", page: null },
    ];
    const { draft: next, results } = applyNavigationChanges(draft(), changes);
    expect(results.every((r) => r.ok)).toBe(true);
    expect(titles(next.menus.main)).toEqual(["Home", "About", "Company", "News"]);
    expect(next.menus.main[1]).toEqual({ title: "About", url: "entity:node:4", enabled: true });
    expect(titles(next.menus.main[2].children ?? [])).toEqual(["Jobs"]);
    expect(next.identity.site.page_404).toBe("entity:node:30");
    expect(next.identity.site.front).toBe("");
  });

  it("finds a link by the name a rename in the same card gives it, either way round", () => {
    // Seen live: "add Web design after Services, rename Services to Leistungen"
    // came back as add(after: "Leistungen") BEFORE the rename row.
    const { draft: next, results } = applyNavigationChanges(draft(), [
      { action: "add_link", menu: "main", title: "Web design", url: "entity:node:10", after: "Leistungen" },
      { action: "rename_link", menu: "main", link: "Blog", title: "Leistungen" },
      { action: "add_link", menu: "main", title: "Archive", url: "/archive", after: "Blog" },
    ]);
    expect(results.every((r) => r.ok)).toBe(true);
    expect(titles(next.menus.main)).toEqual(["Home", "Company", "Leistungen", "Archive", "Web design"]);
  });

  it("fails a row that no longer fits, applies the rest, and never edits the input", () => {
    const input = draft();
    const { draft: next, results } = applyNavigationChanges(input, [
      { action: "remove_link", menu: "footer", link: "Imprint" },
      { action: "remove_link", menu: "main", link: "Company" },
      { action: "rename_link", menu: "main", link: "Shop", title: "Store" },
      { action: "add_link", menu: "main", title: "X", url: "/x", under: "Nope" },
      { action: "add_link", menu: "main", title: "Y", url: "/y", error: "Refused by the server." },
      { action: "add_link", menu: "footer", title: "Privacy", url: "/privacy" },
    ]);
    expect(results.map((r) => r.ok)).toEqual([false, false, false, false, false, true]);
    expect(results[0].message).toContain("2 links are called “Imprint”");
    expect(results[1].message).toContain("has links under it");
    expect(results[2].message).toContain("No link called “Shop”");
    expect(results[4].message).toBe("Refused by the server.");
    expect(titles(next.menus.main)).toEqual(["Home", "Company", "Blog"]);
    expect(titles(next.menus.footer)).toEqual(["Imprint", "Imprint", "Privacy"]);
    expect(titles(input.menus.footer)).toEqual(["Imprint", "Imprint"]);
  });
});

describe("NavigationDraftCard", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    window.localStorage.clear();
    setChromeDraft(draft());
  });
  afterEach(() => {
    cleanup();
    resetChromeDraft();
  });

  const payload = {
    changes: [
      { action: "add_link", menu: "main", title: "Launch", url: "entity:node:7", page: 7, page_title: "Launch", page_address: "/launch", page_status: "draft", notice: "\"Launch\" is a draft: its menu link stays hidden from visitors until it is published." },
      { action: "set_special", role: "page_403", error: "No such page." },
    ] as NavigationChange[],
  };

  it("lists the changes and applies the good ones to the room's draft", async () => {
    render(<NavigationDraftCard payload={payload} toolCallId="t1" />);
    expect(screen.getByText(/nothing changes until you apply and publish/)).toBeTruthy();
    expect(screen.getByText(/stays hidden from visitors/)).toBeTruthy();
    expect(screen.getByText(/Can’t apply: No such page/)).toBeTruthy();
    expect(getChromeDraft()?.menus.main.length).toBe(3);

    fireEvent.click(screen.getByText("Add 1 change to the draft"));
    await waitFor(() => expect(screen.getByText(/Added 1 of 1 change to the Navigation draft/)).toBeTruthy());
    expect(ensureStudio).toHaveBeenCalledWith("globals");
    expect(titles(getChromeDraft()?.menus.main ?? [])).toEqual(["Home", "Company", "Blog", "Launch"]);
    expect(screen.queryByText(/to the draft$/)).toBeNull();
  });

  it("does not offer the same Apply twice", () => {
    window.localStorage.setItem("ain-navigation-applied:t2", JSON.stringify([{ ok: true }, { ok: false }]));
    render(<NavigationDraftCard payload={payload} toolCallId="t2" />);
    expect(screen.getByText(/Added 1 of 1/)).toBeTruthy();
    expect(screen.queryByRole("button")).toBeNull();
  });

  it("a mark from before 0.45.0 does not make a new card look applied", async () => {
    window.localStorage.setItem("ain-navigation-applied:navigation_draft-0", "[]");
    window.localStorage.setItem("ain-redirects-applied:redirects_draft-1", "[]");
    window.localStorage.setItem("ain-navigation-applied:toolu_1", "[]");
    vi.resetModules();
    await import("./navigation-draft-tool");
    expect(Object.keys(window.localStorage).filter((k) => k.includes("-applied:"))).toEqual(["ain-navigation-applied:toolu_1"]);
  });
});
