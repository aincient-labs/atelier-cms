import { type PageMeta } from "@console/sdk";
/**
 * The editable SEO/meta fields of a page — the single source of the field
 * definitions shared by the Presence-facet editor ({@link SeoMetaGroup}) and,
 * later, the Checks findings mapping. Keys are the `PageMeta` keys (Metatag
 * plugin ids); each field stages into `draft.meta` and persists to
 * `field_metatag` as a per-page override (blank ⇒ inherit the site default).
 */

export type MetaFieldDef = {
  key: keyof PageMeta;
  label: string;
  placeholder: string;
  /** Render a textarea instead of a single-line input. */
  multiline?: boolean;
  /** Inclusive [min, max] length for a live character gauge. */
  counter?: [number, number];
  /**
   * Render the shared media picker (search / upload / paste-a-token) instead of a
   * text input. The value is stored as a `media:<id>` token — resolved to an
   * absolute URL at render (see aincient_pages_metatags_alter) — or a raw URL.
   */
  image?: boolean;
  /** A line under the field saying what it does, linked to it for screen readers. */
  help?: string;
};

export const META_FIELDS: MetaFieldDef[] = [
  {
    key: "description",
    label: "Meta description",
    placeholder: "A 50–160 character summary for search results and social cards",
    multiline: true,
    counter: [50, 160],
  },
  {
    key: "canonical_url",
    label: "Canonical URL",
    // Blank inherits the metatag default `[node:url]` — i.e. this page's own
    // alias — so the placeholder states the override semantics rather than a
    // fake example. SeoMetaGroup swaps in the concrete resolved URL once the
    // page has one (see its `canonical_url` placeholder override).
    placeholder: "Defaults to this page’s own URL — set to point canonical elsewhere",
    // #41: people read this as "the page's address". It is not: it only tells
    // search engines where the original lives. SeoMetaGroup also warns when the
    // value points at another address on this site (canonical-check.ts).
    help: "Tells search engines which address holds the original of this page. It doesn’t change this page’s own address, which comes from its title. Leave it blank unless this page copies another one.",
  },
  {
    key: "og_title",
    label: "Open Graph title",
    placeholder: "Falls back to the page title when blank",
  },
  {
    key: "og_description",
    label: "Open Graph description",
    placeholder: "Falls back to the meta description when blank",
    multiline: true,
  },
  {
    key: "og_image",
    label: "Open Graph image",
    placeholder: "or paste a token or URL",
    image: true,
  },
];
