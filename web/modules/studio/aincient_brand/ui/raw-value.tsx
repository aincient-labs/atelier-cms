import { useLayoutEffect, useRef, useState, type CSSProperties } from "react";
import { brandNotTaken } from "@console/sdk";

/** A value typed by hand. It counts when the field is left or on Enter: half a
 *  colour is none, and the shared draft would refuse it while the person types.
 *  `value` is the token's own; one that points at another token is not `shown`. */
export function RawValue({ value, shown = value, onDone, ...input }: { value: string; shown?: string; placeholder: string; style?: CSSProperties; onDone: (text: string) => void }) {
  const [typed, setTyped] = useState<{ text: string; from: string; shown: string } | null>(null);
  const last = useRef({ typed, value, onDone });
  last.current = { typed, value, onDone };
  const done = () => {
    const { typed: mine, value: now, onDone: tell } = last.current;
    last.current.typed = null;
    if (!mine || mine.text === mine.shown || mine.text === now) return;
    // It changed while this was typed, by whoever: that stays.
    if (now !== mine.from) brandNotTaken("This value changed while you typed, so your text was not used.", mine.text);
    else tell(mine.text);
  };
  // A popover or a studio that closes takes the field away without leaving it.
  // A layout effect, for those are cleaned up before the studio leaves the draft.
  useLayoutEffect(() => done, []);
  const leave = () => {
    done();
    setTyped(null);
  };
  return (
    <input
      type="text"
      className="ain-field__input"
      spellCheck={false}
      {...input}
      value={typed?.text ?? shown}
      onChange={(e) => setTyped({ text: e.target.value, from: typed?.from ?? value, shown: typed?.shown ?? shown })}
      onBlur={leave}
      onKeyDown={(e) => e.key === "Enter" && leave()}
    />
  );
}
