/**
 * The console UI audit probe (plans/console-ui-audit.md M6).
 *
 * One self-contained function, run in the page with `page.evaluate(auditProbe)`:
 * Playwright serialises it, so it must not close over anything in this module.
 * It measures the checks the 2026-11-12 audit made by hand:
 *
 *  - hiddenFocus — tabbable controls inside a panel the user cannot see (a
 *    zero-size clip, a container off-canvas sideways, or a transformed sheet
 *    parked below/above the viewport). `inert` / `aria-hidden` subtrees are fine.
 *  - contrast — text under WCAG AA (4.5:1, 3:1 for large), opacity included.
 *  - dimmed — enabled text whose ancestors' opacity mutes it (0376).
 *  - glyphs — arrow / geometric / emoji glyphs standing in for icons (Law: SVG).
 *  - rows — controls sharing a line whose heights or centres differ by > 1.5px.
 *  - overflowX — sideways page scroll, in px.
 *  - small — controls in view smaller than 24px on a side (WCAG 2.5.8).
 *  - depth — painted boxes (frame / fill / shadow) nested inside the panes;
 *    the declutter target (M3) is ≤ 1 inside a pane.
 */

export type AuditFinding = { el: string; text?: string; why?: string; [k: string]: unknown };

export type AuditResult = {
  hiddenFocus: AuditFinding[];
  contrast: AuditFinding[];
  dimmed: AuditFinding[];
  glyphs: AuditFinding[];
  rows: AuditFinding[];
  overflowX: number;
  small: AuditFinding[];
  depth: { max: number; deepest: AuditFinding[] };
};

