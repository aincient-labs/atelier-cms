/**
 * What a person added to a shared draft from this tab, to notice when somebody
 * else takes it out: an edit that replaces words looks like any other one, and
 * nobody else would tell the writer.
 */

/** A paragraph as the person left it, and which of its words they put there. */
type Own = { text: string; added: string[] };
type Values = ReadonlyMap<string, unknown>;

const WORDS = /[\p{Script=Han}\p{Script=Hiragana}\p{Script=Katakana}\p{Script=Thai}]|[\p{L}\p{N}]+/gu;
/** A choice, a link or a token: replaced by another one, no words are lost. */
const SETTING = /^[a-z0-9_:/.#%(),=?&@+-]*$/;

const plain = (value: unknown): string => {
  if (Array.isArray(value)) return value.map(plain).join("\n\n");
  return typeof value === "string" ? value.replace(/<[^>]+>/g, " ") : "";
};
const paragraphs = (value: unknown): string[] =>
  plain(value)
    .split(/\n\s*\n/)
    .map((p) => p.trim())
    .filter((p) => p !== "");
const wordsOf = (text: string): string[] => text.match(WORDS) ?? [];

/** `words` without those of `taken`, each one as often as it is there. */
function without(words: string[], taken: string[]): string[] {
  const left = new Map<string, number>();
  for (const w of taken) left.set(w, (left.get(w) ?? 0) + 1);
  return words.filter((w) => {
    const n = left.get(w) ?? 0;
    if (n > 0) left.set(w, n - 1);
    return n === 0;
  });
}

/** Whether most of `added` (by its letters) is in `text`: a corrected word
 *  takes nobody's text away. */
function holds(text: string, added: string[]): boolean {
  const size = (words: string[]): number => words.join("").length;
  return size(without(added, wordsOf(text))) * 2 <= size(added);
}

export class OwnWords {
  private readonly texts = new Map<string, Own[]>();
  /** The values a field had since somebody else last changed it, the newest
   *  last. Of very many the oldest and the newest stay. */
  private readonly alone = new Map<string, string[]>();

  /** The person changed these fields, and it is in the draft. */
  note(paths: string[], before: Values, after: Values): void {
    for (const path of paths) {
      const [was, is] = [before.get(path), after.get(path)];
      const known = this.alone.get(path);
      const had = known && known[known.length - 1] === key(was) ? known : [key(was)];
      had.push(key(is));
      if (had.length > 100) had.splice(1, 1);
      this.alone.set(path, had);
      this.keep(path, paragraphs(was), paragraphs(is));
    }
  }

  private keep(path: string, was: string[], is: string[]): void {
    const [gone, fresh] = [was.filter((p) => !is.includes(p)), is.filter((p) => !was.includes(p) && !SETTING.test(p))];
    const own: Own[] = [];
    const grown = new Map<string, string[]>(fresh.map((p) => [p, []]));
    for (const one of this.texts.get(path) ?? []) {
      if (is.includes(one.text)) own.push(one);
      else {
        // Written on, or somebody else worked on it meanwhile; else taken out
        // by the person themselves.
        const now = (gone.includes(one.text) ? fresh : is).find((p) => holds(p, one.added));
        if (now === undefined) continue;
        if (grown.has(now)) grown.get(now)!.push(...one.added);
        else own.push(one);
      }
    }
    const old = gone.flatMap(wordsOf);
    for (const [text, before] of grown) {
      const added = without(wordsOf(text), without(old, before));
      if (added.length > 0) own.push({ text, added });
    }
    if (own.length > 0) this.texts.set(path, own);
    else this.texts.delete(path);
  }

  /** The person's paragraphs that are not in the document any more. Each is
   *  told once. */
  lost(now: Values): string[] {
    const out: string[] = [];
    let all: Set<string> | null = null;
    for (const [path, own] of this.texts) {
      const here = paragraphs(now.get(path));
      const left = own.filter((one) => {
        if (here.some((p) => p === one.text || holds(p, one.added))) return true;
        all ??= new Set([...now.values()].flatMap(paragraphs));
        if (!all.has(one.text)) out.push(one.text);
        return false;
      });
      if (left.length > 0) this.texts.set(path, left);
      else this.texts.delete(path);
    }
    return [...new Set(out)];
  }

  /** Whether the field went from `from` to `to` by this person alone. */
  only(path: string, from: unknown, to: unknown): boolean {
    const known = this.alone.get(path);
    return known !== undefined && known.includes(key(from)) && known[known.length - 1] === key(to);
  }

  clear(): void {
    this.texts.clear();
    this.alone.clear();
  }
}

const key = (value: unknown): string => JSON.stringify(value) ?? "";
