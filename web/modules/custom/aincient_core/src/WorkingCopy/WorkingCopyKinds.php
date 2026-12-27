<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy;

/**
 * Every kind of document that can have drafts, by name, collected from the
 * container by tag.
 */
final class WorkingCopyKinds {

  /**
   * @var array<string, \Drupal\aincient_core\WorkingCopy\WorkingCopyKind>
   */
  private ?array $kinds = NULL;

  /**
   * @param iterable<\Drupal\aincient_core\WorkingCopy\WorkingCopyKind> $services
   *   The tagged `aincient_core.working_copy_kind` services. Not touched
   *   here: a kind's own services may need the engine's.
   */
  public function __construct(private readonly iterable $services) {}

  /**
   * The kind of that name, or NULL when no module serves it.
   */
  public function get(string $kind): ?WorkingCopyKind {
    return $this->all()[$kind] ?? NULL;
  }

  /**
   * Every kind, by name.
   *
   * @return array<string, \Drupal\aincient_core\WorkingCopy\WorkingCopyKind>
   *
   * @throws \LogicException
   *   When two services serve the same kind: one would silently win.
   */
  public function all(): array {
    if ($this->kinds === NULL) {
      $kinds = [];
      foreach ($this->services as $kind) {
        if (isset($kinds[$kind->name])) {
          throw new \LogicException(sprintf('Two services serve the kind "%s".', $kind->name));
        }
        $kinds[$kind->name] = $kind;
      }
      $this->kinds = $kinds;
    }
    return $this->kinds;
  }

  /**
   * The served kinds.
   *
   * @return list<string>
   */
  public function kinds(): array {
    return array_keys($this->all());
  }

}
