<?php

namespace Drupal\aincient_pages\Plugin\RiftBuilder;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\media\MediaInterface;
use Drupal\rift\Attribute\RiftBuilder;
use Drupal\rift\DTO\PictureConfig;
use Drupal\rift\Html\ElementBase;
use Drupal\rift\Html\PictureElement;
use Drupal\rift\Html\SourceElement;
use Drupal\rift\Plugin\RiftBuilder\DefaultBuilder;
use Drupal\rift\RiftMediaSourceInterface;
use Drupal\rift\RiftSourceInterface;

/**
 * The default builder + img-scoped attribute relocation (the LCP seam).
 *
 * Rift places a view mode's custom `attributes` on the <picture> element, but
 * `loading` / `fetchpriority` / `decoding` are only read by browsers on the
 * <img> itself — on <picture> they are inert. This builder is the default in
 * every way except that it moves those img-scoped attributes onto the inner
 * <img>, so the page renderer's LCP hints (`fetchpriority="high"` on the
 * page's first image-bearing section, `loading="lazy"` below the fold — see
 * PageSpikeController::$lcpImagePending) reach the element the browser reads.
 *
 * Two more fixes ride here (image fit, DECISIONS 0551/0552):
 * - A `px` size (`xl:976px`) reaches the `sizes` attribute without its unit
 *   (rift trims "px"), so the unit is put back. Browsers ignore `sizes` next
 *   to the 1x/2x srcset rift emits, so this only keeps the markup valid.
 * - The picture carries the original image width as `--ain-natural-w`. Rift
 *   never upscales, so a small picture's 2x candidate is the same small file
 *   and the browser would draw it at half size; the whole-picture CSS caps the
 *   <img> at this width instead.
 *
 * Delete each part when rift does it upstream.
 *
 * Priority 5 (DECISIONS 0555): above rift's default (0), below its
 * container-query builder (10), which only applies when a slot asks for
 * container queries. At 10 the two tied and discovery order picked the winner;
 * GridCellBuilderTest fails if any other builder takes our priority again.
 */
#[RiftBuilder(
  id: 'aincient_img_attributes',
  label: new TranslatableMarkup('AIncient img-attribute builder'),
  description: new TranslatableMarkup('Default picture builder, with img-scoped attributes (loading/fetchpriority/decoding) relocated from <picture> to the inner <img>.'),
  priority: 5
)]
class ImgAttributeRelocatingBuilder extends DefaultBuilder {

  /**
   * Attributes browsers only honour on <img>, never on <picture>.
   */
  private const IMG_SCOPED = ['loading', 'fetchpriority', 'decoding'];

  /**
   * {@inheritdoc}
   */
  protected function generatePictureElement(PictureConfig $pictureConfig, RiftMediaSourceInterface $riftMediaSource, RiftSourceInterface $riftSource, ?MediaInterface $media = NULL): ElementBase {
    $picture = parent::generatePictureElement($pictureConfig, $riftMediaSource, $riftSource, $media);
    $img = $picture instanceof PictureElement ? $picture->getImg() : NULL;
    if ($img === NULL) {
      return $picture;
    }
    $pictureAttribute = $picture->getAttribute();
    foreach (self::IMG_SCOPED as $name) {
      if ($pictureAttribute->offsetExists($name)) {
        $img->getAttribute()->setAttribute($name, (string) $pictureAttribute->offsetGet($name));
        $pictureAttribute->removeAttribute($name);
      }
    }
    $width = $riftMediaSource->getImageData($media)->getWidth();
    if ($width) {
      $style = trim((string) ($pictureAttribute->offsetExists('style') ? $pictureAttribute->offsetGet('style') : ''));
      $pictureAttribute->setAttribute('style', ltrim($style . ($style !== '' && !str_ends_with($style, ';') ? ';' : '') . ' --ain-natural-w:' . (int) $width . 'px'));
    }
    return $picture;
  }

  /**
   * {@inheritdoc}
   */
  protected function adjustSourceElements(array &$source_elements, PictureConfig $config, ?MediaInterface $media = NULL): void {
    foreach ($source_elements as $source) {
      if (!$source instanceof SourceElement) {
        continue;
      }
      foreach ($source->getSizes() as $item) {
        if (preg_match('/^\d+(\.\d+)?$/', $item->getWidth())) {
          $item->setWidth($item->getWidth() . 'px');
        }
      }
    }
  }

}
