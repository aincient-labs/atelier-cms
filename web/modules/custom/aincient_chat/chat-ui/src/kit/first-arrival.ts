import { useEffect, useLayoutEffect, useRef, useState } from "react";

/**
 * True for the moment a list's rows first arrive — from its loading state to
 * real rows — and never again while the list stays mounted (0579, brand.md §4:
 * staggering is for first arrivals only; refiltering, searching or paging
 * shows rows at once, because "often means quiet").
 *
 * Put the result on the list as `data-arrive`; the kit CSS
 * (`.ain-browser__list[data-arrive] > li`) staggers the first six rows by
 * --ain-motion-stagger and the rest arrive with the sixth. The flag clears
 * after ARRIVAL_MS, so rows that a later filter swaps in do not animate.
 *
 * Set in a layout effect so the flag is on before the rows are first painted
 * (a plain effect would paint them once, then hide and replay them).
 */
export const ARRIVAL_MS = 600; // 5 × stagger (40ms) + m (240ms), with room to finish

export function useFirstArrival(ready: boolean): boolean {
  const seen = useRef(false);
  const [arriving, setArriving] = useState(false);

  useLayoutEffect(() => {
    if (!ready || seen.current) return;
    seen.current = true;
    setArriving(true);
  }, [ready]);

  useEffect(() => {
    if (!arriving) return;
    const t = window.setTimeout(() => setArriving(false), ARRIVAL_MS);
    return () => window.clearTimeout(t);
  }, [arriving]);

  return arriving;
}
