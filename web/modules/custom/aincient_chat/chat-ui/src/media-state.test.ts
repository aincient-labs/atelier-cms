// @vitest-environment jsdom
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { closeMedia, deleteMedia, getMediaDetail, type MediaDetail, replaceMediaFile, saveMediaMetadata, showMedia } from "./media-state";

// A save that answers late, after another picture was opened (review A2-07).

const picture = (id: string, name = `Picture ${id}`): MediaDetail => ({
  id, token: `media:${id}`, name, alt: "", thumb: "", preview: "", mime: "image/png",
  width: 1, height: 1, status: "published", focal: null, may_change: true, may_delete: true,
});

let answer: (body: unknown) => void;
const left = () => vi.waitFor(() => expect(answer).toBeDefined());
beforeEach(() => {
  answer = undefined as never;
  vi.stubGlobal("fetch", () => new Promise((resolve) => {
    answer = (body) => resolve(new Response(JSON.stringify(body), { status: 200 }));
  }));
  showMedia(picture("1"));
});
afterEach(() => {
  closeMedia();
  vi.unstubAllGlobals();
});

it.each([
  ["save", () => saveMediaMetadata({ name: "New" })],
  ["replace", () => replaceMediaFile(new File(["x"], "x.png"))],
])("a late %s does not put the old picture back", async (_name, ask) => {
  const asked = ask();
  await left();
  showMedia(picture("2"));
  answer({ item: picture("1", "New") });
  expect((await asked).name).toBe("New");
  expect(getMediaDetail()?.id).toBe("2");
});

it("a late delete does not close the picture opened meanwhile", async () => {
  const asked = deleteMedia();
  showMedia(picture("2"));
  answer({});
  await asked;
  expect(getMediaDetail()?.id).toBe("2");
});

it("an answer in time is taken over", async () => {
  const asked = saveMediaMetadata({ name: "New" });
  answer({ item: picture("1", "New") });
  await asked;
  expect(getMediaDetail()?.name).toBe("New");
});
