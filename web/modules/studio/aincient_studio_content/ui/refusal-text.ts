/**
 * The owner-facing sentence for an op the server refused.
 *
 * The server's `reason` is written for the AGENT (it may quote op JSON such as
 * `{"op":"switch_components"}`), so the card never prints it raw when it is a
 * known case with structured data, or when it looks like JSON.
 */

/** One same-name pair the page still holds the older member of. */
export type SwitchPair = { name: string; count: number; drops?: string[] };

/** One op the server refused (PageStore::applyOps `rejected` entry). */
export type Refusal = {
  op?: string;
  reason?: string;
  /** Machine code for known refusals; today only `switch_first`. */
  code?: string;
  pairs?: SwitchPair[];
};

const GENERIC = "This edit couldn't be applied to the page. Ask the assistant to try again.";

const looksLikeJson = (text: string): boolean => /^\s*[[{]/.test(text) || /\{\s*"op"/.test(text);

const sections = (n: number): string => `${n} section${n === 1 ? "" : "s"}`;

function list(items: string[]): string {
  return items.length <= 1 ? (items[0] ?? "") : `${items.slice(0, -1).join(", ")} and ${items[items.length - 1]}`;
}

/** The sentence to print for one refusal. Pure. */
export function refusalText(r: Refusal): string {
  if (r.code === "switch_first" && Array.isArray(r.pairs) && r.pairs.length > 0) {
    const what = list(r.pairs.map((p) => `${p.name} (${sections(p.count)})`));
    const drops = [...new Set(r.pairs.flatMap((p) => p.drops ?? []))];
    const dropNote = drops.length > 0 ? ` Switching drops: ${drops.join(", ")}.` : "";
    return (
      `This page still uses Atelier's older ${what}.${dropNote} ` +
      "Say yes to switch them, or swap every page at once in the Components studio."
    );
  }
  const reason = (r.reason ?? "").trim();
  if (reason === "") return r.op && !looksLikeJson(r.op) ? r.op : "Unusable op.";
  return looksLikeJson(reason) ? GENERIC : reason;
}
