// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import type { DraftActor, DraftWho } from "./draft-sync";

const store = vi.hoisted(() => ({
  who: null as any,
  refusal: "",
  listeners: new Set<() => void>(),
  choosePen: vi.fn(async () => undefined as void),
}));
vi.mock("./page-state", () => ({
  subscribeSharedDraft: (l: () => void) => (store.listeners.add(l), () => store.listeners.delete(l)),
  getWhoIsHere: () => store.who,
  assistantRefusal: () => store.refusal,
  choosePen: store.choosePen,
  getPageDraft: () => ({ type: "landing", sections: [{ id: "aaaa", component: "feature-grid", props: {} }] }),
}));
import { AssistantWatches, WatchingNotice, WhoIsWriting, WhoNews, arrange, whoHeadline } from "./who-is-writing";

const actor = (over: Partial<DraftActor> = {}): DraftActor => ({ key: "2-person", name: "Ben", picture: null, agent: false, you: false, here: true, writing: false, holds: false, watch: false, asks: false, lately: false, section: null, ...over });
const me = (over: Partial<DraftActor> = {}): DraftActor => actor({ key: "1-person", name: "Anna", you: true, ...over });
const mine = (over: Partial<DraftActor> = {}): DraftActor => actor({ key: "1-machine", name: "Anna", you: true, agent: true, ...over });
const tie = (over: Partial<NonNullable<DraftWho["tied"]>> = {}): DraftWho["tied"] => ({ name: "Ben", agent: false, you: false, writing: true, left: 300, ...over });
const say = (who: Partial<DraftWho>): void => {
  store.who = { tied: null, refusal: "", actors: [me(), mine()], ...who, at: Date.now() };
  act(() => store.listeners.forEach((l) => l()));
};
const open = (): HTMLElement => {
  fireEvent.click(screen.getByRole("button", { name: /writing|write/ }));
  return screen.getByRole("dialog");
};

beforeEach(() => {
  localStorage.clear();
  store.who = null;
  store.refusal = "";
  store.choosePen.mockReset().mockResolvedValue(undefined);
});
afterEach(() => {
  cleanup();
  vi.useRealTimers();
});

it("says in words who is writing", () => {
  const line = (actors: DraftActor[], tied: DraftWho["tied"] = null, left = 300): string => whoHeadline({ actors, tied }, left);
  expect(line([me(), actor()])).toBe("Nobody is writing");
  expect(line([actor({ writing: true })])).toBe("Ben is writing");
  expect(line([me({ writing: true })])).toBe("You are writing");
  expect(line([me({ writing: true }), actor({ writing: true })])).toBe("You and Ben are writing");
  expect(line([actor({ name: "e2e_editor", writing: true })])).toBe("e2e_editor is writing");
  expect(line([actor({ name: "youssef", writing: true })])).toBe("youssef is writing");
  expect(line([mine({ writing: true })])).toBe("Your assistant is writing");
  expect(line([actor({ writing: true }), me({ writing: true })])).toBe("Ben and you are writing");
  expect(line([actor({ writing: true }), actor({ agent: true, writing: true })])).toBe("Ben and Ben’s assistant are writing");
  expect(line([actor({ writing: true }), me({ writing: true }), mine({ writing: true })])).toBe("3 are writing");
  expect(line([], tie())).toBe("Only Ben can write");
  expect(line([], tie({ writing: false }), 200)).toBe("Only Ben can write, free in 4 min");
  expect(line([], tie({ you: true, writing: false }), 0)).toBe("Only you can write, free in 1 min");
});

it("shows nothing on a page without a shared draft", () => {
  const { container } = render(<><WhoIsWriting /><WhoNews /><WatchingNotice unsent /><AssistantWatches /></>);
  expect(container.textContent).toBe("");
  expect(container.querySelector("button")).toBeNull();
});

