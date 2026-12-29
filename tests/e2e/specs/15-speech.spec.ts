import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { expect, test } from "@playwright/test";
import { CMS_ROOT, CONSOLE } from "../support/env";

/**
 * Dictation needs the microphone, and the web server in front of a live site
 * decides whether a page may ask for it at all. The release lane comes through
 * that server; the dev site has none, so there the page gets the shipped rule's
 * header (docker/edge.conf) from here.
 */
const HEADER = "permissions-policy";

test.use({
  permissions: ["microphone", "camera"],
  launchOptions: { args: ["--use-fake-device-for-media-stream", "--use-fake-ui-for-media-stream"] },
});

test("the web server lets the console hear, and does not let it see", async ({ page }) => {
  await page.route(/\/atelier(\/|$)/, async (route) => {
    if (route.request().resourceType() !== "document") return route.fallback();
    const response = await route.fetch();
    const headers = response.headers();
    if (!headers[HEADER]) {
      const rule = readFileSync(resolve(CMS_ROOT, "docker/edge.conf"), "utf8");
      headers[HEADER] = /add_header Permissions-Policy "([^"]+)"/.exec(rule)?.[1] ?? "";
    }
    await route.fulfill({ response, headers });
  });
  await page.goto(CONSOLE, { waitUntil: "domcontentloaded" });
  const may = await page.evaluate(async () => {
    const ask = (what: MediaStreamConstraints) =>
      navigator.mediaDevices.getUserMedia(what).then(
        (stream) => (stream.getTracks().forEach((t) => t.stop()), "yes"),
        (e: Error) => e.name,
      );
    return { microphone: await ask({ audio: true }), camera: await ask({ video: true }) };
  });
  expect(may).toEqual({ microphone: "yes", camera: "NotAllowedError" });
});
