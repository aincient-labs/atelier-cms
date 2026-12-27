import { expect, test, type Page } from "@playwright/test";
import { drush } from "../support/env";
import { clickOnHover, openConsole, openSidebar, sidebar } from "../support/console";

/** A deleted conversation can be taken back for ten seconds, then it is gone (0687). */
const left = (id: string): number =>
  Number(drush(["sql:query", `select count(*) from flowdrop_session where name = 'console:${id}'`], { quiet: true }).trim());

let id = "";
let title = "";
test.beforeEach(() => {
  id = `thr_undo_${Date.now()}`;
  title = `Taken back ${Date.now()}`;
  // Named by the console, as after a first answer.
  drush(["php:eval", `
    $flow = \\Drupal::entityTypeManager()->getStorage('flowdrop_workflow')->load('aincient_operator_agent_loop');
    \\Drupal::service('account_switcher')->switchTo(\\Drupal\\user\\Entity\\User::load(1));
    \\Drupal::service('flowdrop_session.service')->createSession($flow, 'console:${id}');
    \\Drupal::service('aincient_chat.thread_store')->setTitle('${id}', 1, '${title}');
  `], { quiet: true });
  expect(left(id)).toBe(1);
});

test.afterEach(() => {
  drush(["php:eval", `\\Drupal::service('aincient_chat.thread_store')->delete('${id}', 1);`], { quiet: true });
});

const row = (page: Page) => sidebar(page).locator(".ain-tli").filter({ hasText: title });
const remove = async (page: Page) => {
  await openConsole(page, "/general");
  await openSidebar(page);
  await clickOnHover(row(page), row(page).getByRole("button", { name: "Thread options" }));
  await page.getByRole("menuitem", { name: "Delete" }).click();
  await expect(page.getByText("Conversation deleted.")).toBeVisible();
  await expect(row(page)).toHaveCount(0);
};

test("Undo brings it back, also after a reload", async ({ page }) => {
  await remove(page);
  await page.screenshot({ path: test.info().outputPath("undo.png") });
  await page.getByRole("button", { name: "Undo", exact: true }).click();
  await expect(row(page)).toBeVisible();
  await page.reload();
  await openSidebar(page);
  await expect(row(page)).toBeVisible();
  expect(left(id)).toBe(1);
});

test("after ten seconds it is really gone", async ({ page }) => {
  await remove(page);
  await page.mouse.move(0, 0);
  expect(left(id)).toBe(1);
  await expect.poll(() => left(id), { timeout: 20_000 }).toBe(0);
  await expect(page.getByText("Conversation deleted.")).toHaveCount(0);
});

test("a reload right away does not bring it back, and cron finishes it", async ({ page }) => {
  await remove(page);
  await page.reload();
  await openSidebar(page);
  // The list is there; on a new site it was the only conversation.
  await expect(sidebar(page).locator(".ain-tli").or(sidebar(page).getByText(/^No conversations here yet/)).first()).toBeVisible();
  await expect(row(page)).toHaveCount(0);
  // Whether the closing page got its last word out is the browser's affair.
  if (left(id) > 0) {
    drush(["sql:query", `update flowdrop_session set metadata = regexp_replace(metadata, '"at":[0-9]+', '"at":1') where name = 'console:${id}'`], { quiet: true });
    drush(["php:eval", "\\Drupal::service('aincient_chat.turn_door')->finishDeleting();"], { quiet: true });
  }
  expect(left(id)).toBe(0);
});
