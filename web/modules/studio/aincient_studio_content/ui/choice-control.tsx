import { SegmentedControl } from "@console/kit";

/** One choice of a menu, in words; `color` is the background it gives. */
export type Choice = { value: string; label: string; color?: string };

/** The rail fits this many letters on one line of buttons. */
const MAX_LETTERS = 26;

/** Whether a menu is short enough to show all its choices as buttons. */
export function fitsButtons(choices: Choice[]): boolean {
  return choices.length >= 2 && choices.length <= 4 && choices.reduce((n, c) => n + c.label.length, 0) <= MAX_LETTERS;
}

type Props = { label: string; choices: Choice[]; value: string; onChange: (value: string) => void; disabled?: boolean };

/** Two to four short choices, all in sight. */
export function ChoiceButtons({ label, choices, value, onChange, disabled }: Props) {
  return (
    <SegmentedControl
      label={label}
      value={value}
      onChange={onChange}
      options={choices.map((c) => ({ ...c, disabled }))}
    />
  );
}

/** Backgrounds as they look on this site: a colour and its name. */
export function SwatchButtons({ label, choices, value, onChange, disabled }: Props) {
  return (
    <div className="ain-content-swatches" role="group" aria-label={label}>
      {choices.map((c) => (
        <button
          key={c.value}
          type="button"
          className="ain-btn ain-content-swatches__btn"
          aria-pressed={c.value === value}
          disabled={disabled}
          onClick={() => onChange(c.value)}
        >
          <span className="ain-content-swatches__color" data-none={c.color ? undefined : true} style={{ background: c.color }} aria-hidden="true" />
          {c.label}
        </button>
      ))}
    </div>
  );
}
