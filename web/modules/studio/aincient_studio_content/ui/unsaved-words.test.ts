import { expect, it } from "vitest";
import { unsavedWords } from "./unsaved-words";

const defs = (component: string) =>
  component === "features" ? [{ name: "items", enum_fields: { icon: ["star", "bolt"] } }, { name: "tone", enum: ["accent", "muted"] }, { name: "text" }] : [];
const doc = (props: Record<string, unknown>, more: unknown[] = []) => ({ title: "Block", sections: [{ id: "aaaa", component: "features", props }, ...more] });
const words = (saved: Record<string, unknown>, shown: Record<string, unknown>, more: unknown[] = []) => unsavedWords(doc(saved), doc(shown, more), defs);

it("names the changed row only, and no choice", () => {
  const rows = (text: string, icon = "star") => ({ tone: "muted", items: [{ id: "1", title: "Unchanged one", icon }, { id: "2", title: text, icon }] });
  expect(words(rows("Old"), { ...rows("New words", "bolt"), tone: "accent" })).toEqual(["New words"]);
});

it("keeps what was typed as it was typed", () => {
  const typed = "See <https://x.org/a>, 3 < 5 and 7 > 2";
  expect(words({ text: "" }, { text: typed })).toEqual([typed]);
  expect(words({ text: "" }, { text: "block: party tonight" })).toEqual(["block: party tonight"]);
  expect(words({ text: "" }, { text: '<p>Fish &amp; chips, <a href="https://x.org/b">here</a>.</p><ul><li>One</li><li>Two</li></ul>' })).toEqual(["Fish & chips, here (https://x.org/b).\n- One\n- Two"]);
});

it("has the title and a new section, pictures not, and nothing for a removed one", () => {
  const added = { id: "bbbb", component: "other", props: { heading: "Added", image: "media:7" } };
  expect(words({ text: "Same" }, { text: "Same" }, [added])).toEqual(["Added"]);
  expect(unsavedWords({ title: "A", sections: [added] }, { title: "B", sections: [] }, defs)).toEqual(["B"]);
});
