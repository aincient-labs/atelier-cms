import { request, type Reply } from "./request";
import { apiUrl } from "./console-config";
import { carriedText, carryChrome, sameChrome, withIds } from "./chrome-carry";
import { cloneChromeDraft, seedChromeDraft, type ChromeManifest, type SiteStructure, type StructureItem } from "./chrome-shared";
import { getChromeDraft, setChromeDraft, type ChromeDraft } from "./globals-state";

/**
 * The site chrome as saved, and what the shared draft was made from. Whoever
 * reads the saved chrome hands it to {@link takeSavedChrome}: the draft's unsaved
 * changes, of every studio, go onto it. Whoever publishes does it with
 * {@link publishChrome}: what was made from an older menu, structure or setting is refused.
 */

type SavedChrome = Pick<ChromeManifest, "chrome" | "identity" | "menus" | "menu_versions" | "structure">;
/** What a publish sends: only what changed. */
export type ChromeSlice = {
  chrome?: { header?: Record<string, unknown>; footer?: Record<string, unknown> };
  identity?: { site: Partial<ChromeDraft["identity"]["site"]> };
  menus?: Partial<ChromeDraft["menus"]>;
  structure?: ChromeDraft["structure"];
};

let saved: ChromeDraft | null = null;
let savedStructure: SiteStructure | null = null;
let versions: Record<string, string | undefined> = {};
let publishing = 0;
let note = "";

/** What the draft was made from; subscribe with `subscribeChromeDraft`. */
export const getSavedChrome = (): ChromeDraft | null => saved;
/** Whether Navigation or Settings hold something unsaved. The brand and the logos
 *  are a copy here, Identity looks after them. */
export function hasUnsavedChrome(): boolean {
  const draft = getChromeDraft();
  if (!saved || !draft) return false;
  const own = ({ chrome, identity, menus, structure }: ChromeDraft) => {
    const layout = (section: ChromeDraft["chrome"]["header"]) => Object.fromEntries(Object.entries(section).filter(([key]) => !key.startsWith("logo_")));
    return { header: layout(chrome.header), footer: layout(chrome.footer), site: identity.site, menus, structure: structure ?? null };
  };
  return !sameChrome(own(draft), own(saved));
}
/** Its structure with titles and addresses, to show; subscribe likewise. */
export const getSavedStructure = (): SiteStructure | null => savedStructure;

/** What others changed that the unsaved changes met, for whichever studio is open;
 *  subscribe likewise. It stays until a publish or a discard. */
export const getChromeNote = (): string => note;
/** Call before the discard itself. */
export const clearChromeNote = (): void => void (note = "");

const titles = (tree: StructureItem[] = [], all = new Map<number, string>()): Map<number, string> => {
  for (const item of tree) {
    all.set(item.page, item.title);
    titles(item.children, all);
  }
  return all;
};

function take(next: ChromeDraft, structure: SiteStructure | null | undefined, mine: ChromeDraft | null, base: ChromeDraft, published = false): void {
  saved = next;
  savedStructure = structure ?? null;
  if (mine) {
    const names = titles(structure?.tree);
    const carried = carryChrome(base, mine, next, (page) => names.get(page) ?? `Page ${page}`);
    note = carriedText(carried.told) || (published ? "" : note);
    setChromeDraft(carried.draft);
  } else {
    note = "";
    setChromeDraft(cloneChromeDraft(next));
  }
}

/** The saved chrome was read. `sent`: it is the answer to that publish. */
export function takeSavedChrome(data: SavedChrome, sent?: ChromeSlice): void {
  // The answer to the publish under way is newer, and knows which links are mine.
  if (publishing > 0 && !sent && saved && getChromeDraft()) return;
  const next = seedChromeDraft(data);
  let mine = getChromeDraft();
  let base = saved ?? next;
  if (sent) {
    // What was published is no change any more; what was typed since is one.
    base = cloneChromeDraft(base);
    for (const section of ["header", "footer"] as const) Object.assign(base.chrome[section], sent.chrome?.[section]);
    Object.assign(base.identity.site, sent.identity?.site);
    if (sent.structure) base.structure = sent.structure;
    if (mine) mine = cloneChromeDraft(mine);
    for (const which of ["main", "footer"] as const) {
      const links = sent.menus?.[which];
      if (!links) continue;
      base.menus[which] = withIds(links, links, next.menus[which]);
      if (mine) mine.menus[which] = withIds(mine.menus[which], links, next.menus[which]);
    }
  }
  versions = { ...data.menu_versions, structure: data.structure?.version };
  take(next, data.structure, mine, base, !!sent);
}

/** The saved structure alone changed: a page was added, or the addresses. */
export function takeSavedStructure(structure: SiteStructure): void {
  if (!saved) return;
  versions = { ...versions, structure: structure.version };
  take({ ...saved, structure: seedChromeDraft({ structure } as SavedChrome).structure }, structure, getChromeDraft(), saved);
}

/** The brand is saved by Identity: here it is a copy. */
export function amendSavedChrome(amend: (saved: ChromeDraft) => ChromeDraft): void {
  if (saved) saved = amend(saved);
}

/** The values the settings of `slice` were changed from. */
function changedFrom({ chrome, identity }: ChromeSlice): Record<string, object> {
  const was = (sent: object = {}, base: object = {}) => Object.fromEntries(Object.entries(base).filter(([key]) => key in sent));
  return { header: was(chrome?.header, saved?.chrome.header), footer: was(chrome?.footer, saved?.chrome.footer), site: was(identity?.site, saved?.identity.site) };
}

/** Publish `slice` of `seen`, the draft the person has before them: what came into
 *  the draft since is published by the next click, never by this one. When a menu,
 *  the structure or one of these settings was changed since it was read, nothing is published: the draft
 *  moves onto what is saved now, and it throws. Answers how many addresses moved. */
export async function publishChrome(slice: ChromeSlice, seen: ChromeDraft): Promise<number> {
  if (getChromeDraft() !== seen) throw new Error("something changed while it was being checked. Look it over, then publish again.");
  publishing++;
  let said: Reply<SavedChrome & { moved?: unknown }>;
  try {
    said = await request(apiUrl("/chrome/save"), { json: { ...slice, versions, from: changedFrom(slice) }, limit: "long" });
  } finally {
    publishing--;
  }
  if (said.kind === "refused" && said.status === 409 && said.data?.code === "changed") {
    takeSavedChrome(said.data as unknown as SavedChrome);
    throw new Error("somebody else published a change meanwhile. Your changes now sit on top of it. Look it over, then publish again.");
  }
  if (said.kind === "unknown") throw new Error(`${said.reason} It may be published all the same. Publish again: nothing is done twice.`);
  if (said.kind !== "ok") throw new Error(said.reason);
  const { data } = said;
  takeSavedChrome(data, slice);
  return Array.isArray(data.moved) ? data.moved.length : 0;
}
