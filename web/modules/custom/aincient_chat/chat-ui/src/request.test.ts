import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { installCsrfFetch, resetCsrf } from "./csrf";
import { LIMITS, onSignedOut, request, type Reply } from "./request";
import { faultyServer, type FaultyServer } from "./testing/faulty-server";

/** Over a real line, to a server that goes wrong on purpose; the limits are cut short. */
let server: FaultyServer;
let answer: { status?: number; headers?: Record<string, string>; body: string };
let token: string;
let signedIn: boolean;
const limits = LIMITS as Record<string, number>;
const normal = { ...LIMITS };
const url = (path: string): string => `${server.url}${path}`;
const sent = (path: string) => server.seen.filter((s) => s.path === path);
const kind = (o: Reply<unknown>): string => o.kind;

beforeEach(async () => {
  token = "tok-1";
  signedIn = true;
  answer = { body: '{"saved":1}' };
  server = await faultyServer({
    answer: ({ path }) => (path === "/session/token" ? { body: token } : path.startsWith("/status") ? { body: signedIn ? "1" : "0" } : answer),
  });
  vi.stubGlobal("window", { location: new URL(server.url), aincientChat: { csrfTokenUrl: url("/session/token"), loginStatusUrl: url("/status") } });
  Object.assign(limits, { read: 1000, write: 1000, long: 2000, upload: 1000 });
  resetCsrf();
});
afterEach(async () => {
  Object.assign(limits, normal);
  vi.unstubAllGlobals();
  vi.useRealTimers();
  await server.close();
});

describe("one answer of four", () => {
  it("ok, with what the server sent", async () => {
    expect(await request(url("/a"))).toEqual({ kind: "ok", status: 200, data: { saved: 1 } });
    answer = { body: "<p>Hi</p>", headers: { "Content-Type": "text/html" } };
    expect(await request(url("/preview"), { json: {}, as: "text" })).toMatchObject({ kind: "ok", data: "<p>Hi</p>" });
    answer = { status: 204, body: "" };
    expect(await request(url("/a"), { method: "DELETE" })).toMatchObject({ kind: "ok", data: null });
  });

  it("refused, in the server's own words", async () => {
    answer = { status: 409, body: '{"error":"Somebody else saved first.","version":7}', headers: { "Retry-After": "3" } };
    expect(await request(url("/a"), { json: {} })).toEqual({
      kind: "refused", status: 409, reason: "Somebody else saved first.", data: { error: "Somebody else saved first.", version: 7 }, retryAfter: 3, signedOut: false,
    });
    answer = { status: 413, body: "<html>Too large</html>" };
    expect(await request(url("/a"), { json: {} })).toMatchObject({ kind: "refused", reason: "This is too large for the server." });
  });

  // What happens on the line, to a read and to a write.
  it.each([
    ["silent", "failed", "unknown"],
    ["refuse", "failed", "unknown"],
    ["lost", "failed", "unknown"],
    ["half", "failed", "unknown"],
    ["stall", "failed", "unknown"],
    [502, "failed", "unknown"],
    [504, "failed", "unknown"],
    // A time limit or a crash may come after the work was done.
    [500, "failed", "unknown"],
    [503, "failed", "unknown"],
    [524, "failed", "unknown"],
  ] as const)("%s: a read %s, a write %s", async (fault, read, write) => {
    await request(url("/first"), { json: {} });
    server.break({ fault, path: /^\/a/ });
    expect(kind(await request(url("/a")))).toBe(read);
    expect(kind(await request(url("/a"), { json: {} }))).toBe(write);
    // It never repeats a write by itself.
    expect(sent("/a").filter((s) => s.method === "POST")).toHaveLength(1);
  });

  it("a gateway's own JSON is not the console saying no; the console's is", async () => {
    answer = { status: 504, body: '{"message":"The upstream server is timing out"}' };
    expect(kind(await request(url("/a"), { json: {} }))).toBe("unknown");
    answer = { status: 503, body: '{"error":"The site is being updated."}' };
    expect(await request(url("/a"), { json: {} })).toMatchObject({ kind: "refused", reason: "The site is being updated." });
  });

  it("nothing at all where something was due is no success", async () => {
    answer = { body: "" };
    expect(kind(await request(url("/a")))).toBe("failed");
    expect(await request(url("/a"), { method: "HEAD" })).toMatchObject({ kind: "ok", data: null });
    expect(kind(await request(url("/a"), { json: {} }))).toBe("ok");
  });

  it("a proxy's page where JSON was due is no success", async () => {
    answer = { body: "<html>Welcome to the hotel</html>" };
    expect(kind(await request(url("/a")))).toBe("failed");
    expect(kind(await request(url("/a"), { json: {} }))).toBe("unknown");
  });
});

