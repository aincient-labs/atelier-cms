<?php

declare(strict_types=1);

namespace Drupal\aincient_studio_media\Controller;

use Drupal\aincient_core\File\ImageUploadValidator;
use Drupal\aincient_pages\MediaRepository;
use Drupal\aincient_pages\MediaUsage;
use Drupal\Core\Database\DatabaseException;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\File\Exception\FileException;
use Drupal\media\MediaInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * JSON API of the Media studio's editor rail — ONE image item's detail + writes.
 *
 * Lives in the Library STUDIO module (plans/studio-modules.md Phase E): these
 * five routes exist only for the rail, so they are gated by the studio's
 * derived permission and by its on/off switch. Everything that other surfaces
 * also need — upload, token → derivative URL, the reference catalog — stays in
 * core (`aincient_pages`'s MediaController / ReferenceController), and all
 * shaping still goes through {@see MediaRepository} so the rail, the picker and
 * the agent's tools see the same library.
 */
final class MediaEditController implements ContainerInjectionInterface {

  public function __construct(
    private readonly MediaRepository $media,
    private readonly MediaUsage $usage,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self($container->get('aincient_pages.media'), $container->get('aincient_pages.media_usage'));
  }

  /**
   * GET /atelier/media/{media}/schema — the editable detail of one image item.
   *
   * The "open this media item" read behind the editor rail — the name, alt,
   * display-sized preview, and read-only facts (mime + dimensions + status).
   * Mirrors BlockController::blockSchema: a non-image bundle 404s, a view-access
   * denial 403s (so the console can render its dead-end pane), a source file
   * that has vanished 404s (nothing editable).
   */
  public function detail(MediaInterface $media): JsonResponse {
    if ($media->bundle() !== 'image') {
      return new JsonResponse(['error' => 'Not an editable image.'], 404);
    }
    if (!$media->access('view')) {
      return new JsonResponse(['error' => 'You don’t have access to view this media item.'], 403);
    }
    $row = $this->media->detail((string) $media->id());
    if ($row === NULL) {
      return new JsonResponse(['error' => 'That media item is missing its file.'], 404);
    }
    return new JsonResponse($row);
  }

  /**
   * POST /atelier/media/{media} — update an image item's name and/or alt text.
   *
   * JSON body `{ name?: string, alt?: string, focal?: {x, y}|null }` (focal in
   * percent; null clears it) — only the keys present are
   * written, so the two editor controls save independently. Returns the fresh
   * detail row. The words are for everybody who has the studio and sees the
   * image: they are part of writing a page. Anything else changes the picture
   * and takes edit access (403), and then nothing is written. Wrong bundle
   * (404), bad input (422).
   */
  public function save(MediaInterface $media, Request $request): JsonResponse {
    if ($media->bundle() !== 'image') {
      return new JsonResponse(['error' => 'Not an editable image.'], 404);
    }
    if (!$media->access('view')) {
      return new JsonResponse(['error' => 'You don’t have access to this media item.'], 403);
    }
    $body = json_decode((string) $request->getContent(), TRUE);
    if (!is_array($body)) {
      return new JsonResponse(['error' => 'Expected a JSON object.'], 400);
    }
    $fields = array_intersect_key($body, ['name' => TRUE, 'alt' => TRUE, 'focal' => TRUE]);
    if (array_key_exists('focal', $fields) && !$media->access('update')) {
      return new JsonResponse(['error' => 'You can change the name and alt text of this image, but not its focus point.'], 403);
    }
    try {
      $row = $this->media->updateMetadata((string) $media->id(), $fields);
    }
    catch (\Throwable $e) {
      return self::unprocessable($e);
    }
    return new JsonResponse(['item' => $row]);
  }

  /**
   * POST /atelier/media/{media}/file — swap the image file, keeping the token.
   *
   * Multipart body: `file` (the replacement image). The `media:<id>` token is
   * unchanged, so every page/block/chrome that embeds it now serves the new
   * bytes with no reference rewrite. Alt text is preserved. Gated on edit access.
   */
  public function replaceFile(MediaInterface $media, Request $request): JsonResponse {
    if ($media->bundle() !== 'image') {
      return new JsonResponse(['error' => 'Not an editable image.'], 404);
    }
    if (!$media->access('update')) {
      return new JsonResponse(['error' => 'You don’t have access to edit this media item.'], 403);
    }
    $file = $request->files->get('file');
    if ($file === NULL) {
      return new JsonResponse(['error' => ImageUploadValidator::noFile($request)], 400);
    }
    try {
      $row = $this->media->replaceFile((string) $media->id(), $file);
    }
    catch (\Throwable $e) {
      return self::unprocessable($e);
    }
    return new JsonResponse(['item' => $row]);
  }

  /**
   * POST /atelier/media/{media}/replace-from — overwrite {media} with another
   * item's bytes, keeping {media}'s token.
   *
   * JSON body `{ from: 'media:<id>' }`. The "commit this edit onto the original"
   * write: {media} is the original every page embeds, `from` the generated edit
   * result. {media} keeps its `media:<id>` token, so consumers update in place.
   * Gated on edit access to {media} (403), wrong bundle (404), bad input (422).
   */
  public function replaceFrom(MediaInterface $media, Request $request): JsonResponse {
    if ($media->bundle() !== 'image') {
      return new JsonResponse(['error' => 'Not an editable image.'], 404);
    }
    if (!$media->access('update')) {
      return new JsonResponse(['error' => 'You don’t have access to edit this media item.'], 403);
    }
    $body = json_decode((string) $request->getContent(), TRUE);
    $from = is_array($body) ? (string) ($body['from'] ?? '') : '';
    if ($from === '') {
      return new JsonResponse(['error' => 'Expected a JSON body with a "from" media token.'], 400);
    }
    try {
      $row = $this->media->replaceFromMedia((string) $media->id(), $from);
    }
    catch (\Throwable $e) {
      return self::unprocessable($e);
    }
    return new JsonResponse(['item' => $row]);
  }

  /**
   * POST /atelier/media/{media}/delete — delete an image-media item.
   *
   * The human's explicit discard for an unwanted (e.g. just-generated) image.
   * Returns `{ deleted: true }`. Gated on delete access (403), wrong bundle (404);
   * refused with 409 while the image is still in use, since it can't be undone.
   */
  public function delete(MediaInterface $media): JsonResponse {
    if ($media->bundle() !== 'image') {
      return new JsonResponse(['error' => 'Not an editable image.'], 404);
    }
    if (!$media->access('delete')) {
      return new JsonResponse(['error' => 'You don’t have access to delete this media item.'], 403);
    }
    if ($refused = $this->stillUsed($media, 'deleted')) {
      return $refused;
    }
    try {
      $this->media->delete((string) $media->id());
    }
    catch (\Throwable $e) {
      return self::unprocessable($e);
    }
    return new JsonResponse(['deleted' => TRUE]);
  }

  /**
   * GET /atelier/media/{media}/usage — asked before offering to delete.
   *
   * `placements` hold the image back; `locked_drafts` only lose their picture.
   */
  public function usage(MediaInterface $media): JsonResponse {
    if ($media->bundle() !== 'image') {
      return new JsonResponse(['error' => 'Not an editable image.'], 404);
    }
    if (!$media->access('delete')) {
      return new JsonResponse(['error' => 'You don’t have access to delete this media item.'], 403);
    }
    return new JsonResponse([
      'placements' => $this->usage->placements((string) $media->id()),
      'locked_drafts' => $this->usage->lockedDrafts((string) $media->id()),
    ]);
  }

  /**
   * The refusal while the image is still placed somewhere, or NULL.
   */
  private function stillUsed(MediaInterface $media, string $verb): ?JsonResponse {
    $placements = $this->usage->placements((string) $media->id());
    return $placements === [] ? NULL : new JsonResponse([
      'error' => "This image is still used, so it can’t be $verb. Remove it from these first: " . implode(', ', $placements) . '.',
      'placements' => $placements,
    ], 409);
  }

  /**
   * POST /atelier/media/{media}/discard — the human rejects a generated image.
   *
   * Unpublishes it (DECISIONS 0512): it stays in the Library, marked, and can be
   * restored, but the Pages agent stops offering it. Refused with 409 while the
   * image is still placed on a page, block, the identity or the chrome, since
   * an unpublished image stops rendering for visitors.
   */
  public function discard(MediaInterface $media): JsonResponse {
    if ($media->bundle() !== 'image') {
      return new JsonResponse(['error' => 'Not an editable image.'], 404);
    }
    if (!$media->access('update')) {
      return new JsonResponse(['error' => 'You don’t have access to edit this media item.'], 403);
    }
    if ($refused = $this->stillUsed($media, 'discarded')) {
      return $refused;
    }
    try {
      $row = $this->media->setPublished((string) $media->id(), FALSE);
    }
    catch (\Throwable $e) {
      return self::unprocessable($e);
    }
    return new JsonResponse(['item' => $row]);
  }

  /**
   * POST /atelier/media/{media}/restore — undo a discard (publish it again).
   */
  public function restore(MediaInterface $media): JsonResponse {
    if ($media->bundle() !== 'image') {
      return new JsonResponse(['error' => 'Not an editable image.'], 404);
    }
    if (!$media->access('update')) {
      return new JsonResponse(['error' => 'You don’t have access to edit this media item.'], 403);
    }
    try {
      $row = $this->media->setPublished((string) $media->id(), TRUE);
    }
    catch (\Throwable $e) {
      return self::unprocessable($e);
    }
    return new JsonResponse(['item' => $row]);
  }

  /**
   * 422 for a refused write. Our own messages are written for the editor; a
   * fault of the database or the disk is not, and its SQL (table and column names, the values) never
   * reaches the client: it is logged and the editor gets a plain sentence.
   */
  private static function unprocessable(\Throwable $e): JsonResponse {
    if ($e instanceof DatabaseException || $e instanceof EntityStorageException || $e instanceof FileException || $e instanceof \Error) {
      \Drupal::logger('aincient_studio_media')->error('A media item could not be saved: @message', ['@message' => $e->getMessage()]);
      return new JsonResponse(['error' => 'The image could not be saved.'], 422);
    }
    return new JsonResponse(['error' => $e->getMessage()], 422);
  }

}
