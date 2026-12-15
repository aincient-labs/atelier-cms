import type { ReactNode } from "react";
import { Field, RadioCard, Select } from "@console/kit";
import {
  humanizeName,
  kindPick,
  pairKindIds,
  pairMode,
  pairView,
  PAIR_PER_KIND,
  setPairKindPick,
  setPairMode,
  type ConstraintDraft,
  type PairDraft,
  type PairEntry,
  type ScopeInfo,
} from "./constraint-model";

/**
 * "Same-name components" (release B, D-03): one block per short name that a
 * built-in and a pack both ship. The owner picks which one the site renders —
 * the pack's everywhere, Atelier's everywhere, or one per page type. The choice
 * is staged in the site draft and goes out with Publish (the kind lists first,
 * then the site's `pairs`). Rendered only when the site has a pair.
 */

/**
 * The slot for Track 4's "N pages use X — Swap all". It renders nothing today;
 * the section passes it the pair and its staged choice, and a later change
 * fills `PairSection`'s `swapSlot` prop (or replaces this body) with the
 * count and the Swap all action. Pages that already use the other one keep
 * it until then.
 */
export function PairSwapSlot(_props: { pair: PairEntry; view: PairDraft }): ReactNode {
  return null;
}

/** How the owner hears whose it is: "Atelier" for the built-in, else the pack's name. */
function whose(o: { provider: string; label: string }): string {
  return o.provider === "atelier" ? "Atelier" : o.label;
}

function PairBlock({ pair, draft, scopes, onDraft, swapSlot }: {
  pair: PairEntry;
  draft: ConstraintDraft;
  scopes: ScopeInfo[];
  onDraft: (next: ConstraintDraft) => void;
  swapSlot: (props: { pair: PairEntry; view: PairDraft }) => ReactNode;
}) {
  const view = pairView(draft, pair);
  const mode = pairMode(view);
  const label = humanizeName(pair.name);
  const radio = `ain-components-pair-${pair.name}`;
  const kinds = pairKindIds(pair, scopes);
  const kindLabel = (id: string) => scopes.find((s) => s.id === id)?.label ?? id;
  const names = pair.options.map(whose);
  return (
    <section className="ain-components__pair" aria-labelledby={`${radio}-title`} data-ain-pair={pair.name}>
      <h4 id={`${radio}-title`} className="ain-components__pairtitle">{label}</h4>
      <p className="ain-components__hint">
        Two components share this name: {names.join(" and ")}. Choose which one pages get.
        {!pair.chosen && !draft.pairs?.[pair.name] && ` Not chosen yet — the site uses ${whose(pair.options.find((o) => o.id === pair.use) ?? pair.options[0])} for now.`}
      </p>
      <fieldset className="ain-components__regime">
        <legend className="ain-sr-only">Which {label} to use</legend>
        {pair.options.map((o) => (
          <RadioCard
            key={o.id}
            name={radio}
            label={`Use ${whose(o)}’s everywhere`}
            hint={!pair.chosen && o.id === pair.use && !draft.pairs?.[pair.name] ? "This is the default." : undefined}
            checked={mode === o.id}
            onChange={() => onDraft(setPairMode(draft, pair, o.id))}
          />
        ))}
        <RadioCard
          name={radio}
          label="Choose per page kind"
          hint="Each page kind gets the one you pick below."
          checked={mode === PAIR_PER_KIND}
          onChange={() => onDraft(setPairMode(draft, pair, PAIR_PER_KIND))}
        />
      </fieldset>
      {mode === PAIR_PER_KIND && (
        <div className="ain-components__pairkinds">
          {kinds.length === 0 && <p className="ain-components__hint">No page kind offers {label}.</p>}
          {kinds.map((kind) => (
            <Field key={kind} label={kindLabel(kind)}>
              <Select
                value={kindPick(view, kind)}
                onChange={(e) => onDraft(setPairKindPick(draft, pair, kind, e.target.value))}
              >
                {pair.options.map((o) => (
                  <option key={o.id} value={o.id}>{whose(o)}</option>
                ))}
              </Select>
            </Field>
          ))}
        </div>
      )}
      {swapSlot({ pair, view })}
    </section>
  );
}

export function PairSection({ pairs, draft, scopes, onDraft, swapSlot = PairSwapSlot }: {
  pairs: PairEntry[] | undefined;
  draft: ConstraintDraft;
  scopes: ScopeInfo[];
  onDraft: (next: ConstraintDraft) => void;
  swapSlot?: (props: { pair: PairEntry; view: PairDraft }) => ReactNode;
}) {
  if (!pairs || pairs.length === 0) return null;
  return (
    <>
      {pairs.map((pair) => (
        <PairBlock key={pair.name} pair={pair} draft={draft} scopes={scopes} onDraft={onDraft} swapSlot={swapSlot} />
      ))}
    </>
  );
}
