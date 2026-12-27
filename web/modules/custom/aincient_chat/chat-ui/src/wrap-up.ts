import { tellFailed } from "./console-notice";
import { rememberThreadSeal, type PublishedRef } from "./thread-seal";
import { sealThread } from "./threads-api";

/** Wrap a conversation up: its row goes at once, and comes back if the server
 *  did not do it. */
export function wrapUp(threadId: string, published?: PublishedRef): void {
  rememberThreadSeal(threadId, true, published);
  sealThread(threadId, true, published).catch((e: unknown) => {
    rememberThreadSeal(threadId, false);
    tellFailed("The conversation could not be finished; it is in the list again.")(e);
  });
}
