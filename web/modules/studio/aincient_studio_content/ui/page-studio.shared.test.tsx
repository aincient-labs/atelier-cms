// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { getPageDraft, setPageDraft, type PageSchema } from "@console/sdk";
import { PageStudio } from "./page-studio";

vi.mock("@console/aui", async (original) => ({
  ...(await original<object>()),
  useConsoleChat: () => chat,
}));
const chat = vi.hoisted(() => ({ subscribe: () => () => undefined, activeThread: () => ({ remoteId: "" }) }));

/**
 * Somebody else's edits come in while a person is at work: what the person does
 * goes into the section they are in, on the page as it is by then.
 */
const def = (component: string, props: object[]) => ({ component, icon: "", use: component, props });
const manifest = {
  sections: [
    def("hero", [{ name: "heading", meaning: "Heading" }]),
    def("image", [{ name: "image", meaning: "Image", image: true }, { name: "caption", meaning: "Caption" }]),
    def("faq", [{ name: "questions", meaning: "Questions", shape: "[{question,answer}]" }]),
  ],
  reference: [],
  image_props: ["image"],
};
const start = (): PageSchema =>
  ({
    type: "landing",
    title: "Home",
    sections: [
      { id: "aaaa", component: "hero", props: { heading: "First" } },
      { id: "bbbb", component: "image", props: { caption: "Second" } },
      { id: "cccc", component: "faq", props: { questions: [{ id: "q001", question: "Why?", answer: "So" }, { id: "q002", question: "How?", answer: "Thus" }] } },
    ],
  }) as PageSchema;
const props = (id: string): Record<string, any> => getPageDraft()!.sections!.find((s) => s.id === id)!.props;
let upload: (r: Response) => void;

beforeEach(async () => {
  vi.stubGlobal("ResizeObserver", class { observe() {} unobserve() {} disconnect() {} });
  vi.stubGlobal("matchMedia", () => ({ matches: false, addEventListener() {}, removeEventListener() {} }));
  vi.stubGlobal("fetch", vi.fn(async (url: string, init?: RequestInit) => {
    if (init?.body instanceof FormData) return new Promise<Response>((done) => (upload = done));
    if (String(url).includes("/page/save")) return new Response(JSON.stringify({ node_id: 9, base_vid: 1, schema: getPageDraft() }), { status: 200 });
    return new Response(JSON.stringify(String(url).includes("/page/manifest") ? manifest : { items: [] }), { status: 200 });
  }));
  setPageDraft(start());
  render(<PageStudio onClose={() => undefined} />);
  fireEvent.click(await screen.findByRole("button", { name: "Expand all" }));
});
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});
/** Somebody else: a section on top, another heading, a changed second question. */
const others = () =>
  act(() => {
    const now = getPageDraft()!;
    const [hero, image, faq] = now.sections!;
    const questions = [{ id: "q000", question: "New?", answer: "Yes" }, (faq.props.questions as any[])[0], { id: "q002", question: "How so?", answer: "Thus" }];
    setPageDraft({ ...now, sections: [{ id: "zzzz", component: "hero", props: { heading: "On top" } }, { ...hero, props: { heading: "Theirs" } }, image, { ...faq, props: { questions } }] });
  });

it("typing stays in its section and row when others are added above", async () => {
  const caption = await screen.findByDisplayValue("Second");
  const answer = screen.getByDisplayValue("Thus");
  caption.focus();
  others();
  expect(document.activeElement).toBe(caption);
  expect((caption as HTMLInputElement).value).toBe("Second");
  fireEvent.change(caption, { target: { value: "Second, longer" } });
  fireEvent.change(answer, { target: { value: "Thus!" } });
  expect(props("bbbb").caption).toBe("Second, longer");
  expect(props("aaaa").heading).toBe("Theirs");
  expect(props("zzzz").heading).toBe("On top");
  expect(props("cccc").questions).toEqual([{ id: "q000", question: "New?", answer: "Yes" }, { id: "q001", question: "Why?", answer: "So" }, { id: "q002", question: "How so?", answer: "Thus!" }]);
});

it("an upload that ends late changes only its own field", async () => {
  await screen.findByDisplayValue("Second");
  const open = [...document.querySelectorAll("button")].find((b) => /choose|add an image|select|pick/i.test(b.textContent + (b.getAttribute("aria-label") ?? "")) && b.closest('[data-ain-sec-id="bbbb"]'));
  fireEvent.click(open!);
  const file = await waitFor(() => document.querySelector<HTMLInputElement>('input[type="file"]')!);
  fireEvent.change(file, { target: { files: [new File(["x"], "x.png", { type: "image/png" })] } });
  await waitFor(() => expect(upload).toBeTypeOf("function"));
  others();
  await act(async () => upload(new Response(JSON.stringify({ item: { token: "media:9" } }), { status: 200 })));
  await waitFor(() => expect(props("bbbb")).toEqual({ caption: "Second", image: "media:9" }));
  expect(getPageDraft()!.sections!.map((s) => s.id)).toEqual(["zzzz", "aaaa", "bbbb", "cccc"]);
  expect(props("aaaa").heading).toBe("Theirs");
});

it("\"Draft saved\" goes once somebody changes the page again", async () => {
  await screen.findByDisplayValue("Second");
  const slot = document.body.appendChild(Object.assign(document.createElement("div"), { id: "ain-studio-actions" }));
  cleanup();
  render(<PageStudio onClose={() => undefined} />);
  fireEvent.change(await screen.findByDisplayValue("Home"), { target: { value: "Home page" } });
  fireEvent.click(await screen.findByRole("button", { name: "Save draft" }));
  await screen.findByText("Draft saved");
  others();
  await waitFor(() => expect(screen.queryByText("Draft saved")).toBeNull());
  slot.remove();
});