describe("every wait has an end", () => {
  // Short only where a limit is what is measured: elsewhere a busy machine would hit it.
  beforeEach(() => void Object.assign(limits, { read: 150, write: 150, long: 400, upload: 150 }));

  it("at its limit, by name", async () => {
    server.break({ fault: "late", ms: 250, path: /^\/a/ });
    expect(await request(url("/a"))).toMatchObject({ kind: "failed", reason: "The server did not answer in time.", gone: false });
    expect(kind(await request(url("/a"), { limit: "long" }))).toBe("ok");
  });

  it("when the caller has moved on", async () => {
    server.break({ fault: "silent", path: /^\/a/ });
    const cut = new AbortController();
    const waiting = request(url("/a"), { signal: cut.signal });
    cut.abort();
    expect(await waiting).toMatchObject({ kind: "failed", gone: true });
    const before = server.seen.length;
    expect(await request(url("/a"), { json: {}, signal: cut.signal })).toMatchObject({ kind: "failed", gone: true });
    expect(server.seen).toHaveLength(before);
  });

  it("a write that was on its way when the caller moved on may have happened", async () => {
    await request(url("/first"), { json: {} });
    server.break({ fault: "silent", path: /^\/a/ });
    const cut = new AbortController();
    const waiting = request(url("/a"), { json: {}, signal: cut.signal });
    await vi.waitFor(() => expect(sent("/a")).toHaveLength(1));
    cut.abort();
    expect(await waiting).toMatchObject({ kind: "unknown", gone: true });
  });

  it("also while it asks who is signed in", async () => {
    answer = { status: 403, body: "<html>Access denied</html>" };
    server.break({ fault: "silent", path: /^\/status/ });
    server.break({ fault: "late", ms: 100, path: /^\/a/ });
    const from = Date.now();
    expect(await request(url("/a"))).toMatchObject({ kind: "refused", signedOut: false });
    expect(Date.now() - from).toBeLessThan(220);
  });

  it("more than 64 KB is not refused by the browser for a closing tab", async () => {
    await request(url("/first"), { json: {} });
    const calls: RequestInit[] = [];
    vi.stubGlobal("fetch", (_url: string, init: RequestInit) => (calls.push(init), Promise.resolve(new Response("{}"))));
    await request(url("/last"), { json: { text: "ü".repeat(33_000) }, keepalive: true });
    expect(calls[0].keepalive).toBeUndefined();
  });
});

describe("the token", () => {
  it("goes with every write and no read, and is fetched once", async () => {
    await Promise.all([request(url("/a"), { json: {} }), request(url("/b"), { json: {} }), request(url("/c"))]);
    expect(sent("/session/token")).toHaveLength(1);
    expect(["/a", "/b", "/c"].map((path) => sent(path)[0].headers["x-csrf-token"])).toEqual(["tok-1", "tok-1", undefined]);
  });

  it("a request for it that hangs or fails once does not stop the next write", async () => {
    limits.write = 60;
    server.break({ fault: "silent", path: /token/, times: 1 });
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"], shouldAdvanceTime: true });
    // Nothing left: known not to have happened.
    expect(kind(await request(url("/a"), { json: {} }))).toBe("failed");
    expect(sent("/a")).toHaveLength(0);
    await vi.advanceTimersByTimeAsync(10_000);
    vi.useRealTimers();
    limits.write = 1000;
    server.break({ fault: 500, path: /token/, times: 1 });
    expect(kind(await request(url("/a"), { json: {} }))).toBe("failed");
    expect(kind(await request(url("/a"), { json: {} }))).toBe("ok");
    expect(sent("/a")).toHaveLength(1);
  });

  it("the same holds for code that calls fetch itself", async () => {
    const target = { location: new URL(server.url), fetch: (...args: Parameters<typeof fetch>) => fetch(...args) } as unknown as Window & typeof globalThis;
    installCsrfFetch(target);
    server.break({ fault: 500, path: /token/, times: 1 });
    await expect(target.fetch(url("/a"), { method: "POST", body: "{}" })).rejects.toThrow();
    expect((await target.fetch(url("/a"), { method: "POST", body: "{}" })).status).toBe(200);
  });

  it("whoever has moved on does not wait for it, and nothing is sent", async () => {
    server.break({ fault: "silent", path: /token/ });
    const target = { location: new URL(server.url), fetch: (...args: Parameters<typeof fetch>) => fetch(...args) } as unknown as Window & typeof globalThis;
    installCsrfFetch(target);
    const cut = new AbortController();
    const waiting = target.fetch(url("/a"), { method: "POST", body: "{}", signal: cut.signal });
    cut.abort();
    await expect(waiting).rejects.toMatchObject({ name: "AbortError" });
    expect(sent("/a")).toHaveLength(0);
  });

  it("refused for the old one, then left: known not to have happened", async () => {
    await request(url("/a"), { json: {} });
    server.break({ fault: 403, path: /^\/a/ });
    server.break({ fault: "silent", path: /token/ });
    expect(await request(url("/a"), { json: {} })).toMatchObject({ kind: "failed" });
  });

  it("a changed one is used once more, an unchanged one is not", async () => {
    await request(url("/a"), { json: {} });
    server.break({ fault: 403, path: /^\/a/, times: 1 });
    token = "tok-2";
    expect(kind(await request(url("/a"), { json: {} }))).toBe("ok");
    server.break({ fault: 403, path: /^\/a/, times: 1 });
    expect(await request(url("/a"), { json: {} })).toMatchObject({ kind: "refused", status: 403, reason: "You are not allowed to do this.", signedOut: false });
  });

  it("with it at hand a write leaves in the same step: a closing tab waits for nothing", async () => {
    await request(url("/a"), { json: {} });
    const calls: RequestInit[] = [];
    vi.stubGlobal("fetch", (_url: string, init: RequestInit) => (calls.push(init), new Promise(() => {})));
    void request(url("/last"), { json: { text: "typed" }, keepalive: true });
    expect(calls).toMatchObject([{ keepalive: true, body: '{"text":"typed"}' }]);
  });
});

