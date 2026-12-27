import { expect, it } from "vitest";
import { formatEdit, type Format } from "./format-text";

/** Text with the selection between | |, after the edit, marked the same way. */
const run = (marked: string, format: Format) => {
  const start = marked.indexOf("|");
  const end = marked.indexOf("|", start + 1) - 1;
  const text = marked.replace(/\|/g, "");
  const e = formatEdit(text, start, end, format);
  const next = text.slice(0, e.from) + e.insert + text.slice(e.to);
  return `${next.slice(0, e.selectFrom)}|${next.slice(e.selectFrom, e.selectTo)}|${next.slice(e.selectTo)}`;
};

it.each<[string, Format, string]>([
  ["a |big| boat", "bold", "a **|big|** boat"],
  ["a **|big|** boat", "bold", "a |big| boat"],
  ["a |big| boat", "italic", "a *|big|* boat"],
  ["a *|big|* boat", "italic", "a |big| boat"],
  // Bold is not italic, and both can stand together.
  ["a **|big|** boat", "italic", "a ***|big|*** boat"],
  ["a ***|big|*** boat", "bold", "a *|big|* boat"],
  ["a *|big|* boat", "bold", "a ***|big|*** boat"],
  // A double-click takes the space too.
  ["a |big |boat", "bold", "a **|big|** boat"],
  // Marks inside the selection come off too, and never double.
  ["|**big**| boat", "bold", "|big| boat"],
  ["|*big*| boat", "italic", "|big| boat"],
  ["|**big**| boat", "italic", "*|**big**|* boat"],
  ["|***big***| boat", "bold", "|*big*| boat"],
  ["|**one**\n**two**|", "bold", "|one\ntwo|"],
  ["|**a** x **b**|", "bold", "**|a x b|**"],
  ["say |so **hi** you|", "bold", "say **|so hi you|**"],
  // A link gets a new address, not a link inside it.
  ["|[boats](/x)| now", "link", "[boats](|/x|) now"],
  ["see [|boats|](/x) now", "link", "see [boats](|/x|) now"],
  ["one ||two", "bold", "one **|bold text|**two"],
  ["|one\ntwo|", "bold", "**|one**\n**two|**"],
  ["see |our boats| now", "link", "see [our boats](|/|) now"],
  ["||", "link", "[link text](|/|)"],
])("%s + %s", (from, format, to) => {
  expect(run(from, format)).toBe(to);
});
