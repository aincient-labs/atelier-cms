<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy;

/**
 * What a valid document of one kind is, and how a change is applied to it
 * (docs/shared-drafts.md, layer 2). Knows no draft versions, and of
 * who asks only whether a machine sends: the kind may hold it to stricter
 * rules. It may read the target as saved now, where its rules depend on it.
 */
interface WorkingCopyContentInterface {

  /**
   * The formats the kind's documents are and were stored in (0649). A draft in
   * an older one is brought to the last when it is first touched.
   */
  public function formats(): WorkingCopyFormats;

  /**
   * Apply a batch of ops to a document, in order. All or nothing.
   *
   * Checks every op against the target's grammar as it is now (for pages the
   * kind's catalog with the site's restrictions): this is processing's
   * "still valid?", so no batch is trusted for having been valid before.
   *
   * @param array<int, array> $ops
   *   The ops, in order, as the target's grammar defines them.
   * @param bool $machine
   *   Whether an agent sends them: the target may hold it to stricter rules.
   */
  public function apply(WorkingCopyTarget $target, array $document, array $ops, bool $machine = FALSE): WorkingCopyApplyResult;

  /**
   * The ops as they are kept, one for one: each names what it changed by its
   * id, so it can still be told who changed what when the document it was typed
   * on is gone.
   *
   * @param array $typed
   *   The document the ops were typed on.
   * @param array $was
   *   The document they went into.
   * @param array $now
   *   What they made of it.
   */
  public function named(array $ops, array $typed, array $was, array $now): array;

  /**
   * Clamp a document to the target's grammar, and to what the target takes
   * from elsewhere (the layout of a translation that follows its source).
   *
   * @param array|null $like
   *   A document to take that from instead of the target as saved now: for an
   *   edit, the draft it goes into. The target may have moved on since.
   */
  public function validate(WorkingCopyTarget $target, array $document, ?array $like = NULL): array;

  /**
   * What $after says that $before did not, for a person to read and copy: the
   * field in the studio's words and its text ('' where text was only removed).
   *
   * @return list<array{label: string, text: string}>
   */
  public function describe(array $before, array $after): array;

  /**
   * Whether the value at $path is a long text, of which two people may change
   * different paragraphs at the same time (0651).
   *
   * @param string $path
   *   As {@see WorkingCopyPatch} writes it.
   */
  public function isLongText(string $path): bool;

  /**
   * The path of the value that says what the one at $path means, or NULL: a
   * section's text is written for its component. Did somebody change that one,
   * a change at $path does not fit any more.
   */
  public function writtenFor(string $path): ?string;

  /**
   * What people call the field at $path of $document, in the words of its form,
   * or NULL when it is no single field.
   */
  public function fieldName(array $document, string $path): ?string;

  /**
   * A stored document as an editor works with it. Documents are stored so
   * that a site setting changed later does not change what they say (a page
   * names its components in full); editors use the names of today.
   */
  public function present(array $document): array;

}
