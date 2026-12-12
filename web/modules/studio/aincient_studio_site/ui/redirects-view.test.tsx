// @vitest-environment jsdom
/**
 * The Redirects view (DECISIONS 0556, D-09), rendered against a mocked backend.
 *
 * The contract with the operator: the list shows each old address with where
 * it goes (a page by title and address) and its status; Add posts exactly
 * `{from, to|page, status}` and a refused one (422) says why beside the form;
 * an import reports what was added and every skipped line; and sending a
 * missing address to a page posts `{path, page}` and takes the row away.
 * Every write is immediate — none of it goes through Publish.
 */

import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { RedirectsView, pageOfToken, relativeTime, targetFields, type Redirect } from "./redirects-view";
import { resetSiteTree } from "./room-links";

const redirect = (id: number, over: Partial<Redirect> = {}): Redirect => ({
  id,
  from: `/old-${id}`,
  to: `/new-${id}`,
  page: null,
  page_title: null,
  status: 301,
  langcode: "en",
  created: 1_765_000_000,
  ...over,
});

type Responder = (body: unknown) => { status?: number; json: unknown };
let routes: Record<string, Responder>;
let calls: { key: string; url: string; body: unknown }[];

const jsonResponse = (status: number, json: unknown) =>
  ({ ok: status >= 200 && status < 300, status, json: async () => json }) as unknown as Response;

beforeEach(() => {
  routes = {
    "GET /redirects/list": () => ({ json: { items: [], total: 0 } }),
    "GET /redirects/missing": () => ({ json: { items: [] } }),
  };
  calls = [];
  resetSiteTree();
  vi.stubGlobal(
    "fetch",
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const path = String(input).replace(/^.*?\/atelier/, "").replace(/\?.*$/, "");
      const key = `${init?.method ?? "GET"} ${path}`;
      const body = init?.body ? JSON.parse(String(init.body)) : undefined;
      calls.push({ key, url: String(input), body });
      const route = routes[key];
      if (!route) return jsonResponse(404, { error: `no route for ${key}` });
      const { status = 200, json } = route(body);
      return jsonResponse(status, json);
    }),
  );
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

const list = () => screen.findByRole("list", { name: "Redirects" });

