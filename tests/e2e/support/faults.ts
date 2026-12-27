import type { BrowserContext, Page, Route } from "@playwright/test";

/**
 * A bad line between the console and the real server.
 *
 * `answer lost`: the server does it, the browser never hears. `never arrived`: it
 * does not get there. `down`: something on the way answers 503 with a page of its
 * own. The next `times` matching requests are hit, later ones get through.
 */
export type Fault = "answer lost" | "never arrived" | "down";

export async function badLine(page: Page, fault: Fault, path: RegExp, times = 1): Promise<{ hit: () => number }> {
  let hit = 0;
  await page.route(
    (url) => path.test(url.pathname),
    async (route: Route) => {
      if (hit >= times || route.request().resourceType() === "document") return route.fallback();
      hit++;
      if (fault === "answer lost") await route.fetch();
      if (fault === "down") return route.fulfill({ status: 503, contentType: "text/html", body: "<h1>Service unavailable</h1>" });
      return route.abort();
    },
  );
  return { hit: () => hit };
}

type Turn = { number: string; message: string; conversation: string; state: string; answer: string };

/**
 * A stand-in for the assistant, for every tab of `context`: it keeps the numbers
 * as the real door does (docs/chat-turns.md) and answers "Answer to <message>".
 * What a turn does on the server has its own tests (TurnFaultsTest, turn-cut-off.sh).
 */
export async function standInAssistant(context: BrowserContext) {
  const turns = new Map<string, Turn>();
  const it = {
    /** How long one answer takes. */
    ms: 300,
    /** No server at all. */
    offline: false,
    /** The stream breaks after the first words; the turn goes on. */
    cut: false,
    /** Every message that arrived, in order; one number twice counts twice. */
    arrived: [] as string[],
    turns,
  };
  const row = (t: Turn) => ({ state: t.state, number: t.number, changed: t.state !== "withdrawn" });
  const sse = (events: [string, object][]) => events.map(([e, d]) => `event: ${e}\ndata: ${JSON.stringify(d)}\n\n`).join("");
  const stream = (route: Route, events: [string, object][]) => route.fulfill({ contentType: "text/event-stream", body: sse(events) }).catch(() => undefined);
  const end = (t: Turn, state = "done") => {
    if (t.state === "working") Object.assign(t, { state, answer: state === "stopped" ? "Stopped. Nothing was changed." : `Answer to ${t.message}` });
  };

  await context.route(/\/atelier\/chat(\?.*)?$/, async (route) => {
    if (route.request().method() !== "POST") return route.fallback();
    if (it.offline) return route.abort();
    const said = route.request().postDataJSON() as { message: string; number: string; thread_id: string };
    it.arrived.push(said.message);
    const known = turns.get(said.number);
    if (known) return stream(route, [["turn", row(known)], ["done", {}]]);
    if ([...turns.values()].some((t) => t.conversation === said.thread_id && t.state === "working"))
      return stream(route, [["turn", { state: "busy", number: said.number, reason: "The assistant is still working on the previous request." }], ["done", {}]]);
    const turn: Turn = { number: said.number, message: said.message, conversation: said.thread_id, state: "working", answer: "" };
    turns.set(turn.number, turn);
    setTimeout(() => end(turn), it.ms);
    if (it.cut) return stream(route, [["turn", { state: "accepted", number: turn.number }], ["turn", { state: "stored", number: turn.number }], ["token", { text: "Answ" }]]);
    while (turn.state === "working") await new Promise((r) => setTimeout(r, 25));
    return stream(route, [["turn", { state: "accepted" }], ["turn", { state: "stored" }], ["result", { text: turn.answer }], ["turn", row(turn)], ["done", {}]]);
  });
  await context.route(/\/chat\/turn\/[^/]+(\/\w+)?$/, (route) => {
    if (it.offline) return route.abort();
    const [, number, what] = /turn\/([^/]+)(\/\w+)?$/.exec(route.request().url())!;
    const turn = turns.get(number);
    if (what && !turn) turns.set(number, { number, message: "", conversation: "", state: "withdrawn", answer: "" });
    if (what === "/stop" && turn?.state === "working") {
      setTimeout(() => end(turn, "stopped"), 200);
      return route.fulfill({ json: { ...row(turn), state: "stopping" } });
    }
    const now = turns.get(number);
    return route.fulfill({ json: now ? row(now) : { state: "unknown", number } });
  });
  await context.route(/\/chat\/thread\/[^/?]+\/events(\?.*)?$/, (route) => {
    if (it.offline) return route.abort();
    const id = decodeURIComponent(/thread\/([^/?]+)/.exec(route.request().url())![1]);
    const mine = [...turns.values()].filter((t) => t.conversation === id);
    if (route.request().method() !== "GET" || mine.length === 0) return route.fallback();
    const running = mine.find((t) => t.state === "working");
    let n = 0;
    const kept = mine.flatMap((t) => [
      { id: ++n, role: "user", text: t.message, number: t.number },
      ...(t.answer ? [{ id: ++n, role: "assistant", text: t.answer, number: t.number }] : []),
    ]);
    return route.fulfill({ json: { turns: kept, has_more: false, oldest_id: 1, ...(running ? { turn: { number: running.number, state: "stored" } } : {}) } });
  });
  await context.route(/\/chat\/threads(\?.*)?$/, (route) => {
    if (it.offline) return route.abort();
    const ids = [...new Set([...turns.values()].map((t) => t.conversation).filter(Boolean))];
    return route.fulfill({ json: { threads: ids.map((id) => ({ remoteId: id, title: `Conversation ${id}`, status: "regular" })) } });
  });
  return it;
}
