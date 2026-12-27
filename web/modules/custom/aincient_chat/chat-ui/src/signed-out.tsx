import { useEffect, useState, useSyncExternalStore } from "react";
import { loginUrl } from "./console-config";
import { isWaiting, onWaiting } from "./once";
import { onSignedOut, signedIn } from "./request";

/**
 * Said once for the whole console when the server answers that nobody is signed
 * in any more. The page stays as it is, with what was typed: signing in happens
 * in a tab of its own, and coming back asks again. In the same place: that work
 * which is done once is still being tried.
 */
export function SignedOutNotice() {
  const [out, setOut] = useState(false);
  useEffect(() => onSignedOut(() => setOut(true)), []);
  useEffect(() => {
    if (!out) return;
    let live = true;
    const look = (): void => {
      if (document.visibilityState === "hidden") return;
      void signedIn().then((yes) => live && yes && setOut(false));
    };
    window.addEventListener("focus", look);
    document.addEventListener("visibilitychange", look);
    return () => {
      live = false;
      window.removeEventListener("focus", look);
      document.removeEventListener("visibilitychange", look);
    };
  }, [out]);
  const waiting = useSyncExternalStore(onWaiting, isWaiting);
  if (!out) {
    return (
      <div role="status">{waiting && <p className="ain-signedout" data-tone="wait">The server is slow to answer. Still trying; nothing is done twice.</p>}</div>
    );
  }
  const url = loginUrl();
  return (
    <div className="ain-signedout" role="alert">
      <span>You are signed out. Nothing can be saved until you sign in again; leave this tab open.</span>
      {url && (
        <a href={url} target="_blank" rel="noopener">
          Sign in in a new tab
        </a>
      )}
    </div>
  );
}
