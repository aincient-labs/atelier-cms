import { useEffect, type ReactNode } from "react";
import { Button } from "./button";
import { cx } from "./cx";

/**
 * What a pane, rail or section shows when it could not get its content
 * (kit/failed-state.css): what is missing, why, and "Try again" where trying
 * can help. Failed never looks empty: "nothing here yet" after a lost answer is
 * a wrong statement. It also tries by itself once the browser is back online. Leave `onRetry` out when the server refused (not allowed,
 * not there any more): the same question gets the same answer.
 */
export function FailedState({ reason, onRetry, className, children }: { /** The service's sentence (`outcome.reason`). */ reason?: string; onRetry?: () => void; className?: string; children: ReactNode }) {
  useEffect(() => {
    if (!onRetry) return;
    window.addEventListener("online", onRetry);
    return () => window.removeEventListener("online", onRetry);
  }, [onRetry]);
  return (
    <div className={cx("ain-failed", className)} role="alert">
      <p>
        {children}
        {reason ? ` ${reason}` : null}
      </p>
      {onRetry && (
        <Button size="sm" onClick={onRetry}>
          Try again
        </Button>
      )}
    </div>
  );
}
