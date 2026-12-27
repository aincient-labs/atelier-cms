// @vitest-environment jsdom
import { expect, it, vi } from "vitest";

it("C2: an answer to a card that is given up without a word opens the card again", async () => {
  vi.stubGlobal("fetch", vi.fn((_: string, init?: RequestInit) => new Promise((_r, no) => init?.signal?.addEventListener("abort", () => no(new DOMException("x", "AbortError"))))));
  const { makeHttpAdapter } = await import("./adapter");
  const { stageInterruptAnswer, useAnswer } = await import("./interrupt-state");
  const { isTending } = await import("./turn-pickup");
  const { renderHook, act } = await import("@testing-library/react");
  const { result } = renderHook(() => useAnswer("u1"));
  act(() => stageInterruptAnswer("thr_c", { uuid: "u1", response: true, number: "n1" }, { label: "Approve", declined: false }));
  expect(result.current).toMatchObject({ state: "sending" });
  const cut = new AbortController();
  const run = makeHttpAdapter(async () => "thr_c").run({ messages: [], abortSignal: cut.signal } as never) as AsyncGenerator;
  const over = (async () => { for await (const _ of run); })();
  await new Promise((r) => setTimeout(r, 10));
  await act(async () => {
    cut.abort();
    await over;
  });
  expect(result.current).toMatchObject({ state: "back", reason: expect.stringContaining("don’t know") });
  expect(isTending("thr_c")).toBe(true);
});
