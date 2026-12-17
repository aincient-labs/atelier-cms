// @vitest-environment jsdom
import { act, renderHook } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { ARRIVAL_MS, useFirstArrival } from "./first-arrival";

describe("useFirstArrival (0579: stagger on first arrival only)", () => {
  beforeEach(() => vi.useFakeTimers());
  afterEach(() => vi.useRealTimers());

  it("is off while the list is still loading", () => {
    const { result } = renderHook(() => useFirstArrival(false));
    expect(result.current).toBe(false);
  });

  it("is on the moment rows first arrive, then clears", () => {
    const { result, rerender } = renderHook(({ ready }) => useFirstArrival(ready), { initialProps: { ready: false } });
    rerender({ ready: true });
    expect(result.current).toBe(true);
    act(() => vi.advanceTimersByTime(ARRIVAL_MS));
    expect(result.current).toBe(false);
  });

  it("never comes back for a refilter, an empty result or a second load", () => {
    const { result, rerender } = renderHook(({ ready }) => useFirstArrival(ready), { initialProps: { ready: false } });
    rerender({ ready: true });
    act(() => vi.advanceTimersByTime(ARRIVAL_MS));
    rerender({ ready: false });
    rerender({ ready: true });
    expect(result.current).toBe(false);
  });
});