it("a pen is only on somebody who writes, an eye on somebody who only watches", () => {
  render(<WhoIsWriting />);
  say({ actors: [actor({ writing: true }), me(), actor({ key: "3-person", name: "Clara", watch: true })] });
  const [ben, anna, clara] = [...document.querySelectorAll(".ain-who__avatar")];
  expect(ben.querySelector(".ain-who__badge--pen")).not.toBeNull();
  expect(ben.querySelector(".ain-who__string")).toBeNull();
  expect(anna.querySelector(".ain-who__badge")).toBeNull();
  expect(clara.hasAttribute("data-watches")).toBe(true);
  say({ tied: tie(), refusal: "x", actors: [actor({ holds: true, writing: true }), me(), mine()] });
  expect(document.querySelectorAll(".ain-who__string")).toHaveLength(1);
  expect(document.querySelectorAll(".ain-who__badge--pen")).toHaveLength(1);
  expect(document.querySelectorAll("[data-watches]")).toHaveLength(1);
});

it("the panel says who, where and what, and offers the choices", async () => {
  render(<WhoIsWriting />);
  say({ actors: [actor({ writing: true, section: "aaaa" }), me(), mine()] });
  const panel = open();
  expect(panel.textContent).toContain("Several can write at the same time.");
  const [ben, anna, assistant] = within(panel).getAllByRole("listitem");
  expect(ben.textContent).toContain("In Feature grid, now");
  expect(within(ben).queryByRole("button")).toBeNull();
  expect(anna.textContent).toContain("Ben and your assistant can then only watch.");
  fireEvent.click(within(anna).getByRole("button", { name: "Only I can write for 5 minutes" }));
  expect(store.choosePen).toHaveBeenLastCalledWith("tie", "me");
  await waitFor(() => expect((within(assistant).getByRole("button", { name: "Only watch" }) as HTMLButtonElement).disabled).toBe(false));
  fireEvent.click(within(assistant).getByRole("button", { name: "Only watch" }));
  expect(store.choosePen).toHaveBeenLastCalledWith("watch", "assistant");
});

it("closes with Escape", async () => {
  render(<WhoIsWriting />);
  say({});
  fireEvent.keyDown(open(), { key: "Escape" });
  await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
});

it("tied to somebody else: ask, and take it back; why it failed is told", async () => {
  render(<WhoIsWriting />);
  say({ tied: tie(), refusal: "x", actors: [actor({ holds: true }), me(), mine()] });
  const panel = open();
  expect(within(panel).queryByRole("button", { name: /for 5 minutes|Only watch|again/ })).toBeNull();
  store.choosePen.mockRejectedValueOnce(new Error("Nope."));
  fireEvent.click(within(panel).getByRole("button", { name: "Ask Ben to let me write" }));
  expect((await within(panel).findByRole("alert")).textContent).toBe("Nope.");
  say({ tied: tie(), refusal: "x", actors: [actor({ holds: true }), me({ asks: true }), mine()] });
  expect(panel.textContent).toContain("Asked Ben, waiting for an answer");
  fireEvent.click(within(panel).getByRole("button", { name: "Cancel" }));
  expect(store.choosePen).toHaveBeenLastCalledWith("unask", undefined);
});

it("tied to my assistant: I can end it", () => {
  render(<WhoIsWriting />);
  say({ tied: tie({ name: "Anna", agent: true, you: true }), refusal: "x", actors: [me(), mine({ holds: true, writing: true })] });
  const panel = open();
  expect(panel.textContent).toContain("The pen is tied to your assistant");
  fireEvent.click(within(panel).getByRole("button", { name: "Let others write again" }));
  expect(store.choosePen).toHaveBeenLastCalledWith("untie", undefined);
});

it("the holder decides about somebody who asks", () => {
  render(<WhoNews />);
  say({ tied: tie({ name: "Anna", you: true }), actors: [actor({ asks: true }), me({ holds: true })] });
  expect(document.body.textContent).toContain("Ben asks to write.");
  fireEvent.click(screen.getByRole("button", { name: "Not now" }));
  expect(store.choosePen).toHaveBeenLastCalledWith("decline", undefined);
});

