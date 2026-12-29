// @vitest-environment jsdom
/**
 * The image panel offers what the person may do: an editor names and describes
 * an image, the picture itself takes the right to change it.
 */

import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import type { MediaDetail } from "@console/sdk";

let open: MediaDetail | null = null;
let guard = (go: () => void): void => go();
const listeners = new Set<() => void>();
const moved = () => listeners.forEach((cb) => cb());
const saveMediaMetadata = vi.fn(async (_fields: unknown) => open);

vi.mock("@console/sdk", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@console/sdk")>()),
  getMediaDetail: () => open,
  guardedLeave: (go: () => void) => guard(go),
  subscribeMedia: (cb: () => void) => (listeners.add(cb), () => void listeners.delete(cb)),
  saveMediaMetadata: (fields: unknown) => saveMediaMetadata(fields),
}));

import { consoleNav, leaveCustomStudio } from "@console/sdk";
import { MediaStudio } from "./media-studio";

const image: MediaDetail = {
  id: "7", token: "media:7", name: "Harbour", alt: "Boats", thumb: "/t.png", preview: "/p.png",
  mime: "image/png", width: 10, height: 10, status: "published", focal: { x: 50, y: 50 },
  may_change: true, may_delete: true,
};

beforeEach(() => vi.clearAllMocks());
afterEach(cleanup);

describe("MediaStudio", () => {
  it("offers everything to who may change the image", () => {
    open = image;
    render(<MediaStudio onClose={() => {}} />);
    expect(screen.getByText("Replace file")).toBeTruthy();
    expect(screen.getByText("Delete image")).toBeTruthy();
    expect(screen.getByRole("slider")).toBeTruthy();
    expect(screen.queryByText(/You can change the name and alt text/)).toBeNull();
  });

  it("offers an editor the name and alt text, and saves only those", async () => {
    open = { ...image, may_change: false, may_delete: false };
    render(<MediaStudio onClose={() => {}} />);
    expect(screen.queryByText("Replace file")).toBeNull();
    expect(screen.queryByText("Delete image")).toBeNull();
    expect(screen.queryByRole("slider")).toBeNull();
    expect(screen.getByText(/You can change the name and alt text/)).toBeTruthy();

    fireEvent.change(screen.getByLabelText("Alt text"), { target: { value: "Boats at dawn" } });
    fireEvent.click(screen.getByRole("button", { name: "Save" }));
    await waitFor(() => expect(saveMediaMetadata).toHaveBeenCalledWith({ name: "Harbour", alt: "Boats at dawn" }));
  });

  it("asks before typed words are left behind, and only then", () => {
    open = image;
    const enterRoom = vi.spyOn(consoleNav, "enterRoom").mockImplementation(() => {});
    let asked: (() => void) | null = null;
    guard = (go) => void (asked = go);
    const rail = render(<MediaStudio onClose={() => {}} />);
    expect(leaveCustomStudio(() => {})).toBe(true);

    fireEvent.change(screen.getByLabelText("Name"), { target: { value: "Old harbour" } });
    expect(leaveCustomStudio(() => {})).toBe(false);
    fireEvent.click(screen.getByRole("button", { name: "Library" }));
    expect([enterRoom.mock.calls.length, asked !== null]).toEqual([0, true]);
    asked!();
    expect(enterRoom).toHaveBeenCalledWith({ kind: "shelf" });

    // Left without saving: the same picture opens as it is saved.
    open = null;
    act(() => moved());
    expect(leaveCustomStudio(() => {})).toBe(true);
    open = { ...image };
    act(() => moved());
    expect((screen.getByLabelText("Name") as HTMLInputElement).value).toBe("Harbour");

    // A space at the end is not saved, so it is nothing to lose.
    fireEvent.change(screen.getByLabelText("Alt text"), { target: { value: "Boats " } });
    expect(leaveCustomStudio(() => {})).toBe(true);
    fireEvent.change(screen.getByLabelText("Alt text"), { target: { value: "Boats at dawn" } });
    expect(leaveCustomStudio(() => {})).toBe(false);
    rail.unmount();
    expect(leaveCustomStudio(() => {})).toBe(true);
    guard = (go) => go();
  });
});
