import { ArrowRightIcon, Button } from "@console/kit";
import { consoleNav, isStudioAccessible } from "@console/sdk";

/**
 * The links between Navigation & Pages and Redirects (DECISIONS 0560,
 * room:D-03, m5-18). An address change made in the tree hands over to the
 * redirects it created. A missing address picks its page from the kit's page
 * index, in the same structure order (0563 m7).
 */

/** "Review in Redirects", only for someone who may open that room. */
export function RedirectsLink() {
  if (!isStudioAccessible("redirects")) return null;
  return (
    <Button
      size="sm"
      variant="quiet"
      className="ain-redirects-link"
      onClick={() => consoleNav.enterRoom({ kind: "studio", studio: "redirects" })}
      title="Open Redirects to see where the old addresses go"
    >
      Review in Redirects <ArrowRightIcon />
    </Button>
  );
}