it("warns the holder a minute before the end, with five more", () => {
  vi.useFakeTimers();
  render(<WhoNews />);
  say({ tied: tie({ name: "Anna", you: true, writing: false, left: 90 }), actors: [me({ holds: true })] });
  expect(screen.queryByRole("button")).toBeNull();
  act(() => void vi.advanceTimersByTime(35_000));
  fireEvent.click(screen.getByRole("button", { name: "5 more minutes" }));
  expect(store.choosePen).toHaveBeenLastCalledWith("tie", "me");
});

it("tells a screen reader when a pen is tied and comes loose", () => {
  render(<WhoNews />);
  say({});
  expect(screen.getByRole("status").textContent).toBe("");
  say({ tied: tie() });
  expect(screen.getByRole("status").textContent).toBe("Only Ben can write now.");
  say({});
  expect(screen.getByRole("status").textContent).toBe("Everybody can write again.");
});

it("says above the fields why they are off, and what happens to typed text", () => {
  const { rerender } = render(<WatchingNotice unsent />);
  say({ refusal: "Only Ben can write right now.", tied: tie(), actors: [actor({ holds: true }), me()] });
  expect(document.body.textContent).toContain("What you typed last is kept");
  expect(screen.getByRole("button", { name: "Ask Ben to let me write" })).toBeTruthy();
  rerender(<WatchingNotice unsent={false} />);
  say({ refusal: "You only watch this page right now.", actors: [me({ watch: true })] });
  expect(document.body.textContent).not.toContain("What you typed");
  fireEvent.click(screen.getByRole("button", { name: "Start writing" }));
  expect(store.choosePen).toHaveBeenLastCalledWith("write", undefined);
});

it("the chat says when the assistant can change nothing", () => {
  render(<AssistantWatches />);
  store.refusal = "Only Ben can write right now.";
  act(() => store.listeners.forEach((l) => l()));
  expect(screen.getByRole("status").textContent).toBe("Only Ben can write right now. You can ask questions, but nothing on the page changes.");
});

const row = (): string => [...document.querySelectorAll(".ain-who__account")].map((a) => [...a.querySelectorAll(".ain-who__avatar")].map((i) => i.textContent || "*").join("")).join(" ");
const many = (n: number): DraftActor[] => Array.from({ length: n }, (_, i) => actor({ key: `${i + 2}-person`, name: String.fromCharCode(66 + i) }));

it("whoever starts to write comes to the front and stays; nobody else moves", () => {
  const start = { accounts: [], writing: [] };
  const [anna, ben, clara] = [me(), actor(), actor({ key: "3-person", name: "Clara" })];
  let order = arrange(start, [anna, ben, { ...clara, lately: true }]);
  expect(order.accounts).toEqual(["3", "1", "2"]);
  order = arrange(order, [anna, { ...ben, writing: true }, clara]);
  expect(order.accounts).toEqual(["2", "3", "1"]);
  order = arrange(order, [anna, { ...ben, writing: true }, { ...clara, writing: true }]);
  expect(order.accounts).toEqual(["3", "2", "1"]);
  order = arrange(order, [anna, ben, { ...clara, writing: true }]);
  expect(order.accounts).toEqual(["3", "2", "1"]);
  order = arrange(order, [anna, ben, actor({ key: "9-person" })]);
  expect(order.accounts).toEqual(["2", "1", "9"]);
});