export function auditProbe(): AuditResult {
  const W = innerWidth;
  const H = innerHeight;
  const vis = (e: Element) => {
    const r = e.getBoundingClientRect();
    const cs = getComputedStyle(e);
    // In the viewport both ways: a visually-hidden skip link parked at
    // left:-9999px is not text anyone reads until it is focused.
    return (
      r.width > 0 && r.height > 0 && cs.visibility !== "hidden" && cs.display !== "none" &&
      r.bottom > 0 && r.top < H && r.right > 0 && r.left < W
    );
  };
  const name = (e: Element) => {
    let s = e.tagName.toLowerCase();
    const cls = [...e.classList].filter((c) => !c.startsWith("radix")).slice(0, 2);
    if (cls.length) s += "." + cls.join(".");
    return s;
  };
  const path = (e: Element) => {
    const p: string[] = [];
    let n: Element | null = e;
    for (let i = 0; i < 3 && n && n !== document.body; i++) {
      p.unshift(name(n));
      n = n.parentElement;
    }
    return p.join(" > ");
  };
  const ownText = (e: Element) =>
    [...e.childNodes]
      .filter((n) => n.nodeType === 3)
      .map((n) => n.textContent ?? "")
      .join("")
      .trim();
  const label = (e: Element) =>
    (e.getAttribute("aria-label") || e.getAttribute("placeholder") || e.textContent || (e as HTMLInputElement).value || "")
      .trim()
      .replace(/\s+/g, " ")
      .slice(0, 28);

  // --- hidden focus -------------------------------------------------------
  const hiddenFocus: AuditFinding[] = [];
  for (const e of document.querySelectorAll<HTMLElement>("a[href],button,input,select,textarea,[tabindex]")) {
    if (e.tabIndex < 0 || (e as HTMLButtonElement).disabled) continue;
    const cs = getComputedStyle(e);
    if (cs.display === "none" || cs.visibility === "hidden") continue;
    if (e.closest("[inert],[aria-hidden=true]")) continue;
    // Contrib's Coffee quick-search parks its form transparent on Drupal admin
    // pages; not console markup, so out of this audit's reach.
    if (e.closest(".coffee-form-wrapper")) continue;
    const r = e.getBoundingClientRect();
    if (!r.width && !r.height) continue;
    let n = e.parentElement;
    let why: string | null = null;
    while (n && n !== document.body) {
      const c = getComputedStyle(n);
      const nr = n.getBoundingClientRect();
      if ((c.overflow !== "visible" || c.overflowX !== "visible") && (nr.width < 2 || nr.height < 2)) {
        why = `inside a ${Math.round(nr.width)}x${Math.round(nr.height)} clipped ${name(n)}`;
        break;
      }
      if (nr.width && (nr.right <= 0 || nr.left >= W)) {
        why = `inside off-screen ${name(n)} (x ${Math.round(nr.left)})`;
        break;
      }
      if (c.transform !== "none" && nr.height && (nr.top >= H - 1 || nr.bottom <= 1)) {
        why = `inside a parked sheet ${name(n)} (y ${Math.round(nr.top)})`;
        break;
      }
      if (parseFloat(c.opacity) === 0 && c.pointerEvents === "none") {
        why = `inside a transparent ${name(n)}`;
        break;
      }
      n = n.parentElement;
    }
    if (why) hiddenFocus.push({ el: path(e), text: label(e), why });
  }

  // --- colour: contrast + opacity dimming + glyphs --------------------------
  const cv = document.createElement("canvas").getContext("2d", { willReadFrequently: true })!;
  const rgba = (c: string): number[] => {
    cv.clearRect(0, 0, 1, 1);
    cv.fillStyle = "#000";
    cv.fillStyle = c;
    cv.fillRect(0, 0, 1, 1);
    const d = cv.getImageData(0, 0, 1, 1).data;
    return [d[0], d[1], d[2], d[3] / 255];
  };
  const lum = ([r, g, b]: number[]) => {
    const f = (v: number) => {
      v /= 255;
      return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
    };
    return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b);
  };
  const blend = (top: number[], bot: number[]) => {
    const a = top[3];
    return [top[0] * a + bot[0] * (1 - a), top[1] * a + bot[1] * (1 - a), top[2] * a + bot[2] * (1 - a), 1];
  };
  const bgOf = (e: Element) => {
    const stack: number[][] = [];
    let n: Element | null = e;
    let img = false;
    while (n) {
      const cs = getComputedStyle(n);
      if (cs.backgroundImage !== "none") img = true;
      const c = rgba(cs.backgroundColor);
      if (c[3] > 0) stack.push(c);
      if (c[3] >= 1) break;
      n = n.parentElement;
    }
    let b = [255, 255, 255, 1];
    for (let i = stack.length - 1; i >= 0; i--) b = blend(stack[i], b);
    return { b, img };
  };
  const opacityChain = (e: Element) => {
    let o = 1;
    let n: Element | null = e;
    while (n) {
      o *= parseFloat(getComputedStyle(n).opacity);
      n = n.parentElement;
    }
    return o;
  };
  const GLYPH = /[←-⇿⌀-⏿■-◿☀-➿⬀-⯿\u{1F300}-\u{1FAFF}]/u;
  const contrast: AuditFinding[] = [];
  const dimmed: AuditFinding[] = [];
  const glyphs: AuditFinding[] = [];
  for (const e of document.body.querySelectorAll("*")) {
    if (!vis(e)) continue;
    const t = ownText(e);
    if (!t) continue;
    if (e.closest("svg,[inert],[aria-hidden=true],[data-audit-injected]")) continue;
    // Content, not chrome: a component's own description (the Features block's icon field takes a
    // glyph, so its hint quotes some) is site copy shown in the picker, not a console icon.
    if (GLYPH.test(t) && !e.closest(".ain-content-picker__use")) glyphs.push({ el: path(e), text: t.slice(0, 20) });
    const cs = getComputedStyle(e);
    const { b, img } = bgOf(e);
    if (img) continue;
    const op = opacityChain(e);
    const fg = rgba(cs.color);
    const f = blend([fg[0], fg[1], fg[2], fg[3] * op], b);
    const L1 = lum(f);
    const L2 = lum(b);
    const cr = (Math.max(L1, L2) + 0.05) / (Math.min(L1, L2) + 0.05);
    const fs = parseFloat(cs.fontSize);
    const bold = parseInt(cs.fontWeight) >= 700;
    const large = fs >= 24 || (bold && fs >= 18.66);
    const disabled = e.closest(":disabled,[aria-disabled=true]");
    if (disabled) continue;
    if (cr < (large ? 3 : 4.5)) contrast.push({ el: path(e), text: t.slice(0, 30), cr: Math.round(cr * 100) / 100, color: cs.color });
    if (op < 0.99) dimmed.push({ el: path(e), text: t.slice(0, 30), opacity: Math.round(op * 100) / 100 });
  }

  // --- control rows, size, overflow -----------------------------------------
  const CTRL =
    "button, input:not([type=hidden]):not([type=checkbox]):not([type=radio]):not([type=range]):not([type=color]), select, a.ain-topbtn, a.ain-btn, [role=tab], [role=button]";
  const rows: AuditFinding[] = [];
  const seen = new Set<string>();
  for (const c of document.querySelectorAll("*")) {
    const cs = getComputedStyle(c);
    if (!/flex|grid/.test(cs.display) || !vis(c)) continue;
    if (c.closest("[inert],[data-audit-injected]")) continue;
    if (cs.display.includes("flex") && cs.flexDirection.startsWith("column")) continue;
    const kids = [...c.children]
      .filter(vis)
      .map((k) => {
        if (k.matches(CTRL)) return k;
        const inner = [...k.querySelectorAll(CTRL)].filter(vis);
        if (inner.length === 1) {
          const a = k.getBoundingClientRect();
          const b = inner[0].getBoundingClientRect();
          if (Math.abs(a.height - b.height) < 1 && Math.abs(a.width - b.width) < 2) return inner[0];
        }
        return null;
      })
      .filter((k): k is Element => k !== null);
    if (kids.length < 2) continue;
    const items = kids.map((k) => ({ k, r: k.getBoundingClientRect() })).sort((a, b) => a.r.top - b.r.top);
    const lines: { top: number; bot: number; items: typeof items }[] = [];
    for (const it of items) {
      const L = lines.find((l) => it.r.top < l.bot - 2 && it.r.bottom > l.top + 2);
      if (L) {
        L.items.push(it);
        L.top = Math.min(L.top, it.r.top);
        L.bot = Math.max(L.bot, it.r.bottom);
      } else lines.push({ top: it.r.top, bot: it.r.bottom, items: [it] });
    }
    for (const L of lines) {
      if (L.items.length < 2) continue;
      const hs = L.items.map((i) => i.r.height);
      const cy = L.items.map((i) => i.r.top + i.r.height / 2);
      const dh = Math.max(...hs) - Math.min(...hs);
      const dc = Math.max(...cy) - Math.min(...cy);
      if (dh <= 1.5 && dc <= 1.5) continue;
      const key = L.items.map((i) => path(i.k)).join("|");
      if (seen.has(key)) continue;
      seen.add(key);
      rows.push({
        el: path(c),
        dh: Math.round(dh * 10) / 10,
        dc: Math.round(dc * 10) / 10,
        items: L.items.map((i) => `${name(i.k)} "${label(i.k)}" h${Math.round(i.r.height)}`),
      });
    }
  }
  const overflowX = Math.max(0, document.documentElement.scrollWidth - W);
  const small: AuditFinding[] = [];
  for (const e of document.querySelectorAll(CTRL)) {
    if (!vis(e) || e.closest("[inert],[data-audit-injected]")) continue;
    const r = e.getBoundingClientRect();
    // A drawn-small target may carry its hit area on an absolutely placed ::after (kit rule, 0517).
    const after = getComputedStyle(e, "::after");
    let grow = { w: 0, h: 0 };
    if (after.content !== "none" && after.position === "absolute") {
      const px = (v: string) => (v.endsWith("px") ? -Math.min(0, parseFloat(v)) : 0);
      grow = { w: px(after.left) + px(after.right), h: px(after.top) + px(after.bottom) };
    }
    if (Math.min(r.width + grow.w, r.height + grow.h) < 24) small.push({ el: path(e), text: label(e), w: Math.round(r.width), h: Math.round(r.height) });
  }

  // --- box depth inside the panes -------------------------------------------
  const alpha = (c: string) => rgba(c)[3];
  // Controls draw their own frame (R6); a segmented track or tab list is one control (0516 D4).
  const PAINT_SKIP = "button,input,select,textarea,img,svg,iframe,video,canvas,[role=tab],[role=button],label.ain-field--radio,.ain-seg";
  const painted = (e: Element): string | null => {
    if (e.matches(PAINT_SKIP)) return null;
    if (e.closest("button,[role=button]") && e.closest("button,[role=button]") !== e) return null;
    const cs = getComputedStyle(e);
    const sides = (["Top", "Right", "Bottom", "Left"] as const).filter(
      (s) =>
        parseFloat(cs.getPropertyValue(`border-${s.toLowerCase()}-width`)) >= 1 &&
        cs.getPropertyValue(`border-${s.toLowerCase()}-style`) !== "none" &&
        alpha(cs.getPropertyValue(`border-${s.toLowerCase()}-color`)) > 0.05,
    ).length;
    const parentBg = e.parentElement ? getComputedStyle(e.parentElement).backgroundColor : "";
    const bg = alpha(cs.backgroundColor) > 0.05 && cs.backgroundColor !== parentBg;
    if (sides >= 3) return "frame";
    if (bg) return "fill";
    // A one-sided inset shadow with no blur (`inset 2px 0 0`) is the ledger's ink bar: a rule, not a box (0516 R3).
    // Colours compute to rgb(), oklch() or color(); only the px lengths matter.
    const bar = cs.boxShadow !== "none" &&
      cs.boxShadow.split(/,(?![^(]*\))/).every((one) => {
        const n = (one.match(/-?\d+(?:\.\d+)?px/g) ?? []).map(parseFloat);
        return /inset/.test(one) && n.length >= 3 && n[2] === 0 && (n[3] ?? 0) === 0 && (n[0] === 0) !== (n[1] === 0);
      });
    if (cs.boxShadow !== "none" && !bar) return "shadow";
    return null;
  };
  // The onboarding wizard's backdrop (.ain-wiz) is its whole page, like the console shell.
  const SHELL = ".ain-main, .ain-workspace, .ain-shell, #aincient-chat-root, .ain-wiz";
  const OUTSIDE = ".ain-topbar, .ain-sidebar, [role=menu], [role=dialog], [role=listbox], .ain-composer-dock, [inert], [data-audit-injected]";
  const boxes: AuditFinding[] = [];
  for (const e of document.body.querySelectorAll("*")) {
    const r = e.getBoundingClientRect();
    if (r.width <= 40 || r.height <= 16 || !vis(e) || r.right <= 0 || r.left >= W) continue;
    const k = painted(e);
    if (!k || e.closest("iframe") || e.closest(OUTSIDE)) continue;
    let d = 0;
    const chain: string[] = [];
    let n: Element | null = e;
    while (n && n !== document.body) {
      const kk = painted(n);
      if (kk && !n.matches(SHELL)) {
        d++;
        chain.unshift(`${name(n)}[${kk}]`);
      }
      n = n.parentElement;
    }
    // Depth counts boxes INSIDE the pane: the pane's own surface is level 0.
    boxes.push({ el: name(e), d: Math.max(0, d - 1), chain: chain.join(" > ") });
  }
  const max = Math.max(0, ...boxes.map((b) => b.d as number));
  const deepest = boxes.filter((b) => (b.d as number) >= Math.max(2, max)).slice(0, 6);

  const uniq = (a: AuditFinding[]) => {
    const s = new Set<string>();
    return a.filter((x) => {
      const k = x.el + "|" + (x.text ?? "");
      if (s.has(k)) return false;
      s.add(k);
      return true;
    });
  };
  return {
    hiddenFocus: uniq(hiddenFocus),
    contrast: uniq(contrast),
    dimmed: uniq(dimmed),
    glyphs: uniq(glyphs),
    rows,
    overflowX,
    small: uniq(small),
    depth: { max, deepest },
  };
}
