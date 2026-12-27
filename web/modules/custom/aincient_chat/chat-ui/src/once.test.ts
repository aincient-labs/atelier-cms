// @vitest-environment jsdom
import { afterEach, beforeEach, expect, it, vi } from "vitest";

type Answer = unknown | "lost";
let sends: Answer[];
let asks: unknown[];
let calls: string[];
let once: typeof import("./once");
const requestOnce = (...a: Parameters<typeof once.requestOnce>) => once.requestOnce(...a);
const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status });

beforeEach(async () => {
  vi.resetModules();
  vi.useFakeTimers();
  [sends, asks, calls] = [[], [], []];
  vi.stubGlobal("fetch", vi.fn(async (url: string, init?: RequestInit) => {
    if (init?.method !== "POST") {
      if (!url.includes("/once/")) return new Response("token");
      calls.push(`ask ${url.split("/").pop()}`);
      const said = asks.length > 1 ? asks.shift() : asks[0];
      if (said === "lost") throw new TypeError("line");
      return json(said);
    }
    calls.push(`send ${new Headers(init.headers).get("X-Atelier-Once")}`);
    const said = sends.length > 1 ? sends.shift() : sends[0];
    if (said === "lost") throw new TypeError("line");
    return said instanceof Response ? said.clone() : json(said);
  }));
  once = await import("./once");
});
afterEach(() => void vi.useRealTimers());

const run = async (json_: unknown = { title: "A" }) => {
  const going = requestOnce("/x", { json: json_ });
  await vi.advanceTimersByTimeAsync(200_000);
  return going;
};
const kinds = () => calls.map((c) => c.split(" ")[0]);
const numbers = () => new Set(calls.map((c) => c.split(" ")[1]));

it("answered at once: sent once, and the next one is another", async () => {
  sends = [{ id: 1 }];
  expect(await run()).toMatchObject({ kind: "ok", data: { id: 1 } });
  await run();
  expect([kinds(), numbers().size]).toEqual([["send", "send"], 2]);
});

it("the answer was lost: it is asked for, not sent again", async () => {
  [sends, asks] = [["lost"], [{ state: "working" }, { state: "done", answer: { id: 1 } }]];
  expect(await run()).toMatchObject({ kind: "ok", data: { id: 1 } });
  expect([kinds(), numbers().size]).toEqual([["send", "ask", "ask"], 1]);
});

it("it never arrived: it is sent again under its number", async () => {
  [sends, asks] = [["lost", { id: 1 }], [{ state: "unknown" }]];
  expect(await run()).toMatchObject({ kind: "ok" });
  expect([kinds(), numbers().size]).toEqual([["send", "ask", "send"], 1]);
});

it("no answer for a long time is unknown, and the person's own next try has the same number", async () => {
  [sends, asks] = [["lost"], ["lost"]];
  expect(await run()).toMatchObject({ kind: "unknown" });
  sends = [{ id: 1 }];
  expect(await run()).toMatchObject({ kind: "ok" });
  expect(numbers().size).toBe(1);
  await run({ title: "B" });
  expect(numbers().size).toBe(2);
});

it("a refusal is an answer; one at the door says nothing about an earlier try", async () => {
  sends = [json({ error: "No title." }, 400)];
  expect(await run()).toMatchObject({ kind: "refused", status: 400 });
  expect(kinds()).toEqual(["send"]);
  [sends, asks] = [["lost", json({ error: "Not now." }, 429)], [{ state: "unknown" }]];
  expect(await run()).toMatchObject({ kind: "unknown" });
});

it("another request is at it: waited for", async () => {
  [sends, asks] = [[json({ error: "Still.", code: "working" }, 409)], [{ state: "done", answer: { id: 1 } }]];
  expect(await run()).toMatchObject({ kind: "ok" });
});

it("clicked twice it is one", async () => {
  sends = [{ id: 1 }];
  const both = [requestOnce("/x", { json: { a: 1 } }), requestOnce("/x", { json: { a: 1 } })];
  await vi.advanceTimersByTimeAsync(100);
  await Promise.all(both);
  expect(numbers().size).toBe(1);
});

const broken = () => new Response("<html>", { status: 500 });

