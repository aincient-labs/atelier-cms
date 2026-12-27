import { documentOps, isObject, type DraftOp } from "./draft-ops";

/** The format of the brand document this editor reads and writes; the server's
 *  is `BrandDraftContent::FORMAT`: change both. */
export const BRAND_FORMAT = "brand/1";

/** The brand as its shared draft holds it (`BrandDraftContent`). An empty token
 *  is the shipped value; a draft from before an update may lack a newer one. */
export type BrandDocument = {
  tokens: Record<string, string>;
  identity: Record<string, string>;
  layout: { header: Record<string, string>; footer: Record<string, string> };
};

/** Must be the server's `BrandDraftContent::LONG`. */
const LONG = ["description", "tone", "imagery_style", "imagery_avoid"];

/** The values of `after` that `before` has otherwise; null: none. */
function changed(before: Record<string, string> = {}, after: Record<string, string> = {}): Record<string, string> | null {
  const found = Object.entries(after).filter(([key, value]) => (before[key] ?? "") !== value);
  return found.length > 0 ? Object.fromEntries(found) : null;
}

/** One op per value: a refused one does not take the others along. */
function opsBetween(before: BrandDocument, after: BrandDocument): DraftOp[] {
  const each = (values: Record<string, string> | null, op: (value: Record<string, string>) => DraftOp): DraftOp[] =>
    Object.entries(values ?? {}).map(([key, value]) => op({ [key]: value }));
  return [
    ...each(changed(before.tokens, after.tokens), (tokens) => ({ op: "set_tokens", tokens })),
    ...each(changed(before.identity, after.identity), (fields) => ({ op: "set_identity", fields })),
    ...each(changed(before.layout.header, after.layout.header), (header) => ({ op: "set_layout", header })),
    ...each(changed(before.layout.footer, after.layout.footer), (footer) => ({ op: "set_layout", footer })),
  ];
}

const values = (v: unknown): Record<string, string> => (isObject(v) ? (v as Record<string, string>) : {});

function applyOps(brand: BrandDocument, ops: DraftOp[]): BrandDocument {
  return ops.reduce((doc, op) => {
    switch (op.op) {
      case "set_tokens":
        return { ...doc, tokens: { ...doc.tokens, ...values(op.tokens) } };
      case "set_identity":
        return { ...doc, identity: { ...doc.identity, ...values(op.fields) } };
      case "set_layout":
        return { ...doc, layout: { header: { ...doc.layout.header, ...values(op.header) }, footer: { ...doc.layout.footer, ...values(op.footer) } } };
      default:
        return doc;
    }
  }, brand);
}

/** How the server writes a value down: without spaces around it. */
const tidy = (v: unknown): unknown => (typeof v === "string" ? v.trim().replace(/\s+/g, " ") : v);

export const brandOps = documentOps<BrandDocument>({
  format: BRAND_FORMAT,
  noun: "brand",
  opsBetween,
  applyOps,
  tidied: (_path, a, b) => typeof a === "string" && tidy(a) === tidy(b),
  isLongText: (path) => LONG.some((field) => path === `identity/${field}`),
});
