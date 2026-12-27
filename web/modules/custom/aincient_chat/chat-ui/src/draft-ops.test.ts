import { describe, expect, it } from "vitest";
import { pageOps } from "./page-ops";
import { typedText } from "./draft-ops";
import { mergeText, withParagraphs } from "./draft-text";
import type { PageSchema } from "./page-state";

const { applyOps, changedPaths, opsBetween, rebase, sameButTidied, same: samePage, textOf } = pageOps;

const page = (): PageSchema => ({
  type: "landing",
  title: "Home",
  meta: { description: "About us" },
  sections: [
    { id: "aaaa", component: "hero", props: { heading: "Hi", subheading: "There" } },
    { id: "bbbb", component: "faq", props: { items: [{ id: "q001", question: "Why?", answer: "So" }, { id: "q002", question: "How?" }] } },
    { id: "cccc", component: "cta", props: { heading: "Go" } },
  ],
});
const edit = (from: PageSchema, change: (p: any) => void): PageSchema => {
  const copy = structuredClone(from);
  change(copy);
  return copy;
};

describe("opsBetween", () => {
  it("sends nothing when nothing changed", () => {
    expect(opsBetween(page(), page())).toEqual([]);
    expect(opsBetween(edit(page(), (p) => (p.sections[0].props = {})), edit(page(), (p) => (p.sections[0].props = [])))).toEqual([]);
  });

  it("sends only the fields that changed, and null for a cleared one", () => {
    const after = edit(page(), (p) => {
      p.title = "New";
      delete p.meta.description;
      p.teaser = { title: "Card" };
      p.sections[0].props.heading = "Hello";
      delete p.sections[0].props.subheading;
    });
    expect(opsBetween(page(), after)).toEqual([
      { op: "set_meta", description: null, title: "New" },
      { op: "set_teaser", title: "Card" },
      { op: "update_section", id: "aaaa", props: { heading: "Hello", subheading: null } },
    ]);
  });

  it("does not send a blank title or a trailing space", () => {
    expect(opsBetween(page(), edit(page(), (p) => (p.title = " ")))).toEqual([]);
    expect(opsBetween(page(), edit(page(), (p) => (p.title = "Home ")))).toEqual([]);
    expect(opsBetween(page(), edit(page(), (p) => (p.meta.description = "About us ")))).toEqual([]);
  });

  it("adds, removes and moves sections by id", () => {
    const added = { id: "dddd", component: "hero", props: { heading: "Mid" } };
    expect(opsBetween(page(), edit(page(), (p) => p.sections.splice(1, 0, added)))).toEqual([{ op: "add_section", ...added, after: "aaaa" }]);
    expect(opsBetween(page(), edit(page(), (p) => p.sections.unshift(added)))).toEqual([
      { op: "add_section", ...added },
      { op: "reorder", order: ["dddd", "aaaa", "bbbb", "cccc"] },
    ]);
    expect(opsBetween(page(), edit(page(), (p) => p.sections.splice(1, 1)))).toEqual([{ op: "remove_section", id: "bbbb" }]);
    expect(opsBetween(page(), edit(page(), (p) => p.sections.reverse()))).toEqual([{ op: "reorder", order: ["cccc", "bbbb", "aaaa"] }]);
  });

  it("converts a section in place, so its translations stay", () => {
    expect(opsBetween(page(), edit(page(), (p) => (p.sections[2] = { id: "cccc", component: "hero", props: {} })))).toEqual([
      { op: "update_section", id: "cccc", component: "hero", props: { heading: null } },
    ]);
  });

  it("sends rows whole, so a cleared field and a new row's id are what the server keeps", () => {
    const after = edit(page(), (p) => delete p.sections[1].props.items[0].answer);
    expect(opsBetween(page(), after)).toEqual([
      { op: "update_section", id: "bbbb", props: { items: [{ id: "q001", question: "Why?" }, { id: "q002", question: "How?" }] }, rows: "replace" },
    ]);
  });
});

