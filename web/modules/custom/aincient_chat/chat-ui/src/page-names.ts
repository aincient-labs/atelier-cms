import { apiUrl } from "./console-config";
import { learnNames } from "./page-fields";
import { request } from "./request";

type Catalogue = Partial<Record<"sections" | "layout" | "reference" | "retired", Parameters<typeof learnNames>[0]>> & { universal_fields?: Record<string, { label?: string }> };

/** What a page's catalogue calls its components and fields, for every place that names them. */
export function learnCatalogue(data: Catalogue): void {
  learnNames([...(data.sections ?? []), ...(data.layout ?? []), ...(data.reference ?? []), ...(data.retired ?? [])], data.universal_fields);
}

let asked = false;

/** The Content studio learns them with its form; Checks and the assistant's card
 *  work without it. Without an answer the names stay the plain words. */
export async function loadNames(): Promise<void> {
  if (asked) return;
  asked = true;
  const got = await request<Catalogue>(apiUrl("/page/manifest"));
  if (got.kind === "ok" && got.data) learnCatalogue(got.data);
  else asked = false;
}
