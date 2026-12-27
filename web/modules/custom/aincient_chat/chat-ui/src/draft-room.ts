import { createContext, useContext } from "react";
import * as page from "./page-state";
import { sectionName } from "./page-fields";
import { apiUrl } from "./console-config";
import { request } from "./request";
import type { sharedDraft } from "./shared-draft";

/**
 * The shared draft that who is writing, the notices, the question before joining
 * and the locked drafts are about. A studio of another kind of document gives
 * them its own through {@link DraftRoomContext}; without one it is the open page.
 */
// eslint-disable-next-line @typescript-eslint/no-explicit-any -- the parts only show it
type Draft = ReturnType<typeof sharedDraft<any>>;
export type DraftRoom = Pick<
  Draft,
  | "getWhoIsHere"
  | "choosePen"
  | "subscribeSharedDraft"
  | "getSharedDraft"
  | "getDraftRefusals"
  | "getOffers"
  | "chooseText"
  | "dismissDraftRefusal"
  | "sharedEditsPending"
  | "getLockedDraftCount"
  | "listLockedDrafts"
  | "readLockedDraft"
  | "listVersions"
  | "readVersion"
  | "takeVersion"
  | "getDraftGate"
  | "passDraftGate"
  | "replaceUnreadableDraft"
  | "reopenSharedDraft"
  | "updateFromPage"
> & {
  /** What people call the document. */
  noun: string;
  /** The part of it an edit was in, by the id the server names. */
  sectionName: (id: string) => string;
  /** Write it in the language that has no version yet. */
  translate: () => Promise<void>;
  /** How a draft of it looks, as an HTML page; null: it is told in words only. */
  picture: ((document: unknown) => Promise<string | null>) | null;
};

/** Every function asks page-state when it is called. */
export const pageRoom: DraftRoom = {
  noun: "page",
  getWhoIsHere: () => page.getWhoIsHere(),
  choosePen: (choice, whose) => page.choosePen(choice, whose),
  subscribeSharedDraft: (cb) => page.subscribeSharedDraft(cb),
  getSharedDraft: () => page.getSharedDraft(),
  getDraftRefusals: () => page.getDraftRefusals(),
  getOffers: () => page.getOffers(),
  chooseText: (offer, mine) => page.chooseText(offer, mine),
  dismissDraftRefusal: (refusal) => page.dismissDraftRefusal(refusal),
  sharedEditsPending: () => page.sharedEditsPending(),
  getLockedDraftCount: () => page.getLockedDraftCount(),
  listLockedDrafts: () => page.listLockedDrafts(),
  readLockedDraft: (draft) => page.readLockedDraft(draft),
  listVersions: () => page.listVersions(),
  readVersion: (version) => page.readVersion(version),
  takeVersion: (version) => page.takeVersion(version),
  getDraftGate: () => page.getDraftGate(),
  passDraftGate: (choice) => page.passDraftGate(choice),
  replaceUnreadableDraft: () => page.replaceUnreadableDraft(),
  reopenSharedDraft: () => page.reopenSharedDraft(),
  updateFromPage: () => page.updateFromPage(),
  sectionName: (id) => sectionName(page.getPageDraft(), id),
  translate: () => page.createSharedTranslation(),
  picture: async (document) => {
    const drawn = await request<string>(apiUrl("/page/preview"), { json: { schema: document, langcode: page.getPageLang(), doc: { kind: "page", id: page.getPageNode() } }, as: "text", limit: "read" });
    return drawn.kind === "ok" ? drawn.data : null;
  },
};

export const DraftRoomContext = createContext<DraftRoom>(pageRoom);
export const useDraftRoom = (): DraftRoom => useContext(DraftRoomContext);
