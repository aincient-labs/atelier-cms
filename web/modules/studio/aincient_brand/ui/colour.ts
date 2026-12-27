/**
 * Colours in the Identity studio: reading one, contrast, its hex value. The
 * server has the same rule (`ColorContrast`); the browser needs its own, as it
 * answers while a colour is dragged. Both are held to `contrast-examples.json`.
 */

/** Match `var(--name)` (ignoring any fallback) and return the referenced name. */
export function refTarget(value: string): string | null {
  const m = /^var\(\s*--([a-z0-9-]+)\s*(?:,[^)]*)?\)$/i.exec(value.trim());
  return m ? m[1] : null;
}

/** WCAG AA for normal body text — the threshold a surface/on pair must clear. */
export const AA_NORMAL = 4.5;

const srgbToLinear = (c: number): number =>
  c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;

/** OKLCH → linear sRGB (Björn Ottosson's matrices), clamped to 0..1. */
function oklchToLinear(L: number, C: number, h: number): [number, number, number] {
  const hr = (h * Math.PI) / 180;
  const a = C * Math.cos(hr);
  const b = C * Math.sin(hr);
  const l_ = (L + 0.3963377774 * a + 0.2158037573 * b) ** 3;
  const m_ = (L - 0.1055613458 * a - 0.0638541728 * b) ** 3;
  const s_ = (L - 0.0894841775 * a - 1.291485548 * b) ** 3;
  const clamp = (x: number) => Math.max(0, Math.min(1, x));
  return [
    clamp(4.0767416621 * l_ - 3.3077115913 * m_ + 0.2309699292 * s_),
    clamp(-1.2684380046 * l_ + 2.6097574011 * m_ - 0.3413193965 * s_),
    clamp(-0.0041960863 * l_ - 0.7034186147 * m_ + 1.707614701 * s_),
  ];
}

/** The whole text as a number: `parseFloat` would take "10px" for 10. */
const number = (text: string): number | null => (text.trim() === "" || Number.isNaN(Number(text)) ? null : Number(text));

/** Parse a concrete colour literal (#hex, rgb(), oklch()) to linear sRGB, or null.
 *  Mirrors src/ColorContrast.php so the studio badge matches the server check. */
function colorToLinear(value: string): [number, number, number] | null {
  const v = value.trim();
  let m = /^#([0-9a-f]{3}|[0-9a-f]{6})$/i.exec(v);
  if (m) {
    let hex = m[1];
    if (hex.length === 3) hex = hex.split("").map((c) => c + c).join("");
    return [0, 2, 4].map((i) => srgbToLinear(parseInt(hex.slice(i, i + 2), 16) / 255)) as [number, number, number];
  }
  m = /^rgba?\(([^)]+)\)$/i.exec(v);
  if (m) {
    const parts = m[1].trim().split(/[\s,/]+/).slice(0, 3);
    if (parts.length < 3) return null;
    const chan = (p: string) => {
      const n = number(p.replace(/%$/, ""));
      return n === null ? null : p.endsWith("%") ? n / 100 : n / 255;
    };
    const rgb = parts.map(chan);
    return rgb.some((c) => c === null) ? null : (rgb.map((c) => srgbToLinear(c as number)) as [number, number, number]);
  }
  m = /^oklch\(([^)]+)\)$/i.exec(v);
  if (m) {
    const parts = m[1].replace(/\/.*$/, "").trim().split(/[\s,]+/).slice(0, 3)
      // A `none` channel counts as 0: Tailwind writes its greys that way.
      .map((p) => (p.toLowerCase() === "none" ? "0" : p));
    if (parts.length < 3) return null;
    const [L, C, h] = [number(parts[0].replace(/%$/, "")), number(parts[1]), number(parts[2].replace(/deg$/, ""))];
    if (L === null || C === null || h === null) return null;
    return oklchToLinear(parts[0].endsWith("%") ? L / 100 : L, C, h);
  }
  return null;
}

const luminance = ([r, g, b]: [number, number, number]): number =>
  0.2126 * r + 0.7152 * g + 0.0722 * b;

/** WCAG contrast ratio between two colour LITERALS, or null if either won't parse. */
export function contrastRatio(aLit: string, bLit: string): number | null {
  const a = colorToLinear(aLit);
  const b = colorToLinear(bLit);
  if (!a || !b) return null;
  const la = luminance(a);
  const lb = luminance(b);
  const hi = Math.max(la, lb);
  const lo = Math.min(la, lb);
  return Math.round(((hi + 0.05) / (lo + 0.05)) * 100) / 100;
}

/** The WCAG conformance a ratio earns for normal body text — the plain-language
 *  verdict shown beside the pair preview (so "8.9:1" reads as "AAA", not a number
 *  the user has to grade themselves). 3:1 only clears AA for *large* text. */
export function wcagLevel(ratio: number): { tag: string; passes: boolean } {
  if (ratio >= 7) return { tag: "AAA", passes: true };
  if (ratio >= AA_NORMAL) return { tag: "AA", passes: true };
  if (ratio >= 3) return { tag: "Large", passes: false };
  return { tag: "Fail", passes: false };
}

/**
 * A colour literal as an UPPERCASE hex for display, or null if it won't parse.
 * The rail speaks human first (study 02, Plate 12): "#C21543", never
 * "oklch(0.52 0.22 15)" — the machine syntax stays in the picker's Custom
 * field and the tooltip.
 */
export function toHexDisplay(value: string): string | null {
  const v = value.trim();
  if (/^#[0-9a-fA-F]{6}$/.test(v)) return v.toUpperCase();
  const linear = colorToLinear(v);
  if (!linear) return null;
  const gamma = (c: number) => (c <= 0.0031308 ? c * 12.92 : 1.055 * c ** (1 / 2.4) - 0.055);
  return (
    "#" +
    linear
      .map((c) => Math.round(Math.max(0, Math.min(1, gamma(c))) * 255).toString(16).padStart(2, "0"))
      .join("")
      .toUpperCase()
  );
}
