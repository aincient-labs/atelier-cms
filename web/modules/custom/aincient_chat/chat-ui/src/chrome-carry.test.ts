import { expect, it } from "vitest";
import { carryTree, nothingCarried, withIds } from "./chrome-carry";
import type { ChromeMenuLink } from "./globals-state";

const link = (id: number | undefined, title: string, children: ChromeMenuLink[] = [], url = `/${title}`): ChromeMenuLink => ({ ...(id === undefined ? {} : { id }), title, url, enabled: true, children });
type Short = string | [string, ...Short[]];
const short = (links: ChromeMenuLink[]): Short[] => links.map((l) => (l.children?.length ? [l.title, ...short(l.children)] : l.title));
const base = () => [link(1, "a"), link(2, "b", [link(3, "c"), link(4, "d")]), link(5, "e")];
function carry(mine: ChromeMenuLink[], saved: ChromeMenuLink[]) {
  const told = nothingCarried();
  return { tree: carryTree(base(), mine, saved, (l) => l.id, (l) => l.title, told), told };
}
const nothing = nothingCarried();

it("keeps what somebody else added, next to what I added", () => {
  const { tree, told } = carry([...base(), link(undefined, "mine")], [link(1, "a"), link(9, "theirs"), ...base().slice(1)]);
  expect([short(tree), told]).toEqual([["a", "theirs", ["b", "c", "d"], "e", "mine"], nothing]);
  expect(tree[tree.length - 1].id).toBeUndefined();
});

it("takes theirs whole when I changed nothing, and mine when they did not", () => {
  const theirs = [link(5, "e")];
  expect(carry(base(), theirs).tree).toEqual(theirs);
  expect(carry(theirs, base()).tree).toEqual(theirs);
});

it("renames on both sides: field by field, and says so when it is the same field", () => {
  const mine = base();
  mine[0].title = "A";
  mine[4 - 2].enabled = false;
  const saved = base();
  saved[0].url = "/else";
  expect(carry(mine, saved)).toMatchObject({ tree: [{ id: 1, title: "A", url: "/else" }, {}, { id: 5, enabled: false }], told: nothing });
  saved[0].title = "Z";
  expect(carry(mine, saved)).toMatchObject({ tree: [{ title: "A" }, {}, {}], told: { both: ["A"], gone: [] as string[] } });
});

it("takes out what I took out, but not what they put below it", () => {
  const saved = base();
  saved[1].children!.push(link(9, "theirs"));
  expect(short(carry([link(1, "a"), link(5, "e")], saved).tree)).toEqual(["a", "theirs", "e"]);
});

it("does not bring back what they took out; says so when I had changed it", () => {
  const saved = [link(1, "a"), link(5, "e")];
  const mine = base();
  mine[1].children!.push(link(undefined, "new"));
  mine[0].title = "A";
  expect(carry(mine, saved)).toMatchObject({ told: nothing });
  expect(short(carry(mine, saved).tree).flat(9).sort()).toEqual(["A", "e", "new"]);
  mine[1].title = "B";
  expect(carry(mine, saved).told).toEqual({ ...nothing, gone: ["b"] });
});

it("moves what I moved and leaves what they moved", () => {
  // I put e below b; they put a at the end.
  const mine = [link(1, "a"), link(2, "b", [link(3, "c"), link(5, "e"), link(4, "d")])];
  const saved = [link(2, "b", [link(3, "c"), link(4, "d")]), link(5, "e"), link(1, "a")];
  expect(short(carry(mine, saved).tree)).toEqual([["b", "c", "e", "d"], "a"]);
  // I sorted; they moved c up a level.
  const sorted = [link(5, "e"), link(1, "a"), link(2, "b", [link(3, "c"), link(4, "d")])];
  const up = [link(1, "a"), link(3, "c"), link(2, "b", [link(4, "d")]), link(5, "e")];
  expect(short(carry(sorted, up).tree)).toEqual(["e", "a", ["b", "d"], "c"]);
});

