/**
 * Text as part of an address, for what is shown before the server has answered.
 * The server decides: `AnchorSlug` for an anchor (held to `anchor-examples.json`),
 * pathauto for the address of a page (it also leaves out words like "the").
 */

/** Letters that are no accent on a plain one. */
const LETTERS: Record<string, string> = { ß: "ss", æ: "ae", œ: "oe", ø: "o", ł: "l", đ: "d", ð: "d", þ: "th", ı: "i", ħ: "h" };

const plain = (text: string): string =>
  text
    .normalize("NFKD")
    .replace(/[\u0300-\u036f]/g, "")
    .toLowerCase()
    .replace(/[ßæœøłđðþıħ]/g, (letter) => LETTERS[letter])
    .replace(/[^a-z0-9]+/g, "-")
    .replace(/^-+|-+$/g, "");

/** One part of a page's address. */
export const addressPart = (text: string): string => plain(text);

/** The anchor of a section; "" for a text that gives none. */
export const anchorOf = (text: string): string => plain(text).replace(/^[-0-9]+/, "").slice(0, 64).replace(/-+$/, "");
