import { caretIn } from "./draft-text";

/**
 * A change from outside never disturbs the field somebody types in (0651): the
 * caret and the scroll position stay with the words they were at, and nothing
 * is taken in while a character is being composed.
 */

type TextField = HTMLInputElement | HTMLTextAreaElement;

/** The focused field, when it is one with a caret. */
function field(): TextField | null {
  const el = document.activeElement;
  // Not every input has one: an email or number field says null, or throws.
  return el instanceof HTMLTextAreaElement || (el instanceof HTMLInputElement && ["text", "search", "url", "tel", ""].includes(el.type)) ? el : null;
}

/** Show a change from outside. React puts the caret behind the last character
 *  of a field whose value it replaces; it goes back to its words, before the
 *  next key can arrive. */
export function keepingCaret(show: () => void): void {
  const el = field();
  if (!el) return show();
  const [value, start, end, direction, top, left] = [el.value, el.selectionStart ?? 0, el.selectionEnd ?? 0, el.selectionDirection, el.scrollTop, el.scrollLeft];
  let done = false;
  const back = (): void => {
    if (done || document.activeElement !== el || el.value === value) return;
    done = true;
    el.setSelectionRange(caretIn(value, el.value, start).at, caretIn(value, el.value, end).at, direction ?? undefined);
    [el.scrollTop, el.scrollLeft] = [top, left];
  };
  // The next key moves it itself.
  const typed = (): void => void (done = true);
  el.addEventListener("input", typed);
  show();
  // Asked after React asked for its own, so it runs after the render. A field
  // that takes its value over in an effect has it by the next frame.
  queueMicrotask(back);
  requestAnimationFrame(() => {
    el.removeEventListener("input", typed);
    back();
  });
}

let composing: EventTarget | null = null;
let ended: (() => void)[] = [];
const over = (): void => {
  composing = null;
  // The last character reaches the page with the event after this one.
  setTimeout(() => {
    if (composing) return;
    const waiting = ended;
    ended = [];
    waiting.forEach((go) => go());
  });
};
if (typeof document !== "undefined") {
  document.addEventListener("compositionstart", (e) => (composing = e.target), true);
  document.addEventListener("compositionend", over, true);
  // A field that goes away in the middle never says that it ended.
  document.addEventListener("focusout", (e) => e.target === composing && over(), true);
}

/** Resolves once no character is being composed (Japanese, dead keys, a
 *  phone's keyboard): replacing the text then would break it off. */
export function composed(): Promise<void> {
  if (composing instanceof Node && !composing.isConnected) over();
  return composing ? new Promise((resolve) => ended.push(resolve)) : Promise.resolve();
}