describe("rebase", () => {
  it.each([
    ["at the end", "One\n\nTwo\n\n", "One\n\nTwo\n\nBen's", "One\n\nTwo\n\nBen's\n\n"],
    ["between two", "One\n\n\n\nTwo", "One\n\nBen's\n\nTwo", "One\n\nBen's\n\n\n\nTwo"],
  ])("keeps the empty line I am about to write on, behind a paragraph added there: %s", (_, mine, theirs, both) => {
    const write = (body_md: string): PageSchema => ({ type: "blog", title: "T", body_md });
    expect(rebase(write("One\n\nTwo"), write(mine), write(theirs), { mineStays: true }).schema).toEqual(write(both));
  });

  it("keeps my newer typing on their page", () => {
    const mine = edit(page(), (p) => (p.sections[0].props.heading = "Mine"));
    const theirs = edit(page(), (p) => {
      p.title = "Theirs";
      p.sections[1].props.items[1].question = "When?";
    });
    const { schema, lost } = rebase(page(), mine, theirs);
    expect(lost).toEqual([]);
    expect(schema).toEqual(edit(theirs, (p) => (p.sections[0].props.heading = "Mine")));
  });

  it("two people on two rows of one list", () => {
    const mine = edit(page(), (p) => (p.sections[1].props.items[0].question = "Mine?"));
    const theirs = edit(page(), (p) => p.sections[1].props.items.push({ id: "q003", question: "New" }));
    expect((rebase(page(), mine, theirs).schema.sections![1].props.items as any[]).map((r) => r.question)).toEqual(["Mine?", "How?", "New"]);
  });

  it("names my typing when its section is gone, and does not bring the section back", () => {
    const mine = edit(page(), (p) => (p.sections[0].props.heading = "Mine"));
    const theirs = edit(page(), (p) => p.sections.shift());
    expect(rebase(page(), mine, theirs)).toMatchObject({ schema: theirs, lost: ["Mine"], clashes: [] });
  });

  it("a section I removed is back when they changed it, and gone when not", () => {
    const mine = edit(page(), (p) => p.sections.shift());
    const theirs = edit(page(), (p) => (p.sections[0].props.heading = "Theirs"));
    expect(rebase(page(), mine, theirs)).toMatchObject({ schema: theirs, kept: true });
    const elsewhere = edit(page(), (p) => (p.title = "Theirs"));
    expect(rebase(page(), mine, elsewhere)).toMatchObject({ schema: { ...mine, title: "Theirs" }, kept: false });
  });

  it("keeps theirs where both changed the same value, and names mine", () => {
    const mine = edit(page(), (p) => (p.sections[0].props.heading = "Mine"));
    const theirs = edit(page(), (p) => (p.sections[0].props.heading = "Theirs"));
    const { schema, clashes } = rebase(page(), mine, theirs);
    expect(schema).toEqual(theirs);
    expect(textOf(mine, clashes)).toEqual(["Mine"]);
    // The same change twice is no clash.
    expect(rebase(page(), mine, mine).clashes).toEqual([]);
  });

  it("what the server made of my own edit is no change of theirs", () => {
    const sent = edit(page(), (p) => (p.sections[0].props.heading = "<x>Mine"));
    const mine = edit(page(), (p) => (p.sections[0].props.heading = "<x>Mine, longer"));
    const theirs = edit(page(), (p) => (p.sections[0].props.heading = "Mine"));
    expect(rebase(sent, mine, theirs, { own: changedPaths(page(), sent) })).toMatchObject({ schema: mine, clashes: [] });
  });

  it("a row added to a list they took away is a clash", () => {
    const mine = edit(page(), (p) => p.sections[1].props.items.push({ id: "q003", question: "New" }));
    const theirs = edit(page(), (p) => delete p.sections[1].props.items);
    const { schema, lost, clashes } = rebase(page(), mine, theirs);
    expect(schema).toEqual(theirs);
    expect([...lost, ...textOf(mine, clashes)]).toContain("New");
  });

  it("both added a section", () => {
    const mine = edit(page(), (p) => p.sections.splice(1, 0, { id: "mmmm", component: "hero", props: { heading: "M" } }));
    const theirs = edit(page(), (p) => p.sections.push({ id: "tttt", component: "hero", props: { heading: "T" } }));
    const { schema } = rebase(page(), mine, theirs);
    expect(schema.sections!.map((s) => s.id)).toEqual(["aaaa", "mmmm", "bbbb", "cccc", "tttt"]);
    expect(schema.sections![1].component).toBe("hero");
  });

  it("I moved sections while they removed one", () => {
    const mine = edit(page(), (p) => p.sections.reverse());
    const theirs = edit(page(), (p) => p.sections.splice(1, 1));
    expect(rebase(page(), mine, theirs).schema.sections!.map((s) => s.id)).toEqual(["cccc", "aaaa"]);
  });

  it("a space at the end of a field is not taken from under the cursor", () => {
    const sent = edit(page(), (p) => (p.meta.description = "About "));
    const theirs = edit(page(), (p) => (p.meta.description = "About"));
    const { schema } = rebase(sent, sent, theirs);
    expect(schema.meta!.description).toBe("About ");
    expect(opsBetween(theirs, schema)).toEqual([]);
  });

  it("takes everything of theirs when I typed nothing since", () => {
    const theirs = edit(page(), (p) => (p.sections = []));
    expect(rebase(page(), page(), theirs)).toMatchObject({ schema: theirs, lost: [], clashes: [], kept: false });
  });
});

