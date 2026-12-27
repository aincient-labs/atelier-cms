import { existsSync, readFileSync, writeFileSync } from "node:fs";
import { resolve } from "node:path";
import { expect, it } from "vitest";
import { pageOps } from "./page-ops";
import type { PageSchema } from "./page-state";

const { rebase } = pageOps;

/**
 * One merge rule, two programs (0651): what this browser makes of my changes
 * and somebody else's is what the server makes of them. The file is shared with
 * `MergeExamplesTest` (PHP), which merges the same pages and must get the same
 * page, and a clash exactly where there is one here. Write it again after a
 * change on purpose:
 * `UPDATE_MERGE_EXAMPLES=1 npx vitest run src/draft-merge.contract.test.ts`.
 */
const FILE = process.env.MERGE_EXAMPLES_FILE ?? resolve(__dirname, "../../../aincient_pages/tests/fixtures/merge-examples.json");
const RANDOM = Number(process.env.MERGE_EXAMPLES ?? 150);

type Edit = (p: any) => void;
const text = (...paragraphs: string[]): string => paragraphs.join("\n\n");
const page = (): PageSchema => ({
  type: "landing",
  title: "T",
  body_md: text("One", "Two", "Three"),
  sections: [
    { id: "a", component: "hero", props: { heading: "A", text: text("A1", "A2", "A3") } },
    { id: "b", component: "faq", props: { heading: "B", rows: [{ id: "r1", q: "Q1", a: text("X1", "X2") }, { id: "r2", q: "Q2", a: "Y" }, { id: "r3", q: "Q3", a: "Z" }] } },
    { id: "c", component: "cta", props: { heading: "C" } },
    { id: "d", component: "cta", props: { heading: "D" } },
  ],
});
const body = (...paragraphs: string[]): Edit => (p) => (p.body_md = text(...paragraphs));
const at = (p: any, id: string): any => p.sections.find((s: any) => s.id === id);

const cases: Record<string, [mine: Edit, theirs: Edit]> = {
  "different paragraphs": [body("One", "Two", "Three!"), body("One!", "Two", "Three")],
  "the same paragraph, and one of my own": [body("One!", "Two mine", "Three"), body("One", "Two theirs", "Three!")],
  "the same change twice": [body("One", "Two!", "Three"), body("One", "Two!", "Three")],
  "both add at the end": [body("One", "Two", "Three", "Mine"), body("One", "Two", "Three", "Theirs")],
  "both add the same paragraph": [body("One", "New", "Two", "Three"), body("One", "New", "Two", "Three", "More")],
  "I add below the paragraph they change": [body("One", "Two", "Three", "Four"), body("One", "Two", "Three!")],
  "I change what they removed": [body("One", "Two!", "Three"), body("One", "Three")],
  "I remove what they changed": [body("One", "Three"), body("One", "Two!", "Three")],
  "we remove different paragraphs": [body("Two", "Three"), body("One", "Two")],
  "they cleared the text": [body("One", "Two", "Three!"), (p) => (p.body_md = "")],
  "I cleared the text": [(p) => (p.body_md = ""), body("One", "Two", "Three!")],
  "umlauts, code and wider gaps": [(p) => (p.body_md = "Größe\n\nTwo\n\n\n\nThree"), body("One", "Two", "Three", "```\ncode\n```")],
  "I add above the paragraph we both change": [body("One", "My new", "Two mine", "Three"), body("One", "Two theirs", "Three")],
  "they add above the paragraph we both change": [body("One", "Two mine", "Three"), body("One", "Their new", "Two theirs", "Three")],
  "I change one and add two around it, in Größe": [body("One", "Vorher", "Two Größe 😀", "Nachher", "Three"), body("One", "Two", "Three", "Four")],
  "I rewrite one of two and remove the other": [body("One", "Three, but longer"), body("One!", "Two", "Three")],
  "a paragraph said twice": [body("One", "One", "Two", "Three"), body("One", "Two", "Two", "Three")],
  "a text in a section": [(p) => (at(p, "a").props.text = text("A1!", "A2", "A3")), (p) => (at(p, "a").props.text = text("A1", "A2", "A3!"))],
  "a text in a row": [(p) => (at(p, "b").props.rows[0].a = text("X1!", "X2")), (p) => (at(p, "b").props.rows[0].a = text("X1", "X2!"))],
  "a heading has no paragraphs": [(p) => (at(p, "a").props.heading = "Mine"), (p) => (at(p, "a").props.heading = "Theirs")],
  "I type in what became another component": [(p) => (at(p, "a").props.heading = "Mine"), (p) => (at(p, "a").component = "cta")],
  "we both make it the same component": [
    (p) => ((at(p, "a").component = "cta"), (at(p, "a").props.heading = "Mine")),
    (p) => (at(p, "a").component = "cta"),
  ],
  "I make it another component, they removed it": [(p) => (at(p, "a").component = "cta"), (p) => p.sections.shift()],
  "I remove the section they typed in": [(p) => p.sections.shift(), (p) => (at(p, "a").props.heading = "Theirs")],
  "I move, they add": [(p) => p.sections.reverse(), (p) => p.sections.splice(1, 0, { id: "n", component: "cta", props: { heading: "N" } })],
  "we both move": [(p) => p.sections.reverse(), (p) => p.sections.push(p.sections.shift())],
  "we both add at one place": [
    (p) => p.sections.splice(1, 0, { id: "m", component: "cta", props: { heading: "M" } }),
    (p) => p.sections.splice(1, 0, { id: "n", component: "cta", props: { heading: "N" } }),
  ],
};

