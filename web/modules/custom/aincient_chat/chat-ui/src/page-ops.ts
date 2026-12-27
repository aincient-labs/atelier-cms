import { documentOps, isObject, onlySpacing, sameValue, type DraftOp, type Obj } from "./draft-ops";
import type { PageBlog, PageSchema, PageSection } from "./page-state";
import { anchorOf } from "./slug";

/**
 * What is special about a page in a shared draft (docs/shared-drafts.md): the
 * page operations a batch carries, and the rules the server has for its values.
 */

export const PAGE_FORMAT = "page/1";

/** The blog body keys, in editor display order (mirrors PageContent::BLOG_CONTENT_KEYS). */
export const BLOG_FIELDS: (keyof PageBlog)[] = [
  "category",
  "lead",
  "author",
  "author_bio",
  "date",
  "cover",
  "body_md",
];
const META = ["description", "canonical_url", "og_title", "og_description", "og_image"];
const TEASER = ["title", "description", "image"];

/** The keys of a flat block that changed: a value sets it, null clears it. */
function changedKeys(before: Obj, after: Obj, keys: string[]): Obj {
  const out: Obj = {};
  for (const key of keys) {
    const a = after[key] ?? "";
    if (!sameValue(before[key] ?? "", a) && !onlySpacing(before[key] ?? "", a)) out[key] = a === "" ? null : a;
  }
  return out;
}

/**
 * The operations that turn `before` into `after`: empty when nothing the
 * server would store changed. A blank title is left out (a page needs one), so
 * an emptied title field sends nothing until something is typed in it.
 */
function opsBetween(before: PageSchema, after: PageSchema): DraftOp[] {
  const ops: DraftOp[] = [];
  const title = String(after.title ?? "").trim();
  const meta = changedKeys((before.meta ?? {}) as Obj, (after.meta ?? {}) as Obj, META);
  if (title !== "" && title !== String(before.title ?? "").trim()) meta.title = title;
  if (Object.keys(meta).length > 0) ops.push({ op: "set_meta", ...meta });
  const teaser = changedKeys((before.teaser ?? {}) as Obj, (after.teaser ?? {}) as Obj, TEASER);
  if (Object.keys(teaser).length > 0) ops.push({ op: "set_teaser", ...teaser });
  const content = changedKeys(before, after, BLOG_FIELDS);
  if (Object.keys(content).length > 0) ops.push({ op: "set_content", ...content });

  const old = new Map((before.sections ?? []).map((s) => [s.id, s]));
  const next = (after.sections ?? []).filter((s): s is PageSection & { id: string } => !!s.id);
  const ids = next.map((s) => s.id);
  let order = (before.sections ?? []).map((s) => s.id ?? "");
  for (const id of order.filter((o) => !ids.includes(o))) ops.push({ op: "remove_section", id });
  order = order.filter((id) => ids.includes(id));

  next.forEach((section, i) => {
    const was = old.get(section.id);
    if (!was) {
      const after = i > 0 ? next[i - 1].id : null;
      ops.push({ op: "add_section", id: section.id, component: section.component, props: section.props, ...(after ? { after } : {}) });
      order.splice(after ? order.indexOf(after) + 1 : order.length, 0, section.id);
      return;
    }
    const props: Obj = {};
    for (const key of new Set([...Object.keys(was.props ?? {}), ...Object.keys(section.props ?? {})])) {
      const from = was.props?.[key];
      const to = section.props?.[key];
      if (!sameValue(from, to)) props[key] = to === undefined ? null : to;
    }
    const converted = was.component !== section.component;
    if (converted || Object.keys(props).length > 0) {
      // Rows go whole, under their own ids. Without `rows` the server matches
      // them loosely, as the chat agent needs, and gives a new row another id.
      const rows = Object.values(props).some((v) => Array.isArray(v) && v.some(isObject));
      ops.push({ op: "update_section", id: section.id, ...(converted ? { component: section.component } : {}), props, ...(rows ? { rows: "replace" } : {}) });
    }
  });
  if (!sameValue(order, ids)) ops.push({ op: "reorder", order: ids });
  return ops;
}

/** `page` with operations of {@link opsBetween} done to it. */
function applyOps(page: PageSchema, ops: DraftOp[]): PageSchema {
  const merge = (into: Obj, from: Obj): Obj => {
    const out = { ...into };
    for (const [key, v] of Object.entries(from)) {
      if (v === null) delete out[key];
      else out[key] = v;
    }
    return out;
  };
  return ops.reduce((doc: PageSchema, { op, ...rest }): PageSchema => {
    const sections = doc.sections ?? [];
    switch (op) {
      case "set_meta": {
        const { title, ...meta } = rest;
        return { ...doc, ...(typeof title === "string" ? { title } : {}), ...(Object.keys(meta).length > 0 ? { meta: merge((doc.meta ?? {}) as Obj, meta) } : {}) } as PageSchema;
      }
      case "set_teaser":
        return { ...doc, teaser: merge((doc.teaser ?? {}) as Obj, rest) } as PageSchema;
      case "set_content":
        return merge(doc as Obj, rest) as PageSchema;
      case "remove_section":
        return { ...doc, sections: sections.filter((s) => s.id !== rest.id) };
      case "add_section": {
        const at = rest.after ? sections.findIndex((s) => s.id === rest.after) + 1 : sections.length;
        return { ...doc, sections: [...sections.slice(0, at), { id: rest.id, component: rest.component, props: rest.props } as PageSection, ...sections.slice(at)] };
      }
      case "update_section":
        return {
          ...doc,
          sections: sections.map((s) =>
            s.id === rest.id ? { ...s, ...(rest.component ? { component: rest.component as string } : {}), props: merge((s.props ?? {}) as Obj, rest.props as Obj) } : s,
          ),
        };
      case "reorder": {
        const order = rest.order as string[];
        const rank = (s: PageSection): number => (order.includes(s.id ?? "") ? order.indexOf(s.id ?? "") : order.length);
        return { ...doc, sections: [...sections].sort((a, b) => rank(a) - rank(b)) };
      }
    }
    return doc;
  }, page);
}

const lines = (v: unknown): string[] | null =>
  Array.isArray(v) && v.every((s) => typeof s === "string") ? (v as string[]).map((s) => s.trim()).filter((s) => s !== "") : null;

/** What the server tidies up while a person is still typing: the empty line that
 *  starts a list's next item, the dash an anchor ends in for now. */
function tidied(path: string, a: unknown, b: unknown): boolean {
  const [la, lb] = [lines(a), lines(b)];
  if (la && lb) return sameValue(la, lb);
  return path.endsWith("/props/anchor") && typeof a === "string" && typeof b === "string" && anchorOf(a) === anchorOf(b);
}

/** Pages, for everything that works on any kind of document. */
export const pageOps = documentOps<PageSchema>({
  format: PAGE_FORMAT,
  noun: "page",
  opsBetween,
  applyOps,
  isLongText: (path) => path === "body_md" || /^sections\/[^/]+\/props\//.test(path),
  tidied,
  governs: (path) => (/^sections\/[^/]+\/component$/.test(path) ? path.replace(/component$/, "props/") : null),
  isBag: (path) => /^sections\/[^/]+\/props$/.test(path),
  // No SEO or teaser values is the same as an empty set of them.
  optional: ["meta", "teaser"],
});

/** Whether two pages say the same, however they are written down. */
export const samePage = pageOps.same;
