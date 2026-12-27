import { useRef, useState, type KeyboardEvent } from "react";
import { BoldIcon, IconButton, ItalicIcon, LinkIcon, TextInput, Textarea } from "@console/kit";
import { formatEdit, type Format } from "./format-text";
import { IconControl } from "./icon-control";
import { boxNumber } from "./row-fields";

/** How a field looks to people (the server's FieldTable, DECISIONS 0667). */
export type FieldText = {
  label: string;
  /** `line` = one line of writing; `raw` = one line that is not language (a slug,
   *  a price); `multiline` = a box that grows; `markdown` = Markdown source; `number` = a whole number;
   *  `icon` = one symbol. */
  control?: string;
  /** One line under the field. */
  help?: string;
  /** A menu's choices in words, by value. */
  options?: Record<string, string>;
  /** Bounds of a `number`. */
  min?: number;
  max?: number;
  /** A `number` that need not be whole. */
  decimal?: boolean;
  /** What an unset menu comes out as. */
  default?: string;
};

/** The text box a field asks for. Goes inside a kit `Field`, which names it. */
export function TextControl({
  control = "line",
  value,
  onChange,
  disabled,
  min,
  max,
  decimal,
  plain = false,
}: {
  control?: string;
  value: unknown;
  onChange: (value: string | number) => void;
  disabled?: boolean;
  min?: number;
  max?: number;
  decimal?: boolean;
  /** Lines that are not Markdown (one item per line): no format buttons. */
  plain?: boolean;
}) {
  const props = {
    value: String(value ?? ""),
    onChange: (e: { target: { value: string } }) => onChange(e.target.value),
    disabled,
  };
  if (control === "number") {
    return <NumberBox value={value} onChange={onChange} disabled={disabled} min={min} max={max} decimal={decimal} />;
  }
  if (control === "markdown") return <Textarea mono rows={8} spellCheck={false} {...props} />;
  if (control === "icon") return <IconControl value={value} onChange={onChange} disabled={disabled} />;
  if (control === "multiline") {
    return plain ? <Textarea grow rows={3} spellCheck {...props} /> : <FormattedBox value={props.value} onChange={onChange} disabled={disabled} />;
  }
  return <TextInput spellCheck={control !== "raw"} {...props} />;
}

/** A number box. It keeps what is typed: on the way to 150 stands 1, which may
 *  be too small. Limits hold when the box is left, and it says so. */
function NumberBox({ value, onChange, disabled, min, max, decimal }: { value: unknown; onChange: (value: string | number) => void; disabled?: boolean; min?: number; max?: number; decimal?: boolean }) {
  const [typed, setTyped] = useState<string | null>(null);
  const [note, setNote] = useState("");
  const stored = String(value ?? "");
  const leave = () => {
    if (typed === null) return;
    const kept = boxNumber(typed, min, max, decimal);
    setTyped(null);
    if (String(kept) !== stored) onChange(kept);
    if (kept === "" || kept === Number(typed)) return;
    setNote(max !== undefined && Number(typed) > max ? `At most ${max}, so it is ${kept} now.` : min !== undefined && Number(typed) < min ? `At least ${min}, so it is ${kept} now.` : `A whole number, so it is ${kept} now.`);
  };
  const says = typed === null && stored !== "" && Number.isNaN(Number(stored)) ? `“${stored}” is not a number, so the page leaves it out.` : note;
  return (
    <>
      <TextInput
        value={typed ?? stored}
        disabled={disabled}
        type="number"
        inputMode={decimal ? "decimal" : "numeric"}
        min={min}
        max={max}
        step={decimal ? "any" : 1}
        onChange={(e) => {
          setTyped(e.target.value);
          setNote("");
          const now = boxNumber(e.target.value, min, max, decimal);
          if (now === "" ? e.target.value === "" : now === Number(e.target.value)) onChange(now);
        }}
        onBlur={leave}
        onKeyDown={(e) => e.key === "Enter" && leave()}
      />
      <span className="ain-field__hint" role="status">
        {says}
      </span>
    </>
  );
}

const FORMATS: { format: Format; label: string; key?: string; Icon: typeof BoldIcon }[] = [
  { format: "bold", label: "Bold", key: "b", Icon: BoldIcon },
  { format: "italic", label: "Italic", key: "i", Icon: ItalicIcon },
  { format: "link", label: "Link", Icon: LinkIcon },
];

/** A growing box with bold, italic and link buttons. They write the Markdown
 *  the page shows; Ctrl/⌘ B and I do the same. */
function FormattedBox({ value, onChange, disabled }: { value: string; onChange: (value: string) => void; disabled?: boolean }) {
  const box = useRef<HTMLTextAreaElement>(null);
  const apply = (format: Format) => {
    const el = box.current;
    if (!el || disabled) return;
    const edit = formatEdit(el.value, el.selectionStart, el.selectionEnd, format);
    el.focus();
    el.setSelectionRange(edit.from, edit.to);
    // Typed in, so the browser's undo takes it back; React hears it as typing.
    if (!document.execCommand?.("insertText", false, edit.insert)) {
      onChange(el.value.slice(0, edit.from) + edit.insert + el.value.slice(edit.to));
    }
    requestAnimationFrame(() => el.setSelectionRange(edit.selectFrom, edit.selectTo));
  };
  // One Tab stop for the three; the arrow keys go between them.
  const step = (e: KeyboardEvent<HTMLElement>) => {
    const by = e.key === "ArrowRight" ? 1 : e.key === "ArrowLeft" ? -1 : 0;
    if (by === 0) return;
    e.preventDefault();
    const all = [...e.currentTarget.querySelectorAll("button")];
    all[(all.indexOf(e.target as HTMLButtonElement) + by + all.length) % all.length]?.focus();
  };
  return (
    <div className="ain-content-format">
      <div className="ain-content-format__bar" role="toolbar" aria-label="Format" onKeyDown={step}>
        {FORMATS.map(({ format, label, Icon }, i) => (
          <IconButton
            key={format}
            label={label}
            tabIndex={i === 0 ? 0 : -1}
            className="ain-content-format__btn"
            disabled={disabled}
            // Keep the selection in the box.
            onMouseDown={(e) => e.preventDefault()}
            onClick={() => apply(format)}
          >
            <Icon />
          </IconButton>
        ))}
      </div>
      <Textarea
        ref={box}
        grow
        rows={3}
        spellCheck
        value={value}
        disabled={disabled}
        onChange={(e) => onChange(e.target.value)}
        onKeyDown={(e) => {
          const hit = (e.metaKey || e.ctrlKey) && !e.altKey && !e.shiftKey && FORMATS.find((f) => f.key === e.key.toLowerCase());
          if (!hit) return;
          e.preventDefault();
          apply(hit.format);
        }}
      />
    </div>
  );
}
