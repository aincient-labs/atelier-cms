import { chromium } from "@playwright/test";
import { mkdirSync, existsSync, readFileSync } from "node:fs";
import { dirname, resolve } from "node:path";
import { BASE_URL, CHECKS_ON, CMS_ROOT, REINSTALL, STORAGE_STATE, ddev, drush, readFixture, script, stateGet } from "./env";

/**
 * Bring the site to a known state, then park a signed-in admin session.
 *
 * Order matters:
 *   1. reinstall from config/sync (the appliance's own path — `ddev atelier-install`)
 *   2. bind provider keys + model roles, because a fresh install is keyless and
 *      the console would greet every test with the onboarding wizard
 *   3. switch the Checks studio on (it ships off) unless the run asks for the off arm
 *   4. seed the fixture content
 *   5. log in once and save the cookie jar for every worker
 */
export default async function globalSetup(): Promise<void> {
  if (REINSTALL) {
    console.log("[e2e] reinstalling Atelier from config/sync …");
    ddev(["atelier-install"]);
  } else {
    console.log("[e2e] ATELIER_E2E_INSTALL=0 — reusing the current site state");
  }

  bindProviders();

  console.log(`[e2e] Checks studio ${CHECKS_ON ? "ON" : "OFF"} for this run …`);
  drush([CHECKS_ON ? "atelier:studio-enable" : "atelier:studio-disable", "checks"], { quiet: true });

  console.log("[e2e] seeding fixture …");
  script("seed.php");
  drush(["cache:rebuild"], { quiet: true });

  const fixture = readFixture();
  console.log(`[e2e] fixture: ${JSON.stringify(fixture)}`);

  await saveAdminSession();
  console.log(`[e2e] ready — ${BASE_URL}`);
}

/**
 * Seed API keys into Drupal State and bind the model roles.
 *
 * A fresh install-from-config ships EMPTY `aincient_core.model_roles`, which is
 * the onboarding wizard's trigger. Keys come from the environment (or the
 * gitignored `.ddev/.env.web`) and are never written to any file the suite
 * tracks. Roles are bound with drush, not `cex` — a state-seeded install must
 * bind them at runtime (they are deliberately blank in config/sync).
 */
function bindProviders(): void {
  const env = readEnvWeb();
  const pick = (...names: string[]): string => {
    for (const n of names) {
      const v = process.env[n] ?? env[n];
      if (v) return v.trim();
    }
    return "";
  };

  // `.ddev/.env.web` carries a long-standing typo in the Anthropic var name;
  // accept both spellings plus the conventional one.
  const anthropic = pick("ANTHROPIC_API_KEY", "AINCIENT_ANTHROPIC_API_KEY", "AINCIENT_ANTRHOPIC_API_KEY");
  const google = pick("GEMINI_API_KEY", "GOOGLE_API_KEY", "NANOBANANA_API_KEY");

  if (!anthropic && !REINSTALL && stateGet("aincient.anthropic_api_key")) {
    console.log("[e2e] no key given — the site keeps its own keys and models");
    drush(["state:set", "aincient_onboarding.completed", "1"], { quiet: true });
    return;
  }
  if (!anthropic) {
    // Everything but the live turns works without one: no `studios` test calls a
    // model. The live specs skip, and say so.
    console.log(
      "[e2e] NO ANTHROPIC KEY: the live agent turns are SKIPPED. Set ANTHROPIC_API_KEY in your " +
        "environment, or AINCIENT_ANTRHOPIC_API_KEY in apps/cms/.ddev/.env.web (gitignored), to run them.",
    );
  }

  console.log("[e2e] binding providers + model roles …");
  if (anthropic) drush(["state:set", "aincient.anthropic_api_key", anthropic], { quiet: true });
  // Every provider resolves its key through a `<provider>_default_key` Key
  // entity backed by this State key — Google's is shared by gemini + nanobanana.
  if (google) {
    drush(["state:set", "aincient.gemini_api_key", google], { quiet: true });
    drush(["state:set", "aincient.nanobanana_api_key", google], { quiet: true });
  }

  const roles: Record<string, [string, string]> = {
    reasoning: ["anthropic", "claude-sonnet-5"],
    task: ["anthropic", "claude-haiku-4-5-20251001"],
    fast: ["anthropic", "claude-haiku-4-5-20251001"],
    vision: ["anthropic", "claude-sonnet-5"],
  };
  if (google) roles.image = ["nanobanana", "gemini-2.5-flash-image"];

  for (const [role, [provider, model]] of Object.entries(roles)) {
    drush(["config:set", "aincient_core.model_roles", `roles.${role}.provider_id`, provider, "-y"], { quiet: true });
    drush(["config:set", "aincient_core.model_roles", `roles.${role}.model_id`, model, "-y"], { quiet: true });
  }
  // Mark onboarding satisfied so the wizard does not overlay the console.
  drush(["state:set", "aincient_onboarding.completed", "1"], { quiet: true });
}

/** Parse `.ddev/.env.web` (KEY=value, optionally quoted) if it exists. */
function readEnvWeb(): Record<string, string> {
  const path = resolve(CMS_ROOT, ".ddev/.env.web");
  if (!existsSync(path)) return {};
  const out: Record<string, string> = {};
  for (const line of readFileSync(path, "utf8").split("\n")) {
    const m = /^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/.exec(line);
    if (!m) continue;
    out[m[1]] = m[2].trim().replace(/^["'](.*)["']$/, "$1");
  }
  return out;
}

/**
 * Log in as admin and persist the session for every worker.
 *
 * Prefers the REAL login form — the gate should walk through the same door an
 * operator does, and `ddev atelier-install` pins admin/atelier so that works on
 * the install path. On a reused site (`ATELIER_E2E_INSTALL=0`) the password is
 * whatever the developer set, so we fall back to a `drush user:login` one-time
 * link rather than failing the whole run on an unrelated credential.
 */
async function saveAdminSession(): Promise<void> {
  mkdirSync(dirname(STORAGE_STATE), { recursive: true });
  const browser = await chromium.launch();
  const context = await browser.newContext({ ignoreHTTPSErrors: true, baseURL: BASE_URL });
  const page = await context.newPage();
  try {
    const password = process.env.ATELIER_E2E_ADMIN_PASS ?? "atelier";
    let signedIn = false;
    try {
      await page.goto("/user/login", { waitUntil: "domcontentloaded" });
      await page.getByLabel("Username").fill("admin");
      await page.getByLabel("Password").fill(password);
      await page.getByRole("button", { name: "Log in" }).click();
      await page.waitForURL(/\/user\/\d+/, { timeout: 20_000 });
      signedIn = true;
    } catch {
      console.log("[e2e] form login failed — falling back to a drush one-time link");
    }

    if (!signedIn) {
      const link = drush(["user:login", "--uri", BASE_URL], { quiet: true }).trim().split(/\s+/).pop() ?? "";
      if (!link.startsWith("http")) {
        throw new Error(`Could not sign in as admin: neither the login form nor drush uli worked (got "${link}").`);
      }
      await page.goto(link, { waitUntil: "domcontentloaded" });
      // The uli lands on the password-reset form; the session is already live.
      await page.goto("/user", { waitUntil: "domcontentloaded" });
      await page.waitForURL(/\/user\/\d+/, { timeout: 20_000 });
    }

    await context.storageState({ path: STORAGE_STATE });
  } finally {
    await browser.close();
  }
}
