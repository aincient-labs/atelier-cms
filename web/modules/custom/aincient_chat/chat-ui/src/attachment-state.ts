import { apiUrl } from "./console-config";
import { request } from "./request";
import { tooLarge } from "./uploads";

/**
 * The files next to a conversation's composer, before they are sent. They belong
 * to that conversation, never to the tab: another one must not get them. On Send
 * they move to the queue entry ({@link takeAttachments}); one that is still being
 * uploaded reports there ({@link onFile}).
 */
export interface PendingAttachment {
  /** Ours, from the moment it is picked. */
  id: string;
  state: "uploading" | "ready" | "failed";
  /** The `context:<id>` handle the server folds into the turn; "" until it is there. */
  ref: string;
  /** Original filename, shown (truncated) on the chip. */
  filename: string;
  /** What kind of attachment this is; drives the chip's icon-vs-thumb render. */
  kind: "image" | "document";
  /** A small preview URL for an image chip; absent for a document. */
  thumb?: string;
  /** Byte size, shown on a document chip. */
  size?: number;
}

const NONE: readonly PendingAttachment[] = [];
const pending = new Map<string, readonly PendingAttachment[]>();
/** The files themselves, to try again. */
const picked = new Map<string, { conversation: string; file: File }>();
const subscribers = new Set<() => void>();
const followers = new Set<(file: PendingAttachment) => void>();

function put(conversation: string, files: readonly PendingAttachment[]): void {
  if (files.length > 0) pending.set(conversation, files);
  else pending.delete(conversation);
  for (const cb of [...subscribers]) cb();
}

export function subscribeAttachments(cb: () => void): () => void {
  subscribers.add(cb);
  return () => void subscribers.delete(cb);
}
/** Told when an upload ended, wherever its file is by now. */
export function onFile(cb: (file: PendingAttachment) => void): () => void {
  followers.add(cb);
  return () => void followers.delete(cb);
}

/** A conversation's unsent files (a stable array between changes). */
export const getAttachments = (conversation: string | undefined): readonly PendingAttachment[] => (conversation === undefined ? NONE : (pending.get(conversation) ?? NONE));

export function removeAttachment(conversation: string, id: string): void {
  picked.delete(id);
  put(conversation, getAttachments(conversation).filter((a) => a.id !== id));
}

/** The files go with a message. */
export function takeAttachments(conversation: string): PendingAttachment[] {
  const files = [...getAttachments(conversation)];
  if (files.length > 0) put(conversation, NONE);
  return files;
}
/** A message is given back to the composer. */
export function returnAttachments(conversation: string, files: readonly PendingAttachment[]): void {
  put(conversation, [...files, ...getAttachments(conversation)]);
}

/** Whether a file that did not arrive can be sent again: not after a reload. */
export const canRetry = (id: string): boolean => picked.has(id);
export function forgetFile(id: string): void {
  picked.delete(id);
}

type Stored = { item?: { ref?: string; filename?: string; kind?: string; thumb?: string; size?: number } };

/** Upload a picked file. "" when it arrived, else why not. */
export async function attachFile(conversation: string, file: File): Promise<string> {
  const why = tooLarge(file, /\.(md|txt)$/i.test(file.name) ? "document" : "image");
  if (why) return why;
  const id = crypto.randomUUID();
  picked.set(id, { conversation, file });
  put(conversation, [...getAttachments(conversation), { id, state: "uploading", ref: "", filename: file.name, kind: file.type.startsWith("image/") ? "image" : "document", size: file.size }]);
  return upload(id);
}

/** Upload it, or again. */
export async function upload(id: string): Promise<string> {
  const from = picked.get(id);
  if (!from) return "Pick the file again.";
  const { conversation, file } = from;
  const form = new FormData();
  form.append("file", file);
  const said = await request<Stored>(apiUrl(`/chat/thread/${encodeURIComponent(conversation)}/attach`), { form });
  const item = said.kind === "ok" ? said.data?.item : undefined;
  const base = { id, filename: item?.filename ?? file.name, size: item?.size ?? file.size };
  const now: PendingAttachment = item?.ref
    ? { ...base, state: "ready", ref: item.ref, kind: item.kind === "document" ? "document" : "image", ...(item.thumb ? { thumb: item.thumb } : {}) }
    : { ...base, state: "failed", ref: "", kind: file.type.startsWith("image/") ? "image" : "document" };
  if (now.state === "ready") picked.delete(id);
  const here = getAttachments(conversation);
  // Beside the composer a failed one leaves, and the reason is said there.
  if (here.some((a) => a.id === id)) put(conversation, now.state === "ready" ? here.map((a) => (a.id === id ? now : a)) : here.filter((a) => a.id !== id));
  for (const tell of [...followers]) tell(now);
  return now.state === "ready" ? "" : said.kind === "ok" ? "The server’s answer was not readable." : said.reason;
}