it("signed out: says so once for all, whatever was asked", async () => {
  const told = vi.fn();
  const stop = onSignedOut(told);
  signedIn = false;
  answer = { status: 403, body: "<html>Access denied</html>" };
  expect(await request(url("/a"))).toMatchObject({ kind: "refused", signedOut: true, reason: "You are signed out. Sign in again to go on." });
  expect(told).toHaveBeenCalledTimes(1);
  // A refusal with a reason of its own is not asked about.
  answer = { status: 403, body: '{"error":"This draft is locked."}' };
  expect(await request(url("/a"))).toMatchObject({ signedOut: false, reason: "This draft is locked." });
  expect(told).toHaveBeenCalledTimes(1);
  stop();
});

describe("a file", () => {
  /** As much of XMLHttpRequest as an upload needs, moved by hand. */
  class Line {
    static last: Line;
    static sent = 0;
    upload: { onprogress?: (e: Partial<ProgressEvent>) => void } = {};
    headers: Record<string, string> = {};
    status = 0;
    responseText = "";
    aborted = false;
    onload = (): void => {};
    onabort = (): void => {};
    onerror = (): void => {};
    constructor() {
      Line.last = this;
    }
    open(): void {}
    setRequestHeader(name: string, value: string): void {
      this.headers[name] = value;
    }
    getResponseHeader(): null {
      return null;
    }
    send(): void {
      Line.sent++;
    }
    abort(): void {
      this.aborted = true;
      this.onabort();
    }
    moves(loaded: number): void {
      this.upload.onprogress?.({ lengthComputable: true, loaded, total: 100 });
    }
    answers(status: number, text: string): void {
      this.status = status;
      this.responseText = text;
      this.onload();
    }
  }
  const pause = (ms: number) => new Promise((resolve) => setTimeout(resolve, ms));
  beforeEach(async () => {
    vi.stubGlobal("XMLHttpRequest", Line);
    await request(url("/first"), { json: {} });
  });

  it("takes as long as it takes while it moves", async () => {
    const shares: number[] = [];
    const sending = request(url("/upload"), { form: new FormData(), onProgress: (share) => shares.push(share) });
    for (const loaded of [20, 40, 60, 80, 100]) {
      await pause(60);
      Line.last.moves(loaded);
    }
    Line.last.answers(201, '{"item":{"id":4}}');
    expect(await sending).toEqual({ kind: "ok", status: 201, data: { item: { id: 4 } } });
    expect(shares).toEqual([0.2, 0.4, 0.6, 0.8, 1]);
    expect(Line.last.headers["x-csrf-token"]).toBe("tok-1");
  });

  it("ends when nothing moves any more, and lets go of the line", async () => {
    const sending = request(url("/upload"), { form: new FormData() });
    await pause(30);
    Line.last.moves(20);
    expect(await sending).toMatchObject({ kind: "unknown", gone: false });
    expect(Line.last.aborted).toBe(true);
  });

  it("given up before it left is never sent; on its way it may have arrived", async () => {
    resetCsrf();
    server.break({ fault: "late", ms: 60, path: /token/, times: 1 });
    const cut = new AbortController();
    Line.sent = 0;
    const early = request(url("/upload"), { form: new FormData(), signal: cut.signal });
    cut.abort();
    expect(await early).toMatchObject({ kind: "failed", gone: true });
    await pause(100);
    expect(Line.sent).toBe(0);

    const again = new AbortController();
    const late = request(url("/upload"), { form: new FormData(), signal: again.signal });
    await pause(20);
    again.abort();
    expect(await late).toMatchObject({ kind: "unknown", gone: true });
    expect([Line.sent, Line.last.aborted]).toEqual([1, true]);
  });

  it("goes again with a new token, and says when the line broke", async () => {
    token = "tok-2";
    const sending = request(url("/upload"), { form: new FormData() });
    await pause(10);
    const first = Line.last;
    first.answers(403, "");
    await vi.waitFor(() => expect(Line.last).not.toBe(first));
    expect(Line.last.headers["x-csrf-token"]).toBe("tok-2");
    Line.last.onerror();
    expect(await sending).toMatchObject({ kind: "unknown", reason: "The server cannot be reached." });
  });

  it("is refused in the server's words", async () => {
    const sending = request(url("/upload"), { form: new FormData() });
    await pause(5);
    Line.last.answers(400, '{"error":"The file is too large. 20 MB is the most."}');
    expect(await sending).toMatchObject({ kind: "refused", reason: "The file is too large. 20 MB is the most." });
  });
});
