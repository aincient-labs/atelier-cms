/**
 * The logos in the brand preview frame (DECISIONS 0559).
 *
 * The server picks each surface's logo from the SAVED brand and the SAVED
 * logos. The preview shows DRAFTS: colours as inline custom properties, and
 * logos picked in the Identity card but not yet published. So the preview
 * swaps the header/footer logo images itself:
 *
 *  - {@link applyLogoDraft} writes the draft logos (resolved to URLs) and the
 *    draft "Show" choice onto the `img[data-site-logo]` the SDCs render;
 *  - {@link syncAutoLogos} re-picks every automatic logo from the computed
 *    background behind it, with WCAG's black-or-white-text test (the same rule
 *    as `ColorContrast::isDark()` on the server);
 *  - the surfaces' darkness is published to {@link subscribeSurfaceDarkness},
 *    so the Identity card's hint follows the draft colours too.
 */

/** sRGB channel 0–255 → linear. */
function linear(c: number): number {
  const s = c / 255;
  return s <= 0.04045 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
}

/** Whether an sRGB colour is dark: white text would out-contrast black. */
export function isDarkRgb(r: number, g: number, b: number): boolean {
  const l = 0.2126 * linear(r) + 0.7152 * linear(g) + 0.0722 * linear(b);
  return 1.05 / (l + 0.05) > (l + 0.05) / 0.05;
}

/**
 * A computed CSS colour as sRGB bytes + alpha, or null. Painting it onto a
 * 1×1 canvas normalises every syntax a browser may return (rgb(), oklab(),
 * oklch(), color(srgb …)) without parsing it ourselves.
 */
function toRgba(doc: Document, color: string): [number, number, number, number] | null {
  const canvas = doc.createElement("canvas");
  canvas.width = canvas.height = 1;
  const ctx = canvas.getContext("2d", { willReadFrequently: true });
  if (!ctx) return null;
  ctx.clearRect(0, 0, 1, 1);
  ctx.fillStyle = color;
  ctx.fillRect(0, 0, 1, 1);
  const [r, g, b, a] = ctx.getImageData(0, 0, 1, 1).data;
  return [r, g, b, a];
}

/** Whether the first non-transparent background from `el` up is dark, or null. */
function darkBehind(el: Element): boolean | null {
  const doc = el.ownerDocument;
  const view = doc.defaultView;
  if (!view) return null;
  for (let node: Element | null = el; node; node = node.parentElement) {
    const rgba = toRgba(doc, view.getComputedStyle(node).backgroundColor);
    if (rgba && rgba[3] > 0) return isDarkRgb(rgba[0], rgba[1], rgba[2]);
  }
  return null;
}

export type Surface = "header" | "footer";
export type SurfaceDarkness = Record<Surface, boolean | null>;

let darkness: SurfaceDarkness | null = null;
const listeners = new Set<(d: SurfaceDarkness | null) => void>();

/** The preview's last reading of each surface (null before the first). */
export function getSurfaceDarkness(): SurfaceDarkness | null {
  return darkness;
}

/** Follow the preview's reading; returns the unsubscribe. */
export function subscribeSurfaceDarkness(fn: (d: SurfaceDarkness | null) => void): () => void {
  listeners.add(fn);
  return () => listeners.delete(fn);
}

function publishDarkness(next: SurfaceDarkness | null): void {
  if (next?.header === darkness?.header && next?.footer === darkness?.footer) return;
  darkness = next;
  for (const fn of listeners) fn(darkness);
}

/** The draft logos for the preview: URLs ('' = none) + each surface's "Show". */
export type LogoDraft = {
  light: string;
  dark: string;
  show: Record<Surface, string | undefined>;
};

/**
 * Write the draft logos onto the frame's header/footer logo images. `auto`
 * carries both candidates for {@link syncAutoLogos}; `logo`/`dark` force one
 * (falling back to the logo when no dark one is set, as the server does). A
 * surface with no logo hides its image. A surface the server rendered without
 * an image (no saved logo) is left alone: it shows the site name.
 */
export function applyLogoDraft(doc: Document | null | undefined, draft: LogoDraft): void {
  if (!doc?.body) return;
  for (const img of doc.querySelectorAll<HTMLImageElement>("img[data-site-logo]")) {
    const surface = img.dataset.siteLogo as Surface;
    const show = draft.show[surface] ?? "auto";
    const auto = show === "auto" && draft.light !== "" && draft.dark !== "";
    img.hidden = draft.light === "" && draft.dark === "";
    if (show === "auto" && draft.light === "" && draft.dark !== "") {
      // Only a logo for dark backgrounds: it shows where the background is
      // dark; elsewhere the image hides, as the server leaves it out.
      delete img.dataset.logoLight;
      delete img.dataset.logoDark;
      if (img.getAttribute("src") !== draft.dark) img.setAttribute("src", draft.dark);
      img.hidden = darkBehind(img) !== true;
      continue;
    }
    if (auto) {
      img.dataset.logoLight = draft.light;
      img.dataset.logoDark = draft.dark;
    } else {
      delete img.dataset.logoLight;
      delete img.dataset.logoDark;
      const src = show === "dark" && draft.dark !== "" ? draft.dark : draft.light;
      if (src !== "" && img.getAttribute("src") !== src) img.setAttribute("src", src);
    }
  }
}

/**
 * Swap every automatic logo in `doc` to the candidate its background needs,
 * and publish what the header and footer backgrounds read as.
 */
export function syncAutoLogos(doc: Document | null | undefined): void {
  if (!doc?.body) return;
  for (const img of doc.querySelectorAll<HTMLImageElement>("img[data-logo-light][data-logo-dark]")) {
    const dark = darkBehind(img);
    if (dark === null) continue;
    const want = dark ? img.dataset.logoDark : img.dataset.logoLight;
    if (want && img.getAttribute("src") !== want) img.setAttribute("src", want);
  }
  const header = doc.querySelector("header");
  const footer = doc.querySelector("footer");
  publishDarkness({
    header: header ? darkBehind(header) : null,
    footer: footer ? darkBehind(footer) : null,
  });
}