it("the server breaks down over it twice, and nothing is left: it is not done, and said soon", async () => {
  [sends, asks] = [[broken()], [{ state: "unknown" }]];
  const from = Date.now();
  const going = requestOnce("/x", { json: {} });
  await vi.advanceTimersByTimeAsync(5_000);
  expect(await going).toMatchObject({ kind: "failed" });
  expect([kinds(), Date.now() - from]).toEqual([["send", "ask", "send", "ask"], 5_000]);
});

it("one that was lost before may still arrive: that is not known", async () => {
  [sends, asks] = [["lost", broken()], [{ state: "unknown" }]];
  expect(await run()).toMatchObject({ kind: "unknown" });
});

it("the wait has an end, and the console says that it is still trying", async () => {
  [sends, asks] = [["lost"], [{ state: "working" }]];
  const told: boolean[] = [];
  once.onWaiting(() => told.push(once.isWaiting()));
  let end = 0;
  const from = Date.now();
  void requestOnce("/x", { json: {} }).then(() => (end = Date.now() - from));
  await vi.advanceTimersByTimeAsync(200_000);
  expect(end).toBeLessThanOrEqual(71_000);
  expect(told).toEqual([true, false]);
});

it("signed out meanwhile: said at once", async () => {
  [sends, asks] = [["lost"], [{ state: "unknown" }]];
  vi.mocked(fetch).mockImplementation(async (_url, init) => {
    if (init?.method === "POST") throw new TypeError("line");
    return json({}, 401);
  });
  const going = requestOnce("/x", { json: {} });
  await vi.advanceTimersByTimeAsync(3_000);
  expect(await going).toMatchObject({ kind: "unknown", reason: "You are signed out. Sign in again to go on." });
});

it("asked for much later, or after something was deleted, it is a new one", async () => {
  [sends, asks] = [["lost"], ["lost"]];
  await run();
  await vi.advanceTimersByTimeAsync(6 * 60_000);
  sends = [{ id: 2 }];
  await run();
  expect(numbers().size).toBe(2);
  sends = ["lost"];
  await run();
  once.forgetOnce("/other");
  once.forgetOnce("/x");
  sends = [{ id: 3 }];
  await run();
  expect(numbers().size).toBe(4);
});

it("the earlier try under a name is told, with what was sent", async () => {
  [sends, asks] = [["lost"], ["lost"]];
  const going = once.requestOnce("/x", { json: { title: "A" } }, "save new");
  await vi.advanceTimersByTimeAsync(200_000);
  await going;
  asks = [{ state: "working" }];
  await expect(once.earlier("save new")).rejects.toThrow("still being done");
  asks = [{ state: "done", answer: { id: 1 } }];
  expect(await once.earlier("save new")).toEqual({ answer: { id: 1 }, sent: { title: "A" } });
  expect(await once.earlier("save new")).toBeNull();
});

it("a server that broke down once and then fell silent: not known", async () => {
  [sends, asks] = [[broken(), "lost"], [{ state: "unknown" }]];
  expect(await run()).toMatchObject({ kind: "unknown" });
});

it("a file that takes long by itself is looked up all the same", async () => {
  [sends, asks] = [["lost"], [{ state: "done", answer: { id: 1 } }]];
  const usual = vi.mocked(fetch).getMockImplementation()!;
  vi.mocked(fetch).mockImplementation(async (url, init) => {
    if (init?.method === "POST") await new Promise((r) => setTimeout(r, 25_000));
    return usual(url, init);
  });
  const going = requestOnce("/x", { json: {}, limit: "long" });
  await vi.advanceTimersByTimeAsync(200_000);
  expect(await going).toMatchObject({ kind: "ok" });
});

it("asked about while it is still being tried: waits for that", async () => {
  [sends, asks] = [["lost", { id: 1 }], [{ state: "unknown" }]];
  const going = once.requestOnce("/x", { json: { title: "A" } }, "save new");
  const asked = once.earlier("save new");
  await vi.advanceTimersByTimeAsync(200_000);
  expect(await asked).toEqual({ answer: { id: 1 }, sent: { title: "A" } });
  await going;
  expect(numbers().size).toBe(1);
});
