/**
 * Duplicate one section of a page draft (atelier-cms#54): a deep copy of its
 * props lands right under the original with a new slot id.
 *
 * The copy drops `anchor`: two sections answering one `#slug` would make every
 * in-page link to it ambiguous, so the original keeps it and the copy can get
 * its own in Appearance. Pure: returns a NEW array; an out-of-range index
 * returns `sections` itself so the caller can skip the commit.
 */
export interface DuplicableSection {
  id?: string;
  component: string;
  props: Record<string, unknown>;
}

export function duplicateSection<T extends DuplicableSection>(
  sections: readonly T[],
  index: number,
  newId: string,
): T[] {
  if (!Number.isInteger(index) || index < 0 || index >= sections.length) return sections as T[];
  const original = sections[index];
  const props = structuredClone(original.props ?? {});
  delete props.anchor;
  const copy = { ...structuredClone(original), id: newId, props } as T;
  return [...sections.slice(0, index + 1), copy, ...sections.slice(index + 1)];
}