it("applyOps does what opsBetween found", () => {
  const after = edit(page(), (p) => {
    p.title = "New";
    delete p.meta.description;
    p.teaser = { title: "T" };
    p.sections[0].props.heading = "Hey";
    delete p.sections[0].props.subheading;
    p.sections.splice(1, 1);
    p.sections.unshift({ id: "dddd", component: "cta", props: { heading: "First" } });
    p.sections.push({ id: "eeee", component: "cta", props: { heading: "Last" } });
  });
  expect(opsBetween(applyOps(page(), opsBetween(page(), after)), after)).toEqual([]);
  expect(applyOps(page(), opsBetween(page(), after)).sections!.map((s) => s.id)).toEqual(after.sections!.map((s) => s.id));
});

it("typedText is the words only", () => {
  expect(
    typedText([
      { op: "update_section", id: "aaaa", component: "hero", props: { heading: "Hey", image: "media:7", wide: true, body: "<p>One</p><p>two &amp; three</p>", items: [{ id: "q1", question: "Why?" }] }, rows: "replace" },
      { op: "reorder", order: ["b", "a"] },
    ]),
  ).toEqual(["Hey", "One two &amp; three", "Why?"]);
});

describe("a long text two people write in", () => {
  it("shares each new paragraph and none we both changed, wherever they are", () => {
    let seed = 7;
    const pick = (below: number): number => (seed = (seed * 48271) % 2147483647) % below;
    const words = ["bridge", "tunnel", "river", "steel", "the", "and", "über", "10", "road", "we"];
    const sentence = (): string => Array.from({ length: 6 + pick(6) }, () => words[pick(words.length)] + pick(1000)).join(" ");
    for (let round = 0; round < 1500; round++) {
      const old = Array.from({ length: 1 + pick(4) }, sentence);
      const contested = pick(old.length);
      const write = (who: string): { text: string; added: string[]; changed: string } => {
        const added: string[] = [];
        const fresh = (): string[] => (pick(3) === 0 ? [added[added.push(`${who} ${sentence()}`) - 1]] : []);
        const changed = `${old[contested]} ${who}${pick(1000)}`;
        const text = [...old.flatMap((p, i) => [...fresh(), i === contested ? changed : p]), ...fresh()].join("\n\n");
        return { text, added, changed };
      };
      const [mine, theirs] = [write("anna"), write("ben")];
      const { text, offered } = mergeText(old.join("\n\n"), mine.text, theirs.text, { mineStays: true })!;
      expect(offered).toEqual([{ theirs: theirs.changed, was: old[contested] }]);
      const shared = withParagraphs(theirs.text, text, offered);
      expect(shared.instead).toEqual([mine.changed]);
      const want = [...old.filter((_, i) => i !== contested), theirs.changed, ...mine.added, ...theirs.added];
      expect(shared.text.split("\n\n").sort()).toEqual(want.sort());
    }
  });
});

