/**
 * Typed row fields in the repeatable rows editor (atelier-cms#47): the
 * manifest marks a shape's list fields (pricing `features`) and boolean
 * fields (pricing `featured`); these map stored values to editor state.
 */

/** A list row field's editor text: an array → one item per line; a legacy
 *  string (saved by the old text box) shows as-is. */
export function listText(v: unknown): string {
  if (Array.isArray(v)) return v.map((x) => String(x ?? "")).join("\n");
  return v == null ? "" : String(v);
}

/** A boolean row field's checked state; legacy strings follow the server's
 *  filter_var (true/1/yes/on). */
export function isOn(v: unknown): boolean {
  if (typeof v === "boolean") return v;
  if (typeof v === "number") return v === 1;
  return ["true", "1", "yes", "on"].includes(String(v ?? "").trim().toLowerCase());
}

/** What the form knows about a prop's value besides its control (manifest). */
type ValueRules = {
  name: string;
  default?: string;
  initial?: string;
  show_when?: Record<string, string[]>;
};

/** A prop's value as the page shows it: what is set, else the default. */
export function shownValue(value: unknown, prop: ValueRules | undefined): string {
  const set = value == null ? "" : String(value);
  return set !== "" ? set : (prop?.default ?? "");
}

/**
 * Whether a prop has any effect with the section's other values (manifest
 * `show_when`: a Text only hero has no image, D-04). A hidden prop keeps its
 * stored value.
 */
export function propShown(prop: ValueRules, props: Record<string, unknown>, defs: ValueRules[]): boolean {
  return Object.entries(prop.show_when ?? {}).every(([other, values]) =>
    values.includes(shownValue(props[other], defs.find((d) => d.name === other))),
  );
}

/** What a new section or block starts with. The server fills the same values
 *  on save, so the form says from the start what will be stored. */
export function newProps(defs: ValueRules[]): Record<string, unknown> {
  return Object.fromEntries(defs.filter((d) => d.initial).map((d) => [d.name, d.initial]));
}

/** A copy's props: a value the server would fill as for a new section is
 *  written out, so the copy looks like its original. */
export function copyProps(props: Record<string, unknown>, defs: ValueRules[]): Record<string, unknown> {
  const open = defs.filter((d) => d.initial && d.default && (props[d.name] ?? "") === "");
  return { ...props, ...Object.fromEntries(open.map((d) => [d.name, d.default])) };
}

/** A number box's text as the value to store: empty, or a number within bounds
 *  (a whole one unless `decimal`). */
export function boxNumber(text: string, min = -Infinity, max = Infinity, decimal = false): number | "" {
  const n = decimal ? Number(text) : Math.trunc(Number(text));
  return text.trim() === "" || Number.isNaN(n) ? "" : Math.min(max, Math.max(min, n));
}

/** A stable id for a studio-added row (DECISIONS 0568), in the shape the server
 *  keeps (`[a-z0-9]{4,32}`, like a slot id). The studio never reads a saved
 *  schema back, so a row it adds must carry its own id: a server-minted one
 *  would be re-minted on the next save and orphan the row's translations. */
export function rowUid(): string {
  const buf = new Uint8Array(4);
  globalThis.crypto.getRandomValues(buf);
  return Array.from(buf, (b) => b.toString(16).padStart(2, "0")).join("");
}

/** A new row for the rows editor: its id, empty fields, typed empties for list
 *  and boolean fields, then the manifest's `row_defaults` (slides: overlay on). */
export function newRow(
  fields: string[],
  listFields: Set<string>,
  boolFields: Set<string>,
  defaults: Record<string, unknown> = {},
): Record<string, unknown> {
  const row: Record<string, unknown> = {
    id: rowUid(),
    ...Object.fromEntries(fields.map((f) => [f, listFields.has(f) ? [] : boolFields.has(f) ? false : ""])),
  };
  for (const [k, v] of Object.entries(defaults)) {
    if (fields.includes(k)) row[k] = v;
  }
  return row;
}

/** Whether another row may be added under the manifest's `max_rows` cap. */
export function canAddRow(count: number, max: number | undefined): boolean {
  return !max || max <= 0 || count < max;
}

/** A boolean row field's checked state, honouring a `row_defaults` value
 *  when the stored row has no value at all (an absent `overlay` is on). */
export function isOnWithDefault(v: unknown, fallback: unknown): boolean {
  return v === undefined || v === null || v === "" ? isOn(fallback) : isOn(v);
}

/** What a row is known by while the list is edited: its id, or its place when
 *  it has none. */
export function rowKey(row: { id?: unknown } | undefined, index: number): string {
  return typeof row?.id === "string" && row.id !== "" ? row.id : `#${index}`;
}

/** An edit of a list as a change to the list the page has by then, for a
 *  control's `onChange` ({@link withProp} runs it). */
export function changeList<T>(change: (now: T[]) => T[]): (now: unknown) => T[] {
  return (now) => change(Array.isArray(now) ? (now as T[]) : []);
}

/** Props with one of them set; an empty value takes it out. A function is a
 *  change to the value there is now. */
export function withProp(props: Record<string, unknown>, name: string, value: unknown): Record<string, unknown> {
  const next = { ...props };
  const to: unknown = typeof value === "function" ? value(props[name]) : value;
  if (to === "" || to === undefined || to === null) delete next[name];
  else next[name] = to;
  return next;
}

/** What a folded row is called: its first words, else "Feature 2". `skip` are
 *  the fields that are not writing (pictures, links, choices, symbols). */
export function rowTitle(row: Record<string, unknown>, fields: string[], skip: Set<string>, noun: string, index: number): string {
  for (const field of fields) {
    const value = row[field];
    if (skip.has(field) || typeof value === "boolean" || (typeof value !== "string" && typeof value !== "number")) continue;
    const words = String(value)
      .replace(/\[([^\]]*)\]\([^)]*\)/g, "$1")
      .replace(/[*`]/g, "")
      .replace(/\s+/g, " ")
      .trim();
    if (words !== "") return words;
  }
  return `${noun} ${index + 1}`;
}
