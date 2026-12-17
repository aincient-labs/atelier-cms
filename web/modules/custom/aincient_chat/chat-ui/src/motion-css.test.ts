import { describe, expect, it } from "vitest";
import { existsSync, readdirSync, readFileSync, statSync } from "node:fs";
import { join } from "node:path";

/**
 * The motion guards (DECISIONS 0579, brand.md §4, docs/console-tokens.md):
 *
 *   1. no raw duration — a `transition` or `animation` (or their -duration /
 *      -delay longhands) reads `--ain-motion-*` tokens, never `120ms` or `.2s`,
 *      so reduced motion and a future retune reach every rule. A component's
 *      own rhythm is a local custom property defined in its file (the thinking
 *      cells' `--ain-thinking-beat`), which this rule does not judge;
 *   2. every loop stops under reduced motion — a rule with an `infinite`
 *      animation names a class that the ONE reduced-motion block at the end of
 *      styles.css stops. The tokens handle durations and distances; loops are
 *      the one thing a token cannot stop.
 *
 * Runs over the console's stylesheets (styles.css + kit/) and every studio
 * stylesheet, the same tree the token-tier rule covers.
 */

const TIMED = /(^|[\s;{])((?:transition|animation)(?:-duration|-delay)?)\s*:\s*([^;}]+)/g;
const RAW_TIME = /(?<![\w.-])\d*\.?\d+m?s\b/;

/** Strip comments; a rule's text is `selector { declarations }`. */
function rules(css: string): { selector: string; body: string }[] {
  const clean = css.replace(/\/\*[\s\S]*?\*\//g, "");
  const out: { selector: string; body: string }[] = [];
  for (const m of clean.matchAll(/([^{}]+)\{([^{}]*)\}/g)) out.push({ selector: m[1].trim(), body: m[2] });
  return out;
}

export function rawDurations(css: string): string[] {
  const out: string[] = [];
  for (const { selector, body } of rules(css)) {
    if (selector.startsWith("@") || /^(from|to|\d+%)/.test(selector)) continue;
    for (const m of body.matchAll(TIMED)) {
      if (RAW_TIME.test(m[3])) out.push(`"${selector}" ${m[2]}: ${m[3].trim()}`);
    }
  }
  return out;
}

const CLASS = /\.([A-Za-z_-][\w-]*)/g;

/** Classes the reduced-motion blocks of `css` stop (any rule inside one). */
export function reducedClasses(css: string): Set<string> {
  const clean = css.replace(/\/\*[\s\S]*?\*\//g, "");
  const out = new Set<string>();
  const start = /@media\s*\(\s*prefers-reduced-motion:\s*reduce\s*\)\s*\{/g;
  for (const m of clean.matchAll(start)) {
    let depth = 1;
    let i = (m.index ?? 0) + m[0].length;
    const from = i;
    while (i < clean.length && depth > 0) {
      if (clean[i] === "{") depth++;
      else if (clean[i] === "}") depth--;
      i++;
    }
    for (const { selector } of rules(clean.slice(from, i - 1))) {
      for (const c of selector.matchAll(CLASS)) out.add(c[1]);
    }
  }
  return out;
}

export function unstoppedLoops(css: string, stopped: Set<string>): string[] {
  const out: string[] = [];
  for (const { selector, body } of rules(css)) {
    if (!/\banimation(-iteration-count)?\s*:[^;]*\binfinite\b/.test(body)) continue;
    const classes = [...selector.matchAll(CLASS)].map((c) => c[1]);
    if (!classes.some((c) => stopped.has(c))) out.push(selector);
  }
  return out;
}

describe("the motion rules", () => {
  it("refuses raw durations and accepts tokens and local rhythm", () => {
    expect(rawDurations(".ain-x { transition: color .12s; }")).toHaveLength(1);
    expect(rawDurations(".ain-x { transition: color 120ms ease; }")).toHaveLength(1);
    expect(rawDurations(".ain-x { animation: ain-spin 1s linear infinite; }")).toHaveLength(1);
    expect(rawDurations(".ain-x { animation-delay: .08s; }")).toHaveLength(1);
    expect(rawDurations(".ain-x { transition: color var(--ain-motion-xs) var(--ain-motion-ease-out); }")).toEqual([]);
    expect(rawDurations(".ain-x { --ain-x-beat: 350ms; animation: a calc(var(--ain-x-beat) * 3) steps(1) infinite; }")).toEqual([]);
    expect(rawDurations(".ain-x { transition: none; }")).toEqual([]);
  });

  it("finds a loop the reduced-motion block forgets", () => {
    const css = ".ain-a { animation: s var(--ain-motion-loop-spin) linear infinite; } .ain-b { animation: s var(--ain-motion-loop-spin) linear infinite; }\n@media (prefers-reduced-motion: reduce) { .ain-a { animation: none; } }";
    expect(unstoppedLoops(css, reducedClasses(css))).toEqual([".ain-b"]);
  });
});

/* ------------------------------------------------------------------ the tree */

const SRC = import.meta.dirname;
const STUDIO_TIER = join(SRC, "../../../../studio");

function cssFiles(dir: string): string[] {
  if (!existsSync(dir)) return [];
  return readdirSync(dir).flatMap((entry) => {
    const full = join(dir, entry);
    if (statSync(full).isDirectory()) return entry === "node_modules" ? [] : cssFiles(full);
    return entry.endsWith(".css") && !entry.endsWith(".generated.css") ? [full] : [];
  });
}

const studioSheets = existsSync(STUDIO_TIER)
  ? readdirSync(STUDIO_TIER).flatMap((m) => cssFiles(join(STUDIO_TIER, m, "ui")))
  : [];
const sheets = [...cssFiles(SRC), ...studioSheets];

describe("the motion rules on the real tree", () => {
  it("find no raw duration in the console, the kit or a studio", () => {
    const found = sheets.flatMap((f) => rawDurations(readFileSync(f, "utf8")).map((o) => `${f.split("/modules/")[1]}: ${o}`));
    expect(found, found.join("\n")).toEqual([]);
  });

  it("find every loop stopped by the one reduced-motion block", () => {
    const stopped = reducedClasses(readFileSync(join(SRC, "styles.css"), "utf8"));
    const found = sheets.flatMap((f) => unstoppedLoops(readFileSync(f, "utf8"), stopped).map((s) => `${f.split("/modules/")[1]}: ${s}`));
    expect(found, found.join("\n")).toEqual([]);
  });

  it("still see styles.css, the kit and a studio stylesheet", () => {
    expect(sheets.some((f) => f.endsWith("/src/styles.css"))).toBe(true);
    expect(sheets.some((f) => f.includes("/kit/"))).toBe(true);
    expect(studioSheets.length).toBeGreaterThan(0);
  });
});
