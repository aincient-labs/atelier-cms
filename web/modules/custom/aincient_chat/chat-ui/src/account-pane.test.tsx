// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import { AccountPane } from "./account-pane";

const viewer = { name: "Anna", email: "anna@example.com", avatarUrl: null, initial: "A", roles: [], since: "" };
const account = { name: "Anna", mail: "anna@example.com", timezone: "UTC", avatarUrl: null, timezones: { UTC: "UTC" }, requiresCurrentPassword: true, viewer };
const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status });

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

/** The pane, with the server's answer to a photo that is added or removed. */
async function pane(answer: () => Response, avatarUrl: string | null = null) {
  vi.stubGlobal("fetch", vi.fn(async (_url: string, init?: RequestInit) => ((init?.method ?? "GET") !== "GET" ? answer() : json({ ...account, avatarUrl }))));
  render(<AccountPane onClose={() => {}} onViewerChange={() => {}} />);
  await screen.findByText(avatarUrl ? "Replace photo" : "Add a photo");
}
const pick = () => fireEvent.change(document.querySelector('input[type="file"]')!, { target: { files: [new File(["x"], "me.png", { type: "image/png" })] } });

it("says a new photo is saved: it does not wait for Save changes", async () => {
  await pane(() => json({ ok: true, avatarUrl: "/me.png", viewer }));
  pick();
  expect((await screen.findByText("Photo saved.")).getAttribute("role")).toBe("status");
});

it("says a photo is removed, or that it could not be", async () => {
  await pane(() => json({ ok: true, viewer }), "/me.png");
  fireEvent.click(screen.getByText("Remove"));
  await screen.findByText("Photo removed.");
  cleanup();
  await pane(() => json({}, 500), "/me.png");
  fireEvent.click(screen.getByText("Remove"));
  await screen.findByText("Couldn’t remove the photo. The server has a problem right now (HTTP 500).");
  expect(screen.queryByText("Photo removed.")).toBeNull();
});

it("a refused photo is not called saved", async () => {
  await pane(() => json({ errors: { avatar: "Too big." } }, 422));
  pick();
  await screen.findByText("Too big.");
  expect(screen.queryByText("Photo saved.")).toBeNull();
});
