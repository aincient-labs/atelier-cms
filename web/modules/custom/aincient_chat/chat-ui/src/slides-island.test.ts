// @vitest-environment jsdom
import { readFileSync } from "node:fs";
import { dirname, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

/**
 * The Slides island (aincient_pages/js/slides.js, 0567): arrows, dots, keys
 * and opt-in autoplay per the W3C APG carousel pattern (D-05).
 *
 * The fixture carries the data hooks slides.twig emits (SlidesRenderTest pins
 * the twig side); the script runs as the plain deferred file it ships as.
 */
// jsdom gives import.meta.url an http: scheme; resolve from the module path.
const HERE = dirname(fileURLToPath(new URL(import.meta.url.replace(/^https?:\/\/[^/]+/, "file://"))));
const SCRIPT = readFileSync(resolve(HERE, "../../../aincient_pages/js/slides.js"), "utf8");

type Api = { show: (i: number, user: boolean) => void; state: () => { index: number; rotating: boolean; paused: boolean } };

function fixture(autoplay: boolean, count = 3): HTMLElement {
  const slides = Array.from({ length: count }, (_, i) =>
    `<div data-slides-slide role="group" aria-roledescription="slide" aria-label="${i + 1} of ${count}"><h2>Slide ${i + 1}</h2><a href="/x">Go</a></div>`,
  ).join("");
  const dots = Array.from({ length: count }, (_, i) =>
    `<button type="button" data-slides-dot="${i}" aria-label="Slide ${i + 1}"${i === 0 ? ' aria-current="true"' : ""}></button>`,
  ).join("");
  document.body.innerHTML = `
    <section data-slides="carousel"${autoplay ? " data-slides-autoplay" : ""} aria-roledescription="carousel" aria-label="Test">
      ${autoplay ? '<button type="button" class="hidden" data-slides-rotation aria-label="Stop slide rotation"><svg data-slides-icon-pause></svg><svg class="hidden" data-slides-icon-play></svg></button>' : ""}
      <div data-slides-track tabindex="0" aria-live="polite">${slides}</div>
      <div class="hidden" data-slides-controls>
        <button type="button" data-slides-prev aria-label="Previous slide"></button>
        <div data-slides-dots>${dots}</div>
        <button type="button" data-slides-next aria-label="Next slide"></button>
      </div>
    </section>`;
  const track = document.querySelector<HTMLElement>("[data-slides-track]")!;
  // jsdom has no layout: give each slide an offset and record scroll calls.
  document.querySelectorAll<HTMLElement>("[data-slides-slide]").forEach((s, i) => {
    Object.defineProperty(s, "offsetLeft", { value: i * 1000 });
  });
  Object.defineProperty(track, "offsetLeft", { value: 0 });
  track.scrollTo = vi.fn() as unknown as typeof track.scrollTo;
  return document.querySelector<HTMLElement>("[data-slides]")!;
}

function run(reduced: boolean) {
  window.matchMedia = ((q: string) => ({
    matches: reduced && q.includes("reduce"),
    media: q,
    addEventListener() {},
    removeEventListener() {},
  })) as unknown as typeof window.matchMedia;
  new Function(SCRIPT)();
}

const api = (section: HTMLElement) => (section as unknown as { slidesIsland: Api }).slidesIsland;
const current = () =>
  [...document.querySelectorAll("[data-slides-dot]")].findIndex((d) => d.getAttribute("aria-current") === "true");

beforeEach(() => vi.useFakeTimers());
afterEach(() => {
  vi.useRealTimers();
  document.body.innerHTML = "";
});

describe("slides island: manual controls", () => {
  it("shows the controls, marks the first dot and disables Previous at the start", () => {
    const section = fixture(false);
    run(false);
    const controls = section.querySelector("[data-slides-controls]")!;
    expect(controls.classList.contains("hidden")).toBe(false);
    expect(current()).toBe(0);
    expect(section.querySelector<HTMLButtonElement>("[data-slides-prev]")!.disabled).toBe(true);
    expect(section.querySelector<HTMLButtonElement>("[data-slides-next]")!.disabled).toBe(false);
  });

  it("steps with Next, the dots and the arrow keys", () => {
    const section = fixture(false);
    run(false);
    section.querySelector<HTMLButtonElement>("[data-slides-next]")!.click();
    expect(current()).toBe(1);
    section.querySelector<HTMLButtonElement>('[data-slides-dot="2"]')!.click();
    expect(current()).toBe(2);
    expect(section.querySelector<HTMLButtonElement>("[data-slides-next]")!.disabled).toBe(true);
    const track = section.querySelector<HTMLElement>("[data-slides-track]")!;
    track.dispatchEvent(new KeyboardEvent("keydown", { key: "ArrowLeft", bubbles: true }));
    expect(current()).toBe(1);
    expect(track.scrollTo).toHaveBeenLastCalledWith({ left: 1000, behavior: "smooth" });
  });

  it("never rotates without autoplay and shows no rotation button", () => {
    const section = fixture(false);
    run(false);
    vi.advanceTimersByTime(30000);
    expect(api(section).state().index).toBe(0);
    expect(section.querySelector("[data-slides-rotation]")).toBeNull();
  });
});

describe("slides island: autoplay (W3C carousel pattern, D-05)", () => {
  it("puts the rotation button first in the tab order and shows it", () => {
    const section = fixture(true);
    run(false);
    const focusable = section.querySelectorAll("button, a[href], [tabindex]");
    expect(focusable[0].hasAttribute("data-slides-rotation")).toBe(true);
    expect(section.querySelector("[data-slides-rotation]")!.classList.contains("hidden")).toBe(false);
  });

  it("rotates every 6 seconds, wrapping, with the live region off", () => {
    const section = fixture(true);
    run(false);
    const track = section.querySelector("[data-slides-track]")!;
    expect(track.getAttribute("aria-live")).toBe("off");
    vi.advanceTimersByTime(6000);
    expect(api(section).state().index).toBe(1);
    vi.advanceTimersByTime(12000);
    expect(api(section).state().index).toBe(0);
  });

  it("pauses on hover and on focus, and resumes when both leave", () => {
    const section = fixture(true);
    run(false);
    section.dispatchEvent(new MouseEvent("mouseenter"));
    vi.advanceTimersByTime(18000);
    expect(api(section).state().index).toBe(0);
    section.dispatchEvent(new MouseEvent("mouseleave"));
    section.dispatchEvent(new FocusEvent("focusin"));
    vi.advanceTimersByTime(18000);
    expect(api(section).state().index).toBe(0);
    section.dispatchEvent(new FocusEvent("focusout", { relatedTarget: null }));
    vi.advanceTimersByTime(6000);
    expect(api(section).state().index).toBe(1);
  });

  it("stops for good on the button, says so, and turns the live region polite", () => {
    const section = fixture(true);
    run(false);
    const button = section.querySelector<HTMLButtonElement>("[data-slides-rotation]")!;
    button.click();
    expect(button.getAttribute("aria-label")).toBe("Start slide rotation");
    expect(section.querySelector("[data-slides-track]")!.getAttribute("aria-live")).toBe("polite");
    vi.advanceTimersByTime(30000);
    expect(api(section).state().index).toBe(0);
    button.click();
    expect(button.getAttribute("aria-label")).toBe("Stop slide rotation");
    vi.advanceTimersByTime(6000);
    expect(api(section).state().index).toBe(1);
  });

  it("stops when the visitor moves a slide by hand", () => {
    const section = fixture(true);
    run(false);
    section.querySelector<HTMLButtonElement>("[data-slides-next]")!.click();
    expect(api(section).state().rotating).toBe(false);
    vi.advanceTimersByTime(30000);
    expect(api(section).state().index).toBe(1);
  });

  it("never starts under reduced motion, and offers to start", () => {
    const section = fixture(true);
    run(true);
    vi.advanceTimersByTime(30000);
    expect(api(section).state()).toMatchObject({ index: 0, rotating: false });
    expect(section.querySelector("[data-slides-rotation]")!.getAttribute("aria-label")).toBe("Start slide rotation");
  });
});
