/**
 * The words on the screen that the saved version does not have, for somebody
 * who has to copy them before loading another version. As they were typed: a
 * link keeps its address, a list its lines. Choices, switches and pictures are
 * no words.
 */

type Defs = (component: string) => { name: string; enum?: string[]; enum_fields?: Record<string, string[]> }[];
type Doc = { title?: string; sections?: unknown[] };

const NOT_WORDS = new Set(["id", "component", "anchor"]);
const isObject = (v: unknown): v is Record<string, unknown> => typeof v === "object" && v !== null && !Array.isArray(v);

export function unsavedWords(saved: Doc, shown: Doc, defs: Defs): string[] {
  const before = new Set(texts(saved, defs));
  return [...new Set(texts(shown, defs))].filter((text) => !before.has(text)).map(readable);
}

const texts = (doc: Doc, defs: Defs): string[] => [doc.title ?? "", ...(doc.sections ?? [])].flatMap((v) => collect(v, defs, new Set()));

function collect(value: unknown, defs: Defs, choices: Set<string>): string[] {
  if (Array.isArray(value)) return value.flatMap((v) => collect(v, defs, choices));
  if (!isObject(value)) return typeof value === "string" && value.trim() !== "" && !/^(media|block):\d+$|^entity:[a-z_]+:\S+$/.test(value) ? [value] : [];
  const props = typeof value.component === "string" && isObject(value.props) ? value.props : null;
  if (props) {
    return defs(value.component as string).length === 0
      ? collect(props, defs, new Set())
      : Object.entries(props).flatMap(([name, v]) => {
          const def = defs(value.component as string).find((d) => d.name === name);
          return def?.enum || NOT_WORDS.has(name) ? [] : collect(v, defs, new Set(Object.keys(def?.enum_fields ?? {})));
        });
  }
  return Object.entries(value).flatMap(([key, v]) => (NOT_WORDS.has(key) || choices.has(key) ? [] : collect(v, defs, choices)));
}

const TAG = /<\/?[a-z][a-z0-9]*(\s[^<>]*)?\/?>/i;
const ENTITIES: Record<string, string> = { "&lt;": "<", "&gt;": ">", "&quot;": '"', "&#39;": "'", "&nbsp;": " ", "&amp;": "&" };

/** Formatted text as plain lines; anything else as it is. */
function readable(text: string): string {
  if (!TAG.test(text)) return text;
  return text
    .replace(/<a\s[^<>]*href="([^"]*)"[^<>]*>(.*?)<\/a>/gis, "$2 ($1)")
    .replace(/<li(\s[^<>]*)?>/gi, "\n- ")
    .replace(/<br\s*\/?>|<\/(p|h[1-6]|ul|ol|blockquote|div)>/gi, "\n")
    .replace(new RegExp(TAG.source, "gi"), "")
    .replace(/&(lt|gt|quot|#39|nbsp|amp);/g, (e) => ENTITIES[e])
    .replace(/\n{2,}/g, "\n")
    .trim();
}
