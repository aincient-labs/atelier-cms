import { useEffect, useState } from "react";
import { request, apiUrl } from "@console/sdk";

/** Pictures found so far, by token: a list is folded and opened often. */
const found = new Map<string, string>();

/** The picture of a folded row, so rows without words can be told apart. */
export function RowThumb({ token }: { token: string }) {
  const [src, setSrc] = useState<string | undefined>(() => found.get(token));
  useEffect(() => {
    setSrc(found.get(token));
    if (!token.startsWith("media:") || found.has(token)) return;
    let live = true;
    void request<{ item?: { thumb?: string | null } | null }>(`${apiUrl("/reference/resolve")}?token=${encodeURIComponent(token)}`).then((said) => {
        // Without an answer the row has no picture; it is only a help.
        const thumb = said.kind === "ok" ? said.data?.item?.thumb : null;
        if (!thumb) return;
        found.set(token, thumb);
        if (live) setSrc(thumb);
      });
    return () => {
      live = false;
    };
  }, [token]);
  return src ? <img className="ain-content-row__thumb" src={src} alt="" /> : null;
}
