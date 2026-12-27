<?php

declare(strict_types=1);

namespace Drupal\aincient_pages;

use Drupal\Component\Render\PlainTextOutput;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Utility\Token;
use Drupal\aincient_core\File\ImageUploadValidator;
use Drupal\aincient_core\File\UploadRefusedException;
use Drupal\file\FileInterface;
use Drupal\focal_point\FocalPointManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The image-media library, shaped for the page authoring path.
 *
 * The single seam between page authoring and Drupal media. The unified reference
 * layer reads media through here via {@see \Drupal\aincient_pages\Reference\MediaReferenceProvider}
 * (the studio's ReferenceField and the agent's find_reference tool both go through
 * the catalog), and uploads land here too — so every path surfaces the identical
 * library and emits the same opaque `media:<id>` TOKEN the page schema stores
 * (resolved at render by {@see EntityEmbedResolver}).
 *
 * Deliberately narrow: only the standard `image` media type (the one Phase 4a
 * ships). A row is `{ id, token, name, thumb, alt }` — `thumb` and `alt` are
 * resolved THROUGH EntityEmbedResolver so token semantics live in exactly one
 * place.
 */
final class MediaRepository {

  /** The media `name` base field's column length. */
  public const NAME_MAX = 255;

  /** The image field's `alt` column length (core's image item). */
  public const ALT_MAX = 512;

  /**
   * The media bundle the page authoring path works with (Phase 4a ships one).
   */
  private const BUNDLE = 'image';

