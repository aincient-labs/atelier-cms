// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { OnboardingWizard } from "./onboarding-wizard";

/** Setup is the one place nobody can go around: every failure there has a way on. */
let answer: (url: string) => Response;
let sent: { provider: string; credential: string }[];
beforeEach(() => {
  sent = [];
  Element.prototype.scrollIntoView = () => undefined;
  const store = new Map<string, string>();
  vi.stubGlobal("localStorage", { getItem: (k: string) => store.get(k) ?? null, setItem: (k: string, v: string) => void store.set(k, v) });
  (window as unknown as { aincientChat: unknown }).aincientChat = {
    onboarding: {
      needed: true,
      canConfigure: true,
      providers: [{ id: "openai", label: "OpenAI", auth: "api_key", capabilities: { chat: true } }],
      roles: [{ id: "chat", label: "Chat", pool: "chat" }],
    },
  };
  vi.stubGlobal("fetch", vi.fn(async (url: string, init?: RequestInit) => {
    if (String(url).includes("connect-provider")) sent.push(JSON.parse(String(init!.body)));
    return answer(String(url));
  }));
});
afterEach(() => {
  delete (window as unknown as { aincientChat?: unknown }).aincientChat;
  cleanup();
  vi.unstubAllGlobals();
});
const type = (key: string) => {
  fireEvent.change(document.querySelector<HTMLInputElement>(".ain-wiz__input")!, { target: { value: key } });
  fireEvent.click(screen.getByRole("button", { name: "Connect" }));
};

it("a wrong key is told in the provider's words, and the right one then works", async () => {
  render(<OnboardingWizard />);
  fireEvent.click(screen.getByRole("button", { name: /OpenAI/ }));
  answer = () => new Response(JSON.stringify({ error: "OpenAI does not know this key." }), { status: 422 });
  type("wrong");
  await screen.findByText("OpenAI does not know this key.");

  // Then the server is away for a moment: said too, and what was typed stays.
  answer = () => new Response("", { status: 502 });
  type("right");
  await waitFor(() => expect(screen.queryByText("OpenAI does not know this key.")).toBeNull());
  await waitFor(() => expect(document.querySelector(".ain-wiz__error")?.textContent).toBeTruthy());
  expect(document.querySelector<HTMLInputElement>(".ain-wiz__input")!.value).toBe("right");

  answer = () => new Response(JSON.stringify({ models: { chat: { "openai:x": "X" }, image: {} }, suggested: { chat: "openai:x" } }));
  fireEvent.click(screen.getByRole("button", { name: "Connect" }));
  await waitFor(() => expect(document.querySelector(".ain-wiz__error")).toBeNull());
  await waitFor(() => expect(document.querySelector(".ain-wiz__input")).toBeNull());
  expect(sent.map((s) => s.credential)).toEqual(["wrong", "right", "right"]);
});
