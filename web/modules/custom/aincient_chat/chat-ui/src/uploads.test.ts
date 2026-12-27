// @vitest-environment jsdom
import { afterEach, expect, it, vi } from "vitest";
import { acceptOf, tooLarge, uploadPicture } from "./uploads";

const w = window as unknown as { aincientChat?: unknown };
afterEach(() => void delete w.aincientChat);
const file = (size: number) => Object.defineProperty(new File(["x"], "a.png"), "size", { value: size });

it("the file field offers what the server takes, never every picture", () => {
  w.aincientChat = { uploads: { picture: { types: ["png", "jpg"], max: 0 } } };
  expect(acceptOf("picture")).toBe(".png,image/png,.jpg,image/jpeg");
  delete w.aincientChat;
  expect(acceptOf("picture", "document")).not.toContain("*");
});

it("a file that is too large is told before it is sent", async () => {
  w.aincientChat = { uploads: { picture: { types: ["png"], max: 8 * 1024 * 1024 } } };
  vi.stubGlobal("fetch", vi.fn());
  expect(tooLarge(file(8 * 1024 * 1024), "picture")).toBe("");
  await expect(uploadPicture(file(9 * 1024 * 1024))).rejects.toThrow("The largest that can be uploaded here is 8 MB.");
  expect(fetch).not.toHaveBeenCalled();
});
