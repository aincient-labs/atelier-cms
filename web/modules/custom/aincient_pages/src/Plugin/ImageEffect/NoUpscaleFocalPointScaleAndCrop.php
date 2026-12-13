<?php

declare(strict_types=1);

namespace Drupal\aincient_pages\Plugin\ImageEffect;

use Drupal\Core\Image\ImageInterface;
use Drupal\focal_point\Plugin\ImageEffect\FocalPointScaleAndCropImageEffect;

/**
 * focal_point's scale-and-crop, honouring the style's own `upscale: false`.
 *
 * Swapped in for `focal_point_scale_and_crop` by
 * aincient_pages_image_effect_info_alter(). Contrib's effect resizes straight to
 * cover the target box and never reads `upscale`, so every Rift 2× variant of a
 * small picture was blown up (a 900 px source asked for 2560 px came out 2560 px
 * and soft). Here, when `upscale` is FALSE and the source is smaller than the
 * box, the box is shrunk — same aspect ratio — until it fits inside the source,
 * and contrib's own resize + focal crop run on that. The picture keeps the
 * shape the section asked for at its own resolution; nothing is enlarged.
 *
 * A style without `upscale`, or with it TRUE, behaves exactly as contrib.
 * Derivatives already on disk are not touched; new ones come out right.
 */
class NoUpscaleFocalPointScaleAndCrop extends FocalPointScaleAndCropImageEffect {

  /**
   * {@inheritdoc}
   */
  public function applyEffect(ImageInterface $image) {
    $box = $this->fittedBox((int) $image->getWidth(), (int) $image->getHeight());
    if ($box === NULL) {
      return parent::applyEffect($image);
    }
    $saved = $this->configuration;
    [$this->configuration['width'], $this->configuration['height']] = $box;
    try {
      return parent::applyEffect($image);
    }
    finally {
      $this->configuration = $saved;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function transformDimensions(array &$dimensions, $uri) {
    $box = $this->fittedBox((int) ($dimensions['width'] ?? 0), (int) ($dimensions['height'] ?? 0));
    if ($box === NULL) {
      parent::transformDimensions($dimensions, $uri);
      return;
    }
    [$dimensions['width'], $dimensions['height']] = $box;
  }

  /**
   * The target box shrunk to fit the source, or NULL when no shrink applies.
   *
   * @return array{0: int, 1: int}|null
   */
  public function fittedBox(int $sourceWidth, int $sourceHeight): ?array {
    if (!array_key_exists('upscale', $this->configuration) || $this->configuration['upscale']) {
      return NULL;
    }
    $width = (int) $this->configuration['width'];
    $height = (int) $this->configuration['height'];
    if ($sourceWidth <= 0 || $sourceHeight <= 0 || $width <= 0 || $height <= 0) {
      return NULL;
    }
    if ($sourceWidth >= $width && $sourceHeight >= $height) {
      return NULL;
    }
    $scale = min($sourceWidth / $width, $sourceHeight / $height);
    return [max(1, (int) floor($width * $scale)), max(1, (int) floor($height * $scale))];
  }

}
