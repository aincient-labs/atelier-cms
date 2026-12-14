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

/**
 * Whether a prop limited to some variants (manifest `variants`, D-04: the
 * Centered hero has no image) shows on a section. An absent variant reads as
 * the variant enum's first value, the SDC default the renderer backfills.
 */
export function propShown(
  variants: string[] | undefined,
  sectionVariant: unknown,
  variantEnum: string[] | undefined,
): boolean {
  if (!variants || variants.length === 0) return true;
  const current =
    typeof sectionVariant === "string" && sectionVariant !== ""
      ? sectionVariant
      : (variantEnum?.[0] ?? "");
  return variants.includes(current);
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
