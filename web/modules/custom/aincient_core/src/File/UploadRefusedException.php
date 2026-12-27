<?php

declare(strict_types=1);

namespace Drupal\aincient_core\File;

/**
 * An upload is not taken; the message is for people. Any other exception on the
 * way is a fault of ours, and its message is for the log.
 */
class UploadRefusedException extends \RuntimeException {}
