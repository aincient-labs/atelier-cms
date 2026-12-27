import { afterEach, expect, it } from "vitest";
import { faultyServer, type Fault, type FaultyServer } from "./faulty-server";

const open: FaultyServer[] = [];
afterEach(async () => {
  await Promise.all(open.splice(0).map((s) => s.close()));
});
const start = async (...args: Parameters<typeof faultyServer>) => {
  const server = await faultyServer(...args);
  open.push(server);
  return server;
};

/** How a request ends: its text, "broken", or "nothing" within 150 ms. */
const end = async (url: string, init?: RequestInit): Promise<string> => {
  try {
    const res = await fetch(url, { ...init, signal: AbortSignal.timeout(150) });
    return `${res.status} ${await res.text()}`;
  } catch (e) {
    return (e as Error).name === "TimeoutError" ? "nothing" : "broken";
  }
};

it.each<[Fault, string, boolean]>([
  ["silent", "nothing", false],
  ["refuse", "broken", false],
  ["lost", "broken", true],
  ["half", "broken", true],
  ["stall", "nothing", true],
  [502, "502 <html><body><h1>Error</h1></body></html>", false],
])("%s", async (fault, ends, reached) => {
  const server = await start({ answer: () => ({ body: '{"ok":true}' }) });
  server.break({ fault, times: 1 });
  expect(await end(`${server.url}/save`, { method: "POST", body: "x" })).toBe(ends);
  expect(server.seen).toMatchObject([{ method: "POST", path: "/save", body: "x", reached, fault }]);
  expect(await end(`${server.url}/save`)).toBe('200 {"ok":true}');
});

it("late: the answer comes in the end", async () => {
  const server = await start({ answer: () => ({ body: "done" }) });
  server.break({ fault: "late", ms: 60 });
  const from = performance.now();
  expect(await end(server.url)).toBe("200 done");
  expect(performance.now() - from).toBeGreaterThan(50);
});

it("breaks only what it is told to, until it is healed", async () => {
  const server = await start({ answer: () => ({ body: "ok" }) });
  server.break({ fault: 500, path: /^\/save/, method: "POST" });
  const save = () => end(`${server.url}/save`, { method: "POST" });
  expect([await end(`${server.url}/save`), await end(`${server.url}/other`, { method: "POST" })]).toEqual(["200 ok", "200 ok"]);
  expect([(await save()).slice(0, 3), (await save()).slice(0, 3)]).toEqual(["500", "500"]);
  server.heal();
  expect(await save()).toBe("200 ok");
});

it("stands in front of a site and changes nothing", async () => {
  const site = await start({ answer: (seen) => ({ status: 201, headers: { "X-Site": "yes" }, body: seen.body.toUpperCase() }) });
  const front = await start({ upstream: site.url });
  const res = await fetch(`${front.url}/a?b=1`, { method: "POST", body: "hello" });
  expect([res.status, res.headers.get("x-site"), await res.text(), site.seen[0]?.path]).toEqual([201, "yes", "HELLO", "/a?b=1"]);
});
