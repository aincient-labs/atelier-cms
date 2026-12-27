import { readFileSync, writeFileSync } from "node:fs";
import { resolve } from "node:path";
import { expect, it } from "vitest";
import { pageOps } from "./page-ops";
import type { PageSchema } from "./page-state";

const { opsBetween } = pageOps;

/**
 * The operations this editor sends, as the server reads them. The file is
 * shared with `DraftOpsContractTest` (PHP), which applies them to `before` and
 * must get `after`. Write it again after a change on purpose:
 * `UPDATE_DRAFT_OPS=1 npx vitest run src/draft-ops.contract.test.ts`.
 */
const FILE = resolve(__dirname, "../../../aincient_pages/tests/fixtures/draft-ops.json");

const row = (id: string, question: string, answer?: string) => ({ id, question, ...(answer === undefined ? {} : { answer }) });
const before: PageSchema = {
  type: "landing",
  title: "Home",
  meta: { description: "About us", og_title: "Card" },
  teaser: { title: "Teaser" },
  sections: [
    { id: "aaaa", component: "hero", props: { heading: "Hi", subheading: "There", cta_label: "Go", variant: "centered" } },
    { id: "bbbb", component: "faq", props: { heading: "Questions", questions: [row("q001", "Why?", "So"), row("q002", "How?", "Thus")] } },
    { id: "cccc", component: "cta", props: { heading: "Go", subheading: "Now" } },
  ],
};
const cases: Record<string, (p: any) => void> = {
  "title and meta": (p) => {
    p.title = "New";
    p.meta = { description: "Us", canonical_url: "https://example.com/x" };
  },
  "teaser cleared": (p) => delete p.teaser,
  "a field changed, one cleared": (p) => {
    p.sections[0].props = { heading: "Hello", cta_label: "Go", variant: "centered" };
  },
  "row changed, added and moved": (p) => {
    p.sections[1].props.questions = [row("q003", "New?", "Yes"), row("q002", "How?", "Thus"), row("q001", "Why not?", "So")];
  },
  "row replaced by a new one": (p) => (p.sections[1].props.questions[0] = row("q009", "Another?")),
  "row removed": (p) => p.sections[1].props.questions.shift(),
  "row field cleared": (p) => delete p.sections[1].props.questions[0].answer,
  "section added at the top": (p) => p.sections.unshift({ id: "dddd", component: "cta", props: { heading: "Top" } }),
  "sections added in the middle and at the end": (p) => {
    p.sections.splice(1, 0, { id: "dddd", component: "cta", props: { heading: "Mid" } }, { id: "eeee", component: "cta", props: { heading: "Mid 2" } });
    p.sections.push({ id: "ffff", component: "cta", props: { heading: "End" } });
  },
  "section removed": (p) => p.sections.splice(1, 1),
  "all rows removed": (p) => delete p.sections[1].props.questions,
  "all sections removed": (p) => (p.sections = []),
  "sections moved": (p) => p.sections.reverse(),
  "section converted in place": (p) => (p.sections[2] = { id: "cccc", component: "faq", props: { heading: "Big" } }),
  "everything at once": (p) => {
    p.title = "All";
    p.sections = [p.sections[2], { id: "dddd", component: "cta", props: { heading: "Mid" } }, p.sections[0]];
    p.sections[2].props.heading = "Moved and changed";
  },
};

it("sends the operations the server test applies", () => {
  const built = Object.entries(cases).map(([name, change]) => {
    const after = structuredClone(before);
    change(after);
    return { name, before, after, ops: opsBetween(before, after) };
  });
  if (process.env.UPDATE_DRAFT_OPS) writeFileSync(FILE, `${JSON.stringify(built, null, 1)}\n`);
  expect(built).toEqual(JSON.parse(readFileSync(FILE, "utf8")));
});
