// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, renderHook } from "@testing-library/react";
import {
  LEAVE_TIMEOUT_MS,
  clearThreadLeaving,
  markThreadLeaving,
  switchMoves,
  threadLeaving,
  useThreadLeaving,
} from "./thread-leave";

afterEach(() => {
  cleanup();
  clearThreadLeaving();
  vi.useRealTimers();
});

describe("switchMoves", () => {
  const open = { id: "__LOCAL_1", remoteId: "thr_a", status: "regular" };
  const fresh = { id: "__LOCAL_2", remoteId: undefined, status: "new" };

  it("moves to another thread, or from a used thread to a fresh one", () => {
    expect(switchMoves(open, "thr_b")).toBe(true);
    expect(switchMoves(open, null)).toBe(true);
    expect(switchMoves(fresh, "thr_a")).toBe(true);
  });

  it("stays put for the open thread (either id) and for fresh → fresh", () => {
    expect(switchMoves(open, "thr_a")).toBe(false);
    expect(switchMoves(open, "__LOCAL_1")).toBe(false);
    expect(switchMoves(fresh, null)).toBe(false);
  });
});

describe("useThreadLeaving", () => {
  it("is true while the runtime still shows the marked thread, then clears", () => {
    const { result, rerender } = renderHook(({ id }) => useThreadLeaving(id), {
      initialProps: { id: "__LOCAL_1" },
    });
    expect(result.current).toBe(false);
    act(() => markThreadLeaving("__LOCAL_1"));
    expect(result.current).toBe(true);
    rerender({ id: "__LOCAL_2" });
    expect(result.current).toBe(false);
    expect(threadLeaving()).toBeNull();
  });

  it("never stays blank: a switch that never lands times out", () => {
    vi.useFakeTimers();
    const { result } = renderHook(() => useThreadLeaving("__LOCAL_1"));
    act(() => markThreadLeaving("__LOCAL_1"));
    expect(result.current).toBe(true);
    act(() => vi.advanceTimersByTime(LEAVE_TIMEOUT_MS));
    expect(result.current).toBe(false);
  });
});
