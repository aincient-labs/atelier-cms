<?php

declare(strict_types=1);

namespace Drupal\Tests\aincient_pages\Kernel;

use Symfony\Component\HttpFoundation\Request;
use Drupal\aincient_studio_media\Controller\MediaEditController;
use Drupal\aincient_pages\MediaRepository;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\image\Entity\ImageStyle;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\media\Entity\MediaType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Tests the image-media library behind the page authoring path (Phase 4a).
 *
 * @group aincient
 */
#[RunTestsInSeparateProcesses]
final class MediaRepositoryTest extends KernelTestBase {

  use ConsoleCallTrait;
  use UserCreationTrait;

  protected static $modules = [
    'system', 'user', 'field', 'text', 'file', 'image', 'media', 'workflows', 'content_moderation',
    'aincient_core', 'atelier', 'aincient_pages', 'aincient_chat', 'aincient_studio_content',
  ];

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'field', 'media']);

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
      'settings' => [
        'alt_field' => TRUE,
        'file_extensions' => 'png jpg jpeg',
        'uri_scheme' => 'public',
        // The core default: a directory built ENTIRELY of date tokens joined by
        // a literal '-'. Regression guard — this must resolve to e.g. '2026-07',
        // not collapse to the bare '-' separator (public://-/). See
        // testCreateFromUploadResolvesDateTokens().
        'file_directory' => '[date:custom:Y]-[date:custom:m]',
      ],
    ])->save();
    ImageStyle::create(['name' => 'media_library', 'label' => 'Media Library'])->save();
    // The display-sized crop the Presence teaser card resolves through.
    ImageStyle::create(['name' => '960w540h', 'label' => '960w540h'])->save();
  }

  private function repo(): MediaRepository {
    return $this->container->get('aincient_pages.media');
  }

  /** Persist a real-enough image media item with the given name. */
  private function makeMedia(string $name, ?string $alt = NULL): int {
    $path = 'public://' . $name . '.png';
    file_put_contents($path, base64_decode(
      'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='
    ));
    $file = File::create(['uri' => $path, 'status' => 1]);
    $file->save();
    $media = Media::create([
      'bundle' => 'image',
      'name' => $name,
      'field_media_image' => ['target_id' => $file->id(), 'alt' => $alt ?? $name . ' alt'],
    ]);
    $media->save();
    return (int) $media->id();
  }

  public function testSearchReturnsShapedTokens(): void {
    $id = $this->makeMedia('Falcon');
    $rows = $this->repo()->search();
    $this->assertCount(1, $rows);
    $this->assertSame((string) $id, $rows[0]['id']);
    $this->assertSame('media:' . $id, $rows[0]['token']);
    $this->assertSame('Falcon', $rows[0]['name']);
    $this->assertSame('Falcon alt', $rows[0]['alt']);
    // The thumbnail resolves through the media_library style.
    $this->assertStringContainsString('styles/media_library', $rows[0]['thumb']);
  }

  public function testSearchFiltersByName(): void {
    $this->makeMedia('Hero background');
    $this->makeMedia('Team photo');
    $this->assertCount(1, $this->repo()->search('team'));
    $this->assertCount(1, $this->repo()->search('hero'));
    $this->assertCount(0, $this->repo()->search('nope'));
    $this->assertCount(2, $this->repo()->search(''));
  }

  /**
   * A description finds an image by its alt text, word by word, in any order.
   */
  public function testSearchMatchesEveryWordOfADescription(): void {
    $red = $this->makeMedia('Eval IMG_2041', 'A red kayak resting on a frozen lake under snow');
    $yellow = $this->makeMedia('Eval IMG_2042', 'A yellow kayak on a summer river');
    $ids = fn(string $q): array => array_map('intval', array_column($this->repo()->search($q), 'id'));

    $this->assertSame([$red], $ids('red kayak frozen lake'));
    $this->assertSame([$red], $ids('the photo of the red kayak on the frozen lake'));
    $this->assertSame([$red], $ids('Frozen lake, red kayak'), 'Any order, any case, punctuation ignored.');
    $this->assertSame([], $ids('red kayak summer river'), 'Every word must match: no near miss.');
    $this->assertEqualsCanonicalizing([$red, $yellow], $ids('kayak'));
    // The name still matches as one term, underscore and all.
    $this->assertSame([$yellow], $ids('IMG_2042'));
  }

  public function testSearchTerms(): void {
    $this->assertSame(['red', 'kayak', 'frozen', 'lake'], MediaRepository::searchTerms('The photo of the red kayak on the frozen lake.'));
    $this->assertSame(['img_2041'], MediaRepository::searchTerms(' IMG_2041 '));
    $this->assertSame(['hero-bg.jpg'], MediaRepository::searchTerms('hero-bg.jpg'));
    // Filler only: matched as typed rather than matching everything.
    $this->assertSame(['the photo'], MediaRepository::searchTerms('the photo'));
    $this->assertSame([], MediaRepository::searchTerms('  '));
  }

  public function testResolveTokenRoundTrips(): void {
    $id = $this->makeMedia('Falcon');
    $row = $this->repo()->resolveToken('media:' . $id);
    $this->assertNotNull($row);
    $this->assertSame('media:' . $id, $row['token']);
    // A bare id is accepted too; a dangling / malformed token is NULL.
    $this->assertNotNull($this->repo()->resolveToken((string) $id));
    $this->assertNull($this->repo()->resolveToken('media:999999'));
    $this->assertNull($this->repo()->resolveToken('not-a-token'));
  }

  public function testPreviewUrlResolvesAtDisplayStyle(): void {
    $id = $this->makeMedia('Falcon');
    // A media token resolves through the requested display-sized style — NOT the
    // small media_library thumb the picker rows carry (which upscales blurry).
    $url = $this->repo()->previewUrl('media:' . $id, '960w540h');
    $this->assertNotNull($url);
    $this->assertStringContainsString('styles/960w540h', $url);
    // Non-media tokens (and dangling refs) don't resolve — the card falls back.
    $this->assertNull($this->repo()->previewUrl('entity:node:1', '960w540h'));
    $this->assertNull($this->repo()->previewUrl('media:999999', '960w540h'));
    $this->assertNull($this->repo()->previewUrl('not-a-token', '960w540h'));
  }

  public function testCreateFromUploadMakesMediaWithAlt(): void {
    $tmp = $this->container->get('file_system')->realpath('temporary://') . '/' . uniqid('upl') . '.png';
    // A GD-decodable PNG — the upload path now re-encodes through GD
    // ({@see \Drupal\aincient_core\File\ImageUploadValidator}), so a fixture
    // whose header sniffs as PNG but fails full decode is correctly rejected.
    file_put_contents($tmp, base64_decode(
      'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWP4z8AAAAMBAQCc479ZAAAAAElFTkSuQmCC'
    ));
    $upload = new UploadedFile($tmp, 'logo.png', 'image/png', NULL, TRUE);
    $row = $this->repo()->createFromUpload($upload, 'Our logo');
    $this->assertSame('Our logo', $row['name']);
    $this->assertSame('Our logo', $row['alt']);
    $this->assertMatchesRegularExpression('/^media:\d+$/', $row['token']);
    // The new item is findable through the same library.
    $this->assertNotNull($this->repo()->resolveToken($row['token']));
  }

  public function testCreateFromUploadResolvesDateTokens(): void {
    $tmp = $this->container->get('file_system')->realpath('temporary://') . '/' . uniqid('upl') . '.png';
    // A GD-decodable PNG (see the same note in testCreateFromUploadMakesMediaWithAlt).
    file_put_contents($tmp, base64_decode(
      'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWP4z8AAAAMBAQCc479ZAAAAAElFTkSuQmCC'
    ));
    $upload = new UploadedFile($tmp, 'logo.png', 'image/png', NULL, TRUE);
    $row = $this->repo()->createFromUpload($upload);

    // The file must land in the field's token-resolved directory (e.g.
    // 'public://2026-07/…'), NOT public://-/ from stripping the date tokens.
    $expected = $this->container->get('date.formatter')
      ->format($this->container->get('datetime.time')->getRequestTime(), 'custom', 'Y-m');
    $id = (int) explode(':', $row['token'])[1];
    $uri = Media::load($id)->get('field_media_image')->entity->getFileUri();
    $this->assertStringStartsWith('public://' . $expected . '/', $uri);
    $this->assertStringNotContainsString('://-/', $uri);
  }

  public function testRejectsDisallowedExtension(): void {
    $tmp = $this->container->get('file_system')->tempnam('temporary://', 'upl') . '.txt';
    file_put_contents($tmp, 'not an image');
    $upload = new UploadedFile($tmp, 'notes.txt', 'text/plain', NULL, TRUE);
    $this->expectException(\RuntimeException::class);
    $this->repo()->createFromUpload($upload);
  }

  public function testDetailSupersetsAPickerRow(): void {
    $id = $this->makeMedia('Falcon');
    $row = $this->repo()->detail($id);
    $this->assertNotNull($row);
    // The picker-row fields still hold …
    $this->assertSame((string) $id, $row['id']);
    $this->assertSame('media:' . $id, $row['token']);
    $this->assertSame('Falcon', $row['name']);
    $this->assertSame('Falcon alt', $row['alt']);
    // … plus the editor-only additions.
    $this->assertSame('published', $row['status']);
    $this->assertSame('image/png', $row['mime']);
    $this->assertSame(1, $row['width']);
    $this->assertSame(1, $row['height']);
    // The preview is the source file, not the small media_library thumb.
    $this->assertStringNotContainsString('styles/media_library', $row['preview']);
    // An unknown / non-image id has no detail.
    $this->assertNull($this->repo()->detail(999999));
  }

  public function testUpdateMetadataWritesNameAndAltIndependently(): void {
    $id = $this->makeMedia('Falcon');
    // Alt-only save leaves the name alone.
    $row = $this->repo()->updateMetadata($id, ['alt' => 'A soaring falcon']);
    $this->assertSame('Falcon', $row['name']);
    $this->assertSame('A soaring falcon', $row['alt']);
    // Name-only save leaves the (now updated) alt alone.
    $row = $this->repo()->updateMetadata($id, ['name' => 'Peregrine']);
    $this->assertSame('Peregrine', $row['name']);
    $this->assertSame('A soaring falcon', $row['alt']);
    // Persisted, not just returned.
    $reloaded = $this->repo()->detail($id);
    $this->assertSame('Peregrine', $reloaded['name']);
    $this->assertSame('A soaring falcon', $reloaded['alt']);
  }

  public function testUpdateMetadataRejectsEmptyNameAndUnknownId(): void {
    $id = $this->makeMedia('Falcon');
    try {
      $this->repo()->updateMetadata($id, ['name' => '   ']);
      $this->fail('Expected an empty name to be rejected.');
    }
    catch (\RuntimeException) {
    }
    $this->expectException(\RuntimeException::class);
    $this->repo()->updateMetadata(999999, ['name' => 'X']);
  }

  /**
   * Past the columns' lengths the save is refused in words before the write; it
   * used to reach the database and send its SQL error back (contract suite).
   */
  public function testUpdateMetadataRefusesOverlongNameAndAlt(): void {
    $id = $this->makeMedia('Falcon', 'A falcon');
    foreach ([
      ['alt' => str_repeat('a', MediaRepository::ALT_MAX + 1)],
      ['name' => str_repeat('n', MediaRepository::NAME_MAX + 1)],
      ['alt' => ['not', 'text']],
    ] as $fields) {
      try {
        $this->repo()->updateMetadata($id, $fields);
        $this->fail('Expected ' . key($fields) . ' to be refused.');
      }
      catch (\InvalidArgumentException $e) {
        $this->assertStringNotContainsString('SQLSTATE', $e->getMessage());
      }
    }
    // At the limit it saves, and nothing above was written.
    $row = $this->repo()->updateMetadata($id, ['alt' => str_repeat('a', MediaRepository::ALT_MAX)]);
    $this->assertSame(MediaRepository::ALT_MAX, mb_strlen($row['alt']));
    $this->assertSame('Falcon', $row['name']);
  }

  public function testCreateFromBytesMintsMediaAndToken(): void {
    $png = base64_decode(
      'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='
    );
    $row = $this->repo()->createFromBytes($png, 'a-warm-sunrise.png', 'A warm sunrise');
    // A generated image is indistinguishable from an upload: name/alt seed from
    // the alt, and it carries a fresh, resolvable media:<id> token.
    $this->assertSame('A warm sunrise', $row['name']);
    $this->assertSame('A warm sunrise', $row['alt']);
    $this->assertMatchesRegularExpression('/^media:\d+$/', $row['token']);
    $this->assertNotNull($this->repo()->resolveToken($row['token']));
    // The bytes really landed as a readable image file.
    $id = (int) explode(':', $row['token'])[1];
    $detail = $this->repo()->detail($id);
    $this->assertSame(1, $detail['width']);
    $this->assertSame(1, $detail['height']);
    // Empty bytes are rejected (a provider that returned nothing).
    $this->expectException(\RuntimeException::class);
    $this->repo()->createFromBytes('', 'x.png', NULL);
  }

  public function testCreateFromBytesNormalisesExtension(): void {
    $png = base64_decode(
      'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='
    );
    // A filename with no / a disallowed extension is normalised to png (what the
    // field allows and Nano Banana returns) so the stored file is always valid.
    $row = $this->repo()->createFromBytes($png, 'no-extension-here', NULL);
    $id = (int) explode(':', $row['token'])[1];
    $uri = Media::load($id)->get('field_media_image')->entity->getFileUri();
    $this->assertStringEndsWith('.png', $uri);
  }

  public function testSourceBytesReadsAnExistingItem(): void {
    $id = $this->makeMedia('Falcon');
    $bytes = $this->repo()->sourceBytes('media:' . $id);
    $this->assertNotNull($bytes);
    $this->assertNotSame('', $bytes['binary']);
    $this->assertSame('image/png', $bytes['mime']);
    $this->assertStringEndsWith('.png', $bytes['filename']);
    // A bare id works; a dangling / non-media / malformed token is NULL.
    $this->assertNotNull($this->repo()->sourceBytes((string) $id));
    $this->assertNull($this->repo()->sourceBytes('media:999999'));
    $this->assertNull($this->repo()->sourceBytes('entity:node:1'));
    $this->assertNull($this->repo()->sourceBytes('not-a-token'));
  }

  public function testReplaceFileKeepsTokenAndAlt(): void {
    $id = $this->makeMedia('Falcon');
    $before = $this->repo()->detail($id);

    $tmp = $this->container->get('file_system')->realpath('temporary://') . '/' . uniqid('upl') . '.png';
    // A 2×2 PNG — distinct dimensions from the 1×1 the item started with, so we
    // can prove the file (and its derived width/height) actually changed.
    file_put_contents($tmp, base64_decode(
      'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAEElEQVR4nGM4IScHRAwQCgAfJgQRoo8irwAAAABJRU5ErkJggg=='
    ));
    $upload = new UploadedFile($tmp, 'replacement.png', 'image/png', NULL, TRUE);
    $this->setCurrentUser($this->createUser(['administer media']));
    $answer = MediaEditController::create($this->container)->replaceFile(Media::load($id), new Request([], [], [], [], ['file' => $upload]));
    $this->assertSame(200, $answer->getStatusCode(), (string) $answer->getContent());
    $after = json_decode((string) $answer->getContent(), TRUE)['item'];

    // Same media item → same id + token (every consumer keeps resolving).
    $this->assertSame($before['token'], $after['token']);
    $this->assertSame($before['id'], $after['id']);
    // Alt text is a property of the item, preserved across the file swap.
    $this->assertSame('Falcon alt', $after['alt']);
    // The bytes really changed.
    $this->assertSame(2, $after['width']);
    $this->assertSame(2, $after['height']);
  }

  public function testReplaceFromMediaOverwritesTargetKeepingItsToken(): void {
    $target = $this->makeMedia('Original');
    // A distinct 2×2 source whose bytes we commit onto the target.
    $srcPath = 'public://edited.png';
    file_put_contents($srcPath, base64_decode(
      'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAEElEQVR4nGM4IScHRAwQCgAfJgQRoo8irwAAAABJRU5ErkJggg=='
    ));
    $srcFile = File::create(['uri' => $srcPath, 'status' => 1]);
    $srcFile->save();
    $source = Media::create([
      'bundle' => 'image',
      'name' => 'Edited',
      'field_media_image' => ['target_id' => $srcFile->id(), 'alt' => 'Edited alt'],
    ]);
    $source->save();

    $before = $this->repo()->detail($target);
    $this->setCurrentUser($this->createUser(['administer media']));
    $answer = MediaEditController::create($this->container)->replaceFrom(Media::load($target), Request::create('/', 'POST', [], [], [], [], json_encode(['from' => 'media:' . $source->id()])));
    $this->assertSame(200, $answer->getStatusCode(), (string) $answer->getContent());
    $after = json_decode((string) $answer->getContent(), TRUE)['item'];

    // Target keeps its identity + its own alt; only the pixels change.
    $this->assertSame($before['token'], $after['token']);
    $this->assertSame($before['id'], $after['id']);
    $this->assertSame('Original alt', $after['alt']);
    $this->assertSame(2, $after['width']);
    $this->assertSame(2, $after['height']);
    // The source is untouched (non-destructive on the "from" side).
    $this->assertNotNull(Media::load($source->id()));
  }

  public function testReplaceFromMediaRejectsUnreadableSource(): void {
    $target = $this->makeMedia('Original');
    $this->expectException(\RuntimeException::class);
    $this->repo()->replaceFromMedia($target, 'media:999999');
  }

  public function testDeleteRemovesTheItem(): void {
    $id = $this->makeMedia('Disposable');
    $this->assertNotNull($this->repo()->detail($id));
    $this->repo()->delete($id);
    $this->assertNull(Media::load($id));
    $this->assertNull($this->repo()->detail($id));
  }

  public function testDeleteRejectsUnknownId(): void {
    $this->expectException(\RuntimeException::class);
    $this->repo()->delete(999999);
  }

  /**
   * A description that came with an upload is the name too, which holds less;
   * one that cannot be kept is refused in words, and leaves no file.
   */
  public function testTheDescriptionOfAnUpload(): void {
    $this->container->get('router.builder')->rebuild();
    $this->createUser();
    $anna = $this->createUser(['use aincient studio content', 'access content']);
    $send = function (string $alt) use ($anna): array {
      $tmp = $this->container->get('file_system')->realpath('temporary://') . '/' . uniqid('upl');
      file_put_contents($tmp, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWP4z8AAAAMBAQCc479ZAAAAAElFTkSuQmCC'));
      return $this->console($anna, '/atelier/media/upload', ['alt' => $alt], NULL, ['file' => new UploadedFile($tmp, 'boat.png', 'image/png', NULL, TRUE)]);
    };
    $long = str_repeat('ü', MediaRepository::ALT_MAX);
    [$status, $json] = $send($long);
    $this->assertSame(201, $status, json_encode($json));
    $this->assertSame([$long, mb_substr($long, 0, MediaRepository::NAME_MAX)], [$json['item']['alt'], $json['item']['name']]);

    $files = count($this->container->get('file_system')->scanDirectory('public://', '/boat/'));
    $this->assertSame([422, ['error' => 'Alt text can be at most 512 characters.']], $send($long . 'ü'));
    $this->assertSame([422, ['error' => 'Alt text must be text.']], $send("a\0b"));
    $this->assertSame([422, ['error' => 'Alt text must be text.']], $send("\xC3("));
    $this->assertCount($files, $this->container->get('file_system')->scanDirectory('public://', '/boat/'));
  }

  /**
   * The upload of the console: asked for twice it is one picture; one that
   * cannot be kept leaves no file; and a fault is not told in its own words.
   */
  public function testTheUploadOfTheConsole(): void {
    $this->installSchema('aincient_core', ['aincient_once']);
    $this->container->get('router.builder')->rebuild();
    $this->createUser();
    $anna = $this->createUser(['use aincient studio content', 'access content']);
    $number = '0a51d6a4-3c5e-4b3f-9b1c-0d5a4a7c1e0';
    $send = function (string $last, string $name = 'logo.png', ?string $bytes = NULL) use ($anna, $number): array {
      $tmp = $this->container->get('file_system')->realpath('temporary://') . '/' . uniqid('upl');
      file_put_contents($tmp, $bytes ?? base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWP4z8AAAAMBAQCc479ZAAAAAElFTkSuQmCC'));
      return $this->console($anna, '/atelier/media/upload', ['alt' => 'Our logo'], $number . $last, ['file' => new UploadedFile($tmp, $name, 'image/png', NULL, TRUE)]);
    };
    $files = fn (): int => count($this->container->get('file_system')->scanDirectory('public://', '/logo/'));
    $media = fn (): int => (int) $this->container->get('database')->query('SELECT COUNT(*) FROM {media}')->fetchField();

    [$status, $first] = $send('1');
    $this->assertSame(201, $status, json_encode($first));
    $this->assertSame([201, $first], $send('1'));
    $this->assertSame([1, 1], [$media(), $files()]);

    $this->assertSame([422, ['error' => 'That file is not a valid image.']], $send('2', 'logo.png', 'no picture'));

    $this->container->get('database')->schema()->renameTable('media_field_data', 'media_field_data_away');
    [$status, $json] = $send('3');
    $this->container->get('database')->schema()->renameTable('media_field_data_away', 'media_field_data');
    $this->assertSame([500, 'The picture could not be saved. Nothing was kept of it.'], [$status, $json['error']]);
    $this->assertSame([1, 1], [$media(), $files()], 'And no file is left.');
    $this->assertSame(['png', 'jpg', 'jpeg'], $this->repo()->uploadLimits()['types']);
    $this->assertGreaterThan(0, $this->repo()->uploadLimits()['max']);
  }

}
