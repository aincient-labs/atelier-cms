import { DictationAdapter } from "./aui";
import { tell } from "./console-notice";

/**
 * Voice-to-text for the composer, via the browser's native Web Speech API — no
 * model, no API key, nothing routed through our chat backend. The adapter ends a
 * session the browser refused without a word to anybody; this one says it.
 */
export class Dictation extends DictationAdapter {
  override listen() {
    const session = super.listen();
    const watch = setInterval(() => {
      if (session.status.type !== "ended") return;
      clearInterval(watch);
      if (session.status.reason === "error") void microphoneBlocked().then(sayWhy);
    }, 100);
    return session;
  }
}

function sayWhy(blocked: boolean): void {
  tell(
    blocked
      ? "Your browser does not let this site use the microphone. You can allow it in the browser's settings for this site."
      : "Dictation stopped. Your browser heard nothing, or could not turn it into text.",
  );
}

async function microphoneBlocked(): Promise<boolean> {
  try {
    return (await navigator.permissions.query({ name: "microphone" as PermissionName })).state === "denied";
  } catch {
    return false; // Not every browser knows this question.
  }
}
