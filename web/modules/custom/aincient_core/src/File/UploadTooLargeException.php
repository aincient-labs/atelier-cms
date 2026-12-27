<?php

declare(strict_types=1);

namespace Drupal\aincient_core\File;

/**
 * An upload is over a size limit; the message is for people and names the limit.
 */
final class UploadTooLargeException extends UploadRefusedException {}