it("an assistant stands beside its person, in the same colour, only while it matters", () => {
  render(<WhoIsWriting />);
  say({ actors: [me(), mine(), actor()] });
  expect(row()).toBe("A B");
  say({ actors: [me(), mine(), actor(), actor({ key: "2-machine", agent: true, writing: true })] });
  expect(row()).toBe("B* A");
  const [ben, assistant] = [...document.querySelectorAll<HTMLElement>(".ain-who__avatar")];
  expect(ben.style.getPropertyValue("--ain-who-hue")).toBe(assistant.style.getPropertyValue("--ain-who-hue"));
  expect(ben.querySelector(".ain-who__badge")).toBeNull();
  expect(assistant.querySelector(".ain-who__badge--pen")).not.toBeNull();
  expect(assistant.title).toBe("Ben’s assistant: writing");
});

it("four accounts, then how many more and how many of them write; I am always there", () => {
  render(<WhoIsWriting />);
  say({ actors: [...many(3), me()] });
  expect(row()).toBe("B C D A");
  expect(document.querySelector(".ain-who__more")).toBeNull();
  say({ actors: [...many(23), me()] });
  expect(row()).toBe("B C D A");
  expect(document.querySelector(".ain-who__more")?.textContent).toBe("+20");
  say({ actors: [...many(23).map((a, i) => ({ ...a, writing: i > 17 })), me()] });
  expect(row()).toBe("T U V A");
  expect(document.querySelector(".ain-who__more")?.textContent).toBe("+202");
  expect(document.querySelector<HTMLElement>(".ain-who__more")?.title).toBe("20 more, 2 writing");
});

it("words only while a pen is tied or I only watch; a screen reader has them always", () => {
  render(<WhoIsWriting />);
  const words = (): string | undefined => document.querySelector(".ain-who__headline")?.textContent ?? undefined;
  say({ actors: [me(), actor({ writing: true })] });
  expect(words()).toBeUndefined();
  expect(screen.getByRole("button", { name: /^Ben is writing/ })).toBeTruthy();
  say({ tied: tie({ agent: true, writing: false }), refusal: "x", actors: [me(), actor(), actor({ key: "2-machine", agent: true, holds: true })] });
  expect(words()).toBe("Only Ben’s assistant can write, free in 5 min");
  expect(row()).toBe("B* A");
  expect(document.querySelectorAll("[data-watches]")).toHaveLength(2);
  say({ refusal: "x", actors: [me({ watch: true }), actor()] });
  expect(words()).toBe("You only watch");
});

it("nothing changes places under an open panel", async () => {
  render(<WhoIsWriting />);
  say({ actors: [me(), mine(), actor()] });
  const panel = open();
  const names = (): string[] => within(panel).getAllByRole("listitem").map((li) => li.querySelector(".ain-who__name")!.textContent!);
  say({ actors: [me(), mine(), actor({ writing: true })] });
  expect(names()).toEqual(["Anna (you)", "Your assistant", "Ben"]);
  fireEvent.keyDown(panel, { key: "Escape" });
  await waitFor(() => expect(row()).toBe("B A"));
});

it("says once that several can write", () => {
  const { unmount } = render(<WhoNews />);
  const text = "Ben is writing. You can write at the same time.";
  say({ actors: [me(), mine({ writing: true })] });
  expect(document.body.textContent).not.toContain("at the same time");
  say({ actors: [me(), actor({ writing: true })] });
  expect(document.body.textContent).toContain(text);
  fireEvent.click(screen.getByRole("button", { name: "OK" }));
  expect(document.body.textContent).not.toContain(text);
  unmount();
  render(<WhoNews />);
  say({ actors: [me(), actor({ writing: true })] });
  expect(document.body.textContent).not.toContain(text);
});

it("does not say so while a pen is tied", () => {
  render(<WhoNews />);
  say({ tied: tie(), refusal: "x", actors: [me(), actor({ writing: true, holds: true })] });
  expect(document.body.textContent).not.toContain("at the same time");
});

it("an assistant stays a while after its last change, whatever it changed", () => {
  render(<WhoIsWriting />);
  say({ actors: [me(), actor(), actor({ key: "2-machine", agent: true, lately: true })] });
  expect(row()).toBe("B* A");
});

