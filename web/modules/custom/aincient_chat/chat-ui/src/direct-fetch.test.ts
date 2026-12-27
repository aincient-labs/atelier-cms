import { expect, it } from "vitest";
import { existsSync, readdirSync, readFileSync, statSync } from "node:fs";
import { join, relative } from "node:path";

/**
 * Requests go through `request.ts` (docs/requests.md): only there every wait has
 * an end and every answer a meaning. These files still call `fetch` themselves.
 * A number may only go down, and a file that is done leaves the list.
 */
const STILL: Record<string, number> = {
  "turn-line.ts": 1,
};

/** The way out itself: the service, its token, and `ctx.api.fetch`, which gives
 *  packs a plain `Response`. */
const THE_WAY_OUT = ["request.ts", "csrf.ts", "mount/pack-studios.tsx"];

const SRC = import.meta.dirname;
const STUDIOS = join(SRC, "../../../../studio");

export function directRequests(source: string): number {
  // `accept="image/*"` opens no comment.
  const code = source.replace(/(?<![\w"'`])\/\*[\s\S]*?\*\/|(?<![:"'`])\/\/[^\n]*/g, "");
  const itself = "(?<![.\\w])(?:(?:window|globalThis|self)\\.)?fetch";
  const ways = [
    `${itself}(?:\\?\\.|\\.(?:call|apply|bind))?\\((?!\\s*\\w+\\??:)`,
    // Handed on under another name.
    `(?:(?<![=!<>])=|[(,])\\s*${itself}\\s*(?=[,;)}\\n])`,
    "new XMLHttpRequest|sendBeacon\\(|sendWithToken\\(",
  ];
  return ways.reduce((n, way) => n + [...code.matchAll(new RegExp(way, "g"))].length, 0);
}

function* files(dir: string): Generator<string> {
  for (const name of readdirSync(dir)) {
    const path = join(dir, name);
    if (statSync(path).isDirectory()) {
      if (name !== "testing" && name !== "node_modules") yield* files(path);
    } else if (/\.tsx?$/.test(name) && !/\.test\.tsx?$/.test(name)) yield path;
  }
}

it("sees the ways around it", () => {
  expect(directRequests('await fetch(url); window.fetch("/x"); new XMLHttpRequest(); navigator.sendBeacon("/x")')).toBe(4);
  expect(directRequests('self.fetch(url); fetch?.(url); fetch.call(null, url); sendWithToken(url)')).toBe(4);
  expect(directRequests("(url, get: typeof fetch = fetch) => get(url); run(fetch); const go = window.fetch;")).toBe(3);
  expect(directRequests('<input accept="image/*" />; fetch(url); /* fetch(url) */')).toBe(1);
  expect(directRequests("// fetch(url)\nctx.api.fetch(path); prefetch(url); /* fetch( */ class A { fetch(base: Doc) {} }")).toBe(0);
});

it("nobody new sends requests past the service", () => {
  const found: Record<string, number> = {};
  const count = (path: string, name: string): void => {
    const n = directRequests(readFileSync(path, "utf8"));
    if (n > 0 && !THE_WAY_OUT.includes(name)) found[name] = n;
  };
  for (const path of files(SRC)) count(path, relative(SRC, path));
  for (const studio of readdirSync(STUDIOS)) {
    const ui = join(STUDIOS, studio, "ui");
    if (existsSync(ui)) for (const path of files(ui)) count(path, relative(STUDIOS, path));
  }
  expect(found).toEqual(STILL);
});
