// @vitest-environment jsdom
import { afterEach, beforeEach, expect, test, vi } from "vitest";

const tell = vi.hoisted(() => vi.fn());
vi.mock("./console-notice", () => ({ tell }));

class Browser extends EventTarget {
  static last: Browser;
  constructor() {
    super();
    Browser.last = this;
  }
  start() {}
  stop() {}
  abort() {}
  fails(error: string) {
    this.dispatchEvent(Object.assign(new Event("error"), { error, message: "" }));
    this.dispatchEvent(new Event("end"));
  }
}

async function listen(permission: string) {
  vi.stubGlobal("navigator", { language: "en", permissions: { query: async () => ({ state: permission }) } });
  const { Dictation } = await import("./dictation");
  return new Dictation().listen();
}

beforeEach(() => {
  vi.useFakeTimers();
  vi.spyOn(console, "error").mockImplementation(() => {});
  Object.assign(window, { SpeechRecognition: Browser });
});
afterEach(() => {
  vi.useRealTimers();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
  tell.mockClear();
});

test("a blocked microphone is said, with where to allow it", async () => {
  await listen("denied");
  Browser.last.fails("not-allowed");
  await vi.advanceTimersByTimeAsync(200);
  expect(tell).toHaveBeenCalledExactlyOnceWith(expect.stringContaining("does not let this site use the microphone"));
});

test("silence is not called a blocked microphone", async () => {
  await listen("granted");
  Browser.last.fails("no-speech");
  await vi.advanceTimersByTimeAsync(200);
  expect(tell).toHaveBeenCalledExactlyOnceWith(expect.stringContaining("heard nothing"));
});

test("stopping by hand says nothing", async () => {
  await listen("granted");
  Browser.last.dispatchEvent(new Event("start"));
  Browser.last.dispatchEvent(new Event("end"));
  await vi.advanceTimersByTimeAsync(500);
  expect(tell).not.toHaveBeenCalled();
});
