/**
 * The edit-lock banner's sentence (Plan A / DECISIONS 0099): who holds the pen
 * for this page, in which room, and since when — so a take-over is an informed
 * decision rather than a blind steal.
 *
 * The holder row stores the studio's frozen ID (`content`, `checks`, …); the
 * banner names the ROOM the way the nav does ("Pages"), so `roomName` is the
 * console's `studioName` (it falls back to the id for an unknown studio).
 *
 * Pure: the studio passes the holder, the formatted clock and the resolver.
 */
export type LockBannerHolder = { name: string; studio: string; mine: boolean };

export function lockBannerText(
  holder: LockBannerHolder,
  since: string | null,
  roomName: (studio: string) => string,
): string {
  if (holder.mine) {
    return `You’re editing this page in another tab${since ? ` (opened ${since})` : ""}. Take over here to make changes — the other tab will lose the lock and any unsaved edits there.`;
  }
  const room = holder.studio ? ` in ${roomName(holder.studio)}` : "";
  return `${holder.name} is editing this page${room}${since ? `, since ${since}` : ""}. Take over to make changes — their unsaved edits will be lost.`;
}
