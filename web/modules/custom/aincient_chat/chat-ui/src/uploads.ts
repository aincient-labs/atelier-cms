import { NotDone } from "./ask";
import { apiUrl } from "./console-config";
import { requestOnce, safeAgain } from "./once";

/** What the server takes, as it says itself: types by their ending, and the
 *  largest size in bytes (0: it did not say). */
type Limits = { types: string[]; max: number };
export type UploadKind = "picture" | "avatar" | "image" | "document";

const MIME: Record<string, string> = {
  png: "image/png", gif: "image/gif", jpg: "image/jpeg", jpeg: "image/jpeg", webp: "image/webp", avif: "image/avif", md: "text/markdown", txt: "text/plain",
};

function limitsOf(kind: UploadKind): Limits {
  const said = (window as unknown as { aincientChat?: { uploads?: Partial<Record<UploadKind, Limits>> } }).aincientChat?.uploads?.[kind];
  return said ?? { types: kind === "document" ? ["md", "txt"] : ["png", "gif", "jpg", "jpeg", "webp", "avif"], max: 0 };
}

/** The `accept` of a file field. Never `image/*`: a phone then offers types the
 *  server cannot read, instead of converting them. */
export function acceptOf(...kinds: UploadKind[]): string {
  const types = kinds.flatMap((k) => limitsOf(k).types);
  return [...new Set(types.flatMap((t) => [`.${t}`, ...(MIME[t] ? [MIME[t]] : [])]))].join(",");
}

/** Why a file is not worth sending; "" when it is. */
export function tooLarge(file: File, kind: UploadKind): string {
  const { max } = limitsOf(kind);
  return max > 0 && file.size > max ? `The file is too large. The largest that can be uploaded here is ${Math.max(1, Math.floor(max / 1024 / 1024))} MB.` : "";
}

/** Put a new picture into the library, once. Gives its token, or throws why not. */
export async function uploadPicture(file: File): Promise<string> {
  const why = tooLarge(file, "picture");
  if (why) throw new Error(why);
  const form = new FormData();
  form.append("file", file);
  const said = await requestOnce<{ item: { token: string } }>(apiUrl("/media/upload"), { form });
  if (said.kind !== "ok") throw new NotDone(said, safeAgain(said));
  return said.data.item.token;
}
