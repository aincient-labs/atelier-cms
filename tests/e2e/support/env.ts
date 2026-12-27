import { execFileSync } from "node:child_process";
import { fileURLToPath } from "node:url";
import { dirname, resolve } from "node:path";

/**
 * Everything the suite needs to know about WHERE it is pointed and WHAT the
 * fixture site contains. Single module so the config, the global setup and the
 * specs cannot disagree.
 */

const here = dirname(fileURLToPath(import.meta.url));

/** apps/cms — where every `ddev …` command must run. */
export const CMS_ROOT = resolve(here, "../../..");

/** tests/e2e — the suite root. */
export const E2E_ROOT = resolve(here, "..");

/** The site under test. Override to point at a preview instance. */
export const BASE_URL = process.env.ATELIER_E2E_BASE_URL ?? "https://aincient.ddev.site";

/** Where global setup parks the signed-in admin cookie jar. */
export const STORAGE_STATE = resolve(E2E_ROOT, ".auth/admin.json");

/** The console's base path (mirrors chat-ui's injected `basePath`). */
export const CONSOLE = "/atelier";

/**
 * How to reach drush when the site is not this checkout's DDEV project: a
 * command line, split on spaces (the release lane: `docker compose … exec -T app
 * …/drush --root=…`, tools/lane/run.sh `browser`). Empty = `ddev drush`.
 */
const DRUSH = (process.env.ATELIER_E2E_DRUSH ?? "").split(" ").filter(Boolean);

/** Where the site finds this folder's PHP scripts (seed.php, reset-pages.php). */
const SCRIPTS = process.env.ATELIER_E2E_SCRIPTS ?? "/var/www/html/tests/e2e/support";

/**
 * Whether global setup should reinstall the site. On by default: a gate that
 * runs against whatever state the local site drifted into is not a gate. Set
 * `ATELIER_E2E_INSTALL=0` for a fast re-run against the fixture already seeded
 * by a previous run. Never for a site reached through ATELIER_E2E_DRUSH: whoever
 * names one has installed it.
 */
export const REINSTALL = DRUSH.length === 0 && process.env.ATELIER_E2E_INSTALL !== "0";

/**
 * Whether global setup switches the Checks studio on. It ships off
 * (`disabled_studios: [checks]`), so a gate that left it alone would skip every
 * Checks case. On by default; `ATELIER_E2E_CHECKS=0` runs the "studio off" arm.
 */
export const CHECKS_ON = process.env.ATELIER_E2E_CHECKS !== "0";

/**
 * The fixture the seed script creates, by the ids it writes to Drupal State.
 * Populated by global setup (which reads them back out of State) and imported
 * by the specs, so no spec hardcodes a node id.
 */
export type Fixture = {
  /** A published `aincient_page` with sections — the Content/Checks subject. */
  pageNid: number;
  /** A second published page, used for list/navigation assertions. */
  otherPageNid: number;
  /** A published `aincient_block` — the Content block room subject. */
  blockNid: number;
  /** An image media entity — the Library item-room subject. */
  mediaId: number;
  /** Whether the Checks studio is switched on (`disabled_studios`, 0440). */
  checksEnabled: boolean;
  /** Whether a reasoning/task model role is bound (live chat is possible). */
  textModelBound: boolean;
  /** Whether the image role is bound (Library generation is possible). */
  imageModelBound: boolean;
};

/** Run a `ddev` command in apps/cms and return its stdout. */
export function ddev(args: string[], opts: { quiet?: boolean } = {}): string {
  return execFileSync("ddev", args, {
    cwd: CMS_ROOT,
    encoding: "utf8",
    maxBuffer: 32 * 1024 * 1024,
    stdio: opts.quiet ? ["ignore", "pipe", "pipe"] : ["ignore", "pipe", "inherit"],
  });
}

/** Run drush on the site under test and return its stdout. */
export function drush(args: string[], opts: { quiet?: boolean } = {}): string {
  if (DRUSH.length === 0) return ddev(["drush", ...args], opts);
  return execFileSync(DRUSH[0], [...DRUSH.slice(1), ...args], {
    encoding: "utf8",
    maxBuffer: 32 * 1024 * 1024,
    stdio: opts.quiet ? ["ignore", "pipe", "pipe"] : ["ignore", "pipe", "inherit"],
  });
}

/** Run one of support/'s PHP scripts on the site under test. */
export function script(name: string, opts: { quiet?: boolean; args?: string[] } = {}): string {
  return drush(["php:script", `${SCRIPTS}/${name}`, ...(opts.args ? ["--", ...opts.args] : [])], opts);
}

/** Read a Drupal State key as a trimmed string ("" when unset). */
export function stateGet(key: string): string {
  try {
    return drush(["state:get", key, "--format=string"], { quiet: true }).trim();
  } catch {
    return "";
  }
}

/**
 * The fixture manifest the seed script parked in State, as JSON. Throws a
 * pointed error rather than letting every spec fail on `undefined` if the seed
 * never ran.
 */
export function readFixture(): Fixture {
  const raw = stateGet("aincient_e2e.fixture");
  if (!raw) {
    throw new Error(
      "No e2e fixture in Drupal State. Run the suite through `ddev e2e` " +
        "(or `npm test` in tests/e2e) so global setup can seed it.",
    );
  }
  return JSON.parse(raw) as Fixture;
}

/**
 * Return the fixture pages to their seeded, published state and drop any edit
 * locks. Cheap (one drush call) and worth running around specs that write —
 * see `support/reset-pages.php` for why.
 */
export function resetFixturePages(): void {
  script("reset-pages.php", { quiet: true });
}