describe("what the server tidies while a person types", () => {
  const tiers = (features: string[], anchor: string): PageSchema =>
    edit(page(), (p) => (p.sections[2].props = { anchor, tiers: [{ id: "t001", features }] }));
  it("stays as typed, and is not sent again", () => {
    const typed = tiers(["Fast ", ""], "my-");
    const stored = tiers(["Fast"], "my");
    expect(rebase(typed, typed, stored)).toMatchObject({ schema: typed, clashes: [] });
    const further = tiers(["Fast support", ""], "my-s");
    expect(rebase(typed, further, stored)).toMatchObject({ schema: further, clashes: [] });
    expect([sameButTidied(typed, stored), sameButTidied(typed, tiers(["Slow"], "my"))]).toEqual([true, false]);
  });
  it("somebody else's change to it still shows", () => {
    const typed = tiers(["Fast", ""], "my");
    const theirs = tiers(["Fast", "Safe"], "my");
    expect(rebase(typed, typed, theirs).schema).toEqual(theirs);
  });
});

it("two people may both add the first section", () => {
  const empty = edit(page(), (p) => (p.sections = []));
  const one = (id: string): PageSchema => edit(empty, (p) => p.sections.push({ id, component: "hero", props: { heading: id } }));
  const { schema, clashes, lost } = rebase(empty, one("mine"), one("their"));
  expect([clashes, lost]).toEqual([[], []]);
  expect(schema.sections!.map((s) => s.id).sort()).toEqual(["mine", "their"]);
  expect(rebase(one("mine"), one("mine"), empty).schema.sections).toEqual([]);
});

it("no SEO values and an empty set of them are the same page", () => {
  const { meta, ...bare } = page();
  expect([samePage(bare as PageSchema, { ...bare, meta: {}, teaser: {} } as PageSchema), samePage(bare as PageSchema, page())]).toEqual([true, false]);
});

it("two people may fill different fields of a new, empty section", () => {
  const empty = edit(page(), (p) => (p.sections[0].props = {}));
  const mine = edit(empty, (p) => (p.sections[0].props.heading = "Mine"));
  const theirs = edit(empty, (p) => (p.sections[0].props.subheading = "Theirs"));
  const { schema, clashes } = rebase(empty, mine, theirs);
  expect([clashes, schema.sections![0].props]).toEqual([[], { heading: "Mine", subheading: "Theirs" }]);
});

it("typing in a section somebody replaced meanwhile is a clash, also when it is empty now", () => {
  const was = edit(page(), (p) => (p.sections[0].props = {}));
  const mine = edit(was, (p) => (p.sections[0].props.heading = "Mine"));
  const theirs = edit(was, (p) => (p.sections[0].component = "image"));
  expect(rebase(was, mine, theirs).clashes).toEqual(["sections/@aaaa/props/heading"]);
  const filled = edit(page(), (p) => (p.sections[0] = { id: "aaaa", component: "image", props: {} }));
  const typed = edit(page(), (p) => (p.sections[0].props.eyebrow = "Mine"));
  expect(rebase(page(), typed, filled).clashes).toEqual(["sections/@aaaa/props/eyebrow"]);
});
