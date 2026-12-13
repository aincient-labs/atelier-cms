<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Drupal\aincient_pages\MediaRepository;
use Drupal\aincient_pages\Plugin\ImageEffect\NoUpscaleFocalPointScaleAndCrop;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\image\Entity\ImageStyle;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\media\Entity\MediaType;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The Library's focus point, and cropped renditions that never enlarge.
 *
 * Two halves of one promise (plans/release-0.40.md A1): the person picks where a
 * picture's subject is, and every cropped rendition keeps it in frame at no more
 * than the picture's own resolution.
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class MediaFocalPointTest extends KernelTestBase {

  protected static $modules = [
    'system', 'user', 'field', 'text', 'file', 'image', 'media', 'workflows', 'content_moderation',
    'crop', 'focal_point',
    'aincient_core', 'atelier', 'aincient_pages',
  ];

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installEntitySchema('crop');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'field', 'media', 'image', 'crop', 'focal_point']);

    MediaType::create([
      'id' => 'image',
      'label' => 'Image',
      'source' => 'image',
      'source_configuration' => ['source_field' => 'field_media_image'],
    ])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_media_image',
      'entity_type' => 'media',
      'type' => 'image',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_media_image',
      'entity_type' => 'media',
      'bundle' => 'image',
      'label' => 'Image',
      'settings' => ['alt_field' => TRUE, 'file_extensions' => 'png', 'uri_scheme' => 'public'],
    ])->save();
    ImageStyle::create(['name' => 'media_library', 'label' => 'Media Library'])->save();
  }

  private function repo(): MediaRepository {
    return $this->container->get('aincient_pages.media');
  }

  /** A real PNG of the given size, as an image media item. */
  private function makeMedia(int $width, int $height): int {
    $gd = imagecreatetruecolor($width, $height);
    imagefill($gd, 0, 0, imagecolorallocate($gd, 200, 80, 40));
    $path = 'public://photo-' . $width . 'x' . $height . '.png';
    ob_start();
    imagepng($gd);
    file_put_contents($path, ob_get_clean());
    $file = File::create(['uri' => $path, 'status' => 1]);
    $file->save();
    $media = Media::create([
      'bundle' => 'image',
      'name' => 'Photo',
      'field_media_image' => ['target_id' => $file->id(), 'alt' => 'Photo'],
    ]);
    $media->save();
    return (int) $media->id();
  }

  private function cropStyle(int $width, int $height, ?bool $upscale): ImageStyle {
    $style = ImageStyle::create(['name' => "{$width}w{$height}h", 'label' => "{$width}w{$height}h"]);
    $data = ['width' => $width, 'height' => $height, 'crop_type' => 'focal_point'];
    if ($upscale !== NULL) {
      $data['upscale'] = $upscale;
    }
    $style->addImageEffect(['id' => 'focal_point_scale_and_crop', 'weight' => 0, 'data' => $data]);
    $style->save();
    return $style;
  }

  public function testFocusPointRoundTripsAndClears(): void {
    $id = $this->makeMedia(800, 600);
    $this->assertSame(['x' => 50, 'y' => 50], $this->repo()->detail($id)['focal'], 'No point picked means the centre.');

    $row = $this->repo()->updateMetadata($id, ['focal' => ['x' => 25, 'y' => 70]]);
    $this->assertSame(['x' => 25, 'y' => 70], $row['focal']);
    $this->assertSame('Photo', $row['name'], 'A focal-only save leaves the name alone.');

    $row = $this->repo()->updateMetadata($id, ['focal' => NULL]);
    $this->assertSame(['x' => 50, 'y' => 50], $row['focal'], 'Reset puts it back in the centre.');
  }

  public function testAnOutOfRangePointIsRefused(): void {
    $id = $this->makeMedia(800, 600);
    $this->expectException(\RuntimeException::class);
    $this->repo()->updateMetadata($id, ['focal' => ['x' => 140, 'y' => 20]]);
  }

  public function testOurEffectReplacesContribs(): void {
    $style = $this->cropStyle(1600, 900, FALSE);
    $this->assertInstanceOf(NoUpscaleFocalPointScaleAndCrop::class, $style->getEffects()->getIterator()->current());
  }

  public function testASmallPictureIsCroppedToShapeWithoutEnlarging(): void {
    $id = $this->makeMedia(900, 600);
    $uri = Media::load($id)->get('field_media_image')->entity->getFileUri();
    $style = $this->cropStyle(1600, 900, FALSE);

    $dimensions = ['width' => 900, 'height' => 600];
    $style->transformDimensions($dimensions, $uri);
    $this->assertSame(['width' => 900, 'height' => 506], $dimensions, '16:9 at the source\'s own width.');

    $derivative = $style->buildUri($uri);
    $this->assertTrue($style->createDerivative($uri, $derivative));
    [$w, $h] = getimagesize($derivative);
    $this->assertSame([900, 506], [$w, $h]);
  }

  public function testALargePictureStillGetsTheFullBox(): void {
    $id = $this->makeMedia(2000, 1500);
    $uri = Media::load($id)->get('field_media_image')->entity->getFileUri();
    $style = $this->cropStyle(1600, 900, FALSE);
    $derivative = $style->buildUri($uri);
    $this->assertTrue($style->createDerivative($uri, $derivative));
    $this->assertSame([1600, 900], array_slice(getimagesize($derivative), 0, 2));
  }

  public function testAStyleWithoutUpscaleFalseBehavesAsContrib(): void {
    $id = $this->makeMedia(900, 600);
    $uri = Media::load($id)->get('field_media_image')->entity->getFileUri();
    $style = $this->cropStyle(1600, 900, NULL);
    $derivative = $style->buildUri($uri);
    $this->assertTrue($style->createDerivative($uri, $derivative));
    $this->assertSame([1600, 900], array_slice(getimagesize($derivative), 0, 2));
  }

}
