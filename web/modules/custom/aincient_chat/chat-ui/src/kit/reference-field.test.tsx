// @vitest-environment jsdom
/**
 * ReferenceField's `whenUnpublished` slot (DECISIONS 0562): Special pages warns
 * when the chosen front page isn't published, because visitors then get the
 * access-denied page at the site's address. The field resolves the token and
 * shows the slot only while the resolved reference is unpublished.
 */

import { afterEach, describe, expect, it, vi } from "vitest";
import { cleanup, render, screen } from "@testing-library/react";
import { ReferenceField } from "./reference-field";
import { Notice } from "./notice";

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

function resolvesTo(status: "published" | "unpublished" | null) {
  vi.stubGlobal(
    "fetch",
    vi.fn(async () => ({
      ok: true,
      json: async () => ({
        item: { token: "entity:node:2", type: "node", label: "Home", status, thumb: null, description: null, edit_url: null },
      }),
    })),
  );
}

const field = () => (
  <ReferenceField
    label="Front page"
    value="entity:node:2"
    onChange={() => {}}
    types={["node"]}
    whenUnpublished={<Notice tone="warning">Not published yet</Notice>}
  />
);

describe("ReferenceField whenUnpublished", () => {
  it("shows the slot once the reference resolves unpublished, as a polite status", async () => {
    resolvesTo("unpublished");
    render(field());
    const note = await screen.findByText("Not published yet");
    expect(note.closest("[role]")?.getAttribute("role")).toBe("status");
  });

  it("stays hidden for a published reference", async () => {
    resolvesTo("published");
    render(field());
    await screen.findByText("Home");
    expect(screen.queryByText("Not published yet")).toBeNull();
  });
});
