/** Bold, italic and link in a Markdown text box, as a change to its selection. */
export type Format = "bold" | "italic" | "link";

/** Put `insert` over from..to, then select selectFrom..selectTo. */
export type TextEdit = { from: number; to: number; insert: string; selectFrom: number; selectTo: number };

const MARK = { bold: "**", italic: "*" } as const;

/** Whether `mark` stands right around from..to: `*` is not half of a `**`. */
function wrapped(text: string, from: number, to: number, mark: string): boolean {
  const before = /\**$/.exec(text.slice(0, from))![0].length;
  const after = /^\**/.exec(text.slice(to))![0].length;
  const stars = Math.min(before, after);
  return mark === "**" ? stars >= 2 : stars === 1 || stars === 3;
}

/** The mark alone: `*` is not half of a `**`. */
const only = (mark: string) => (mark === "**" ? /\*\*/g : /(?<!\*)\*(?!\*)/g);

/** A line without its marks inside, so they never double. Half a pair stays. */
function unmark(line: string, mark: string): string {
  return (line.match(only(mark)) ?? []).length % 2 === 0 ? line.replace(only(mark), "") : line;
}

/** The line without the mark, when all of it stands in one pair; else null. */
function bare(line: string, mark: string): string | null {
  const [, pre, words, post] = /^(\s*)(.*?)(\s*)$/.exec(line)!;
  const n = mark.length;
  const inner = words.slice(n, -n);
  const stars = Math.min(/^\**/.exec(words)![0].length, /\**$/.exec(words)![0].length);
  if (inner === "" || !(mark === "**" ? stars >= 2 : stars === 1 || stars === 3) || only(mark).test(inner.replace(/^\*+|\*+$/g, ""))) return null;
  return pre + inner + post;
}

export function formatEdit(text: string, start: number, end: number, format: Format): TextEdit {
  // A double-click also takes the space after the word; Markdown needs the
  // marks on the word itself.
  const picked = text.slice(start, end);
  const from = picked.trim() === "" ? start : start + (picked.length - picked.trimStart().length);
  const to = picked.trim() === "" ? end : end - (picked.length - picked.trimEnd().length);
  const words = text.slice(from, to);
  if (format === "link") {
    // On a link already: its address is what there is to change.
    const inside = /\[[^\][]*$/.exec(text.slice(0, from));
    const at = inside ? inside.index : from;
    const link = /^\[[^\][]*\]\(([^()\s]*)\)/.exec(text.slice(at));
    if (link && to <= at + link[0].length) {
      const end = at + link[0].length;
      return { from: at, to: end, insert: link[0], selectFrom: end - 1 - link[1].length, selectTo: end - 1 };
    }
    const label = words.trim() === "" ? "link text" : words;
    const insert = `[${label}](/)`;
    const url = from + label.length + 3;
    return { from, to, insert, selectFrom: url, selectTo: url + 1 };
  }
  const mark = MARK[format];
  const n = mark.length;
  if (words !== "" && wrapped(text, from, to, mark)) {
    return { from: from - n, to: to + n, insert: words, selectFrom: from - n, selectTo: to - n };
  }
  const lines = words.split("\n");
  const filled = lines.filter((line) => line.trim() !== "");
  if (filled.length > 0 && filled.every((line) => bare(line, mark) !== null)) {
    const insert = lines.map((line) => bare(line, mark) ?? line).join("\n");
    return { from, to, insert, selectFrom: from, selectTo: from + insert.length };
  }
  // Marks don't reach over a line break: each line gets its own.
  const insert = words.trim() === ""
    ? `${mark}${format} text${mark}`
    : lines.map((line) => (line.trim() === "" ? line : unmark(line, mark).replace(/^(\s*)(.*?)(\s*)$/, `$1${mark}$2${mark}$3`))).join("\n");
  return { from, to, insert, selectFrom: from + n, selectTo: from + insert.length - n };
}
