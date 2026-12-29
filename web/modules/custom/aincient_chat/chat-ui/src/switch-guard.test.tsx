// @vitest-environment jsdom
import { renderHook } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import { closeMedia, showMedia, type MediaDetail } from "./media-state";
import { SwitchGuardContext, useGuardedNewChat } from "./switch-guard";

const asked = vi.fn();
const newChat = () => {
  const go = vi.fn();
  const { result } = renderHook(useGuardedNewChat, { wrapper: ({ children }) => <SwitchGuardContext.Provider value={asked}>{children}</SwitchGuardContext.Provider> });
  result.current(go);
  return go;
};
afterEach(() => {
  closeMedia();
  asked.mockClear();
});

it("a new conversation about the open picture keeps what is typed, so it does not ask", () => {
  showMedia({ id: "7", name: "Harbour", alt: "" } as MediaDetail);
  expect(newChat()).toHaveBeenCalledOnce();
  expect(asked).not.toHaveBeenCalled();
});

it("a page that was never saved would be lost, so it asks", () => {
  expect(newChat()).not.toHaveBeenCalled();
  expect(asked).toHaveBeenCalledOnce();
});