it("never puts a link below itself", () => {
  // I put a below b, they put b below a.
  const mine = [link(2, "b", [link(3, "c"), link(4, "d"), link(1, "a")]), link(5, "e")];
  const saved = [link(1, "a", [link(2, "b", [link(3, "c"), link(4, "d")])]), link(5, "e")];
  expect(short(carry(mine, saved).tree)).toEqual([["a", ["b", "c", "d"]], "e"]);
  expect(carry(mine, saved).told).toEqual({ ...nothing, stays: ["a"] });
});

it("says so when both moved the same link, or both sorted", () => {
  const under = (id: number) => base().flatMap((l) => (l.id === 5 ? [] : [l.id === id ? link(l.id, l.title, [...l.children!, link(5, "e")]) : l]));
  expect(carry(under(1), under(2))).toMatchObject({ tree: [{ id: 1, children: [{ id: 5 }] }, { id: 2 }], told: { ...nothing, both: ["e"] } });
  expect(carry(under(1), under(1)).told).toEqual(nothing);
  const [a, b, e] = base();
  expect(carry([e, a, b], [b, a, e])).toMatchObject({ tree: [{ id: 5 }, { id: 1 }, { id: 2 }], told: { ...nothing, both: ["the order"] } });
});

it("an address in two languages is two changes", () => {
  type Page = { page: number; segments: Record<string, string>; children: Page[] };
  const page = (segments: Record<string, string>): Page[] => [{ page: 1, segments, children: [] }];
  const told = nothingCarried();
  const merge = (mine: Record<string, string>, saved: Record<string, string>) => carryTree(page({ fr: "vieux" }), page(mine), page(saved), (p) => p.page, () => "p", told)[0].segments;
  expect(merge({ en: "mine" }, { fr: "vieux", de: "ihre" })).toEqual({ en: "mine", de: "ihre" });
  expect(told).toEqual(nothing);
  merge({ fr: "a" }, { fr: "b" });
  expect(told.both).toEqual(["p"]);
});

it("loses and doubles nothing, whatever two people do", () => {
  let seed = 7;
  const random = (n: number) => (seed = (seed * 48271) % 2147483647) % n;
  const all = (links: ChromeMenuLink[]): ChromeMenuLink[] => links.flatMap((l) => [l, ...all(l.children ?? [])]);
  const change = (who: string, first: number) => {
    const tree = base();
    const gone = new Set<number>();
    for (let i = 0; i < 1 + random(5); i++) {
      const lists = [tree, ...all(tree).map((l) => (l.children ??= []))];
      const from = lists[random(lists.length)];
      const what = random(3);
      if (what === 0) from.splice(random(from.length + 1), 0, link(who === "mine" ? undefined : first + i, `${who}${i}`));
      else if (from.length > 0) {
        const [taken] = from.splice(random(from.length), 1);
        if (what === 1) all([taken]).forEach((l) => l.id && gone.add(l.id));
        else {
          const free = [tree, ...all(tree).map((l) => (l.children ??= []))];
          const to = free[random(free.length)];
          to.splice(random(to.length + 1), 0, taken);
        }
      }
    }
    return { tree, gone };
  };
  for (let round = 0; round < 3000; round++) {
    const [mine, theirs] = [change("mine", 0), change("theirs", 100)];
    const titles = (t: ChromeMenuLink[]) => all(t).map((l) => l.title).sort();
    const was = titles(base());
    const [m, s] = [titles(mine.tree), titles(theirs.tree)];
    const want = [...was.filter((t) => m.includes(t) && s.includes(t)), ...m.filter((t) => !was.includes(t)), ...s.filter((t) => !was.includes(t))].sort();
    expect(titles(carry(mine.tree, theirs.tree).tree), `round ${round}`).toEqual(want);
  }
});

it("gives new links the ids of the publish, also when more was typed meanwhile", () => {
  const sent = [link(1, "a"), link(undefined, ""), link(undefined, "x", [link(undefined, "y")])];
  const saved = [link(1, "a"), link(7, "x", [link(8, "y")])];
  expect(withIds([...sent, link(undefined, "later")], sent, saved)).toMatchObject([{ id: 1 }, { title: "" }, { id: 7, children: [{ id: 8 }] }, { title: "later" }]);
});
