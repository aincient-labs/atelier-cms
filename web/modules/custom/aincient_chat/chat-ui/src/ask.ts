import { request, type NotOk, type RequestOptions } from "./request";

/** A request that did not give what was asked for, in words for the person.
 *  `said` tells what it was: refused, failed, or not known. */
export class NotDone extends Error {
  constructor(
    public readonly said: NotOk,
    words: string = said.kind === "unknown" ? `${said.reason} It may be done all the same: look before you try again.` : said.reason,
  ) {
    super(words);
  }
}

/** {@link request} for code that catches: gives the data, or throws {@link NotDone}. */
export async function ask<T = Record<string, unknown>>(url: string, options?: RequestOptions): Promise<T> {
  const said = await request<T>(url, options);
  if (said.kind !== "ok") throw new NotDone(said);
  return said.data;
}