it("tying the pen moves nobody under an open panel either", async () => {
  render(<WhoIsWriting />);
  say({ actors: [actor(), me(), mine()] });
  const panel = open();
  const names = (): string[] => within(panel).getAllByRole("listitem").map((li) => li.querySelector(".ain-who__name")!.textContent!);
  say({ tied: tie({ name: "Anna", you: true }), actors: [actor(), me({ holds: true }), mine()] });
  expect(names()).toEqual(["Ben", "Anna (you)", "Your assistant"]);
  fireEvent.keyDown(panel, { key: "Escape" });
  await waitFor(() => expect(row()).toBe("A B"));
});

it("another page starts afresh, with the panel closed", async () => {
  render(<WhoIsWriting />);
  say({ actors: [me(), actor({ writing: true })] });
  open();
  act(() => {
    store.who = null;
    store.listeners.forEach((l) => l());
  });
  say({ actors: [me({ lately: true }), actor({ writing: true })] });
  expect(screen.queryByRole("dialog")).toBeNull();
  expect(row()).toBe("B A");
});

it("whoever holds the pen is always in the bar, also when it is tied under an open panel", () => {
  render(<WhoIsWriting />);
  say({ actors: [...many(6), me()] });
  open();
  say({ tied: tie({ name: "F" }), refusal: "x", actors: [...many(6).map((a) => ({ ...a, holds: a.name === "F" })), me()] });
  expect(row()).toBe("B C F A");
  expect(document.querySelectorAll(".ain-who [data-holds]")).toHaveLength(1);
});

it("counts its places anew when the Checks lenses come and go", () => {
  vi.stubGlobal("ResizeObserver", class { observe() {} disconnect() {} });
  const width = vi.spyOn(HTMLElement.prototype, "clientWidth", "get").mockReturnValue(600);
  const bar = (lensed: boolean) => <div className="ain-preview"><div className={lensed ? "ain-panelbar--lensed" : ""}><WhoIsWriting /></div></div>;
  const { rerender } = render(bar(false));
  say({ actors: [...many(6), me()] });
  expect(row()).toBe("B C D A");
  rerender(bar(true));
  expect(row()).toBe("B A");
  rerender(bar(false));
  expect(row()).toBe("B C D A");
  width.mockRestore();
  vi.unstubAllGlobals();
});

it("shows somebody's photo, and their initial when there is none or it does not load", () => {
  const { container } = render(<WhoIsWriting />);
  say({ actors: [me({ picture: "/anna.png" }), mine({ writing: true }), actor()] });
  const icons = () => [...container.querySelectorAll<HTMLElement>(".ain-who__avatar")];
  expect(icons().map((i) => i.querySelector("img")?.getAttribute("src") ?? i.textContent)).toEqual(["/anna.png", "", "B"]);
  fireEvent.error(icons()[0].querySelector("img")!);
  expect(icons()[0].querySelector("img")).toBeNull();
  expect(icons()[0].textContent).toBe("A");
  // Another photo is tried again.
  say({ actors: [me({ picture: "/new.png" }), mine(), actor()] });
  expect(icons()[0].querySelector("img")?.getAttribute("src")).toBe("/new.png");
});

it("tries a photo again: its small version may still be being made", () => {
  vi.useFakeTimers();
  const { container } = render(<WhoIsWriting />);
  say({ actors: [me({ picture: "/anna.png" }), mine(), actor()] });
  const photo = () => container.querySelector<HTMLElement>(".ain-who__photo");
  for (let i = 0; i < 3; i++) {
    fireEvent.error(photo()!);
    expect(photo()).toBeNull();
    act(() => void vi.advanceTimersByTime(3000));
    expect(photo()).not.toBeNull();
  }
  // Gone for good: no endless asking.
  fireEvent.error(photo()!);
  act(() => void vi.advanceTimersByTime(60000));
  expect(photo()).toBeNull();
});
