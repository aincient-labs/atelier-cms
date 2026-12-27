<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy;

/**
 * One kind of document that can have shared drafts ('page'): its content
 * rules, its lifecycle and who may draft it, each its own service.
 *
 * Tag the service `aincient_core.working_copy_kind`; {@see WorkingCopyKinds}
 * collects it.
 */
final class WorkingCopyKind {

  public function __construct(
    public readonly string $name,
    public readonly WorkingCopyContentInterface $content,
    public readonly WorkingCopyLifecycleInterface $lifecycle,
    public readonly WorkingCopyAccessInterface $access,
  ) {}

}