describe("RedirectsView", () => {
  it("lists old addresses with their target and status, and offers Load more", async () => {
    routes["GET /redirects/list"] = () => ({
      json: {
        items: [
          redirect(1, { from: "/de/alt", to: "/de/neu", status: 302 }),
          redirect(2, { from: "/web-design", to: "/services/web-design", page: 21, page_title: "Web design" }),
        ],
        total: 51,
      },
    });
    render(<RedirectsView />);
    const rows = within(await list()).getAllByRole("listitem");
    expect(rows).toHaveLength(2);
    expect(rows[0].textContent).toContain("/de/alt");
    expect(rows[0].textContent).toContain("/de/neu");
    expect(rows[0].textContent).toContain("Temporary (302)");
    expect(rows[1].querySelector(".ain-globals-redirects__totitle")?.textContent).toBe("Web design");
    expect(rows[1].querySelector(".ain-globals-redirects__topath")?.textContent).toBe("/services/web-design");
    expect(rows[1].textContent).toContain("Permanent (301)");
    expect(screen.getByRole("button", { name: "Load more" })).toBeTruthy();
    // The first page was asked for with the page size.
    const first = new URL(calls.find((c) => c.key === "GET /redirects/list")!.url, "http://x");
    expect(Object.fromEntries(first.searchParams)).toEqual({ q: "", offset: "0", limit: "50" });
  });

  it("adds a redirect with the right body, and shows a refusal beside the form", async () => {
    let answer: { status: number; json: unknown } = { status: 422, json: { error: "That old address already redirects." } };
    routes["POST /redirects"] = () => answer;
    render(<RedirectsView />);
    await screen.findByText("No redirects yet.");

    fireEvent.click(screen.getByRole("button", { name: "Add redirect" }));
    const form = screen.getByRole("form", { name: "Add redirect" });
    fireEvent.change(within(form).getByLabelText("Old address"), { target: { value: " /old-offer " } });
    fireEvent.change(within(form).getByRole("textbox", { name: "New address or page (URL)" }), { target: { value: "/offers" } });
    fireEvent.change(within(form).getByLabelText("Status"), { target: { value: "302" } });
    fireEvent.click(within(form).getByRole("button", { name: "Add redirect" }));

    expect(await within(form).findByText("That old address already redirects.")).toBeTruthy();
    expect(calls.find((c) => c.key === "POST /redirects")?.body).toEqual({ from: "/old-offer", to: "/offers", status: 302 });

    answer = { status: 201, json: redirect(9, { from: "/old-offer", to: "/offers", status: 302 }) };
    fireEvent.click(within(form).getByRole("button", { name: "Add redirect" }));
    const row = await within(await list()).findByText("/old-offer");
    expect(row).toBeTruthy();
    expect(screen.queryByRole("form", { name: "Add redirect" })).toBeNull();
  });

  it("imports pasted lines and lists every skipped line with its reason", async () => {
    routes[`POST /redirects/import`] = () => ({
      json: { created: 2, updated: 1, skipped: [{ line: 4, text: "/a,/a", reason: "points at itself" }] },
    });
    render(<RedirectsView />);
    fireEvent.click(screen.getByRole("button", { name: "Import from a spreadsheet" }));
    const csv = "old,new\n/x,/y\n/p;/q;302\n/a,/a";
    fireEvent.change(screen.getByLabelText(`Lines to import`), { target: { value: csv } });
    fireEvent.click(screen.getByRole("button", { name: "Import" }));

    expect(await screen.findByText("2 added, 1 updated")).toBeTruthy();
    expect(calls.find((c) => c.key === `POST /redirects/import`)?.body).toEqual({ csv });
    const skipped = screen.getByRole("list", { name: "Skipped lines" });
    expect(skipped.textContent).toContain("Line 4");
    expect(skipped.textContent).toContain("/a,/a");
    expect(skipped.textContent).toContain("points at itself");
  });

  it("sends a missing address to a page with {path, page} and removes the row", async () => {
    const now = Date.now() / 1000;
    routes["GET /redirects/missing"] = () => ({
      json: {
        items: [
          { path: "/old-contact", langcode: "en", count: 7, last_seen: now - 3 * 86400 },
          { path: "/wp-login", langcode: "en", count: 1, last_seen: now - 60 },
        ],
      },
    });
    routes["POST /redirects/missing"] = (body) => ({ json: redirect(12, { from: (body as { path: string }).path, page: 5 }) });
    render(<RedirectsView />);

    const missing = await screen.findByRole("list", { name: "Addresses visitors could not find" });
    const row = missing.querySelector('[data-path="/old-contact"]') as HTMLElement;
    expect(row.textContent).toContain("Asked 7 times");
    expect(row.textContent).toContain("3 days ago");

    fireEvent.click(within(row).getByRole("button", { name: "Send to a page" }));
    // No site tree for this person (the manifest answers 404): the page search alone.
    fireEvent.change(await within(row).findByPlaceholderText(/paste a token/), { target: { value: "entity:node:5" } });
    fireEvent.click(within(row).getByRole("button", { name: "Send here" }));

    await waitFor(() => expect(missing.querySelector('[data-path="/old-contact"]')).toBeNull());
    expect(calls.find((c) => c.key === "POST /redirects/missing")?.body).toEqual({ path: "/old-contact", page: 5 });
    expect(missing.querySelector('[data-path="/wp-login"]')).not.toBeNull();
  });

  it("picks the page for a missing address from the site tree, in order and indented", async () => {
    routes["GET /redirects/missing"] = () => ({ json: { items: [{ path: "/team-2019", langcode: "en", count: 2, last_seen: Date.now() / 1000 }] } });
    routes["GET /chrome/manifest"] = () => ({
      json: {
        structure: {
          nested: true,
          langcode: "en",
          tree: [
            { page: 3, title: "About", address: "/about", published: true, children: [{ page: 4, title: "Team", address: "/about/team", published: false, children: [] }] },
            { page: 5, title: "Contact", address: "/contact", published: true, children: [] },
          ],
        },
      },
    });
    routes["POST /redirects/missing"] = (body) => ({ json: redirect(13, { from: (body as { path: string }).path, page: 4 }) });
    render(<RedirectsView />);
    const missing = await screen.findByRole("list", { name: "Addresses visitors could not find" });
    const row = (await within(missing).findByText("/team-2019")).closest("li") as HTMLElement;
    fireEvent.click(within(row).getByRole("button", { name: "Send to a page" }));

    const select = (await within(row).findByLabelText("Page for /team-2019")) as HTMLSelectElement;
    expect([...select.options].map((o) => o.textContent)).toEqual([
      "Choose a page",
      "About · /about",
      "\u00a0\u00a0\u00a0Team · /about/team (draft)",
      "Contact · /contact",
      "Another page (search)…",
    ]);
    expect(within(row).queryByPlaceholderText(/paste a token/)).toBeNull();
    expect((within(row).getByRole("button", { name: "Send here" }) as HTMLButtonElement).disabled).toBe(true);
    fireEvent.change(select, { target: { value: "4" } });
    fireEvent.click(within(row).getByRole("button", { name: "Send here" }));
    await waitFor(() => expect(calls.find((c) => c.key === "POST /redirects/missing")?.body).toEqual({ path: "/team-2019", page: 4 }));

    // "Another page" opens the search.
    cleanup();
    render(<RedirectsView />);
    const again = (await screen.findByText("/team-2019")).closest("li") as HTMLElement;
    fireEvent.click(within(again).getByRole("button", { name: "Send to a page" }));
    fireEvent.change(await within(again).findByLabelText("Page for /team-2019"), { target: { value: "other" } });
    expect(within(again).getByPlaceholderText(/paste a token/)).toBeTruthy();
  });

  it("reads the missing addresses again after an import, which clears the imported ones", async () => {
    let logged = [{ path: "/old-blog/hello", langcode: "en", count: 2, last_seen: Date.now() / 1000 }];
    routes["GET /redirects/missing"] = () => ({ json: { items: logged } });
    routes[`POST /redirects/import`] = () => {
      logged = [];
      return { json: { created: 1, updated: 0, skipped: [] } };
    };
    render(<RedirectsView />);
    const missing = await screen.findByRole("list", { name: "Addresses visitors could not find" });
    expect(missing.querySelector('[data-path="/old-blog/hello"]')).not.toBeNull();

    fireEvent.click(screen.getByRole("button", { name: "Import from a spreadsheet" }));
    fireEvent.change(screen.getByLabelText(`Lines to import`), { target: { value: "/old-blog/hello,/blog/hello" } });
    fireEvent.click(screen.getByRole("button", { name: "Import" }));

    expect(await screen.findByText("No missing addresses recorded.")).toBeTruthy();
    expect(calls.filter((c) => c.key === "GET /redirects/missing")).toHaveLength(2);
  });

  it("shows an empty state when no address went missing", async () => {
    render(<RedirectsView />);
    expect(await screen.findByText("No missing addresses recorded.")).toBeTruthy();
  });
});

describe("helpers", () => {
  it("turns a picked page token into {page} and anything else into {to}", () => {
    expect(pageOfToken("entity:node:12@teaser")).toBe(12);
    expect(targetFields("entity:node:12")).toEqual({ page: 12 });
    expect(targetFields(" https://example.com/x ")).toEqual({ to: "https://example.com/x" });
  });

  it("says how long ago, in words", () => {
    expect(relativeTime(1000, 1030)).toBe("just now");
    expect(relativeTime(0, 3600)).toBe("1 hour ago");
    expect(relativeTime(0, 3 * 86400 + 5)).toBe("3 days ago");
  });
});
