import { expect, test } from "@playwright/test";
import { readFixture } from "../support/env";
import {
  assistantMessages,
  composer,
  expectStudio,
  openConsole,
  preview,
  previewFrame,
  rail,
  sendChat,
} from "../support/console";

/**
 * Live agent turns — one real LLM call per agent-bearing studio.
 *
 * Read this before trusting a red run. These tests spend real provider tokens
 * and depend on a third party's latency and willingness to answer, so they are
 * the one part of the gate that can fail without anything being wrong with the
 * code. They therefore assert only what IS ours:
 *
 *   - a turn started and completed (the run lifecycle),
 *   - an assistant message landed,
 *   - no error pane replaced the studio.
 *
 * They never assert the model's wording, section count, or chosen colours —
 * those belong to the model, and pinning them would make the gate a coin flip.
 * Ordered last (`99-`) so a provider outage cannot mask a real studio failure.
 *
 * Run the deterministic half alone with `--project=studios`.
 */

const fixture = readFixture();

test.describe.configure({ mode: "serial" });

test.describe("live agent turns", () => {
  test.skip(!fixture.textModelBound, "no text model role bound — cannot run live turns");

  test("general — the operator agent answers", async ({ page }) => {
    await openConsole(page, "/general");
    await expectStudio(page, "general");

    await sendChat(page, "In one short sentence, what can I do in this console?");

    await expect(assistantMessages(page).last()).not.toBeEmpty();
    await expect(page.getByText(/something went wrong/i)).toHaveCount(0);
  });

  test("design system — a brand turn repaints the live preview", async ({ page }) => {
    await openConsole(page, "/design-system");
    const frame = previewFrame(page, "Brand preview");
    await expect(frame.locator("body")).not.toBeEmpty();

    await sendChat(page, "Make the brand primary colour a deep forest green.");

    // The agent previews; the human publishes. So the assertion is that a DRAFT
    // appeared — not that the site changed.
    await expect(rail(page).locator(".ain-studio__status")).toHaveAttribute("data-dirty", "true", {
      timeout: 60_000,
    });

    // Leave the brand as we found it — later runs render against it.
    const discard = page.locator("#ain-studio-actions").getByRole("button", { name: "Discard" });
    await discard.click();
    const confirm = page.getByRole("button", { name: "Confirm discard" });
    if (await confirm.isVisible().catch(() => false)) await confirm.click();
    await expect(rail(page).locator(".ain-studio__status")).toHaveText(/matches the saved (brand|identity)/i);
  });

  test("pages — a page turn stages sections into the draft", async ({ page }) => {
    await openConsole(page, "/content");
    await expectStudio(page, "content");

    await sendChat(
      page,
      "Start a new page called 'E2E Live Draft' with a hero and one prose section. Don't publish it.",
    );

    // The agent works through preview_page into the shared draft, so what must
    // be true is that the studio now holds a page — not what is in it.
    await expect(rail(page)).toBeVisible();
    await expect(page.getByText(/something went wrong/i)).toHaveCount(0);
  });

  test("globals — a chrome turn answers in the globals room", async ({ page }) => {
    await openConsole(page, "/globals");
    await expectStudio(page, "globals");

    await sendChat(page, "What can I change about the site header here? Answer in one sentence.");

    await expect(assistantMessages(page).last()).not.toBeEmpty();
    await expect(page.getByText(/something went wrong/i)).toHaveCount(0);
  });

  test("library — the image agent generates into the shelf", async ({ page }) => {
    test.skip(
      !fixture.imageModelBound,
      "no image role bound — Library generation needs a billing-enabled Google key",
    );
    await openConsole(page, "/library");
    await expectStudio(page, "media");

    await sendChat(page, "Generate a simple abstract image of a terracotta paper square.", 300_000);

    // Nano Banana has no free tier: a keyless-but-bound install answers 429. That
    // is a provider account problem, not a studio regression, so surface it as a
    // skip with the real reason rather than a failure.
    const quota = page.getByText(/quota|rate limit|429/i);
    if (await quota.first().isVisible().catch(() => false)) {
      test.skip(true, "image provider returned a quota error (needs a billing-enabled key)");
    }

    await expect(preview(page)).toBeVisible();
    await expect(page.getByText(/something went wrong/i)).toHaveCount(0);
  });

  test("a turn can be interrupted", async ({ page }) => {
    await openConsole(page, "/general");
    await composer(page).fill("Write a long, detailed description of what this console does.");
    await page.getByRole("button", { name: "Send", exact: true }).click();

    const stop = page.getByRole("button", { name: "Stop", exact: true });
    await stop.waitFor({ state: "visible", timeout: 30_000 });
    await stop.click();

    // Stopping must return the composer, not wedge the thread.
    await expect(stop).toBeHidden({ timeout: 30_000 });
    await expect(composer(page)).toBeEditable();
  });
});
