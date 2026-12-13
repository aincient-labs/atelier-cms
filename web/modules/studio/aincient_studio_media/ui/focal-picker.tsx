import type { KeyboardEvent, PointerEvent } from "react";
import { Button, RotateCcwIcon } from "@console/kit";

export type Focal = { x: number; y: number };

const CENTRE: Focal = { x: 50, y: 50 };
const clamp = (v: number) => Math.max(0, Math.min(100, Math.round(v)));

/**
 * Where the picture's subject is: the point every cropped rendition keeps in frame.
 *
 * Click (or drag) on the picture to place it; with the picture focused, arrow
 * keys move it 5% (Shift: 1%). "Centre" puts it back to 50/50, focal_point's own
 * default. The value is the rail's form state — saved with the name and alt text.
 */
export function FocalPicker({
  src,
  value,
  onChange,
}: {
  src: string;
  value: Focal;
  onChange: (next: Focal) => void;
}) {
  const place = (e: PointerEvent<HTMLDivElement>) => {
    const box = e.currentTarget.getBoundingClientRect();
    if (box.width === 0 || box.height === 0) return;
    onChange({
      x: clamp(((e.clientX - box.left) / box.width) * 100),
      y: clamp(((e.clientY - box.top) / box.height) * 100),
    });
  };

  const onKey = (e: KeyboardEvent<HTMLDivElement>) => {
    const step = e.shiftKey ? 1 : 5;
    const moves: Record<string, Focal> = {
      ArrowLeft: { x: value.x - step, y: value.y },
      ArrowRight: { x: value.x + step, y: value.y },
      ArrowUp: { x: value.x, y: value.y - step },
      ArrowDown: { x: value.x, y: value.y + step },
    };
    const next = moves[e.key];
    if (!next) return;
    e.preventDefault();
    onChange({ x: clamp(next.x), y: clamp(next.y) });
  };

  const isCentre = value.x === CENTRE.x && value.y === CENTRE.y;

  return (
    <div className="ain-field ain-media-focal">
      <span className="ain-field__label" id="ain-focal-label">Focus point</span>
      <div
        className="ain-media-focal__stage"
        role="slider"
        tabIndex={0}
        aria-labelledby="ain-focal-label"
        aria-valuetext={`${value.x}% from the left, ${value.y}% from the top`}
        aria-valuenow={value.x}
        aria-valuemin={0}
        aria-valuemax={100}
        data-testid="focal-stage"
        onPointerDown={(e) => {
          e.currentTarget.setPointerCapture(e.pointerId);
          place(e);
        }}
        onPointerMove={(e) => {
          if (e.currentTarget.hasPointerCapture(e.pointerId)) place(e);
        }}
        onKeyDown={onKey}
      >
        <img className="ain-media-focal__img" src={src} alt="" draggable={false} />
        <span
          className="ain-media-focal__mark"
          aria-hidden="true"
          style={{ left: `${value.x}%`, top: `${value.y}%` }}
        />
      </div>
      <div className="ain-media-focal__foot">
        <span className="ain-field__hint">
          Click the subject. Cropped versions of this picture keep it in frame on every page.
        </span>
        <Button
          type="button"
          onClick={() => onChange(CENTRE)}
          disabled={isCentre}
          title="Put the focus point back in the centre"
        >
          <RotateCcwIcon />
          Centre
        </Button>
      </div>
    </div>
  );
}
