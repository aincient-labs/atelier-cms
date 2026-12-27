// @vitest-environment jsdom
import { cleanup, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { StudioStatus } from "./studio-status";
import { StudioMessages, StudioUIContext } from "./studio-ui";

/** The rail is a sheet: what is said must not stay in it while it is closed. */
const ui = (editOpen: boolean) => ({ editOpen, convoOpen: false, toggleEdit: vi.fn(), toggleConvo: vi.fn(), closeSheets: vi.fn() });
let narrow = true;
const Shell = ({ open = false }) => (
  <StudioUIContext.Provider value={ui(open)}>
    <div id="ain-studio-messages" data-testid="bar" />
    <div data-testid="rail">
      <StudioMessages>
        <button>Keep mine</button>
      </StudioMessages>
      <StudioStatus saved="Page published" />
      <StudioStatus dirty="3 unsaved" saved="old" />
      <StudioStatus dirty="Not shared yet" attention />
      <StudioStatus>At rest</StudioStatus>
    </div>
  </StudioUIContext.Provider>
);
const said = (where: string) => screen.getByTestId(where).textContent;

beforeEach(() => {
  narrow = true;
  vi.stubGlobal("matchMedia", () => ({ matches: narrow, addEventListener: vi.fn(), removeEventListener: vi.fn() }));
});
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe("StudioMessages", () => {
  it("shows messages under the top bar while the rail is closed, and the rest in the rail", () => {
    render(<Shell />);
    expect(said("bar")).toBe("Keep mine Page publishedNot shared yet");
    expect(said("rail")).toBe("3 unsavedAt rest");
  });

  it("keeps them in the rail once it is open, and on a wide window", () => {
    render(<Shell open />);
    expect(said("bar")).toBe("");
    cleanup();
    narrow = false;
    render(<Shell />);
    expect(said("bar")).toBe("");
    expect(said("rail")).toContain("Keep mine");
  });
});
