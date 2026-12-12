import { ArrowRightIcon, Button } from "@console/kit";
import { apiUrl, consoleNav, isStudioAccessible, type StructureItem } from "@console/sdk";

/**
 * The links between Navigation & Pages and Redirects (DECISIONS 0560,
 * room:D-03, m5-18). An address change made in the tree hands over to the
 * redirects it created; a missing address picks its page from the same tree.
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

/** One page of the site tree, flattened in tree order. */
export type TreePage = { page: number; title: string; address: string; depth: number; published: boolean };

export function flattenTree(tree: StructureItem[], depth = 0, out: TreePage[] = []): TreePage[] {
  for (const item of tree ?? []) {
    out.push({ page: Number(item.page), title: item.title, address: item.address, depth, published: item.published });
    flattenTree(item.children ?? [], depth + 1, out);
  }
  return out;
}

let treeRequest: Promise<TreePage[] | null> | null = null;

/**
 * The site tree, once per page load. NULL when this person may not read it
 * (the manifest belongs to Navigation & Pages): the picker then offers the
 * page search alone.
 */
export function loadSiteTree(): Promise<TreePage[] | null> {
  treeRequest ??= fetch(apiUrl("/chrome/manifest"), { credentials: "same-origin" })
    .then(async (res) => (res.ok ? flattenTree(((await res.json()) as { structure?: { tree?: StructureItem[] } })?.structure?.tree ?? []) : null))
    .catch(() => null);
  return treeRequest;
}

/** Tests only. */
export function resetSiteTree(): void {
  treeRequest = null;
}