/** Random numbers that are the same every time. */
function random(seed: number): (below: number) => number {
  let a = seed;
  return (below) => {
    a = (a + 0x6d2b79f5) | 0;
    let t = Math.imul(a ^ (a >>> 15), 1 | a);
    t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
    return ((t ^ (t >>> 14)) >>> 0) % below;
  };
}

function edit(p: any, side: string, pick: (below: number) => number): void {
  const sections = p.sections as any[];
  const s = sections[pick(Math.max(1, sections.length))];
  const mark = `${side}${pick(1000)}`;
  const write = (t: string): string => {
    const parts = t.split("\n\n");
    const i = pick(parts.length);
    const what = pick(4);
    if (what === 0) parts.splice(i, 0, mark);
    else if (what === 1 && parts.length > 1) parts.splice(i, 1);
    else if (what === 2) parts.push(mark);
    else parts[i] = `${parts[i]} ${mark}`;
    return parts.join("\n\n");
  };
  const move = (list: any[]): void => void list.splice(pick(list.length), 0, ...list.splice(pick(list.length), 1));
  switch (pick(10)) {
    case 0:
    case 1:
      p.body_md = write(p.body_md);
      return;
    case 2:
      p.title = mark;
      return;
    case 3:
      sections.splice(pick(sections.length + 1), 0, { id: mark, component: "cta", props: { heading: mark } });
      return;
    case 4:
      if (sections.length > 1) sections.splice(sections.indexOf(s), 1);
      return;
    case 5:
      if (sections.length > 1) move(sections);
      return;
    case 6:
      if (s) s.component = pick(2) ? "hero" : "cta";
      return;
    case 7:
      if (s?.props.rows?.length > 1) {
        if (pick(2)) move(s.props.rows);
        else s.props.rows.splice(pick(s.props.rows.length), 1);
      }
      return;
    case 8:
      if (s?.props.rows) s.props.rows.splice(pick(s.props.rows.length + 1), 0, { id: mark, q: mark, a: mark });
      else if (s?.props.text) s.props.text = write(s.props.text);
      return;
    default:
      if (s?.props.rows?.length && pick(2)) {
        const row = s.props.rows[pick(s.props.rows.length)];
        row.a = write(row.a);
      } else if (s) s.props.heading = mark;
  }
}

/** A text rewritten all over: words changed, paragraphs added and removed
 *  beside each other, so that only their likeness tells which became which. */
function rewrite(p: any, side: string, pick: (below: number) => number): void {
  const extra = ["Größe", "One", "Two", "10", "0", "😀", "Three", "é", "the"];
  const say = (): string => Array.from({ length: 1 + pick(4) }, () => extra[pick(extra.length)]).join(pick(4) ? " " : "\n");
  const mark = (): string => `${side}${pick(100000)}`;
  const out: string[] = [];
  for (const old of p.body_md.split("\n\n") as string[]) {
    for (let n = pick(3); n > 0; n--) out.push(`${say()} ${mark()}`);
    if (pick(5) > 0) out.push([old, `${old} ${mark()}`, `${mark()} ${old}`, `${say()} ${mark()} ${old} ${say()}`][pick(4)]);
  }
  p.body_md = out.join("\n\n") || mark();
}

it("merges as the server does", () => {
  const made: Record<string, [PageSchema, PageSchema]> = {};
  const done = (change: Edit): PageSchema => {
    const p = structuredClone(page());
    change(p);
    return p;
  };
  for (const [name, [mine, theirs]] of Object.entries(cases)) made[name] = [done(mine), done(theirs)];
  for (let i = 0; i < RANDOM; i++) {
    const pick = random(i);
    const side = (name: string): Edit => (p) => {
      for (let n = 1 + pick(3); n > 0; n--) edit(p, name, pick);
    };
    made[`random ${i}`] = [done(side("m")), done(side("t"))];
  }
  for (let i = 0; i < RANDOM / 5; i++) {
    const pick = random(100000 + i);
    made[`rewritten ${i}`] = [done((p) => rewrite(p, "m", pick)), done((p) => rewrite(p, "t", pick))];
  }
  const old = page();
  const built = {
    old,
    cases: Object.entries(made).map(([name, [mine, theirs]]) => {
      const { schema, clashes, clashed, lost, gone, kept } = rebase(old, mine, theirs);
      // Whoever wrote it, a text is on the page or handed back to its writer.
      const there = JSON.stringify([schema, [...clashed.values()], lost]);
      const written = (p: PageSchema, side: string): string[] => JSON.stringify(p).match(new RegExp(`${side}\\d+`, "g")) ?? [];
      expect([name, written(mine, "m").filter((mark) => !there.includes(mark))]).toEqual([name, []]);
      expect([name, written(theirs, "t").filter((mark) => !JSON.stringify(schema).includes(mark))]).toEqual([name, []]);
      return { name, mine, theirs, page: schema, clash: clashes.length > 0 || gone || kept };
    }),
  };
  if (process.env.UPDATE_MERGE_EXAMPLES) {
    const lines = built.cases.map((c) => ` ${JSON.stringify(c)}`).join(",\n");
    writeFileSync(FILE, `{"old": ${JSON.stringify(old)},\n"cases": [\n${lines}\n]}\n`);
  }
  expect(existsSync(FILE)).toBe(true);
  expect(JSON.parse(JSON.stringify(built))).toEqual(JSON.parse(readFileSync(FILE, "utf8")));
});
