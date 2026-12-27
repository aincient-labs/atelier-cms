<?php

declare(strict_types=1);

namespace Drupal\aincient_core\WorkingCopy\Engine;

use Drupal\aincient_core\WorkingCopy\WorkingCopyLifecycleInterface;

/**
 * A draft was asked for of a document that was never written (0633). The message
 * is its kind's own ({@see WorkingCopyLifecycleInterface::explain()}).
 */
final class DraftNotWrittenException extends \RuntimeException {}
