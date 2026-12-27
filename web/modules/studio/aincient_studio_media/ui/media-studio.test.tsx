// @vitest-environment jsdom
/**
 * The image panel offers what the person may do: an editor names and describes
 * an image, the picture itself takes the right to change it.
 */

import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import type { MediaDetail } from "@console/sdk";

let open: MediaDetail | null = null;
const saveMediaMetadata = vi.fn(async (_fields: unknown) => open);

vi.mock("@console/sdk", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@console/sdk")>()),
  getMediaDetail: () => open,
  saveMediaMetadata: (fields: unknown) => saveMediaMetadata(fields),
}));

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
});
