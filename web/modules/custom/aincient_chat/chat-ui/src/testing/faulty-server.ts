import { createServer, request, type IncomingMessage, type ServerResponse } from "node:http";
import type { AddressInfo } from "node:net";

/**
 * A server that goes wrong on purpose, over a real line: for unit tests it
 * answers itself (`answer`), for browser tests it stands in front of a site
 * (`upstream`). What works in between goes through unchanged.
 *
 *  - `silent`   takes the request and never says anything; the site never sees it
 *  - `refuse`   hangs up at once; the site never sees it
 *  - `lost`     the site does the work, and its answer never arrives
 *  - `half`     the answer starts, and the line breaks in the middle of it
 *  - `stall`    the answer starts, and then nothing more comes
 *  - `late`     the answer comes, after `ms`
 *  - a number   that status, with an HTML page as a broken server sends it
 */
export type Fault = "silent" | "refuse" | "lost" | "half" | "stall" | "late" | number;
export type FaultRule = {
  fault: Fault;
  /** Which requests: by path, and by method when given. Default: all. */
  path?: RegExp;
  method?: string;
  /** How many of them; default: until `heal()`. */
  times?: number;
  ms?: number;
};
/** A request as it came in. `reached`: the site (or `answer`) got it. */
export type Seen = { method: string; path: string; body: string; headers: IncomingMessage["headers"]; reached: boolean; fault: Fault | null };
type Answer = { status?: number; headers?: Record<string, string | string[] | undefined>; body: string | Buffer };

export type FaultyServer = {
  url: string;
  seen: Seen[];
  /** A later rule goes before an earlier one. */
  break(rule: FaultRule): void;
  /** All is well again. What is silent stays silent: nobody comes back to an old request. */
  heal(): void;
  close(): Promise<void>;
};

export async function faultyServer(options: { answer?: (seen: Seen) => Answer | Promise<Answer>; upstream?: string; port?: number }): Promise<FaultyServer> {
  let rules: FaultRule[] = [];
  const seen: Seen[] = [];

  const fromSite = (req: IncomingMessage, body: Buffer): Promise<Answer> =>
    new Promise((resolve, reject) => {
      const to = new URL(req.url ?? "/", options.upstream);
      const out = request(to, { method: req.method, headers: req.headers }, (res) => {
        const parts: Buffer[] = [];
        res.on("data", (part: Buffer) => parts.push(part));
        res.on("end", () => resolve({ status: res.statusCode, headers: res.headers, body: Buffer.concat(parts) }));
        res.on("error", reject);
      });
      out.on("error", reject);
      out.end(body);
    });

  const handle = async (req: IncomingMessage, res: ServerResponse): Promise<void> => {
    const parts: Buffer[] = [];
    for await (const part of req) parts.push(part as Buffer);
    const body = Buffer.concat(parts);
    const path = req.url ?? "/";
    const method = req.method ?? "GET";
    const rule = rules.find((r) => (r.path?.test(path) ?? true) && (r.method ?? method) === method);
    if (rule?.times !== undefined && --rule.times <= 0) rules = rules.filter((r) => r !== rule);
    const fault = rule?.fault ?? null;
    const entry: Seen = { method, path, body: body.toString(), headers: req.headers, reached: false, fault };
    seen.push(entry);

    if (fault === "silent") return;
    if (fault === "refuse") return void res.destroy();
    if (typeof fault === "number") {
      res.writeHead(fault, { "Content-Type": "text/html" }).end("<html><body><h1>Error</h1></body></html>");
      return;
    }
    entry.reached = true;
    const answer = options.upstream ? await fromSite(req, body) : ((await options.answer?.(entry)) ?? { body: "{}" });
    if (fault === "lost") return void res.destroy();
    if (fault === "late") await new Promise((resolve) => setTimeout(resolve, rule?.ms ?? 1000));
    const whole = Buffer.from(answer.body);
    const headers = { "Content-Type": "application/json", ...answer.headers, "transfer-encoding": undefined, "content-length": String(whole.length) };
    res.writeHead(answer.status ?? 200, Object.fromEntries(Object.entries(headers).filter(([, value]) => value !== undefined)));
    if (fault === "half" || fault === "stall") {
      res.write(whole.subarray(0, Math.ceil(whole.length / 2)), () => {
        // Only once the first half is out: a hang-up at once would drop it.
        if (fault === "half") setTimeout(() => res.destroy(), 20);
      });
      return;
    }
    res.end(whole);
  };

  const server = createServer((req, res) => void handle(req, res).catch(() => res.destroy()));
  // Tests decide how long a silence is, not Node.
  server.requestTimeout = 0;
  await new Promise<void>((resolve) => server.listen(options.port ?? 0, "127.0.0.1", resolve));
  return {
    url: `http://127.0.0.1:${(server.address() as AddressInfo).port}`,
    seen,
    break: (rule) => void rules.unshift({ ...rule }),
    heal: () => void (rules = []),
    close: () =>
      new Promise((resolve) => {
        server.close(() => resolve());
        server.closeAllConnections();
      }),
  };
}
