import type { ChromeDraft, ChromeLayout, ChromeMenuLink, StructureDraftItem } from "./globals-state";

/**
 * Shared chrome-studio primitives (DECISIONS 0372).
 *
 * The old Globals studio split into three surfaces — Identity (design_system),
 * Navigation & Pages (globals) and Settings (settings) — that all read the same
 * /atelier/chrome/manifest and stage the same {@link ChromeDraft}. This module
 * holds what they share: the manifest shape, and the seed/clone helpers that
 * build a working draft from the manifest (or a save response — same shape). Each
 * studio renders, counts and publishes only its OWN slice of the draft; the save
 * endpoint merges by provided key, so a partial publish never clobbers another
 * surface's fields.
 */

/** One header/footer layout setting as the manifest describes it for the rail. */
export type RegistrySetting = {
  key: string;
  label: string;
  type: "enum" | "bool";
  enum: string[] | null;
  default: string | boolean;
};

/** The chrome state + editing vocabulary the studios render from. */
export type ChromeManifest = {
  chrome: ChromeLayout;
  registry: { header: RegistrySetting[]; footer: RegistrySetting[] };
  identity: {
    guidelines: {
      name: string;
      tagline: string;
      description: string;
      tone: string;
      imagery_style: string;
      imagery_avoid: string;
    };
    footer_note: string;
    /** `media:<id>` tokens (or '' for none) — the unified picker's value. */
    logo: string;
    /** The logo for dark backgrounds (DECISIONS 0559); absent from an older backend. */
    logo_dark?: string;
    favicon: string;
    /** Site information (mail + front/403/404 `entity:node:<id>` tokens). */
    site: { mail: string; front: string; page_403: string; page_404: string };
  };
  privacy: {
    font_delivery: string;
    /** The delivery modes the backend accepts, in display order. */
    options: string[];
    /** Whether the SAVED state shows a consent banner (a cross-check for the rail). */
    banner_active: boolean;
    /** Whether any brand font is NOT bundled, i.e. would load from Google under
     *  Google delivery. Absent from an older backend (treat as true). */
    remote_fonts?: boolean;
  };
  menus: { main: ChromeMenuLink[]; footer: ChromeMenuLink[] };
  /** The site structure (DECISIONS 0556): every page in one tree. `null` on a
   *  site without one; absent from an older backend. */
  structure?: SiteStructure | null;
  /** Whether each surface's background is dark under the SAVED brand (null =
   *  cannot tell); absent from an older backend (DECISIONS 0559). */
  logo_surfaces?: { header: boolean | null; footer: boolean | null };
};

/** One page of the site structure as the manifest decorates it for display. */
export type StructureItem = {
  page: number;
  title: string;
  published: boolean;
  languages: string[];
  /** Typed segments only, by langcode; `{}` = the address follows the title. */
  segments: Record<string, string>;
  /** The effective segment in the manifest's `langcode`. */
  segment: string;
  /** What the title alone gives (the input's placeholder). */
  title_segment: string;
  /** The live address, e.g. "/services/web-design". */
  address: string;
  children: StructureItem[];
};

/** The site structure: `nested` = addresses already follow the tree. */
export type SiteStructure = { nested: boolean; langcode: string; tree: StructureItem[] };

/** One address a structure change moves (preview, save, update-addresses). */
export type StructureMove = { page: number; langcode: string; title: string; from: string; to: string };

/** The draft tree from the manifest's decorated one: page ids, typed segments, order. */
export function structureDraftTree(tree: StructureItem[]): StructureDraftItem[] {
  return (tree ?? []).map((item) => ({
    page: Number(item.page),
    segments: { ...(Array.isArray(item.segments) ? {} : (item.segments ?? {})) },
    children: structureDraftTree(item.children ?? []),
  }));
}

/** The font-delivery mode that shows a consent banner (must match BrandRepository). */
export const DELIVERY_GOOGLE = "google";

/** The site-information keys (mirrors SiteIdentity::SITE_KEYS). */
export const SITE_KEYS = ["mail", "front", "page_403", "page_404"] as const;

/** A plain-JSON deep clone — the draft is pure data, so this is safe + cheap. */
export const cloneChromeDraft = <T,>(v: T): T => JSON.parse(JSON.stringify(v)) as T;

/** Title-case a raw enum value ("nav_alignment" → "Nav alignment", "left" → "Left"). */
export function titleCase(s: string): string {
  const t = s.replace(/[_-]+/g, " ").trim();
  return t.charAt(0).toUpperCase() + t.slice(1);
}

/** Build a working draft from the manifest (or the save response — same shape). */
export function seedChromeDraft(
  data: Pick<ChromeManifest, "chrome" | "identity" | "privacy" | "menus" | "structure">,
): ChromeDraft {
  const g = data.identity?.guidelines ?? ({} as ChromeManifest["identity"]["guidelines"]);
  return {
    chrome: cloneChromeDraft(data.chrome ?? { header: {}, footer: {} }),
    identity: {
      guidelines: {
        name: String(g.name ?? ""),
        tagline: String(g.tagline ?? ""),
        description: String(g.description ?? ""),
        tone: String(g.tone ?? ""),
        imagery_style: String(g.imagery_style ?? ""),
        imagery_avoid: String(g.imagery_avoid ?? ""),
      },
      footer_note: String(data.identity?.footer_note ?? ""),
      logo: String(data.identity?.logo ?? ""),
      logo_dark: String(data.identity?.logo_dark ?? ""),
      favicon: String(data.identity?.favicon ?? ""),
      site: {
        mail: String(data.identity?.site?.mail ?? ""),
        front: String(data.identity?.site?.front ?? ""),
        page_403: String(data.identity?.site?.page_403 ?? ""),
        page_404: String(data.identity?.site?.page_404 ?? ""),
      },
    },
    privacy: {
      font_delivery: String(data.privacy?.font_delivery ?? DELIVERY_GOOGLE),
    },
    menus: {
      main: cloneChromeDraft(data.menus?.main ?? []),
      footer: cloneChromeDraft(data.menus?.footer ?? []),
    },
    structure: data.structure ? { tree: structureDraftTree(data.structure.tree) } : null,
  };
}