  /**
   * The image style used for picker/tool thumbnails (ships with core media).
   */
  private const THUMB_STYLE = 'media_library';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityEmbedResolver $embed,
    private readonly FileSystemInterface $fileSystem,
    private readonly Token $token,
    private readonly FileUrlGeneratorInterface $fileUrlGenerator,
    private readonly ImageUploadValidator $imageValidator,
    private readonly Connection $database,
    // Optional: a site (or a kernel test) without focal_point simply has no
    // focus point to read or write.
    private readonly ?FocalPointManagerInterface $focalPoint = NULL,
  ) {}

  /**
   * Words a description search skips: they say how something is asked for, not
   * what the picture shows ("the photo of the red kayak on the lake").
   */
  private const SEARCH_FILLER = [
    'a', 'an', 'the', 'of', 'on', 'in', 'at', 'to', 'and', 'or', 'with', 'for',
    'from', 'by', 'photo', 'photos', 'photograph', 'picture', 'pictures', 'image', 'images',
  ];

  /**
   * Recent image media, newest first, optionally filtered by name or alt text.
   *
   * The query is matched word by word: every word must appear in the name or
   * the alt text, in any order. A description ("red kayak frozen lake") finds
   * the alt "A red kayak resting on a frozen lake", which a whole-phrase match
   * never did. Filler words are skipped; a query of filler only is matched as
   * it is.
   *
   * @return array<int, array{id:string, token:string, name:string, thumb:string, alt:string, width:int, height:int}>
   */
  public function search(?string $query = NULL, int $limit = 60): array {
    $storage = $this->entityTypeManager->getStorage('media');
    $q = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('bundle', self::BUNDLE)
      ->sort('created', 'DESC')
      ->range(0, $limit);
    foreach (self::searchTerms($query ?? '') as $term) {
      // Name or alt text: people search by what the picture shows.
      $q->condition($q->orConditionGroup()
        ->condition('name', $term, 'CONTAINS')
        ->condition($this->sourceFieldName() . '.alt', $term, 'CONTAINS'));
    }
    return $this->shape($q->execute());
  }

  /**
   * The words a search query must all match (empty = no filter).
   *
   * @return list<string>
   */
  public static function searchTerms(string $query): array {
    $query = trim($query);
    if ($query === '') {
      return [];
    }
    // Underscores, hyphens, dots and slashes stay inside a word, so a file-ish
    // name ("IMG_2041", "hero-bg.jpg") is still one term.
    $words = preg_split('/[^\p{L}\p{N}_\-.\/]+/u', mb_strtolower($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $words = array_map(static fn(string $w): string => trim($w, '.-/'), $words);
    $terms = array_values(array_unique(array_filter(
      $words,
      static fn(string $w): bool => $w !== '' && !in_array($w, self::SEARCH_FILLER, TRUE),
    )));
    return $terms !== [] ? $terms : [$query];
  }

  /**
   * Resolve a single `media:<id>` token (or bare id) to a row, or NULL.
   *
   * @return array{id:string, token:string, name:string, thumb:string, alt:string, width:int, height:int}|null
   */
  public function resolveToken(string $token): ?array {
    $ref = $this->embed->parse($token);
    $id = $ref && $ref['type'] === 'media' ? (string) $ref['id'] : (ctype_digit($token) ? $token : NULL);
    if ($id === NULL) {
      return NULL;
    }
    $rows = $this->shape([$id]);
    return $rows[0] ?? NULL;
  }

  /**
   * Resolve a `media:<id>` token to a file URL at a named image style, or NULL.
   *
   * The display-sized counterpart to the `thumb` on a picker row: pickers want the
   * small square `media_library` derivative, but a preview surface that renders the
   * image at real card size (the Presence teaser / social cards) needs a derivative
   * cut to that size — a media_library thumb upscaled into a 16:9 card looks blurry.
   * Only media tokens resolve; a non-media / dangling token → NULL. An unknown style
   * name falls back to the source file (see {@see EntityEmbedResolver::url()}).
   */
  public function previewUrl(string $token, string $style): ?string {
    $ref = $this->embed->parse($token);
    if (!$ref || $ref['type'] !== 'media') {
      return NULL;
    }
    return $this->embed->url($token, $style);
  }

  /**
   * Create an image-media entity from an uploaded file.
   *
   * Validates the upload against the media type's own source-field settings
   * (allowed extensions + max size), so the picker can't bypass the limits the
   * library enforces everywhere else. Returns the new row, or throws on a bad
   * upload (caught + reported by the controller).
   *
   * @return array{id:string, token:string, name:string, thumb:string, alt:string, width:int, height:int}
   */
  public function createFromUpload(UploadedFile $upload, ?string $alt = NULL): array {
    // Said in words before anything is written; the database would refuse it.
    if ($alt !== NULL && (!mb_check_encoding($alt, 'UTF-8') || str_contains($alt, "\0"))) {
      throw new UploadRefusedException('Alt text must be text.');
    }
    if ($alt !== NULL && mb_strlen(trim($alt)) > self::ALT_MAX) {
      throw new UploadRefusedException(sprintf('Alt text can be at most %d characters.', self::ALT_MAX));
    }
    $file = $this->saveUploadedImage($upload);
    $basename = basename($upload->getClientOriginalName());
    $name = $alt !== NULL && trim($alt) !== '' ? trim($alt) : pathinfo($basename, PATHINFO_FILENAME);
    $media = $this->entityTypeManager->getStorage('media')->create([
      'bundle' => self::BUNDLE,
      'name' => mb_substr($name, 0, self::NAME_MAX),
      $this->sourceFieldName() => [
        'target_id' => $file->id(),
        'alt' => $alt !== NULL && trim($alt) !== '' ? trim($alt) : $name,
      ],
    ]);
    $media->save();

    return $this->shape([$media->id()])[0];
  }

  /**
   * Create an image-media entity from raw image bytes (the AI-generation path).
   *
   * The {@see self::createFromUpload} sibling for bytes that never touched an
   * `UploadedFile` — the binary an image provider (Nano Banana) returns. Lands
   * the bytes in the SAME token-resolved upload directory as an upload, mints a
   * `file` entity + an `image` media entity, and returns the picker row with its
   * fresh `media:<id>` token — so a generated image is indistinguishable from an
   * uploaded one everywhere downstream (the Library, the reference catalog, page
   * embeds). Throws on an unwritable directory / save failure.
   *
   * @param string $binary
   *   The raw image bytes.
   * @param string $filename
   *   A base filename (extension included, e.g. "hero.png"); used to derive the
   *   stored file name and its extension.
   * @param string|null $alt
   *   Alt text for the media item (also seeds its name when no explicit $name).
   * @param string|null $name
   *   An explicit display name; when given it wins over the alt-seeded name (so a
   *   MADE title and a MADE alt can differ — Law 11). Falls back to $alt, then the
   *   filename, when NULL/blank.
   *
   * @return array{id:string, token:string, name:string, thumb:string, alt:string, width:int, height:int}
   */
  public function createFromBytes(string $binary, string $filename, ?string $alt = NULL, ?string $name = NULL): array {
    if ($binary === '') {
      throw new \RuntimeException('The image generation returned no data.');
    }
    $file = $this->saveImageBytes($binary, $filename);
    $basename = basename($filename);
    $name = $name !== NULL && trim($name) !== ''
      ? trim($name)
      : ($alt !== NULL && trim($alt) !== '' ? trim($alt) : pathinfo($basename, PATHINFO_FILENAME));
    $media = $this->entityTypeManager->getStorage('media')->create([
      'bundle' => self::BUNDLE,
      'name' => mb_substr($name, 0, self::NAME_MAX),
      $this->sourceFieldName() => [
        'target_id' => $file->id(),
        'alt' => $alt !== NULL && trim($alt) !== '' ? trim($alt) : $name,
      ],
    ]);
    $media->save();

    return $this->shape([$media->id()])[0];
  }

  /**
   * The editable detail of one image-media item for the media studio, or NULL.
   *
   * The "open this media item" read behind {@see \Drupal\aincient_pages\Controller\MediaController::detail}.
   * Superset of a picker row: adds the display-sized `preview` (the studio renders
   * the image at real size, not the small square thumb), the source `mime` /
   * pixel `width`+`height` (shown as read-only facts), and the publish `status`.
   * NULL when the id isn't an image-media item, or its source file has vanished
   * (shape() skips it — nothing editable to show).
   *
   * @return array{id:string, token:string, name:string, thumb:string, alt:string, preview:string, mime:string, width:int, height:int, status:string}|null
   */
  public function detail(string|int $id): ?array {
    $base = $this->shape([(string) $id]);
    if ($base === []) {
      return NULL;
    }
    $media = $this->entityTypeManager->getStorage('media')->load($id);
    $field = $media->get($this->sourceFieldName());
    $file = $field->entity;
    return $base[0] + [
      'preview' => $file instanceof FileInterface
        ? $this->fileUrlGenerator->generateString($file->getFileUri())
        : $base[0]['thumb'],
      'mime' => $file instanceof FileInterface ? (string) $file->getMimeType() : '',
      'width' => (int) ($field->width ?? 0),
      'height' => (int) ($field->height ?? 0),
      'status' => $media->isPublished() ? 'published' : 'unpublished',
      'focal' => $file instanceof FileInterface
        ? $this->focal($file, (int) ($field->width ?? 0), (int) ($field->height ?? 0))
        : NULL,
      // What this person may do beyond naming and describing it.
      'may_change' => $media->access('update'),
      'may_delete' => $media->access('delete'),
    ];
  }

  /**
   * The image's focus point in percent of its size (50/50 = the centre).
   *
   * Every cropped rendition (Rift's focal_point_scale_and_crop styles) keeps
   * this point in frame. NULL only when focal_point is off or the image has no
   * dimensions.
   *
   * @return array{x:int, y:int}|null
   */
  private function focal(FileInterface $file, int $width, int $height): ?array {
    if ($this->focalPoint === NULL || $width <= 0 || $height <= 0) {
      return NULL;
    }
    $crop = $this->focalPoint->getCropEntity($file, 'focal_point');
    if ($crop->isNew()) {
      return ['x' => 50, 'y' => 50];
    }
    $position = $crop->position();
    return $this->focalPoint->absoluteToRelative($position['x'], $position['y'], $width, $height);
  }

  /**
   * Sets the image's focus point (x/y in 0–100); NULL resets it to the centre.
   *
   * Saving the crop entity flushes that file's image-style derivatives (crop
   * module), so every cropped rendition is redrawn around the new point.
   */
  private function setFocal(\Drupal\media\MediaInterface $media, ?array $focal): void {
    if ($this->focalPoint === NULL) {
      throw new \RuntimeException('Focus points are not available on this site.');
    }
    $field = $media->get($this->sourceFieldName());
    $file = $field->entity;
    $width = (int) ($field->width ?? 0);
    $height = (int) ($field->height ?? 0);
    if (!$file instanceof FileInterface || $width <= 0 || $height <= 0) {
      throw new \RuntimeException('This image has no dimensions to place a focus point on.');
    }
    // NULL = back to the centre: focal_point gives every image a 50/50 point on
    // save, so "no point" is the centre, never an absent crop.
    $focal ??= ['x' => 50, 'y' => 50];
    $x = $focal['x'] ?? NULL;
    $y = $focal['y'] ?? NULL;
    if (!is_numeric($x) || !is_numeric($y) || $x < 0 || $x > 100 || $y < 0 || $y > 100) {
      throw new \RuntimeException('A focus point needs x and y between 0 and 100.');
    }
    $crop = $this->focalPoint->getCropEntity($file, 'focal_point');
    $this->focalPoint->saveCropEntity((float) $x, (float) $y, $width, $height, $crop);
  }

  /**
   * TRUE when the value is SHAPED like a media reference (no entity load).
   *
   * The forms {@see sourceBytes} accepts: a `media:<id>` / `entity:media:<id>`
   * token or a bare numeric id. Lets a tool tell a non-reference (an agent
   * passing a prompt placeholder such as "CURRENT IMAGE") apart from a
   * well-formed token whose item is gone, and answer each with its own remedy.
   */
  public function isSourceReference(string $token): bool {
    return $this->sourceId($token) !== NULL;
  }

  /**
   * The media id a source reference names, or NULL when it isn't one.
   */
  private function sourceId(string $token): ?string {
    $token = trim($token);
    $ref = $this->embed->parse($token);
    if ($ref) {
      return $ref['type'] === 'media' ? (string) $ref['id'] : NULL;
    }
    return ctype_digit($token) ? $token : NULL;
  }

  /**
   * The source file's bytes for a `media:<id>` token — the image→image input.
   *
   * Resolves a media token to its underlying image file and reads it into memory
   * (binary + mime + filename), the shape {@see \Drupal\ai\OperationType\GenericType\ImageFile}
   * wants when editing an EXISTING image ("make this warmer"). NULL when the token
   * isn't a resolvable image-media item, or its source file has vanished.
   *
   * @return array{binary:string, mime:string, filename:string}|null
   */
  public function sourceBytes(string $token): ?array {
    $id = $this->sourceId($token);
    if ($id === NULL) {
      return NULL;
    }
    $media = $this->entityTypeManager->getStorage('media')->load($id);
    if (!$media instanceof \Drupal\media\MediaInterface || $media->bundle() !== self::BUNDLE) {
      return NULL;
    }
    $file = $media->get($this->sourceFieldName())->entity;
    if (!$file instanceof FileInterface) {
      return NULL;
    }
    $binary = @file_get_contents($file->getFileUri());
    if ($binary === FALSE || $binary === '') {
      return NULL;
    }
    return [
      'binary' => $binary,
      'mime' => (string) $file->getMimeType(),
      'filename' => (string) $file->getFilename(),
    ];
  }

  /**
   * Update an image-media item's editable metadata (name, alt text, focus point).
   *
   * The write behind the media studio's non-AI editor rail. Only the keys present
   * in $fields are touched (a `name`-only save leaves alt alone, and vice-versa),
   * so the two form controls save independently. Returns the fresh {@see detail}
   * row; throws on an unknown id / wrong bundle / empty name (caught + reported by
   * the controller).
   *
   * @param array{name?:string, alt?:string, focal?:array{x:int|float, y:int|float}|null} $fields
   *   `focal` in percent of the image; NULL resets it to the centre.
   *
   * @return array{id:string, token:string, name:string, thumb:string, alt:string, preview:string, mime:string, width:int, height:int, status:string, focal:array{x:int, y:int}|null}
   */
  public function updateMetadata(string|int $id, array $fields): array {
    $media = $this->loadImage($id);
    // Lengths are the columns' (media name varchar 255, image alt varchar 512):
    // past them the database refused the save and its SQL error reached the
    // client (contract suite). Say it in words before the write instead.
    if (array_key_exists('name', $fields)) {
      if (!is_scalar($fields['name'])) {
        throw new \InvalidArgumentException('The name must be text.');
      }
      $name = trim((string) $fields['name']);
      if ($name === '') {
        throw new \RuntimeException('A name is required.');
      }
      if (mb_strlen($name) > self::NAME_MAX) {
        throw new \InvalidArgumentException(sprintf('A name can be at most %d characters.', self::NAME_MAX));
      }
      $media->set('name', $name);
    }
    if (array_key_exists('alt', $fields)) {
      if (!is_scalar($fields['alt'])) {
        throw new \InvalidArgumentException('Alt text must be text.');
      }
      $alt = trim((string) $fields['alt']);
      if (mb_strlen($alt) > self::ALT_MAX) {
        throw new \InvalidArgumentException(sprintf('Alt text can be at most %d characters.', self::ALT_MAX));
      }
      $field = $media->get($this->sourceFieldName());
      if ($field->target_id) {
        $field->alt = $alt;
      }
    }
    if (array_key_exists('focal', $fields)) {
      $this->setFocal($media, is_array($fields['focal']) ? $fields['focal'] : NULL);
    }
    $media->save();
    return $this->detail($id) ?? throw new \RuntimeException('The media item could not be read back.');
  }

  /**
   * Swap the underlying image file, keeping the SAME media id + `media:<id>` token.
   *
   * Every page/block/chrome consumer stores the token, not the file — so replacing
   * the file propagates the new image everywhere the item is embedded, with no
   * reference rewrite (the point of a stable token). Alt text is preserved (it's a
   * property of the media item, not the file). Validates the upload against the
   * same source-field limits as {@see createFromUpload}. Throws on unknown id /
   * wrong bundle / bad upload.
   *
   * @return array{id:string, token:string, name:string, thumb:string, alt:string, preview:string, mime:string, width:int, height:int, status:string}
   */
  public function replaceFile(string|int $id, UploadedFile $upload): array {
    $media = $this->loadImage($id);
    $file = $this->saveUploadedImage($upload);
    $field = $media->get($this->sourceFieldName());
    $alt = trim((string) ($field->alt ?? ''));
    $media->set($this->sourceFieldName(), [
      'target_id' => $file->id(),
      'alt' => $alt !== '' ? $alt : (string) $media->label(),
    ]);
    $media->save();
    return $this->detail($id) ?? throw new \RuntimeException('The media item could not be read back.');
  }

  /**
   * Replace an item's file with ANOTHER media item's bytes, keeping its token.
   *
   * The "commit this edit onto the original" path: `$targetId` is the image being
   * overwritten (the one every consumer embeds), `$fromToken` the source of the new
   * bytes (the generated edit result). Copies the source bytes into a fresh file and
   * repoints the target's source field at it — same media id + `media:<id>` token, so
   * the new image propagates everywhere with no reference rewrite. The target's own
   * alt is preserved. Throws on unknown target / wrong bundle / unreadable source.
   *
   * @return array{id:string, token:string, name:string, thumb:string, alt:string, preview:string, mime:string, width:int, height:int, status:string}
   */
  public function replaceFromMedia(string|int $targetId, string $fromToken): array {
    $target = $this->loadImage($targetId);
    $bytes = $this->sourceBytes($fromToken);
    if ($bytes === NULL) {
      throw new \RuntimeException('The source image could not be read.');
    }
    $file = $this->saveImageBytes(
      $bytes['binary'],
      $bytes['filename'] !== '' ? $bytes['filename'] : 'replacement.png',
    );
    $field = $target->get($this->sourceFieldName());
    $alt = trim((string) ($field->alt ?? ''));
    $target->set($this->sourceFieldName(), [
      'target_id' => $file->id(),
      'alt' => $alt !== '' ? $alt : (string) $target->label(),
    ]);
    $target->save();
    return $this->detail($targetId) ?? throw new \RuntimeException('The media item could not be read back.');
  }

  /**
   * Publish or unpublish an image-media item; returns its detail row.
   *
   * Unpublishing is how a person discards a generated image they rejected
   * (DECISIONS 0512): reversible, unlike delete, and the Pages agent's
   * `find_reference` skips unpublished images.
   *
   * @return array<string, mixed>
   *   The item's {@see self::detail()} row.
   */
  public function setPublished(string|int $id, bool $published): array {
    $media = $this->loadImage($id);
    if ($media->isPublished() !== $published) {
      $published ? $media->setPublished() : $media->setUnpublished();
      $media->save();
    }
    return $this->detail($id) ?? throw new \RuntimeException('That media item has no image file.');
  }

  /**
   * Delete an image-media item — the human's "discard" for an unwanted asset.
   *
   * The AI never deletes its own (expensive) output; this is the human's explicit
   * control. Deletes only the media entity — its now-unused source file is collected
   * by Drupal's file GC. A token that other content still embeds resolves to nothing
   * afterwards (embeds degrade gracefully — {@see shape} skips a vanished file), so
   * the caller asks {@see MediaUsage} first. Throws on unknown id / wrong bundle.
   */
  public function delete(string|int $id): void {
    $this->loadImage($id)->delete();
  }

  /**
   * Load an image-media item by id, or throw if it's missing / the wrong bundle.
   */
  private function loadImage(string|int $id): \Drupal\media\MediaInterface {
    $media = $this->entityTypeManager->getStorage('media')->load($id);
    if (!$media instanceof \Drupal\media\MediaInterface || $media->bundle() !== self::BUNDLE) {
      throw new \RuntimeException('That media item does not exist.');
    }
    return $media;
  }

  /**
   * What the library takes ({@see ImageUploadValidator::limits()}).
   *
   * @return array{types: list<string>, max: int}
   */
  public function uploadLimits(): array {
    $settings = $this->sourceFieldSettings();
    return ImageUploadValidator::limits(self::extensions($settings), $settings['max_filesize'] ?? NULL);
  }

  /**
   * The types the field takes.
   */
  private static function extensions(array $settings): string {
    return trim((string) ($settings['file_extensions'] ?? 'png gif jpg jpeg webp avif'));
  }

  /**
   * Validate an uploaded image and land its re-encoded bytes as a file.
   *
   * The shared bytes-to-file path behind both {@see createFromUpload} (new item)
   * and {@see replaceFile} (swap an existing item's file): delegates the actual
   * validation — extension + max size against the media type's own source-field
   * settings, image-type sniffing, pixel-bomb ceiling, and GD re-encoding — to
   * the shared {@see \Drupal\aincient_core\File\ImageUploadValidator}, then
   * reuses {@see self::saveImageBytes} to land the normalized bytes exactly like
   * the AI-generation path does.
   */
  private function saveUploadedImage(UploadedFile $upload): FileInterface {
    $settings = $this->sourceFieldSettings();
    $valid = $this->imageValidator->validate(
      $upload,
      self::extensions($settings),
      $settings['max_filesize'] ?? NULL,
    );
    $stem = pathinfo(basename($upload->getClientOriginalName()), PATHINFO_FILENAME);
    return $this->saveImageBytes($valid->bytes, ($stem !== '' ? $stem : 'image') . '.' . $valid->extension);
  }

  /**
   * Land raw image bytes in the field's upload directory as a file entity.
   *
   * The bytes counterpart of {@see self::saveUploadedImage} for the AI-generation
   * path: no upload validation (the bytes are ours, not a user file), but it lands
   * them in the SAME token-resolved directory and normalises the extension against
   * the field's allowed set (falling back to `png`, what Nano Banana returns) so a
   * generated file is stored exactly like an uploaded one.
   */
  private function saveImageBytes(string $binary, string $filename): FileInterface {
    $settings = $this->sourceFieldSettings();
    $extensions = preg_split('/\s+/', self::extensions($settings));
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    if ($ext === '' || !in_array($ext, $extensions, TRUE)) {
      // Nano Banana returns PNG; keep that when the field allows it, else the
      // first allowed extension, so the stored file has a valid, allowed name.
      $ext = in_array('png', $extensions, TRUE) ? 'png' : (string) ($extensions[0] ?? 'png');
      $filename = pathinfo($filename, PATHINFO_FILENAME) . '.' . $ext;
    }

    $directory = $this->uploadDirectory($settings);
    $this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
    $destination = $this->fileSystem->createFilename(basename($filename), $directory);
    $uri = $this->fileSystem->saveData($binary, $destination, FileExists::Rename);
    // Nobody finds a file whose record was undone.
    if ($this->database->inTransaction()) {
      $this->database->transactionManager()->addPostTransactionCallback(function (bool $success) use ($uri): void {
        if (!$success) {
          $this->fileSystem->unlink($uri);
        }
      });
    }

    $file = $this->entityTypeManager->getStorage('file')->create([
      'uri' => $uri,
      'status' => 1,
    ]);
    $file->save();
    return $file;
  }

  /**
   * Shape a set of media ids into picker/tool rows (skips anything unresolvable).
   *
   * @param array<int|string> $ids
   *
   * @return array<int, array{id:string, token:string, name:string, thumb:string, alt:string, width:int, height:int}>
   */
  private function shape(array $ids): array {
    $rows = [];
    foreach ($this->entityTypeManager->getStorage('media')->loadMultiple($ids) as $media) {
      $token = 'media:' . $media->id();
      $thumb = $this->embed->url($token, self::THUMB_STYLE);
      if ($thumb === NULL) {
        // A media item whose source file vanished — not pickable.
        continue;
      }
      $rows[] = [
        'id' => (string) $media->id(),
        'token' => $token,
        'name' => (string) $media->label(),
        'thumb' => $thumb,
        'alt' => $this->embed->alt($token) ?? '',
        'width' => (int) ($media->get($this->sourceFieldName())->width ?? 0),
        'height' => (int) ($media->get($this->sourceFieldName())->height ?? 0),
      ];
    }
    return $rows;
  }

  /**
   * The source field name of the image media type (e.g. field_media_image).
   */
  private function sourceFieldName(): string {
    $type = $this->entityTypeManager->getStorage('media_type')->load(self::BUNDLE);
    return $type ? $type->getSource()->getConfiguration()['source_field'] ?? 'field_media_image' : 'field_media_image';
  }

  /**
   * The image source field's third-party settings (extensions, max size, dir).
   *
   * @return array<string, mixed>
   */
  private function sourceFieldSettings(): array {
    $field = $this->entityTypeManager->getStorage('field_config')
      ->load('media.' . self::BUNDLE . '.' . $this->sourceFieldName());
    return $field ? $field->getSettings() : [];
  }

  /**
   * The stream-wrapper directory uploads land in, from the field's settings.
   */
  private function uploadDirectory(array $settings): string {
    $scheme = (string) ($settings['uri_scheme'] ?? 'public');
    $dir = trim((string) ($settings['file_directory'] ?? ''), '/');
    // Resolve any tokens the field directory carries — the core default is
    // '[date:custom:Y]-[date:custom:m]' → '2026-07'. This mirrors core's
    // FileItem::doGetUploadLocation() so programmatic uploads land in the SAME
    // directory as UI uploads. (The previous regex-strip of tokens collapsed a
    // token-only directory to the bare '-' separator → files at public://-/.)
    if ($dir !== '') {
      $dir = PlainTextOutput::renderFromHtml($this->token->replace($dir));
    }
    $dir = trim($dir, '/');
    return $scheme . '://' . ($dir !== '' ? $dir : 'media');
  }

}
