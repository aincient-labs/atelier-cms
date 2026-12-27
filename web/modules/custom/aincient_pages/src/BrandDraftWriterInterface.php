<?php

declare(strict_types=1);

namespace Drupal\aincient_pages;

/**
 * Writes what the brand assistant changed into the brand's shared draft.
 *
 * The Brand studio's module has it; without that module there is no draft.
 */
interface BrandDraftWriterInterface {

  /**
   * Write one validated change as the assistant of the current user.
   *
   * @param int $draft
   *   The draft the person has open.
   * @param int|null $seen
   *   Its version when the turn began, or after the turn's last write.
   * @param array{tokens: array<string, string>, fonts: list<string>, reset: bool} $changes
   *   {@see BrandPreviewApplier::changes()}; tokens by CSS variable.
   *
   * @return array{version: int|null, written: array{draft: int, changes: list<string>, kept: list<string>, refused: list<array>, stopped: array|null}, said: string}
   *   `changes`: the labels of what is in the draft now; `kept`: what a reset
   *   left alone because other people changed it; `said`: what to tell the
   *   agent when not all of it went in, or ''.
   */
  public function write(int $draft, ?int $seen, array $changes): array;

}
