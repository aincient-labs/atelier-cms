import { useState } from "react";
import { Button, TextInput } from "@console/kit";
import { SYMBOLS } from "./symbols";

/** One symbol: picked from a grid, or typed. Goes inside a kit `Field`. */
export function IconControl({ value, onChange, disabled }: { value: unknown; onChange: (value: string) => void; disabled?: boolean }) {
  const [open, setOpen] = useState(false);
  const symbol = String(value ?? "");
  return (
    <>
      <div className="ain-content-symbols">
        <TextInput className="ain-content-symbols__box" value={symbol} spellCheck={false} disabled={disabled} onChange={(e) => onChange(e.target.value)} />
        <Button size="sm" variant="secondary" aria-expanded={open} disabled={disabled} onClick={() => setOpen(!open)}>
          {open ? "Close" : "Choose"}
        </Button>
        {symbol !== "" && (
          <Button size="sm" variant="secondary" disabled={disabled} onClick={() => onChange("")}>
            Remove
          </Button>
        )}
      </div>
      {open && (
        <div className="ain-content-symbols__grid" role="group" aria-label="Symbols">
          {SYMBOLS.map(([glyph, name]) => (
            <button
              key={glyph}
              type="button"
              className="ain-btn ain-content-symbols__symbol"
              aria-label={name}
              title={name}
              aria-pressed={glyph === symbol}
              onClick={() => {
                onChange(glyph);
                setOpen(false);
              }}
            >
              {glyph}
            </button>
          ))}
        </div>
      )}
    </>
  );
}
