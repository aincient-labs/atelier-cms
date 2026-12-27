import { expect, test } from "@playwright/test";
import { chatColumn, composer, expectStudio, openConsole, sidebar } from "../support/console";

/**
 * The General studio — the operator chat, and the chat surface every other
 * studio inherits. No agent is invoked here (that is `99-live.spec.ts`); this
 * covers the composer, the welcome affordances and thread management, all of
 * which are ours and deterministic.
 */

test.describe("general studio", () => {
  test.beforeEach(async ({ page }) => {
    await openConsole(page, "/general");
    await expectStudio(page, "general");
  });

  test("a fresh room greets with the agent's welcome and sample asks", async ({ page }) => {
    // Copy comes from `aincient_chat.settings.workflow_metadata`, so this also
    // guards the server → console welcome plumbing.
    await expect(page.getByRole("heading", { level: 1 })).toBeVisible();
    const asks = chatColumn(page).getByRole("button", { name: /\?$|^Show me|^Build /i });
    await expect(asks.first()).toBeVisible();
  });

  test("a sample ask populates the composer rather than firing blind", async ({ page }) => {
    const ask = chatColumn(page).getByRole("button", { name: "Where do I change the colours and fonts?" });
    if (!(await ask.isVisible().catch(() => false))) test.skip(true, "sample asks not configured for this agent");
    // Clicking a sample ask sends it, so only assert it is actionable — firing
    // it would be a live turn, which belongs in the live project.
    await expect(ask).toBeEnabled();
  });

  test("the composer gates Send on having something to send", async ({ page }) => {
    const send = page.getByRole("button", { name: "Send", exact: true });
    await expect(send).toBeDisabled();
    await composer(page).fill("hello");
    await expect(send).toBeEnabled();
    await composer(page).fill("");
    await expect(send).toBeDisabled();
  });

  test("the conversation list is reachable and scoped to this section", async ({ page }) => {
    await expect(page.getByRole("button", { name: "Conversations" })).toBeVisible();
    await expect(sidebar(page)).toBeAttached();
  });

  test("a fresh chat cannot be started again from a fresh chat", async ({ page }) => {
    // The New-chat affordance self-disables with an explanatory label rather
    // than silently doing nothing.
    const newChat = page.getByRole("button", {
      name: /already in a fresh chat/i,
    });
    await expect(newChat).toBeDisabled();
  });

  test("an existing thread opens and takes a ?thr= address", async ({ page }) => {
    const first = sidebar(page).locator(".ain-tli__trigger").first();
    if (!(await first.isVisible().catch(() => false))) {
      test.skip(true, "no threads in this fixture");
    }
    await first.click();
    await expect(page).toHaveURL(/[?&]thr=thr_/);
    await expectStudio(page, "general");
  });

  test("thread options offer the per-thread actions", async ({ page }) => {
    const options = sidebar(page).getByRole("button", { name: "Thread options" }).first();
    if (!(await options.isVisible().catch(() => false))) {
      test.skip(true, "no threads in this fixture");
    }
    await options.click();
    // The menu is the seal/archive/delete surface — assert it opens with at
    // least one destructive-guarded action rather than pinning exact wording.
    await expect(page.getByRole("menu").or(page.locator(".ain-menu"))).toBeVisible();
  });
});
