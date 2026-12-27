import { defineConfig, devices } from "@playwright/test";
import { BASE_URL, STORAGE_STATE } from "./support/env";

/**
 * The studio gate.
 *
 * Three projects, deliberately separated:
 *
 *  - **studios** — everything deterministic: routing, each studio's editor rail
 *    and live preview, save/publish/discard, permissions, end-states. No provider
 *    calls. This is what must be green before `bin/deploy-atelier`.
 *  - **live** — one real LLM turn per agent-bearing studio. Runs serially with
 *    long timeouts and asserts only STRUCTURAL outcomes (a turn completed, the
 *    preview repainted), never model wording, because the content is not ours to
 *    predict. It costs money per run and can fail on provider latency or a
 *    refusal — treat a red `live` differently from a red `studios`.
 *
 *  - **audit** — the console UI audit (~200 page loads). Not in the bare
 *    `ddev e2e` gate; `ddev e2e-audit` runs it on demand.
 *
 * `--project=studios` runs the deterministic half alone.
 */
export default defineConfig({
  testDir: "./specs",
  // The console is a client-routed SPA over a Drupal backend; a cold room
  // (install-from-config, first render of a preview iframe) is genuinely slow.
  timeout: 90_000,
  expect: { timeout: 15_000 },
  // A shared Drupal site is one mutable fixture — parallel workers publishing
  // brand tokens and page drafts would race each other. Files run in order,
  // tests within a file run in order.
  fullyParallel: false,
  workers: 1,
  forbidOnly: !!process.env.CI,
  // The second try is for its trace: a test that passes only then is a finding, not a pass.
  retries: process.env.CI ? 1 : 0,
  failOnFlakyTests: !!process.env.CI,
  globalSetup: "./support/global-setup.ts",
  reporter: process.env.CI
    ? [["github"], ["html", { open: "never" }], ["list"]]
    : [["list"], ["html", { open: "never" }]],
  use: {
    baseURL: BASE_URL,
    // The DDEV router serves a locally-signed cert.
    ignoreHTTPSErrors: true,
    storageState: STORAGE_STATE,
    trace: "retain-on-failure",
    screenshot: "only-on-failure",
    video: "retain-on-failure",
    actionTimeout: 15_000,
    navigationTimeout: 30_000,
  },
  projects: [
    {
      name: "studios",
      testIgnore: /(live|console-audit)\.spec\.ts$/,
      use: { ...devices["Desktop Chrome"], viewport: { width: 1440, height: 900 } },
    },
    {
      // The console UI audit (plans/console-ui-audit.md M6): ~200 page loads
      // across widths, so it runs on demand, not inside the studios gate.
      name: "audit",
      testMatch: /console-audit\.spec\.ts$/,
      timeout: 60_000,
      use: { ...devices["Desktop Chrome"] },
    },
    {
      name: "live",
      testMatch: /live\.spec\.ts$/,
      // A real agent turn — tool calls, a preview rebuild — outruns the default.
      timeout: 300_000,
      use: { ...devices["Desktop Chrome"], viewport: { width: 1440, height: 900 } },
    },
  ],
});
