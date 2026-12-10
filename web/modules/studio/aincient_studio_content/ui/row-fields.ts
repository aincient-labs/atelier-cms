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
